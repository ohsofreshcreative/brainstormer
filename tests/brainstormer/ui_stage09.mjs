// Kontrola UI etapu 09 (headless Chromium): UX Strategy — utworzenie raportu z klawiatury → dokument z brakami →
// generowanie całości (kolejka → podgląd z diffem, proto-persona) → akceptacja zbiorcza + podwójne kliknięcie →
// bloki journey / IA / rekomendacje → poprawka sekcji z klawiatury → konflikt wersji (diff) → błąd persony →
// historia i rewizja; viewer, 4 szerokości, tekst 200%, kontrast.
// Dane syntetyczne (TEST-S09H…, tests/brainstormer/strategy_fixture.php), sprzątane na końcu.
// Użycie: node ui_stage09.mjs <playwright-core dir> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper wp-cli> <katalog roboczy>
import { createRequire } from 'node:module'
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const [pwDir, chrome, accountsFile, shotsDir, wpCli, workDir] = process.argv.slice(2)
const { chromium } = createRequire(pwDir + '/')('playwright-core')
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const base = process.env.BSTORM_BASE_URL || 'http://brainstormer.local'
const app = `${base}/brainstormer`
const accounts = JSON.parse(fs.readFileSync(accountsFile, 'utf8'))
const results = []
const check = (name, ok, detail = '') => results.push({ name, status: ok ? 'PASS' : 'FAIL', detail: String(detail) })
const wp = (...args) => execFileSync(wpCli, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })
const fixture = path.join(root, 'tests/brainstormer/strategy_fixture.php')
const stateFile = path.join(workDir, 'state09.json')
fs.mkdirSync(shotsDir, { recursive: true })
fs.mkdirSync(workDir, { recursive: true })

wp('eval-file', fixture, 'cleanup')
wp('eval-file', fixture, 'setup', stateFile)
const state = JSON.parse(fs.readFileSync(stateFile, 'utf8'))
const uxUrl = `${app}/projekty/${state.project}/ux`
const docState = (doc) => JSON.parse(wp('eval-file', fixture, 'state', stateFile, doc).trim().split('\n').pop())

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
const pressEnterOn = async (page, locator) => {
  await locator.focus()
  await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')])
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

/*--- Indeks i utworzenie z klawiatury ---*/
await page.goto(uxUrl)
check('U1 zakładka UX Strategy: stan pusty, bez wymogu marketingu, pole snapshotu z etykietą', (await page.getByText('Brak raportu UX').count()) === 1
  && (await page.getByText('Raport marketingowy nie jest potrzebny').count()) === 1 && (await page.getByLabel('Snapshot wiedzy').count()) === 1)
await shot(page, 's09-ux-pusty-1440')
await page.getByLabel('Tytuł raportu (opcjonalnie)').fill('Raport UX — test UI')
await pressEnterOn(page, page.getByRole('button', { name: 'Utwórz raport UX' }))
const docUrl = page.url().split('?')[0]
const doc = docUrl.split('/').pop()
check('U2 raport utworzony z klawiatury: komunikat, 9 sekcji w spisie, rewizja 1', /ux-utworzono/.test(page.url())
  && (await page.getByRole('navigation', { name: 'Sekcje raportu' }).getByRole('link').count()) === 10 && docState(doc).revisions === 1)
check('U3 braki i puste sekcje widoczne: wpis „brak”, stan pusty z celem sekcji', (await page.getByText('Brak danych o ruchu mobilnym').count()) >= 1
  && (await page.locator('#s-personas').innerText()).includes('Braki danych'))
await shot(page, 's09-dokument-szablon-1440')

/*--- Generowanie całości ---*/
await page.getByLabel('Zakres').selectOption('all')
await pressEnterOn(page, page.getByRole('button', { name: 'Zleć propozycję' }))
const runUrl = page.url().split('?')[0]
check('U4 zlecenie: podgląd przebiegu ze stanem kolejki z bazy (aria-live), dokument bez zmian', /ux-zlecono/.test(page.url()) && (await page.getByText('Generowanie w kolejce').count()) === 1 && docState(doc).revisions === 1)
await shot(page, 's09-generowanie-kolejka-1440')
wp('bstorm', 'jobs', 'work', '--drain', '--timeout=60')
await page.goto(runUrl)
const articles = page.locator('main article[id^="p-"]')
const persona = articles.filter({ hasText: 'Persony i potrzeby' })
check('U5 podgląd: 9 propozycji, diff otwarty, ostrzeżenie proto-persona i flaga obniżenia', (await articles.count()) === 9 && (await page.locator('details[open] summary', { hasText: 'Zmiany względem bieżącej treści' }).count()) === 9
  && (await persona.getByText(/Proto-persona \(hipoteza\)/).count()) === 1 && (await persona.getByText(/oznaczona jako proto-persona/).count()) === 1)
check('U6 przyciski akcji z nazwą sekcji dla czytników (sr-only)', (await page.getByRole('button', { name: 'Zastosuj w dokumencie — Persony i potrzeby' }).count()) === 1)
await shot(page, 's09-podglad-propozycji-1440')

/*--- Akceptacja zbiorcza + podwójne kliknięcie ---*/
await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Zastosuj wszystkie oczekujące' }).dblclick()])
await page.waitForLoadState('load')
check('U7 podwójne kliknięcie „Zastosuj wszystkie”: jedna nowa rewizja, wynik decyzji (role=status)', docState(doc).revisions === 2 && /ux-(zaakceptowano|juz)/.test(page.url())
  && (await page.getByRole('status').filter({ hasText: 'Wynik decyzji' }).count()) === 1)
await shot(page, 's09-akceptacja-wynik-1440')

/*--- Dokument po akceptacji: bloki kontrolowane ---*/
await page.goto(docUrl)
const journey = page.locator('#s-journey')
const ia = page.locator('#s-ia')
const recs = page.locator('#s-recommendations')
check('U8 journey: etapy jako lista z emocją tekstową; IA jako zagnieżdżone listy; brak SVG/iframe od AI', (await journey.locator('ol > li').count()) >= 4
  && (await ia.locator('ul ul ul li').count()) >= 1 && (await page.locator('main svg, main iframe').count()) === 0)
check('U9 rekomendacje: uzasadnienie, priorytet, cel pomiaru; podstawa i pewność przy każdym bloku', (await recs.getByText('Uzasadnienie').count()) === 3 && (await recs.getByText('Cel pomiaru').count()) === 3
  && (await recs.getByText('Założenie bez źródła').count()) >= 1 && (await page.locator('main').getByText(/^Pewność:/).count()) >= 9)
await shot(page, 's09-dokument-po-akceptacji-1440')

/*--- Poprawka sekcji z klawiatury ---*/
await pressEnterOn(page, page.locator('#s-personas').getByRole('link', { name: /Popraw sekcję/ }))
const editUrl = page.url().split('?')[0]
check('U10 formularz poprawki: etykiety pól, podstawa persony jako lista wyboru', (await page.getByLabel('Nazwa persony').count()) === 1 && (await page.getByLabel('Podstawa persony').count()) === 1 && (await page.getByLabel('Tytuł sekcji').count()) === 1)
await shot(page, 's09-edycja-sekcji-1440')
await page.getByLabel('Nazwa persony').fill('Kierownik zakupów (UI)')
await pressEnterOn(page, page.getByRole('button', { name: 'Zapisz jako nową rewizję' }))
check('U11 zapis poprawki → komunikat, nowa rewizja, nazwa w dokumencie', /ux-zapisano/.test(page.url()) && docState(doc).revisions === 3 && (await page.locator('#s-personas').getByText('Kierownik zakupów (UI)').count()) === 1)

/*--- Konflikt wersji: dwie karty ---*/
const other = await context.newPage()
await other.goto(editUrl)
await page.goto(editUrl)
await other.getByLabel('Nazwa persony').fill('Wersja z drugiej karty')
await Promise.all([other.waitForNavigation(), other.getByRole('button', { name: 'Zapisz jako nową rewizję' }).click()])
await page.getByLabel('Nazwa persony').fill('Wersja z pierwszej karty')
await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Zapisz jako nową rewizję' }).click()])
check('U12 konflikt: porównanie z bieżącą wersją, treść zachowana w polu, nic nie nadpisano', (await page.getByText('Porównanie z bieżącą wersją').count()) === 1
  && (await page.getByLabel('Nazwa persony').inputValue()) === 'Wersja z pierwszej karty' && docState(doc).revisions === 4)
await shot(page, 's09-konflikt-wersji-1440')
await other.close()

/*--- Błąd: persona z hipotez jako „badania” ---*/
await page.goto(editUrl)
await page.getByLabel('Podstawa persony').selectOption('research')
await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Zapisz jako nową rewizję' }).click()])
const alert = page.getByRole('alert').filter({ hasText: 'Nie zapisano zmian' })
check('U13 błąd persony: komunikat z odnośnikiem do bloku, blok wskazany, nic nie zapisano', (await alert.count()) >= 1 && (await page.getByRole('link', { name: 'Przejdź do bloku' }).count()) === 1
  && (await page.locator('#block-0[aria-describedby="block-0-error"]').count()) === 1 && docState(doc).revisions === 4)
await shot(page, 's09-blad-persony-1440')

/*--- Historia ---*/
await page.goto(`${docUrl}/historia`)
check('U14 historia: 4 rewizje z pochodzeniem', (await page.locator('tbody tr').count()) === 4)
await shot(page, 's09-historia-1440')
await page.goto(`${docUrl}/historia/1`)
check('U15 rewizja r1 tylko do odczytu, suma zgodna; jedyny formularz to „Przywróć” (etap 11, nowa rewizja)', (await page.getByText('Suma SHA-256 zgodna').count()) === 1 && (await page.locator('main form[method="post"]:not([data-bs-restore])').count()) === 0)

/*--- Szerokości, 200%, kontrast ---*/
for (const width of [390, 768, 1280, 1440]) {
  await page.setViewportSize({ width, height: 900 })
  for (const [name, url] of [['indeks', uxUrl], ['dokument', docUrl], ['podglad', runUrl], ['edycja', editUrl], ['historia', `${docUrl}/historia`]]) {
    await page.goto(url)
    check(`W ${name} @${width} bez poziomego scrolla`, await noHScroll(page))
    if (width === 390 || width === 1280) {
      await page.evaluate(() => { document.documentElement.style.fontSize = '200%' })
      check(`Z ${name} tekst 200% @${width} bez poziomego scrolla`, await noHScroll(page))
    }
  }
}
for (const width of [390, 768]) {
  await page.setViewportSize({ width, height: 900 })
  await page.goto(docUrl)
  await shot(page, `s09-dokument-${width}`)
  await page.goto(runUrl)
  await shot(page, `s09-podglad-${width}`)
}
await page.setViewportSize({ width: 1440, height: 900 })
await page.goto(docUrl)
for (const sel of ['main .text-bs-muted', 'main .text-bs-warning', 'main .text-bs-success', 'main .text-bs-accent']) {
  const r = await contrast(page, sel)
  check(`K kontrast ${sel} ≥ 4.5`, r === null || r >= 4.5, r)
}

/*--- Viewer ---*/
const v = await login('bstorm_test_viewer', 1280)
await v.page.goto(docUrl)
check('V1 viewer-członek: dokument tylko do odczytu', (await v.page.locator('main form[method="post"]').count()) === 0 && (await v.page.getByRole('link', { name: /Popraw sekcję/ }).count()) === 0)
await shot(v.page, 's09-viewer-dokument-1280')
await v.page.goto(runUrl)
check('V2 viewer: podgląd propozycji bez akcji', (await v.page.locator('main form[method="post"]').count()) === 0)
await v.context.close()

await context.close()
await browser.close()
if (!process.env.BSTORM_KEEP) wp('eval-file', fixture, 'cleanup')

console.log(JSON.stringify(results, null, 1))
process.exit(results.every((r) => r.status === 'PASS') ? 0 : 1)
