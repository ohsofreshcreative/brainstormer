// Kontrola UI etapu 08 (headless Chromium): Synteza → przegląd (pochodzenie, sprzeczność, braki) → edycja z klawiatury →
// błąd (odrzucenie sprzeczności bez uzasadnienia) → akceptacja + podwójne kliknięcie → Enter w polu nie akceptuje →
// decyzja zbiorcza z klawiatury → snapshot do strategii; viewer, filtr pusty, 4 szerokości, tekst 200%, kontrast.
// Dane syntetyczne (TEST-S08H…, tests/brainstormer/synthesis_fixture.php), sprzątane na końcu.
// Użycie: node ui_stage08.mjs <playwright-core dir> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper wp-cli> <katalog roboczy>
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
const fixture = path.join(root, 'tests/brainstormer/synthesis_fixture.php')
const stateFile = path.join(workDir, 'state08.json')
fs.mkdirSync(shotsDir, { recursive: true })
fs.mkdirSync(workDir, { recursive: true })

wp('eval-file', fixture, 'cleanup')
wp('eval-file', fixture, 'setup', stateFile)
const state = JSON.parse(fs.readFileSync(stateFile, 'utf8'))
const synUrl = `${app}/projekty/${state.project}/synteza`
const proposals = (run) => JSON.parse(wp('eval-file', fixture, 'proposals', stateFile, run).trim().split('\n').pop())
const find = (list, kind, needle) => list.find((p) => p.kind === kind && (p.title + p.body).includes(needle))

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
await page.goto(synUrl)
check('U1 indeks: stan pusty, jawny status FigJam, sesje z etykietami', (await page.getByText('Jeszcze nie utworzono syntezy').count()) === 1
  && (await page.getByText('FigJam: wymiana plikowa, live niezweryfikowana').count()) === 1 && (await page.getByRole('checkbox', { name: /Warsztat 2 \(FigJam\)/ }).count()) === 1)
await shot(page, 's08-synteza-pusta-1440')
await page.getByRole('checkbox', { name: /Warsztat 1/ }).focus()
await page.keyboard.press('Space')
await page.getByRole('checkbox', { name: /Warsztat 2/ }).focus()
await page.keyboard.press('Space')
await pressEnterOn(page, page.getByRole('button', { name: 'Utwórz syntezę' }))
const runUrl = page.url().split('?')[0]
const run = runUrl.split('/').pop()
check('U2 synteza utworzona z klawiatury, komunikat „Gotowe”', /synteza-gotowa/.test(page.url()) && (await page.getByRole('status').filter({ hasText: 'Synteza gotowa' }).count()) + (await page.getByText('Synteza gotowa').count()) >= 1)
let list = proposals(run)

/*--- Przegląd ---*/
const contra = find(list, 'contradiction', 'budżet')
const contraCard = page.locator(`#p-${contra.uuid} article`)
check('U3 sprzeczność: obie wersje, ostrzegawcza ramka, pochodzenie z linkiem do sesji i node FigJam', (await contraCard.innerText()).includes('„50 tys. zł”') && (await contraCard.innerText()).includes('„120 tys. zł”')
  && (await contraCard.evaluate((el) => el.className.includes('border-bs-warning'))) && (await contraCard.getByRole('link', { name: /FigJam node 11:4/ }).count()) === 1)
check('U4 typy rozróżnione: fakt, hipoteza, brak (etykiety tekstowe, nie tylko kolor)', (await page.getByText('Typ: Fakt').count()) >= 1 && (await page.getByText('Typ: Hipoteza').count()) >= 3 && (await page.getByText('Typ: Brak wiedzy').count()) >= 2)
check('U5 checkboxy decyzji zbiorczej mają etykiety', (await page.getByRole('checkbox', { name: 'Zaznacz do decyzji zbiorczej' }).count()) === list.length)
await shot(page, 's08-przeglad-1440')

/*--- Błąd: odrzucenie sprzeczności bez uzasadnienia ---*/
await pressEnterOn(page, contraCard.getByRole('button', { name: 'Odrzuć' }))
check('U6 błąd widoczny (role=alert), nic nie odrzucono', (await page.getByRole('alert').filter({ hasText: 'wymaga uzasadnienia' }).count()) === 1 && proposals(run).find((p) => p.uuid === contra.uuid).status === 'pending')
await shot(page, 's08-blad-sprzecznosc-1440')

/*--- Edycja z klawiatury ---*/
const goal = find(list, 'insight', 'Więcej zapytań')
await page.goto(runUrl)
await pressEnterOn(page, page.locator(`#p-${goal.uuid}`).getByRole('link', { name: 'Edytuj' }))
check('U7 formularz edycji: etykiety pól, źródła jako lista wyboru', (await page.getByLabel('Typ wpisu').count()) === 1 && (await page.getByLabel('Źródła').count()) === 1 && (await page.getByLabel('Tytuł').count()) === 1)
await page.getByLabel('Tytuł').fill('Cel strony: więcej zapytań')
await shot(page, 's08-edycja-1440')
await pressEnterOn(page, page.getByLabel('Tytuł'))
check('U8 zapis edycji Enterem, powrót do przeglądu z komunikatem', /synteza-zapisano/.test(page.url()) && (await page.getByText('✎ edytowana (v2)').count()) === 1)

/*--- Enter w polu uzasadnienia zbiorczego nie akceptuje ---*/
const before = page.url()
await page.locator('#syn-batch-note').fill('test')
await page.locator('#syn-batch-note').press('Enter')
await page.waitForTimeout(600)
check('U9 Enter w polu tekstowym nie wysyła decyzji (domyślny przycisk wyłączony)', page.url() === before && proposals(run).every((p) => p.status === 'pending'))

/*--- Akceptacja + podwójne kliknięcie ---*/
await page.goto(runUrl)
const btn = page.locator(`#p-${goal.uuid}`).getByRole('button', { name: 'Akceptuj' })
await Promise.all([page.waitForNavigation(), btn.dblclick()])
await page.waitForLoadState('load')
const accepted = proposals(run).find((p) => p.uuid === goal.uuid)
check('U10 podwójne kliknięcie „Akceptuj”: jedna akceptacja, komunikat', accepted.status === 'accepted' && /synteza-(zaakceptowano|juz)/.test(page.url()))
await page.goto(`${app}/projekty/${state.project}/wiedza`)
check('U11 dokładnie jeden wpis wiedzy z tej propozycji', (await page.getByText('Cel strony: więcej zapytań').count()) === 1)

/*--- Decyzja zbiorcza z klawiatury ---*/
await page.goto(runUrl)
const f1 = find(list, 'followup', 'Kto podejmuje')
const gap = find(list, 'gap', 'Kto podejmuje')
for (const p of [f1, gap, contra]) {
  await page.locator(`#p-${p.uuid}`).getByRole('checkbox').focus()
  await page.keyboard.press('Space')
}
await pressEnterOn(page, page.getByRole('button', { name: 'Akceptuj zaznaczone' }))
const batchCard = page.getByRole('status').filter({ hasText: 'Wynik decyzji zbiorczej' })
check('U12 wynik decyzji zbiorczej (role=status), 3 zaakceptowane', (await batchCard.count()) === 1 && (await batchCard.getByText('Zaakceptowano').count()) === 3)
await shot(page, 's08-batch-wynik-1440')

/*--- Odrzucenie z uzasadnieniem ---*/
const fig = find(list, 'insight', '120 tys')
await page.locator(`#p-${fig.uuid} summary`).click()
await page.locator(`#note-${fig.uuid}`).fill('Bez potwierdzenia klienta')
await Promise.all([page.waitForNavigation(), page.locator(`#p-${fig.uuid}`).getByRole('button', { name: 'Odrzuć' }).click()])
check('U13 odrzucenie z uzasadnieniem widoczne w karcie', (await page.locator(`#p-${fig.uuid}`).innerText()).includes('„Bez potwierdzenia klienta”'))

/*--- Filtr pusty ---*/
await page.goto(`${runUrl}?rodzaj=contradiction&status=rejected`)
check('U14 filtr bez wyników: stan pusty', (await page.getByText('Żadna propozycja nie pasuje do filtru.').count()) === 1)

/*--- Snapshot do strategii ---*/
await page.goto(runUrl)
await page.getByLabel('Nazwa snapshotu (opcjonalnie)').fill('TEST strategia UI')
await pressEnterOn(page, page.getByRole('button', { name: 'Utwórz snapshot do strategii' }))
const snapUrl = page.url().split('?')[0]
const snapText = await page.locator('main').innerText()
check('U15 snapshot do strategii: wiedza, braki, sprzeczności, pytania uzupełniające; bez odrzuconych', /snapshot-strategia/.test(page.url()) && snapText.includes('Zatwierdzona wiedza')
  && snapText.includes('Sprzeczności (zatwierdzone jako jawne) (1)') && snapText.includes('Pytania uzupełniające (1)') && !snapText.includes('Bez potwierdzenia klienta') && !/\n120 tys\. zł\n/.test(snapText))
await shot(page, 's08-snapshot-strategia-1440')

/*--- Szerokości, 200%, kontrast ---*/
const editUrl = `${runUrl}/${find(list, 'insight', 'Firma Alfa').uuid}`
for (const width of [390, 768, 1280, 1440]) {
  await page.setViewportSize({ width, height: 900 })
  for (const [name, url] of [['indeks', synUrl], ['przeglad', runUrl], ['edycja', editUrl], ['snapshot', snapUrl]]) {
    await page.goto(url)
    check(`W ${name} @${width} bez poziomego scrolla`, await noHScroll(page))
    if (width === 390 || width === 1280) {
      await page.evaluate(() => { document.documentElement.style.fontSize = '200%' })
      check(`Z ${name} tekst 200% @${width} bez poziomego scrolla`, await noHScroll(page))
    }
  }
  if (width === 390) await shot(page, 's08-snapshot-390')
}
await page.setViewportSize({ width: 390, height: 900 })
await page.goto(runUrl)
await shot(page, 's08-przeglad-390')
await page.setViewportSize({ width: 768, height: 900 })
await page.goto(runUrl)
await shot(page, 's08-przeglad-768')
await page.setViewportSize({ width: 1440, height: 900 })
await page.goto(runUrl)
for (const sel of ['main .text-bs-muted', 'main .text-bs-warning', 'main .text-bs-success', 'main .text-bs-accent']) {
  const r = await contrast(page, sel)
  check(`K kontrast ${sel} ≥ 4.5`, r === null || r >= 4.5, r)
}

/*--- Viewer ---*/
const v = await login('bstorm_test_viewer', 1280)
await v.page.goto(runUrl)
check('V1 viewer-członek: przegląd tylko do odczytu (jedynie formularz filtra GET)', (await v.page.locator('main form[method="post"]').count()) === 0 && (await v.page.getByRole('button', { name: 'Akceptuj' }).count()) === 0)
await shot(v.page, 's08-viewer-przeglad-1280')
await v.page.goto(synUrl)
check('V2 viewer: indeks bez formularza syntezy, z listą', (await v.page.locator('main form[method="post"]').count()) === 0 && (await v.page.getByText('Uruchomienie syntezy wymaga roli edytora').count()) === 1)
await v.context.close()

await context.close()
await browser.close()
if (!process.env.BSTORM_KEEP) wp('eval-file', fixture, 'cleanup')

console.log(JSON.stringify(results, null, 1))
process.exit(results.every((r) => r.status === 'PASS') ? 0 : 1)
