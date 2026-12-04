// Zrzut strony realizacji (16:9) dla biblioteki Realizacje: otwiera publiczny adres, klika „Akceptuj” w banerze cookies, robi JPEG.
// Bezpieczeństwo: tylko http(s); każde żądanie (także przekierowania i zasoby) jest sprawdzane przez DNS — adresy lokalne/prywatne są blokowane.
// Użycie: node snapshot.mjs <katalog joba>  (job.json → result.json [+ output.jpg])
import { chromium } from 'playwright-core'
import fs from 'node:fs'
import path from 'node:path'
import dns from 'node:dns/promises'
import net from 'node:net'

const dir = process.argv[2]
const job = JSON.parse(fs.readFileSync(path.join(dir, 'job.json'), 'utf8'))
const result = { status: 'error', cookies: false }
const write = () => fs.writeFileSync(path.join(dir, 'result.json'), JSON.stringify(result))

const privateIp = (ip) => {
  if (net.isIPv4(ip)) {
    const [a, b] = ip.split('.').map(Number)
    return a === 0 || a === 10 || a === 127 || (a === 169 && b === 254) || (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168) || (a === 100 && b >= 64 && b <= 127) || a >= 224
  }
  const v = ip.toLowerCase()
  return v === '::1' || v === '::' || v.startsWith('fc') || v.startsWith('fd') || v.startsWith('fe80') || v.startsWith('::ffff:') && privateIp(v.slice(7))
}
const hostCache = new Map()
const allowed = async (raw) => {
  let u
  try { u = new URL(raw) } catch { return false }
  if (u.protocol === 'data:' || u.protocol === 'blob:') return true
  if (u.protocol !== 'http:' && u.protocol !== 'https:') return false
  const host = u.hostname.replace(/^\[|\]$/g, '')
  if (/(^|\.)(localhost|local|internal|lan|test)$/i.test(host)) return false
  if (!hostCache.has(host)) {
    hostCache.set(host, (async () => {
      if (net.isIP(host)) return !privateIp(host)
      try { const list = await dns.lookup(host, { all: true }); return list.length > 0 && list.every((a) => !privateIp(a.address)) } catch { return false }
    })())
  }
  return hostCache.get(host)
}

// Teksty przycisków zgody (PL/EN/DE), sprawdzane w kolejności — najpierw „zaakceptuj wszystkie”.
const ACCEPT = [
  /^(zaakceptuj|akceptuj|akceptuję|zgadzam się na) wszystk/i, /^accept all/i, /^allow all/i, /^alle akzeptieren/i,
  /^(akceptuj|akceptuję|zaakceptuj|zgadzam się|zgoda|wyrażam zgodę|zezwól|rozumiem|ok|przejdź do serwisu)\b/i,
  /^(accept|i accept|agree|i agree|allow|got it|ok|okay|understood|continue)\b/i, /^(akzeptieren|zustimmen|einverstanden)\b/i,
]
async function acceptCookies(page) {
  for (const frame of page.frames()) {
    const found = await frame.evaluate((sources) => {
      const patterns = sources.map((s) => new RegExp(s, 'i'))
      const nodes = [...document.querySelectorAll('button, a, [role="button"], input[type="button"], input[type="submit"]')]
        .filter((n) => { const r = n.getBoundingClientRect(); const st = getComputedStyle(n); return r.width > 0 && r.height > 0 && st.visibility !== 'hidden' && st.display !== 'none' })
      for (const p of patterns) {
        const n = nodes.find((x) => p.test(((x.innerText || x.value || x.getAttribute('aria-label') || '') + '').trim().replace(/\s+/g, ' ')))
        if (n) { n.click(); return true }
      }
      return false
    }, ACCEPT.map((r) => r.source)).catch(() => false)
    if (found) return true
  }
  return false
}

let browser
try {
  if (!(await allowed(job.url))) { result.status = 'blocked'; write(); process.exit(0) }
  browser = await chromium.launch({
    executablePath: job.chrome,
    headless: true,
    timeout: 20000,
    args: ['--disable-background-networking', '--disable-component-update', '--disable-sync', '--no-first-run', '--disable-extensions', '--js-flags=--max-old-space-size=256', '--disable-dev-shm-usage'],
  })
  const context = await browser.newContext({ acceptDownloads: false, serviceWorkers: 'block', viewport: { width: job.width, height: job.height }, deviceScaleFactor: 1, locale: 'pl-PL' })
  await context.route('**/*', async (route) => ((await allowed(route.request().url())) ? route.continue() : route.abort('blockedbyclient')))
  const page = await context.newPage()
  const response = await page.goto(job.url, { waitUntil: 'load', timeout: job.timeout_ms })
  if (!response || response.status() >= 400) { result.status = 'http_' + (response ? response.status() : 0); write(); process.exit(0) }
  await page.waitForLoadState('networkidle', { timeout: 6000 }).catch(() => {})
  await page.waitForTimeout(1200)
  result.cookies = await acceptCookies(page)
  if (result.cookies) await page.waitForTimeout(1200)
  await page.evaluate(() => window.scrollTo(0, 0))
  await page.waitForTimeout(400)
  await page.screenshot({ path: path.join(dir, 'output.jpg'), type: 'jpeg', quality: 82, timeout: 10000 })
  result.status = 'ok'
} catch (e) {
  result.status = /Timeout/i.test(String(e?.name || e)) ? 'timeout' : 'error'
  // Początek (co padło) + koniec (logi Chrome z przyczyną startu).
  const msg = String(e?.message || e)
  result.error = msg.length > 2000 ? msg.slice(0, 300) + ' … ' + msg.slice(-1700) : msg
} finally {
  write()
  await browser?.close().catch(() => {})
}
