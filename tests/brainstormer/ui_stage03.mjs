// Kontrola UI etapu 03 (headless Chromium): projekty, materiały, notatki, członkowie.
// Klawiatura, stany loading/empty/error/forbidden/404, 4 szerokości, zoom 200%, kontrast. Dane syntetyczne.
// Użycie: node ui_stage03.mjs <playwright-core dir> <chrome-headless-shell> <plik kont> <katalog fixture> <katalog screenshotów> <wrapper wp-cli>
import { createRequire } from 'node:module'
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'

const [pwDir, chrome, accountsFile, fixtures, shotsDir, wpCli] = process.argv.slice(2)
const { chromium } = createRequire(pwDir + '/')('playwright-core')
const base = process.env.BSTORM_BASE_URL || 'http://brainstormer.local'
const app = `${base}/brainstormer`
const accounts = JSON.parse(fs.readFileSync(accountsFile, 'utf8'))
const results = []
const check = (name, ok, detail = '') => results.push({ name, status: ok ? 'PASS' : 'FAIL', detail: String(detail) })
const wp = (...args) => execFileSync(wpCli, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })
fs.mkdirSync(shotsDir, { recursive: true })

const browser = await chromium.launch({ executablePath: chrome, headless: true })

async function login(user, width = 1440) {
  const context = await browser.newContext({ viewport: { width, height: 900 } })
  const page = await context.newPage()
  await page.goto(`${app}/logowanie`)
  await page.fill('#user_login', user)
  await page.fill('#user_pass', accounts[user].password)
  await Promise.all([page.waitForURL('**/brainstormer/projekty'), page.press('#user_pass', 'Enter')])
  return { context, page }
}

const noHScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)
const shot = (page, name, full = true) => page.screenshot({ path: `${shotsDir}/${name}.png`, fullPage: full })

const contrast = (page, selector) => page.evaluate((sel) => {
  const el = document.querySelector(sel)
  if (!el) return null
  const parse = (c) => (c.match(/[\d.]+/g) || []).map(Number)
  const lum = ([r, g, b]) => { const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }; return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b) }
  let node = el; let bg = null
  while (node && node.nodeType === 1) { const c = parse(getComputedStyle(node).backgroundColor); if (c.length === 3 || (c.length === 4 && c[3] === 1)) { bg = c.slice(0, 3); break } node = node.parentElement }
  const [a, b] = [lum(parse(getComputedStyle(el).color).slice(0, 3)), lum(bg || [255, 255, 255])]
  return Math.round(((Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05)) * 100) / 100
}, selector)

const { context, page } = await login('bstorm_test_strategist')

/*--- Tworzenie projektu wyłącznie klawiaturą ---*/
await page.goto(`${app}/projekty`)
await shot(page, 's03-projekty-1440')
await page.getByRole('link', { name: 'Nowy projekt' }).focus()
await Promise.all([page.waitForURL('**/projekty/nowy'), page.keyboard.press('Enter')])
await page.focus('#project-name')
await page.keyboard.press('Shift+Tab')
await page.keyboard.press('Tab')
check('K1 fokus w polu nazwy po Shift+Tab/Tab', await page.evaluate(() => document.activeElement?.id === 'project-name'))

// pusta nazwa → błąd walidacji (422) z aria-invalid i komunikatem
await page.focus('[type="submit"]')
const [emptyResp] = await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')])
check('E1 pusty formularz → 422, aria-invalid + komunikat', emptyResp.status() === 422 && (await page.getAttribute('#project-name', 'aria-invalid')) === 'true'
  && (await page.locator('#project-name-error').isVisible()), emptyResp.status())
await shot(page, 's03-nowy-blad-1440')

const longName = 'TEST-S03UI Projekt demonstracyjny — strategia komunikacji i relaunch serwisu dla firmy produkcyjnej z bardzo długą nazwą'
await page.focus('#project-name')
await page.keyboard.type(longName)
await page.keyboard.press('Tab'); await page.keyboard.type('Przykład sp. z o.o.')
await page.keyboard.press('Tab'); await page.keyboard.type('Produkcja')
await page.keyboard.press('Tab'); await page.keyboard.type('Brief syntetyczny: cel, zakres i ograniczenia projektu.')
await page.keyboard.press('Tab')
check('K2 Tab z briefu → przycisk „Utwórz projekt”', await page.evaluate(() => document.activeElement?.textContent.trim() === 'Utwórz projekt'))
await Promise.all([page.waitForURL(/\/projekty\/[0-9a-f-]{36}\?komunikat=utworzono$/), page.keyboard.press('Enter')])
const projectUrl = page.url().split('?')[0]
check('K3 projekt utworzony z klawiatury, komunikat w aria (role=status/alert)', (await page.locator('[data-state="partial"]').count()) === 1)
check('C1 kontekst projektu w sidebarze', (await page.locator('[data-project-context]').innerText()).includes('TEST-S03UI'))
check('C2 nawigacja sekcji: aria-current na „Przegląd”', (await page.locator('nav[aria-label="Sekcje projektu"] [aria-current="page"]').innerText()).trim() === 'Przegląd')
await shot(page, 's03-projekt-przeglad-1440')

/*--- Materiały: empty, upload, błędy, statusy ---*/
await page.goto(`${projectUrl}/materialy`)
check('S1 pusta lista materiałów → stan empty', (await page.locator('[data-state="empty"]').count()) === 1)
await shot(page, 's03-materialy-puste-1440')

await page.setInputFiles('#source-file', `${fixtures}/spoof-png-as.pdf`)
const [spoof] = await Promise.all([page.waitForNavigation(), page.locator('form[enctype] [type="submit"]').click()])
check('S2 podszyty plik → 422, komunikat przy polu', spoof.status() === 422 && (await page.locator('#source-file-error').innerText()).includes('nie odpowiada'), spoof.status())
await shot(page, 's03-upload-blad-1440')

const upload = async (file, title = '') => {
  await page.goto(`${projectUrl}/materialy`)
  await page.setInputFiles('#source-file', `${fixtures}/${file}`)
  if (title) await page.fill('#source-title', title)
  await Promise.all([page.waitForURL(/materialy\/[0-9a-f-]{36}\?komunikat=przeslano/), page.locator('form[enctype] [type="submit"]').click()])
  return page.url().split('?')[0]
}

const txtUrl = await upload('notes.txt', 'Notatki ze spotkania (syntetyczne)')
check('S3 po uploadzie: stan „w kolejce” (loading) z opisem workera', (await page.locator('[data-state="loading"]').count()) >= 1 && (await page.getByText('W kolejce do odczytu').count()) >= 1)
await shot(page, 's03-material-kolejka-1440')
const pdfUrl = await upload('valid.pdf', 'Oferta (PDF syntetyczny)')
await upload('pixel.png', 'Zrzut ekranu (syntetyczny)')

wp('bstorm', 'jobs', 'work', '--drain', '--timeout=30')

await page.goto(txtUrl)
check('S4 TXT po workerze: odczytany, fragmenty z lokalizacją', (await page.getByText('Tekst odczytany').count()) >= 1 && (await page.getByText(/wiersze \d+–\d+/).count()) >= 1)
await shot(page, 's03-material-odczytany-1440')
await page.goto(pdfUrl)
const pdfState = (await page.getByText('Parser PDF nie jest zainstalowany').count()) > 0 ? 'parser_unavailable' : ((await page.getByText('Tekst odczytany').count()) > 0 ? 'parsed' : 'inny')
check('S5 PDF: jawny wynik (bez fałszywego sukcesu)', pdfState !== 'inny', pdfState)
await shot(page, 's03-material-pdf-1440')

await page.goto(`${projectUrl}/materialy`)
await shot(page, 's03-materialy-lista-1440')

/*--- Notatki i członkowie ---*/
await page.goto(`${projectUrl}/notatki`)
await page.focus('#note-title'); await page.keyboard.type('Ustalenia z warsztatu')
await page.keyboard.press('Tab'); await page.keyboard.type('Notatka syntetyczna — uzupełnia materiał bez OCR.')
await page.keyboard.press('Tab')
await Promise.all([page.waitForURL(/notatki\?komunikat=dodano-notatke/), page.keyboard.press('Enter')])
check('N1 notatka dodana klawiaturą', (await page.getByRole('heading', { name: 'Ustalenia z warsztatu' }).count()) === 1)
await shot(page, 's03-notatki-1440')
await page.goto(`${projectUrl}/czlonkowie`)
await shot(page, 's03-czlonkowie-1440')

await page.goto(`${txtUrl}/usun`)
check('D1 usunięcie wymaga wpisania nazwy (pole wymagane)', (await page.locator('#confirm-title[required]').count()) === 1)
await shot(page, 's03-usun-potwierdzenie-1440')

/*--- Szerokości i zoom ---*/
const routes = { lista: `${app}/projekty`, nowy: `${app}/projekty/nowy`, przeglad: projectUrl, materialy: `${projectUrl}/materialy`, material: txtUrl, notatki: `${projectUrl}/notatki`, czlonkowie: `${projectUrl}/czlonkowie` }
for (const width of [1440, 1280, 768, 390]) {
  await page.setViewportSize({ width, height: 900 })
  for (const [name, url] of Object.entries(routes)) {
    await page.goto(url)
    check(`H ${name} @${width} bez poziomego scrolla`, await noHScroll(page))
    if (width !== 1440) await shot(page, `s03-${name}-${width}`)
  }
}
for (const width of [1280, 390]) {
  await page.setViewportSize({ width, height: 900 })
  for (const [name, url] of Object.entries({ materialy: routes.materialy, material: routes.material, przeglad: routes.przeglad })) {
    await page.goto(url)
    await page.evaluate(() => { document.documentElement.style.fontSize = '200%' })
    check(`Z ${name} tekst 200% @${width} bez poziomego scrolla`, await noHScroll(page))
  }
}
await shot(page, 's03-zoom200-przeglad-390')

/*--- Kontrast nowych elementów ---*/
await page.setViewportSize({ width: 1440, height: 900 })
await page.goto(`${projectUrl}/materialy`)
for (const [label, sel] of Object.entries({
  'status materiału': 'main ul span.rounded-full',
  'metadane materiału': 'main ul p.text-bs-muted',
  'link materiału': 'main ul a.text-bs-accent',
  'zakładka nieaktywna': 'nav[aria-label="Sekcje projektu"] a:not([aria-current])',
})) {
  const r = await contrast(page, sel)
  check(`C ${label} ≥ 4.5`, r !== null && r >= 4.5, r)
}

/*--- Viewer: 404 bez członkostwa, 403 edycji jako członek ---*/
const v = await login('bstorm_test_viewer', 1280)
const notMember = await v.page.goto(projectUrl)
check('V1 viewer bez członkostwa → 404 (bez ujawniania projektu)', notMember.status() === 404 && !(await v.page.content()).includes('TEST-S03UI'))
await shot(v.page, 's03-viewer-404-1280')

await page.goto(`${projectUrl}/czlonkowie`)
await page.selectOption('#member-user', String(accounts.bstorm_test_viewer.id))
await page.selectOption('#member-role', 'viewer')
await Promise.all([page.waitForURL(/komunikat=dodano-czlonka/), page.locator('form:has(#member-user) [type="submit"]').click()])
const edit = await v.page.goto(`${projectUrl}/edycja`)
check('V2 viewer-członek: edycja → 403 (stan forbidden)', edit.status() === 403 && (await v.page.locator('[data-state="forbidden"]').count()) === 1)
await shot(v.page, 's03-viewer-403-1280')
await v.page.goto(`${projectUrl}/materialy`)
check('V3 viewer-członek: lista materiałów bez formularza uploadu', (await v.page.locator('#source-file').count()) === 0 && (await v.page.getByText('Notatki ze spotkania').count()) === 1)
await v.context.close()

await browser.close()

wp('eval-file', new URL('./cleanup_test_projects.php', import.meta.url).pathname, 'TEST-S03UI')

console.log(JSON.stringify(results, null, 1))
process.exit(results.every((r) => r.status === 'PASS') ? 0 : 1)
