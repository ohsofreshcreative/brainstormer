// Renderer PDF Brainstormer (ADR-003): HTML eksportu (generowany serwerowo, bez skryptów) → PDF 16:9, 1 plansza = 1 strona.
// Izolacja: brak sieci (proxy do nieistniejącego portu, resolver MAP * ~NOTFOUND, offline, route abort dla wszystkiego poza data:),
// JavaScript strony wyłączony, treść przez setContent (bez file://), osobny profil, limit pamięci V8, twardy timeout po stronie PHP.
// Użycie: node render.mjs <katalog joba>  (job.json + input.html → result.json [+ output.pdf])
import { chromium } from 'playwright-core'
import fs from 'node:fs'
import path from 'node:path'

const dir = process.argv[2]
const job = JSON.parse(fs.readFileSync(path.join(dir, 'job.json'), 'utf8'))
const html = fs.readFileSync(path.join(dir, 'input.html'), 'utf8')
const result = { status: 'error', blocked: [], overflow: [], images_failed: [], fonts: [], version: null, slides: 0 }
const write = () => fs.writeFileSync(path.join(dir, 'result.json'), JSON.stringify(result))

let browser
try {
  browser = await chromium.launch({
    executablePath: job.chrome,
    headless: true,
    timeout: 20000,
    args: [
      '--proxy-server=http://127.0.0.1:9', '--proxy-bypass-list=<-loopback>', '--host-resolver-rules=MAP * ~NOTFOUND',
      '--disable-background-networking', '--disable-component-update', '--disable-domain-reliability', '--disable-sync', '--no-first-run',
      '--disable-extensions', '--disable-features=MediaRouter,OptimizationHints,Translate', '--js-flags=--max-old-space-size=256', '--disable-dev-shm-usage',
    ],
  })
  result.version = browser.version()
  if (job.expected_version && result.version !== job.expected_version) {
    result.status = 'renderer_version'
    write()
    process.exit(0)
  }
  const context = await browser.newContext({ javaScriptEnabled: false, offline: true, acceptDownloads: false, serviceWorkers: 'block', viewport: { width: job.width, height: job.height } })
  await context.route('**/*', (route) => {
    const url = route.request().url()
    if (url.startsWith('data:')) return route.continue()
    result.blocked.push(url.slice(0, 120))
    return route.abort('blockedbyclient')
  })
  const page = await context.newPage()
  page.on('request', (r) => { if (!r.url().startsWith('data:') && !result.blocked.includes(r.url().slice(0, 120))) result.blocked.push(r.url().slice(0, 120)) })
  await page.setContent(html, { waitUntil: 'load', timeout: job.timeout_ms })
  const probe = await page.evaluate(async (limit) => {
    await document.fonts.ready
    const faces = [...document.fonts].map((f) => ({ family: f.family.replace(/"/g, ''), weight: f.weight, status: f.status }))
    const slides = [...document.querySelectorAll('.bs-slide')].map((s, i) => {
      const body = s.querySelector('.bs-slide-body')
      const over = Math.max(body.scrollHeight - body.clientHeight, body.scrollWidth - body.clientWidth)
      return { i, id: s.dataset.slide, over, title: s.querySelector('.bs-slide-title')?.textContent || '' }
    })
    const images = [...document.images].filter((img) => !img.complete || img.naturalWidth === 0).map((img) => img.closest('[data-slide]')?.dataset.slide || '')
    return { faces, slides, images, scripts: document.scripts.length, title: document.title }
  }, job.overflow_limit)
  result.slides = probe.slides.length
  result.fonts = probe.faces
  result.images_failed = probe.images
  result.scripts = probe.scripts
  result.overflow = probe.slides.filter((s) => s.over > job.overflow_limit)
  result.marker = probe.title
  if (probe.faces.some((f) => f.status === 'error') || !probe.faces.some((f) => f.status === 'loaded')) result.status = 'font_failed'
  else if (probe.images.length) result.status = 'image_failed'
  else if (result.overflow.length) result.status = 'overflow'
  else {
    await page.pdf({ path: path.join(dir, 'output.pdf'), preferCSSPageSize: true, printBackground: true, timeout: job.timeout_ms })
    result.status = 'ok'
  }
} catch (e) {
  result.status = /Timeout/i.test(String(e?.name || e)) ? 'timeout' : 'error'
  // Początek (co padło) + koniec (logi Chrome z przyczyną startu).
  const msg = String(e?.message || e)
  result.error = msg.length > 2000 ? msg.slice(0, 300) + ' … ' + msg.slice(-1700) : msg
} finally {
  write()
  await browser?.close().catch(() => {})
}
