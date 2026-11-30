// Kontrola UI etapu 02 (headless Chromium): screenshoty 1440/1280/768/390, brak poziomego scrolla,
// klawiatura (skip link, drawer, tabs), powiększenie tekstu, reduced motion, błąd API, role, kontrast.
// Użycie: node ui_stage02.mjs <playwright-core dir> <chrome-headless-shell> <plik kont> <katalog screenshotów>
import { createRequire } from 'node:module'
import fs from 'node:fs'

const [pwDir, chrome, accountsFile, shotsDir] = process.argv.slice(2)
const { chromium } = createRequire(pwDir + '/')('playwright-core')
const base = process.env.BSTORM_BASE_URL || 'http://brainstormer.local'
const accounts = JSON.parse(fs.readFileSync(accountsFile, 'utf8'))
const results = []
const check = (name, ok, detail = '') => results.push({ name, status: ok ? 'PASS' : 'FAIL', detail: String(detail) })
const widths = [1440, 1280, 768, 390]
fs.mkdirSync(shotsDir, { recursive: true })

const browser = await chromium.launch({ executablePath: chrome, headless: true })

async function login(context, user) {
  const page = await context.newPage()
  await page.goto(`${base}/brainstormer/logowanie`)
  await page.fill('#user_login', user)
  await page.fill('#user_pass', accounts[user].password)
  await Promise.all([page.waitForURL('**/brainstormer/projekty'), page.press('#user_pass', 'Enter')])
  return page
}

const noHScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)

// Kontrast z obliczonych stylów (WCAG 2.x)
const contrastOf = (page, selector) => page.evaluate((sel) => {
  const el = document.querySelector(sel)
  if (!el) return null
  const parse = (c) => (c.match(/[\d.]+/g) || []).map(Number)
  const lum = ([r, g, b]) => {
    const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)
  }
  let node = el
  let bg = null
  while (node && node.nodeType === 1) {
    const c = parse(getComputedStyle(node).backgroundColor)
    if (c.length === 3 || (c.length === 4 && c[3] === 1)) { bg = c.slice(0, 3); break }
    node = node.parentElement
  }
  bg = bg || [255, 255, 255]
  const fg = parse(getComputedStyle(el).color).slice(0, 3)
  const [a, b] = [lum(fg), lum(bg)]
  return Math.round(((Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05)) * 100) / 100
}, selector)

/*--- OPERATOR ---*/
const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } })
const page = await login(ctx, 'bstorm_test_operator')

check('F1 brak bannera „style niezbudowane”', (await page.locator('body > [data-state="unconfigured"]').count()) === 0)
check('F2 font Inter załadowany', await page.evaluate(async () => { await document.fonts.ready; return document.fonts.check('16px Inter') && getComputedStyle(document.body).fontFamily.startsWith('Inter') }))
check('F3 polskie znaki bez fallbacku', await page.evaluate(async () => { await document.fonts.ready; return document.fonts.check('16px Inter', 'zażółć gęślą jaźń ŻÓŁĆ') }))

const pages = ['projekty', 'postep', 'discovery', 'wzorce', 'wzorce/komponenty', 'wzorce/stany', 'wzorce/discovery', 'wzorce/ux', 'wzorce/marketing', 'wzorce/edytor']

for (const width of widths) {
  await page.setViewportSize({ width, height: 900 })
  for (const route of pages) {
    await page.goto(`${base}/brainstormer/${route}`)
    await page.evaluate(() => document.fonts.ready)
    const ok = await noHScroll(page)
    check(`H ${route} @${width} bez poziomego scrolla`, ok)
    await page.screenshot({ path: `${shotsDir}/${route.replace('/', '-')}-${width}.png`, fullPage: true })
  }
}

/*--- Klawiatura: desktop ---*/
await page.setViewportSize({ width: 1440, height: 900 })
await page.goto(`${base}/brainstormer/projekty`)
await page.keyboard.press('Tab')
check('K1 pierwszy Tab = skip link (widoczny)', await page.evaluate(() => {
  const el = document.activeElement
  return el?.classList.contains('bstorm-skip') && el.getBoundingClientRect().width > 1
}))
await page.keyboard.press('Enter')
check('K2 skip link → main', await page.evaluate(() => document.activeElement?.id === 'bstorm-main'))
await page.goto(`${base}/brainstormer/projekty`)
const order = []
for (let i = 0; i < 6; i++) {
  await page.keyboard.press('Tab')
  order.push(await page.evaluate(() => (document.activeElement?.textContent || '').trim().split('\n')[0].trim()))
}
check('K3 kolejność Tab: skip → logo → nawigacja', order[1].startsWith('Brainstormer') && order[2].startsWith('Projekty') && order[3].startsWith('Discovery'), order.join(' | '))
check('K4 widoczny focus (outline)', await page.evaluate(() => getComputedStyle(document.activeElement).outlineStyle !== 'none'))

await page.goto(`${base}/brainstormer/wzorce/komponenty`)
await page.focus('#demo-tabs-tab-a')
await page.keyboard.press('ArrowRight')
check('K5 tabs: strzałka w prawo wybiera kolejną zakładkę', await page.evaluate(() =>
  document.activeElement?.id === 'demo-tabs-tab-b' && document.getElementById('demo-tabs-tab-b').getAttribute('aria-selected') === 'true'
  && !document.getElementById('demo-tabs-panel-b').hidden && document.getElementById('demo-tabs-panel-a').hidden))
await page.keyboard.press('End')
check('K6 tabs: End → ostatnia', await page.evaluate(() => document.activeElement?.id === 'demo-tabs-tab-c'))

await page.focus('[aria-controls="demo-drawer"]')
await page.keyboard.press('Enter')
check('K7 drawer: otwarty, fokus w środku', await page.evaluate(() => document.getElementById('demo-drawer').dataset.open === 'true' && document.getElementById('demo-drawer').contains(document.activeElement)))
for (let i = 0; i < 5; i++) await page.keyboard.press('Tab')
check('K8 drawer: pułapka fokusu', await page.evaluate(() => document.getElementById('demo-drawer').contains(document.activeElement)))
await page.keyboard.press('Escape')
check('K9 drawer: Esc zamyka i wraca do przycisku', await page.evaluate(() => document.getElementById('demo-drawer').dataset.open === 'false' && document.activeElement?.getAttribute('aria-controls') === 'demo-drawer'))
check('K10 zamknięty drawer niewidoczny dla fokusu', await page.evaluate(() => getComputedStyle(document.getElementById('demo-drawer')).visibility === 'hidden'))

const why = await page.locator('button[aria-disabled="true"]').first()
const describedBy = await why.getAttribute('aria-describedby')
check('K11 niegotowa akcja ma widoczne wyjaśnienie', !!describedBy && (await page.locator(`#${describedBy}`).isVisible()), await page.locator(`#${describedBy}`).textContent())

/*--- Mobile: sidebar jako drawer ---*/
await page.setViewportSize({ width: 390, height: 844 })
await page.goto(`${base}/brainstormer/projekty`)
check('M1 sidebar ukryty na 390', await page.evaluate(() => getComputedStyle(document.getElementById('bs-sidebar')).visibility === 'hidden'))
await page.focus('[aria-controls="bs-sidebar"]')
await page.keyboard.press('Enter')
check('M2 Menu otwiera nawigację, fokus w panelu', await page.evaluate(() => document.getElementById('bs-sidebar').dataset.open === 'true' && document.getElementById('bs-sidebar').contains(document.activeElement)))
await page.screenshot({ path: `${shotsDir}/menu-open-390.png` })
await page.keyboard.press('Escape')
check('M3 Esc zamyka menu i wraca do przycisku Menu', await page.evaluate(() => document.getElementById('bs-sidebar').dataset.open === 'false' && document.activeElement?.getAttribute('aria-controls') === 'bs-sidebar'))

await page.setViewportSize({ width: 768, height: 1024 })
await page.goto(`${base}/brainstormer/wzorce/edytor`)
await page.click('[aria-controls="editor-inspector"]')
check('M4 768: inspektor edytora jako drawer', await page.evaluate(() => document.getElementById('editor-inspector').dataset.open === 'true' && getComputedStyle(document.getElementById('editor-inspector')).visibility === 'visible'))
await page.screenshot({ path: `${shotsDir}/editor-inspector-drawer-768.png` })
await page.keyboard.press('Escape')

/*--- Powiększenie tekstu 200% ---*/
for (const width of [1280, 390]) {
  await page.setViewportSize({ width, height: 900 })
  for (const route of ['projekty', 'wzorce/stany', 'wzorce/edytor']) {
    await page.goto(`${base}/brainstormer/${route}`)
    await page.evaluate(() => { document.documentElement.style.fontSize = '200%' })
    check(`Z ${route} tekst 200% @${width} bez poziomego scrolla`, await noHScroll(page))
  }
}
await page.setViewportSize({ width: 1280, height: 900 })
await page.goto(`${base}/brainstormer/wzorce/stany`)
await page.evaluate(() => { document.documentElement.style.fontSize = '200%' })
await page.screenshot({ path: `${shotsDir}/text-zoom-200-1280.png` })

/*--- Błąd API i stan OK ---*/
await page.goto(`${base}/brainstormer/postep`)
await page.click('[data-bs-progress-refresh]')
await page.waitForFunction(() => ['ok', 'stale'].includes(document.querySelector('[data-bs-progress-status]').dataset.state))
check('A1 odświeżenie z API: ok/stale', true, await page.locator('[data-bs-progress-status]').textContent())
await page.route('**/wp-json/brainstormer/v1/progress', (route) => route.abort())
await page.click('[data-bs-progress-refresh]')
await page.waitForFunction(() => document.querySelector('[data-bs-progress-status]').dataset.state === 'error')
check('A2 błąd API: komunikat error w aria-live', (await page.locator('[data-bs-progress-status]').getAttribute('aria-live')) === 'polite', await page.locator('[data-bs-progress-status]').textContent())
check('A3 przycisk znów aktywny po błędzie', await page.locator('[data-bs-progress-refresh]').isEnabled())
await page.screenshot({ path: `${shotsDir}/postep-api-error-1280.png` })
await page.unroute('**/wp-json/brainstormer/v1/progress')

/*--- Kontrast z obliczonych stylów ---*/
await page.goto(`${base}/brainstormer/wzorce/komponenty`)
const contrastTargets = {
  'tekst nagłówka': 'h1',
  'tekst wyciszony (hint)': '#demo-name-hint',
  'błąd pola': '#demo-goal-error',
  'przycisk główny': 'main button.bg-bs-accent:not([aria-disabled])',
  'link nawigacji (sidebar)': 'nav a:not([aria-current])',
  'aktywny link nawigacji': 'nav a[aria-current="page"]',
  'status demo': '[data-demo-notice] span',
}
for (const [name, sel] of Object.entries(contrastTargets)) {
  const ratio = await contrastOf(page, sel)
  check(`C ${name} ≥ 4.5`, ratio !== null && ratio >= 4.5, ratio)
}
for (const status of ['done', 'stale', 'failed', 'pending', 'running']) {
  const ratio = await page.evaluate((s) => {
    const el = [...document.querySelectorAll('main span.rounded-full')].find((x) => x.textContent.includes(s))
    if (!el) return null
    el.id = 'cx-' + Math.random().toString(36).slice(2)
    return el.id
  }, { done: 'Ukończony', stale: 'Nieaktualny', failed: 'Niepowodzenie', pending: 'Oczekuje', running: 'W toku' }[status])
  const r = ratio ? await contrastOf(page, `#${ratio}`) : null
  check(`C status ${status} ≥ 4.5`, r !== null && r >= 4.5, r)
}

/*--- Reduced motion ---*/
const rm = await browser.newContext({ viewport: { width: 1280, height: 900 }, reducedMotion: 'reduce', storageState: await ctx.storageState() })
const rmPage = await rm.newPage()
await rmPage.goto(`${base}/brainstormer/wzorce/stany`)
check('R1 reduced motion: animacje wyłączone', await rmPage.evaluate(() => {
  const el = document.querySelector('[data-state="loading"] span.rounded')
  const cs = getComputedStyle(el)
  return cs.animationName === 'none' || parseFloat(cs.animationDuration) <= 0.0001
}))
await rm.close()

/*--- Viewer: menu wg ról, brak uprawnień ---*/
const vctx = await browser.newContext({ viewport: { width: 1280, height: 900 } })
const vpage = await login(vctx, 'bstorm_test_viewer')
const navLabels = await vpage.locator('nav[aria-label="Główna nawigacja"] a').allTextContents()
check('V1 viewer: brak Szablonów i Ustawień w menu', !navLabels.some((t) => /Szablony|Ustawienia/.test(t)), navLabels.map((t) => t.trim().split(/\s+/)[0]).join(','))
check('V2 viewer: brak przycisku „Nowy projekt”', (await vpage.getByText('Nowy projekt').count()) === 0)
const forbidden = await vpage.goto(`${base}/brainstormer/ustawienia`)
check('V3 viewer: /ustawienia → 403 ze stanem forbidden', forbidden.status() === 403 && (await vpage.locator('[data-state="forbidden"]').count()) === 1)
await vpage.screenshot({ path: `${shotsDir}/viewer-forbidden-1280.png`, fullPage: true })
const ops = await (async () => { await page.setViewportSize({ width: 1280, height: 900 }); await page.goto(`${base}/brainstormer/projekty`); return page.locator('nav[aria-label="Główna nawigacja"] a').allTextContents() })()
check('V4 operator: Szablony i Ustawienia w menu', ops.some((t) => t.includes('Szablony')) && ops.some((t) => t.includes('Ustawienia')))
await vctx.close()

await browser.close()
console.log(JSON.stringify(results, null, 1))
process.exit(results.every((r) => r.status === 'PASS') ? 0 : 1)
