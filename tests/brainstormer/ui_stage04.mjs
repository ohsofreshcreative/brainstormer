// Kontrola UI etapu 04 (headless Chromium): moduł Wiedza — lista, formularz, wpis, historia i porównanie,
// odłożony zapis po konflikcie dwóch sesji, konflikt źródeł, snapshoty. Klawiatura, stany, 4 szerokości,
// tekst 200%, kontrast, role. Dane syntetyczne (TEST-S04UI…), sprzątane na końcu.
// Użycie: node ui_stage04.mjs <playwright-core dir> <chrome-headless-shell> <plik kont> <katalog fixture> <katalog screenshotów> <wrapper wp-cli>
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
const shot = (page, name) => page.screenshot({ path: `${shotsDir}/${name}.png`, fullPage: true })
const submitVia = async (page, locator, urlPattern) => {
  await locator.focus()
  await Promise.all([page.waitForURL(urlPattern), page.keyboard.press('Enter')])
}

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

/*--- Dane: projekt, materiał, notatka ---*/
await page.goto(`${app}/projekty/nowy`)
await page.fill('#project-name', 'TEST-S04UI Wiedza — projekt demonstracyjny z długą nazwą do sprawdzenia zawijania')
await page.fill('#project-company', 'Przykład sp. z o.o.')
await Promise.all([page.waitForURL(/projekty\/[0-9a-f-]{36}\?komunikat=utworzono/), page.locator('form [type="submit"]').first().click()])
const projectUrl = page.url().split('?')[0]
const k = `${projectUrl}/wiedza`
await page.goto(`${projectUrl}/materialy`)
await page.setInputFiles('#source-file', `${fixtures}/notes.txt`)
await page.fill('#source-title', 'Notatki ze spotkania (syntetyczne)')
await Promise.all([page.waitForURL(/komunikat=przeslano/), page.locator('form[enctype] [type="submit"]').click()])
wp('bstorm', 'jobs', 'work', '--drain', '--timeout=30')
await page.goto(`${projectUrl}/notatki`)
await page.fill('#note-title', 'Ustalenia z warsztatu')
await page.fill('#note-body', 'Zarząd: cel to 30% leadów z WWW (dane syntetyczne).')
await Promise.all([page.waitForURL(/dodano-notatke/), page.locator('form [type="submit"]').first().click()])

/*--- Lista: stan pusty, zakładka projektu ---*/
await page.goto(k)
check('E1 pusta baza → stan empty z CTA', (await page.locator('[data-state="empty"]').count()) === 1)
check('N1 zakładka „Wiedza”: aria-current', (await page.locator('nav[aria-label="Sekcje projektu"] [aria-current="page"]').innerText()).trim() === 'Wiedza')
await shot(page, 's04-wiedza-pusta-1440')

/*--- Formularz klawiaturą: błąd faktu bez źródła, potem zapis ze źródłem ---*/
await submitVia(page, page.getByRole('link', { name: 'Dodaj pierwszy wpis' }), '**/wiedza/nowy')
await page.focus('#k-type')
await page.selectOption('#k-type', 'fact')
await page.keyboard.press('Tab')
check('K1 Tab: typ → kategoria', await page.evaluate(() => document.activeElement?.id === 'k-category'))
await page.selectOption('#k-category', 'goals')
await page.keyboard.press('Tab'); await page.keyboard.type('Cel: 30% leadów z WWW')
await page.keyboard.press('Tab'); await page.keyboard.type('Cel biznesowy na 2027 według zarządu.')
await page.keyboard.press('Tab')
check('K2 Tab: treść → lista źródeł (select multiple)', await page.evaluate(() => document.activeElement?.id === 'k-refs'))
const [bad] = await Promise.all([page.waitForNavigation(), page.locator('form [type="submit"]').first().click()])
check('E2 fakt bez źródła → 422, aria-invalid i komunikat przy źródłach', bad.status() === 422 && (await page.getAttribute('#k-refs', 'aria-invalid')) === 'true'
  && (await page.locator('#k-refs-error').innerText()).includes('Fakt wymaga źródła'), bad.status())
check('E3 wartości formularza zachowane po błędzie', (await page.inputValue('#k-title')) === 'Cel: 30% leadów z WWW')
await shot(page, 's04-formularz-blad-1440')
const noteOption = await page.locator('#k-refs optgroup[label="Notatki projektu"] option').first().getAttribute('value')
const chunkOption = await page.locator('#k-refs option[value^="chunk:"]').nth(1).getAttribute('value')
await page.selectOption('#k-refs', [noteOption, chunkOption])
await submitVia(page, page.locator('form [type="submit"]').first(), /wiedza\/[0-9a-f-]{36}\?komunikat=dodano-wpis/)
const itemUrl = page.url().split('?')[0]
check('S1 wpis: rewizja 1, do przeglądu, źródła z lokalizacją', (await page.getByText('rewizja 1 (bieżąca)').count()) === 1 && (await page.getByText(/wiersze \d+–\d+/).count()) >= 1
  && (await page.getByText('Do przeglądu').count()) >= 1)
await shot(page, 's04-wpis-1440')

/*--- Przegląd klawiaturą ---*/
await submitVia(page, page.getByRole('button', { name: 'Zatwierdź' }), /komunikat=zatwierdzono/)
check('S2 zatwierdzenie z klawiatury, komunikat w aria-live', (await page.getByText('Rewizja została zatwierdzona.').count()) === 1 && (await page.locator('main [data-state] , main [role="status"]').count()) >= 1)

/*--- Konflikt dwóch sesji: dwa niezależne logowania ---*/
const s2 = await login('bstorm_test_strategist')
await page.goto(`${itemUrl}/edycja`)
await s2.page.goto(`${itemUrl}/edycja`)
await page.fill('#k-body', 'SESJA A: cel potwierdzony w drugiej rozmowie.')
await page.fill('#k-change-note', 'potwierdzenie')
await Promise.all([page.waitForURL(/nowa-rewizja/), page.locator('form [type="submit"]').first().click()])
await s2.page.fill('#k-body', 'SESJA B: cel obniżony do 20% leadów.')
await Promise.all([s2.page.waitForURL(/odlozone\/[0-9a-f-]{36}$/), s2.page.locator('form [type="submit"]').first().click()])
const pendingUrl = s2.page.url()
check('L1 druga sesja → odłożony zapis (stale), diff obu wersji', (await s2.page.locator('[data-state="stale"]').count()) === 1
  && (await s2.page.getByText('SESJA B: cel obniżony do 20% leadów.').count()) >= 1 && (await s2.page.getByText('SESJA A: cel potwierdzony w drugiej rozmowie.').count()) >= 1)
await shot(s2.page, 's04-konflikt-zapisu-1440')
await page.goto(itemUrl)
check('L2 wpis: wersja A zapisana + ostrzeżenie o odłożonym zapisie + obowiązuje rew. 1', (await page.getByText('Odłożony zapis czeka na decyzję').count()) === 1
  && (await page.getByText('Obowiązuje zatwierdzona rewizja 1').count()) === 1)
await Promise.all([s2.page.waitForURL(/zastosowano-odlozony/), s2.page.getByRole('button', { name: /Zapisz moją wersję/ }).click()])
await s2.context.close()

/*--- Porównanie rewizji ---*/
await page.goto(`${itemUrl}/porownaj?od=2&do=3`)
check('P1 porównanie: oznaczenia dodano/usunięto (tekst, nie tylko kolor)', (await page.locator('.sr-only', { hasText: 'Dodano:' }).count()) >= 1 && (await page.locator('.sr-only', { hasText: 'Usunięto:' }).count()) >= 1)
await shot(page, 's04-porownanie-1440')

/*--- Snapshot ---*/
await page.goto(itemUrl)
await Promise.all([page.waitForURL(/zatwierdzono/), page.getByRole('button', { name: 'Zatwierdź' }).click()])
await page.goto(`${k}/snapshoty`)
await page.fill('#snap-label', 'Po warsztacie (syntetyczny)')
await Promise.all([page.waitForURL(/snapshoty\/[0-9a-f-]{36}\?komunikat=snapshot/), page.locator('form [type="submit"]').first().click()])
const snapshotUrl = page.url().split('?')[0]
check('SN1 snapshot: integralność potwierdzona', (await page.getByText('Integralność potwierdzona').count()) === 1)
await page.goto(`${itemUrl}/edycja`)
await page.fill('#k-body', 'PO SNAPSHOCIE: nowa treść celu.')
await Promise.all([page.waitForURL(/nowa-rewizja/), page.locator('form [type="submit"]').first().click()])
await Promise.all([page.waitForURL(/zatwierdzono/), page.getByRole('button', { name: 'Zatwierdź' }).click()])
await page.goto(snapshotUrl)
check('SN2 snapshot po edycji pokazuje dawną treść i informację o zmianie', (await page.getByText('SESJA B: cel obniżony do 20% leadów.').count()) === 1
  && (await page.getByText('PO SNAPSHOCIE').count()) === 0 && (await page.getByText(/Wiedza zmieniła się po utworzeniu snapshotu/).count()) === 1)
await shot(page, 's04-snapshot-1440')

/*--- Konflikt źródeł ---*/
await page.goto(`${k}/nowy`)
await page.selectOption('#k-type', 'hypothesis')
await page.selectOption('#k-category', 'goals')
await page.fill('#k-title', 'Cel: 50% leadów z WWW')
await page.fill('#k-body', 'Hipoteza z innego źródła — rozbieżna z zatwierdzonym celem.')
await Promise.all([page.waitForURL(/dodano-wpis/), page.locator('form [type="submit"]').first().click()])
const item2Url = page.url().split('?')[0]
check('B1 hipoteza bez źródła: znacznik „Brak evidence”', (await page.getByText('⚠ Brak evidence').count()) >= 1)
await page.fill('#conflict-description', 'Dwa różne cele procentowe w źródłach.')
await Promise.all([page.waitForURL(/konflikty\/[0-9a-f-]{36}\?komunikat=zgloszono-konflikt/), page.getByRole('button', { name: 'Zgłoś konflikt' }).click()])
const conflictUrl = page.url().split('?')[0]
await shot(page, 's04-konflikt-zrodel-1440')
await page.goto(item2Url)
check('B2 zatwierdzenie zablokowane z widocznym wyjaśnieniem (aria-disabled)', (await page.locator('button[aria-disabled="true"]', { hasText: 'Zatwierdź' }).count()) === 1
  && (await page.getByText('Najpierw rozstrzygnij konflikt źródeł.').count()) === 1)
await page.goto(conflictUrl)
await page.getByLabel('Obowiązuje wpis A — wpis B zostaje odrzucony').check()
const [noNote] = await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Rozstrzygnij' }).click()])
check('B3 rozstrzygnięcie bez uzasadnienia → 422 przy polu', noNote.status() === 422 && (await page.getAttribute('#resolution-note', 'aria-invalid')) === 'true', noNote.status())

/*--- Lista z danymi ---*/
await page.goto(k)
await shot(page, 's04-wiedza-lista-1440')
await page.goto(`${k}/konflikty`)
await shot(page, 's04-konflikty-1440')

/*--- Szerokości i zoom ---*/
const routes = {
  lista: k, nowy: `${k}/nowy`, wpis: itemUrl, edycja: `${itemUrl}/edycja`, porownanie: `${itemUrl}/porownaj?od=1&do=4`,
  odlozony: pendingUrl, konflikty: `${k}/konflikty`, konflikt: conflictUrl, snapshoty: `${k}/snapshoty`, snapshot: snapshotUrl, wybor: `${app}/wiedza`,
}
for (const width of [1440, 1280, 768, 390]) {
  await page.setViewportSize({ width, height: 900 })
  for (const [name, url] of Object.entries(routes)) {
    await page.goto(url)
    check(`H ${name} @${width} bez poziomego scrolla`, await noHScroll(page))
    if (width === 390 || (width === 768 && ['lista', 'wpis', 'porownanie'].includes(name))) await shot(page, `s04-${name}-${width}`)
  }
}
for (const width of [1280, 390]) {
  await page.setViewportSize({ width, height: 900 })
  for (const name of ['lista', 'wpis', 'porownanie', 'konflikt']) {
    await page.goto(routes[name])
    await page.evaluate(() => { document.documentElement.style.fontSize = '200%' })
    check(`Z ${name} tekst 200% @${width} bez poziomego scrolla`, await noHScroll(page))
  }
}
await shot(page, 's04-zoom200-konflikt-390')

/*--- Kontrast ---*/
await page.setViewportSize({ width: 1440, height: 900 })
await page.goto(k)
for (const [label, sel] of Object.entries({
  'status do przeglądu': 'main ul span.rounded-full.bg-bs-info-soft',
  'znacznik brak evidence': 'main ul span.bg-bs-warning-soft',
  'pewność (tekst pomocniczy)': 'main ul .text-bs-muted',
  'podnawigacja aktywna': 'nav[aria-label="Moduł Wiedza"] [aria-current="page"]',
})) {
  const r = await contrast(page, sel)
  check(`C ${label} ≥ 4.5`, r !== null && r >= 4.5, r)
}
await page.goto(`${itemUrl}/porownaj?od=1&do=4`)
for (const [label, sel] of Object.entries({ 'diff: dodano': 'ol li.bg-bs-success-soft span.min-w-0', 'diff: usunięto': 'ol li.bg-bs-danger-soft span.min-w-0' })) {
  const r = await contrast(page, sel)
  check(`C ${label} ≥ 4.5`, r !== null && r >= 4.5, r)
}

/*--- Viewer ---*/
const v = await login('bstorm_test_viewer', 1280)
const nm = await v.page.goto(k)
check('V1 viewer bez członkostwa → 404 bez ujawniania danych', nm.status() === 404 && !(await v.page.content()).includes('TEST-S04UI'))
await page.goto(`${projectUrl}/czlonkowie`)
await page.selectOption('#member-user', String(accounts.bstorm_test_viewer.id))
await page.selectOption('#member-role', 'viewer')
await Promise.all([page.waitForURL(/dodano-czlonka/), page.locator('form:has(#member-user) [type="submit"]').click()])
await v.page.goto(k)
check('V2 viewer-członek: lista bez „Nowy wpis”', (await v.page.getByRole('link', { name: 'Nowy wpis' }).count()) === 0 && (await v.page.getByText('Cel: 30% leadów z WWW').count()) === 1)
const ve = await v.page.goto(`${itemUrl}/edycja`)
check('V3 viewer-członek: edycja → 403 (stan forbidden)', ve.status() === 403 && (await v.page.locator('[data-state="forbidden"]').count()) === 1)
await shot(v.page, 's04-viewer-403-1280')
await v.page.goto(itemUrl)
check('V4 viewer-członek: brak przycisków przeglądu, jawny tryb odczytu', (await v.page.getByRole('button', { name: 'Zatwierdź' }).count()) === 0 && (await v.page.getByText('Masz dostęp tylko do odczytu.').count()) === 1)
await v.context.close()

await context.close()
await browser.close()
wp('eval-file', new URL('./cleanup_test_projects.php', import.meta.url).pathname, 'TEST-S04UI')

console.log(JSON.stringify(results, null, 1))
process.exit(results.every((r) => r.status === 'PASS') ? 0 : 1)
