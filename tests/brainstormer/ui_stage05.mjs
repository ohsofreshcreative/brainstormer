// Kontrola UI etapu 05 (headless Chromium): Propozycje AI — stany fixture/unconfigured/off, formularz zlecenia
// (klawiatura, błąd pola), przebieg loading → succeeded / failed / cancelled, przegląd propozycji (źródła, flagi,
// akceptacja, konflikt base_revision), zgoda materiału na AI, viewer. 4 szerokości, tekst 200%, kontrast.
// Dane syntetyczne (TEST-S05UI…), sprzątane na końcu. Tryb live NIE jest tu testowany (brak konfiguracji).
// Użycie: node ui_stage05.mjs <playwright-core dir> <chrome-headless-shell> <plik kont> <katalog fixture> <katalog screenshotów> <wrapper wp-cli>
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
const drain = () => wp('bstorm', 'jobs', 'work', '--drain', '--timeout=60')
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
const requestScenario = (projectUuid, kind, params, scenario) => wp('eval', `
  $p = App\\Brainstormer\\Projects\\ProjectRepository::findByUuid('${projectUuid}');
  $s = App\\Brainstormer\\Knowledge\\SnapshotService::forProject((int) $p['id'])[0];
  $r = App\\Brainstormer\\Ai\\GenerationService::request(get_user_by('login', 'bstorm_test_strategist')->ID, $p, '${kind}', ${params} + ['snapshot' => $s['uuid']], wp_generate_uuid4(), ['fixture_scenario' => '${scenario}']);
  echo $r['uuid'];`).trim()

const { context, page } = await login('bstorm_test_strategist')

/*--- Dane: projekt, materiał, wiedza zatwierdzona, snapshot ---*/
await page.goto(`${app}/projekty/nowy`)
await page.fill('#project-name', 'TEST-S05UI Propozycje AI — projekt demonstracyjny z długą nazwą do sprawdzenia zawijania')
await page.fill('#project-brief', 'Brief syntetyczny: strona B2B, cel — więcej zapytań ofertowych.')
await Promise.all([page.waitForURL(/projekty\/[0-9a-f-]{36}\?komunikat=utworzono/), page.locator('form [type="submit"]').first().click()])
const projectUrl = page.url().split('?')[0]
const projectUuid = projectUrl.split('/').pop()
const ai = `${projectUrl}/ai`
await page.goto(`${projectUrl}/materialy`)
await page.setInputFiles('#source-file', `${fixtures}/notes.txt`)
await page.fill('#source-title', 'Notatki ze spotkania (syntetyczne)')
await Promise.all([page.waitForURL(/komunikat=przeslano/), page.locator('form[enctype] [type="submit"]').click()])
drain()

/*--- Stan pusty, zakładka, błąd: brak materiałów z zgodą ---*/
await page.goto(ai)
check('N1 zakładka „Propozycje AI”: aria-current', (await page.locator('nav[aria-label="Sekcje projektu"] [aria-current="page"]').innerText()).trim() === 'Propozycje AI')
check('S1 stan FIXTURE i live nieskonfigurowane widoczne', (await page.getByText('Tryb testowy FIXTURE — odpowiedzi syntetyczne').count()) === 1 && (await page.getByText('nieskonfigurowane', { exact: true }).count()) === 1)
check('E1 brak propozycji i przebiegów → stany empty', (await page.locator('[data-state="empty"]').count()) === 2)
await shot(page, 's05-ai-pusty-1440')
await page.focus('#ai-kind')
await page.keyboard.press('Tab')
check('K1 Tab: generator → snapshot → sekcja', await page.evaluate(() => document.activeElement?.id === 'ai-snapshot') && (await page.keyboard.press('Tab'), await page.evaluate(() => document.activeElement?.id === 'ai-section')))
const [noSrc] = await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Zleć generowanie' }).click()])
check('E2 brak materiałów z zgodą → 422 z instrukcją przy polu', noSrc.status() === 422 && (await page.locator('#ai-snapshot-error').innerText()).includes('Zezwól na użycie w AI')
  && (await page.getAttribute('#ai-snapshot', 'aria-describedby')).includes('ai-snapshot-error'), noSrc.status())
await shot(page, 's05-ai-blad-1440')

/*--- Zgoda materiału na AI (klawiatura) ---*/
await page.goto(`${projectUrl}/materialy`)
const sourceUrl = await page.locator('main a[href*="/materialy/"]').first().getAttribute('href')
await page.goto(sourceUrl)
check('Z1 materiał: domyślnie „Nie trafia do AI”', (await page.getByText(/Nie trafia do AI/).count()) === 1)
await submitVia(page, page.getByRole('button', { name: 'Zezwól na użycie w AI' }), /ai-dozwolone/)
check('Z2 zgoda nadana z klawiatury, stan widoczny', (await page.getByText('Dopuszczony do kontekstu AI', { exact: false }).count()) >= 1 && (await page.getByRole('button', { name: 'Wycofaj zgodę na AI' }).count()) === 1)
await shot(page, 's05-material-zgoda-1440')

await page.goto(`${projectUrl}/wiedza/nowy`)
await page.selectOption('#k-type', 'fact')
await page.selectOption('#k-category', 'goals')
await page.fill('#k-title', 'Cel: 30% leadów z WWW')
await page.fill('#k-body', 'Cel biznesowy (dane syntetyczne).')
await page.selectOption('#k-refs', [await page.locator('#k-refs option[value^="chunk:"]').nth(1).getAttribute('value')])
await Promise.all([page.waitForURL(/dodano-wpis/), page.locator('form [type="submit"]').first().click()])
const itemUrl = page.url().split('?')[0]
await Promise.all([page.waitForURL(/zatwierdzono/), page.getByRole('button', { name: 'Zatwierdź' }).click()])
await page.goto(`${projectUrl}/wiedza/snapshoty`)
await page.fill('#snap-label', 'Snapshot do AI (syntetyczny)')
await Promise.all([page.waitForURL(/komunikat=snapshot/), page.locator('form [type="submit"]').first().click()])

/*--- Zlecenie klawiaturą → loading → succeeded ---*/
await page.goto(ai)
await page.selectOption('#ai-kind', 'knowledge_synthesis')
await page.selectOption('#ai-snapshot', { index: 1 })
await submitVia(page, page.getByRole('button', { name: 'Zleć generowanie' }), /\/ai\/[0-9a-f-]{36}\?komunikat=zlecono/)
const runUrl = page.url().split('?')[0]
check('R1 przebieg przed workerem: stan loading (aria-busy) i akcja anulowania', (await page.locator('[data-state="loading"][aria-busy="true"]').count()) >= 1 && (await page.getByRole('button', { name: 'Anuluj generowanie' }).count()) === 1)
await shot(page, 's05-przebieg-kolejka-1440')
drain()
await page.reload()
check('R2 po workerze: zakończony, wersja wejścia (prompt v1, schemat, hash), 3 propozycje', (await page.getByText('Zakończony').count()) >= 1 && (await page.getByText(/knowledge_synthesis v1/).count()) === 1
  && (await page.getByText('knowledge_synthesis.v1').count()) === 1 && (await page.locator('main ul a[href*="/ai/propozycje/"]').count()) === 3)
await shot(page, 's05-przebieg-gotowy-1440')
const proposalLinks = await page.locator('main ul a[href*="/ai/propozycje/"]').evaluateAll((as) => as.map((a) => a.href))

let newUrl = null
let updUrl = null
for (const href of proposalLinks) {
  await page.goto(href)
  if (!newUrl && (await page.getByText(/^Nowy wpis/).count())) newUrl = href
  if (await page.getByText(/^Zmiana istniejącego wpisu/).count()) updUrl = href
}

/*--- Przegląd i akceptacja ---*/
await page.goto(newUrl)
check('P1 propozycja: znacznik FIXTURE, źródła z cytatem, pochodzenie (prompt, schemat)', (await page.getByText('FIXTURE — wynik syntetyczny').count()) >= 1 && (await page.locator('blockquote').count()) >= 1
  && (await page.getByText('knowledge_synthesis.v1').count()) === 1)
await shot(page, 's05-propozycja-1440')
await page.fill('#proposal-title', 'Klient chce skrócić ofertowanie (poprawione)')
await submitVia(page, page.getByRole('button', { name: 'Zastosuj jako rewizję do przeglądu' }), /zaakceptowano/)
check('P2 akceptacja z klawiatury: komunikat, status „Zastosowana”, link do wpisu', (await page.getByText(/nic nie zostało zatwierdzone automatycznie/).count()) === 1
  && (await page.getByText('Zastosowana').count()) >= 1 && (await page.getByRole('link', { name: 'Przejdź do wpisu' }).count()) === 1)

await page.goto(`${itemUrl}/edycja`)
await page.fill('#k-body', 'RĘCZNA ZMIANA po wygenerowaniu propozycji.')
await Promise.all([page.waitForURL(/nowa-rewizja/), page.locator('form [type="submit"]').first().click()])
await page.goto(updUrl)
check('P3 propozycja zmiany: diff względem bazy i ostrzeżenie o nieaktualnej bazie', (await page.getByText(/akceptacja zakończy się konfliktem/).count()) === 1 && (await page.locator('.sr-only', { hasText: 'Dodano:' }).count()) >= 1)
const [stale] = await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Zastosuj jako rewizję do przeglądu' }).click()])
check('P4 akceptacja po zmianie base_revision → 409, stan stale, nic nie nadpisano', stale.status() === 409 && (await page.locator('[data-state="stale"]').count()) >= 1
  && (await page.getByText('Konflikt wersji').count()) >= 1, stale.status())
await shot(page, 's05-propozycja-konflikt-1440')

/*--- Błędy i anulowanie (scenariusze fixture zlecone z CLI) ---*/
const failedRun = requestScenario(projectUuid, 'knowledge_synthesis', '[]', 'invalid_json')
const injRun = requestScenario(projectUuid, 'knowledge_synthesis', '[]', 'injection')
const secRun = requestScenario(projectUuid, 'section_ux', "['section' => 'personas']", 'valid')
drain()
await page.goto(`${ai}/${failedRun}`)
check('F1 niepoprawny JSON: stan error, informacja o odrzuceniu bez zapisu, akcja ponowienia', (await page.locator('[data-state="error"]').count()) === 1
  && (await page.getByText(/nie zapisano żadnej propozycji/).count()) === 1 && (await page.getByRole('button', { name: 'Ponów (ten sam przebieg)' }).count()) === 1)
await shot(page, 's05-przebieg-blad-1440')
await page.goto(`${ai}/${injRun}`)
await page.goto(await page.locator('main ul a[href*="/ai/propozycje/"]').first().getAttribute('href'))
check('F2 prompt injection: ostrzeżenie „Podejrzana treść”, URL usunięty, brak skryptu', (await page.getByText('Podejrzana treść').count()) === 1 && (await page.getByText('[adres usunięty]').count()) >= 1
  && !(await page.content()).includes('evil.example'))
await shot(page, 's05-propozycja-injection-1440')
const injUrl = page.url()
await page.goto(`${ai}/${secRun}`)
await page.goto(await page.locator('main ul a[href*="/ai/propozycje/"]').first().getAttribute('href'))
check('F3 propozycja sekcji: bloki, zastosowanie niedostępne z wyjaśnieniem (aria-disabled)', (await page.locator('button[aria-disabled="true"]', { hasText: 'Zastosuj' }).count()) === 1
  && (await page.getByText(/etap 09/).count()) >= 1 && (await page.locator('main table').count()) >= 1)
await shot(page, 's05-propozycja-sekcja-1440')
const secUrl = page.url()

await page.goto(ai)
await page.selectOption('#ai-kind', 'discovery_questions')
await page.selectOption('#ai-snapshot', { index: 1 })
await Promise.all([page.waitForURL(/komunikat=zlecono/), page.getByRole('button', { name: 'Zleć generowanie' }).click()])
await submitVia(page, page.getByRole('button', { name: 'Anuluj generowanie' }), /komunikat=anulowano/)
drain()
await page.reload()
check('F4 anulowanie z klawiatury: status „Anulowany”, worker nie wykonał', (await page.getByText('Anulowany').count()) >= 1 && (await page.locator('main ul a[href*="/ai/propozycje/"]').count()) === 0)
const cancelledUrl = page.url().split('?')[0]

/*--- Stany konfiguracji: unconfigured i off (lokalny przełącznik z CLI) ---*/
wp('option', 'update', 'bstorm_ai_mode_override', 'live')
await page.goto(ai)
check('U1 live bez konfiguracji: stan unconfigured, lista braków, zlecenie zablokowane z wyjaśnieniem', (await page.locator('[data-state="unconfigured"]').count()) === 1
  && (await page.getByText(/BSTORM_AI_API_KEY/).count()) === 1 && (await page.locator('button[aria-disabled="true"]', { hasText: 'Zleć generowanie' }).count()) === 1)
await shot(page, 's05-ai-unconfigured-1440')
await page.setViewportSize({ width: 390, height: 900 })
check('U2 unconfigured @390 bez poziomego scrolla', await noHScroll(page))
await shot(page, 's05-ai-unconfigured-390')
await page.setViewportSize({ width: 1440, height: 900 })
wp('option', 'update', 'bstorm_ai_mode_override', 'off')
await page.goto(ai)
check('U3 tryb off: stan „wyłączone”', (await page.getByText('Generowanie AI wyłączone').count()) === 1)
wp('option', 'delete', 'bstorm_ai_mode_override')

/*--- Szerokości i zoom ---*/
const routes = { lista: ai, przebieg: runUrl, blad: `${ai}/${failedRun}`, anulowany: cancelledUrl, propozycja: newUrl, konflikt: updUrl, injection: injUrl, sekcja: secUrl, material: sourceUrl }
for (const width of [1440, 1280, 768, 390]) {
  await page.setViewportSize({ width, height: 900 })
  for (const [name, url] of Object.entries(routes)) {
    await page.goto(url)
    check(`H ${name} @${width} bez poziomego scrolla`, await noHScroll(page))
    if (width === 390 || (width === 768 && ['lista', 'propozycja', 'sekcja'].includes(name))) await shot(page, `s05-${name}-${width}`)
  }
}
for (const width of [1280, 390]) {
  await page.setViewportSize({ width, height: 900 })
  for (const name of ['lista', 'przebieg', 'propozycja', 'sekcja']) {
    await page.goto(routes[name])
    await page.evaluate(() => { document.documentElement.style.fontSize = '200%' })
    check(`Z ${name} tekst 200% @${width} bez poziomego scrolla`, await noHScroll(page))
  }
}
await shot(page, 's05-zoom200-sekcja-390')

/*--- Kontrast ---*/
await page.setViewportSize({ width: 1440, height: 900 })
await page.goto(ai)
for (const [label, sel] of Object.entries({
  'znacznik FIXTURE': 'main ul span.rounded-full.bg-bs-accent-soft',
  'tekst pomocniczy listy': 'main ul p.text-bs-muted',
  'status w tabeli': 'main table span.rounded-full',
})) {
  const r = await contrast(page, sel)
  check(`C ${label} ≥ 4.5`, r !== null && r >= 4.5, r)
}
await page.goto(injUrl)
const rInj = await contrast(page, 'main [data-state="partial"] p')
check('C ostrzeżenie walidacji ≥ 4.5', rInj !== null && rInj >= 4.5, rInj)

/*--- Viewer ---*/
const v = await login('bstorm_test_viewer', 1280)
const nm = await v.page.goto(ai)
check('V1 viewer bez członkostwa → 404 bez ujawniania danych', nm.status() === 404 && !(await v.page.content()).includes('TEST-S05UI'))
await page.goto(`${projectUrl}/czlonkowie`)
await page.selectOption('#member-user', String(accounts.bstorm_test_viewer.id))
await page.selectOption('#member-role', 'viewer')
await Promise.all([page.waitForURL(/dodano-czlonka/), page.locator('form:has(#member-user) [type="submit"]').click()])
await v.page.goto(ai)
check('V2 viewer-członek: lista bez formularza, jawny tryb odczytu', (await v.page.locator('#ai-kind').count()) === 0 && (await v.page.getByText('Masz dostęp tylko do odczytu', { exact: false }).count()) === 1)
await v.page.goto(injUrl)
check('V3 viewer-członek: propozycja bez akcji decyzji', (await v.page.locator('form input[name="do"]').count()) === 0)
await shot(v.page, 's05-viewer-propozycja-1280')
await v.context.close()

await context.close()
await browser.close()
wp('eval-file', new URL('./cleanup_test_projects.php', import.meta.url).pathname, 'TEST-S05UI')

console.log(JSON.stringify(results, null, 1))
process.exit(results.every((r) => r.status === 'PASS') ? 0 : 1)
