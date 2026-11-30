// Kontrola UI etapu 10 (headless Chromium): Marketing Strategy — moduł i zakładka → utworzenie raportu z klawiatury bez UX →
// brak baseline jawny → generowanie całości (kolejka → podgląd) → akceptacja zbiorcza → bloki KPI / budżet / lejek /
// kampania / kanał z oznaczeniem propozycji modułu → poprawka KPI z klawiatury (błąd → wynik ze źródłem) → budżet;
// viewer, 4 szerokości, tekst 200%, kontrast.
// Dane syntetyczne (TEST-S10H…, tests/brainstormer/marketing_fixture.php), sprzątane na końcu.
// Użycie: node ui_stage10.mjs <playwright-core dir> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper wp-cli> <katalog roboczy>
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
const fixture = path.join(root, 'tests/brainstormer/marketing_fixture.php')
const stateFixture = path.join(root, 'tests/brainstormer/strategy_fixture.php')
const stateFile = path.join(workDir, 'state10.json')
fs.mkdirSync(shotsDir, { recursive: true })
fs.mkdirSync(workDir, { recursive: true })

wp('eval-file', fixture, 'cleanup')
wp('eval-file', fixture, 'setup', stateFile)
const state = JSON.parse(fs.readFileSync(stateFile, 'utf8'))
const mkUrl = `${app}/projekty/${state.project}/marketing`
const docState = (doc) => JSON.parse(wp('eval-file', stateFixture, 'state', stateFile, doc).trim().split('\n').pop())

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

/*--- Moduł i utworzenie z klawiatury ---*/
await page.goto(`${app}/marketing`)
check('M1 moduł Marketing Strategy w nawigacji dostępny (nie „planowany”), wybór projektu', (await page.getByRole('link', { name: 'TEST-S10H MKT A' }).count()) === 1
  && (await page.getByText('Raporty marketingowe: 0').count()) >= 1)
await page.goto(mkUrl)
check('M2 zakładka: stan pusty, bez wymogu raportu UX, pole snapshotu z etykietą', (await page.getByText('Brak raportu marketingowego').count()) === 1
  && (await page.getByText('Raport UX nie jest potrzebny').count()) === 1 && (await page.getByLabel('Snapshot wiedzy').count()) === 1)
await shot(page, 's10-marketing-pusty-1440')
await page.getByLabel('Tytuł raportu (opcjonalnie)').fill('Raport marketingowy — test UI')
await pressEnterOn(page, page.getByRole('button', { name: 'Utwórz raport marketingowy' }))
const docUrl = page.url().split('?')[0]
const doc = docUrl.split('/').pop()
check('M3 raport utworzony z klawiatury: 12 sekcji w spisie (+okładka), rewizja 1', /ux-utworzono/.test(page.url())
  && (await page.getByRole('navigation', { name: 'Sekcje raportu' }).getByRole('link').count()) === 13 && docState(doc).revisions === 1)
const goals = page.locator('#s-goals')
check('M4 brak baseline jawny: zasada „nie zero”, luka „Brak baseline”, brak ze snapshotu', (await goals.getByText(/nie zero/).count()) >= 1
  && (await goals.getByText(/Brak baseline/).count()) >= 1 && (await page.getByText('Brak danych o liczbie zapytań z WWW').count()) >= 1)
await shot(page, 's10-dokument-szablon-1440')

/*--- Generowanie całości ---*/
await page.getByLabel('Zakres').selectOption('all')
await pressEnterOn(page, page.getByRole('button', { name: 'Zleć propozycję' }))
const runUrl = page.url().split('?')[0]
check('M5 zlecenie: stan kolejki z bazy, dokument bez zmian', (await page.getByText('Generowanie w kolejce').count()) === 1 && docState(doc).revisions === 1)
wp('bstorm', 'jobs', 'work', '--drain', '--timeout=60')
await page.goto(runUrl)
const articles = page.locator('main article[id^="p-"]')
check('M6 podgląd: 12 propozycji z diffem; budżet z walutą i okresem; KPI bez baseline i bez wyniku', (await articles.count()) === 12
  && (await page.getByText(/15 000 PLN/).count()) >= 1 && (await page.getByText('brak pomiaru').count()) >= 2 && (await page.getByText('brak danych', { exact: true }).count()) >= 2)
await shot(page, 's10-podglad-propozycji-1440')
await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Zastosuj wszystkie oczekujące' }).dblclick()])
await page.waitForLoadState('load')
check('M7 podwójne kliknięcie „Zastosuj wszystkie”: jedna nowa rewizja, wynik decyzji (role=status)', docState(doc).revisions === 2 && (await page.getByRole('status').filter({ hasText: 'Wynik decyzji' }).count()) === 1)

/*--- Bloki marketingowe ---*/
await page.goto(docUrl)
const kpiTable = page.locator('#s-kpi table')
check('M8 KPI jako tabela z nagłówkami (jednostka, okres, baseline, cel, wartość rzeczywista, założenie)', (await kpiTable.locator('th[scope="col"]').count()) === 7 && (await kpiTable.getByText('(cel — prognoza)').count()) >= 1)
check('M9 budżet: scenariusze z kwotą, walutą i założeniami, ostrzeżenie „prognoza, nie gwarancja”', (await page.locator('#s-budget').getByText('Założenia', { exact: true }).count()) === 2
  && (await page.locator('#s-budget').getByText(/prognozą, nie gwarancją/).count()) === 1)
check('M10 lejek TOFU/MOFU/BOFU jako lista etapów; kampania bez uruchamiania w systemach reklamowych', (await page.locator('#s-funnel ol[aria-label="Etapy lejka"] > li').count()) === 3
  && (await page.locator('#s-campaigns').getByText(/nie jest uruchamiana w systemach reklamowych/).count()) === 1)
check('M11 rozróżnienie: „Propozycja strategii (moduł)” przy planach, „Baza wiedzy” przy treści opartej na faktach; podstawa i pewność przy blokach', (await page.locator('main').getByText('Propozycja strategii (moduł)').count()) >= 8
  && (await page.locator('main').getByText(/^Pewność:/).count()) >= 12 && (await page.locator('main svg, main iframe').count()) === 0)
await shot(page, 's10-dokument-po-akceptacji-1440')

/*--- Poprawka KPI z klawiatury ---*/
await pressEnterOn(page, page.locator('#s-kpi').getByRole('link', { name: /Popraw sekcję/ }))
const editUrl = page.url().split('?')[0]
const kpiField = page.getByLabel(/KPI \(jeden w linii\)/)
check('M12 formularz KPI: pole z etykietą i podpowiedzią o baseline i źródle wyniku', (await kpiField.count()) === 1 && (await page.getByText(/Pusty baseline = brak danych/).count()) === 1)
await kpiField.fill('Konwersja formularza | % | na czas kampanii |  | 3,5 | Benchmark | 2,1 | ')
await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Zapisz jako nową rewizję' }).click()])
check('M13 wynik bez źródła: alert z odnośnikiem do bloku, nic nie zapisano, treść zachowana', (await page.getByRole('alert').filter({ hasText: 'Nie zapisano zmian' }).count()) >= 1
  && (await page.getByRole('link', { name: 'Przejdź do bloku' }).count()) === 1 && (await page.getByLabel(/KPI \(jeden w linii\)/).inputValue()).includes('2,1') && docState(doc).revisions === 2)
await shot(page, 's10-blad-kpi-1440')
await page.getByLabel(/KPI \(jeden w linii\)/).fill('Konwersja formularza | % | na czas kampanii |  | 3,5 | Benchmark | 2,1 | GA4, marzec (syntetyczne)')
await pressEnterOn(page, page.getByRole('button', { name: 'Zapisz jako nową rewizję' }))
check('M14 wynik ze źródłem: nowa rewizja, cel i wynik osobno, oznaczenie „ręcznie”', docState(doc).revisions === 3 && (await page.locator('#s-kpi').getByText(/ręcznie: GA4, marzec/).count()) === 1)
await page.goto(`${docUrl}/sekcje/budget`)
check('M15 formularz budżetu: waluta i okres jako listy wyboru z etykietami', (await page.getByLabel('Waluta').count()) === 1 && (await page.getByLabel('Okres budżetu').count()) === 1)
await shot(page, 's10-edycja-budzetu-1440')
const budgetUrl = page.url().split('?')[0]

/*--- Szerokości, 200%, kontrast ---*/
for (const width of [390, 768, 1280, 1440]) {
  await page.setViewportSize({ width, height: 900 })
  for (const [name, url] of [['indeks', mkUrl], ['dokument', docUrl], ['podglad', runUrl], ['edycja-kpi', editUrl], ['edycja-budzet', budgetUrl], ['historia', `${docUrl}/historia`]]) {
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
  await shot(page, `s10-dokument-${width}`)
}
await page.setViewportSize({ width: 1440, height: 900 })
await page.goto(docUrl)
for (const sel of ['main .text-bs-muted', 'main .text-bs-warning', 'main .text-bs-success', 'main .text-bs-info', 'main .text-bs-accent']) {
  const r = await contrast(page, sel)
  check(`K kontrast ${sel} ≥ 4.5`, r === null || r >= 4.5, r)
}

/*--- Viewer ---*/
const v = await login('bstorm_test_viewer', 1280)
await v.page.goto(docUrl)
check('V1 viewer-członek: dokument tylko do odczytu', (await v.page.locator('main form[method="post"]').count()) === 0 && (await v.page.getByRole('link', { name: /Popraw sekcję/ }).count()) === 0)
await shot(v.page, 's10-viewer-dokument-1280')
await v.context.close()

await context.close()
await browser.close()
if (!process.env.BSTORM_KEEP) wp('eval-file', fixture, 'cleanup')

console.log(JSON.stringify(results, null, 1))
process.exit(results.every((r) => r.status === 'PASS') ? 0 : 1)
