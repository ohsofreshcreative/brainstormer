// Kontrola UI etapu 06 (headless Chromium): Discovery Studio — lista sesji, utworzenie (klawiatura, błąd pola),
// sekcje i pytania (dodanie, edycja = wersja, konflikt lock_version, kolejność klawiaturą), zatwierdzenie zestawu,
// warsztat (stany odpowiedzi, konflikt), braki i sugestie, eksport (zakres, podgląd, SHA), duplikacja, AI fixture,
// viewer. 4 szerokości, tekst 200%, kontrast. Dane syntetyczne (TEST-S06UI…), sprzątane na końcu.
// Użycie: node ui_stage06.mjs <playwright-core dir> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper wp-cli>
import { createRequire } from 'node:module'
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'

const [pwDir, chrome, accountsFile, shotsDir, wpCli] = process.argv.slice(2)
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
  await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')])
  if (!urlPattern.test(page.url())) throw new Error(`Oczekiwano ${urlPattern}, jest ${page.url()}`)
}
const clickNav = async (page, locator) => (await Promise.all([page.waitForNavigation(), locator.click()]))[0]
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
const qOrder = (page) => page.locator('main li[id^="q-"]').evaluateAll((els) => els.map((e) => e.id.slice(2)))

const { context, page } = await login('bstorm_test_strategist')

/*--- Projekt i lista sesji ---*/
await page.goto(`${app}/projekty/nowy`)
await page.fill('#project-name', 'TEST-S06UI Discovery — projekt demonstracyjny z długą nazwą do sprawdzenia zawijania')
await page.fill('#project-brief', 'Brief syntetyczny: strona B2B, cel — więcej zapytań ofertowych.')
await Promise.all([page.waitForURL(/projekty\/[0-9a-f-]{36}\?komunikat=utworzono/), page.locator('form [type="submit"]').first().click()])
const projectUrl = page.url().split('?')[0]
const disc = `${projectUrl}/discovery`

await page.goto(`${app}/discovery`)
check('N1 moduł Discovery: wybór projektu', (await page.getByRole('link', { name: /TEST-S06UI Discovery/ }).count()) >= 1)
await page.goto(disc)
check('N2 zakładka „Discovery”: aria-current', (await page.locator('nav[aria-label="Sekcje projektu"] [aria-current="page"]').innerText()).trim() === 'Discovery')
check('E1 brak sesji → stan empty, informacja o pracy bez FigJam', (await page.locator('[data-state="empty"]').count()) === 1 && (await page.getByText(/FigJam nie jest wymagany/).count()) === 1)
await shot(page, 's06-lista-pusta-1440')
const [bad] = await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Utwórz sesję' }).click()])
check('E2 pusta nazwa → 422, błąd powiązany z polem (aria-describedby/invalid)', bad.status() === 422 && (await page.getAttribute('#session-title', 'aria-invalid')) === 'true'
  && (await page.getAttribute('#session-title', 'aria-describedby')).includes('session-title-error'), bad.status())
await page.fill('#session-title', 'Warsztat strategiczny — cele, klienci i konkurencja (sesja z długim tytułem)')
await page.fill('#session-goal', 'Ustalić cele strony i priorytety (syntetyczne).')
await page.fill('#session-scope', 'Strona WWW, lejek zapytań.')
await page.fill('#session-agenda', '10:00 Cele\n11:00 Klienci\n12:00 Konkurencja')
await page.focus('#session-title')
await page.keyboard.press('Tab')
check('K1 Tab: nazwa → cel → zakres → agenda', await page.evaluate(() => document.activeElement?.id === 'session-goal')
  && (await page.keyboard.press('Tab'), await page.evaluate(() => document.activeElement?.id === 'session-scope'))
  && (await page.keyboard.press('Tab'), await page.evaluate(() => document.activeElement?.id === 'session-agenda')))
await submitVia(page, page.getByRole('button', { name: 'Utwórz sesję' }), /discovery\/[0-9a-f-]{36}\?komunikat=sesja-utworzona/)
const session = page.url().split('?')[0]
check('S1 sesja utworzona z klawiatury: komunikat, cel/agenda, stan pusty, podnawigacja', (await page.getByText(/Sesja Discovery została utworzona/).count()) === 1 && (await page.getByText('12:00 Konkurencja', { exact: false }).count()) === 1
  && (await page.locator('[data-state="empty"]').count()) >= 1 && (await page.locator('nav[aria-label="Sesja Discovery"] [aria-current="page"]').innerText()).trim() === 'Przygotowanie')
await shot(page, 's06-sesja-pusta-1440')

/*--- Sekcje i pytania ---*/
for (const name of ['Cele biznesowe', 'Klienci']) {
  await page.fill('#new-section-title', name)
  await Promise.all([page.waitForURL(/sekcja-zapisana/), page.getByRole('button', { name: 'Dodaj sekcję' }).click()])
}
const addQ = async (text, category, sectionLabel) => {
  await page.goto(`${session}/pytania/nowe`)
  await page.fill('#q-text', text)
  await page.selectOption('#q-category', category)
  if (sectionLabel) await page.selectOption('#q-section', { label: sectionLabel })
  await Promise.all([page.waitForURL(/pytanie-dodane/), page.getByRole('button', { name: 'Dodaj pytanie' }).click()])
  return page.url().split('#q-')[1]
}
await page.goto(`${session}/pytania/nowe`)
const [qBad] = await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Dodaj pytanie' }).click()])
check('Q1 pytanie bez treści → 422, błąd przy polu (raz, bez duplikatu w banerze)', qBad.status() === 422 && (await page.locator('#q-text-error').count()) === 1 && (await page.getByText('Wpisz treść pytania', { exact: false }).count()) === 1, qBad.status())
const q1 = await addQ('Jakie trzy cele ma osiągnąć nowa strona w ciągu roku?', 'goals', 'Cele biznesowe')
const q2 = await addQ('Po czym poznacie, że strona działa (KPI)?', 'goals', 'Cele biznesowe')
const q3 = await addQ('Kto podejmuje decyzję o zakupie?', 'audience', 'Klienci')
const q4 = await addQ('Jakie pytania klienci zadają najczęściej przed zakupem?', 'audience', null)
check('Q2 cztery pytania w sekcjach + „Bez sekcji”, kotwica #q-UUID', [q1, q2, q3, q4].every((u) => /^[0-9a-f-]{36}$/.test(u || '')) && (await page.getByRole('heading', { name: /Bez sekcji/ }).count()) === 1)
await shot(page, 's06-sesja-pytania-1440')

await submitVia(page, page.getByRole('button', { name: /^Przesuń niżej: Jakie trzy cele/ }), /przesunieto/)
const ord = await qOrder(page)
check('O1 zmiana kolejności klawiaturą (↓ z etykietą dostępną), zapis po przeładowaniu', ord.indexOf(q2) < ord.indexOf(q1), ord.join(','))
check('O2 pierwszy w sekcji: ↑ nieaktywny (disabled)', await page.getByRole('button', { name: /^Przesuń wyżej: Po czym poznacie/ }).isDisabled())
await submitVia(page, page.getByRole('button', { name: /Przesuń sekcję „Klienci” wyżej/ }), /przesunieto/)
const ord2 = await qOrder(page)
check('O3 przestawienie sekcji: pytania sekcji „Klienci” jako pierwsze', ord2[0] === q3, ord2.join(','))
const toggle = () => page.getByRole('button', { name: /W zestawie\s*:\s*Jakie pytania klienci/ })
check('O4a przełącznik zestawu: stała etykieta, stan w aria-pressed', (await toggle().getAttribute('aria-pressed')) === 'true')
await submitVia(page, toggle(), /zestaw-zmieniony/)
check('O4 wyłączenie z zestawu: aria-pressed=false, znacznik „poza zestawem”', (await toggle().getAttribute('aria-pressed')) === 'false'
  && (await page.locator(`#q-${q4}`).getByText('poza zestawem').count()) === 1)

/*--- Edycja = wersja; konflikt ---*/
const other = await context.newPage()
await other.goto(`${session}/pytania/${q1}`)
await page.goto(`${session}/pytania/${q1}`)
await page.fill('#q-text', 'Jakie trzy mierzalne cele ma osiągnąć strona w 2027?')
await page.fill('#q-change-note', 'doprecyzowanie po rozmowie')
await submitVia(page, page.getByRole('button', { name: 'Zapisz nową wersję' }), /pytanie-zapisane/)
check('V1 edycja → wersja 2, historia v2/v1 z opisem zmiany, UUID widoczny', (await page.getByText('v2', { exact: false }).count()) >= 1 && (await page.getByText('doprecyzowanie po rozmowie').count()) === 1
  && (await page.getByText(q1).count()) === 1 && (await page.getByText('Jakie trzy cele ma osiągnąć nowa strona w ciągu roku?').count()) >= 1)
await shot(page, 's06-pytanie-wersje-1440')
await other.fill('#q-text', 'Zmiana z drugiej karty')
const conf = await clickNav(other, other.getByRole('button', { name: 'Zapisz nową wersję' }))
check('V2 równoległa edycja (stara lock_version) → 409, stan stale, aktualna i moja wersja widoczne', conf.status() === 409 && (await other.locator('[data-state="stale"]').count()) >= 1
  && (await other.getByText('Jakie trzy mierzalne cele ma osiągnąć strona w 2027?').count()) >= 1 && (await other.inputValue('#q-text')) === 'Zmiana z drugiej karty', conf.status())
await shot(other, 's06-pytanie-konflikt-1440')

/*--- Zatwierdzenie i warsztat ---*/
await page.goto(session)
await submitVia(page, page.getByRole('button', { name: 'Zatwierdź zestaw' }), /zestaw-zatwierdzony/)
check('A1 zatwierdzenie z klawiatury: „Zatwierdzono wersję”, status w nagłówku', (await page.getByText(/Zatwierdzono wersję/).count()) === 1)
const ws = `${session}/warsztat`
await page.goto(ws)
check('W1 warsztat: tylko pytania z zestawu (3), liczniki stanów, bez procentów', (await page.locator('main li[id^="q-"]').count()) === 3 && (await page.locator(`#q-${q4}`).count()) === 0
  && !(await page.locator('main').innerText()).includes('%'))
await shot(page, 's06-warsztat-1440')
const card = page.locator(`#q-${q1}`)
const [aBad] = await Promise.all([page.waitForNavigation(), card.getByRole('button', { name: /Zapisz odpowiedź/ }).click()])
check('W2 „Bez odpowiedzi” bez treści → brak nowej wersji (bez-zmian)', aBad.url().includes('bez-zmian'), aBad.url())
await card.getByLabel('Odpowiedź', { exact: true }).check()
const [aErr] = await Promise.all([page.waitForNavigation(), card.getByRole('button', { name: /Zapisz odpowiedź/ }).click()])
check('W3 „Odpowiedź” bez treści → 422, błąd w karcie pytania', aErr.status() === 422 && (await page.locator(`#q-${q1} [id$="-text-error"]`).count()) === 1, aErr.status())
const ws2 = await context.newPage()
await ws2.goto(ws)
const c1 = page.locator(`#q-${q1}`)
await c1.getByLabel('Odpowiedź', { exact: true }).check()
await c1.locator('textarea').fill('Więcej zapytań B2B, krótsze ofertowanie (synt.).')
await c1.locator('select').selectOption('client')
await c1.locator('input[name="source_note"]').fill('Zarząd')
await submitVia(page, c1.getByRole('button', { name: /Zapisz odpowiedź/ }), /odpowiedz-zapisana/)
const meta = await page.locator(`#q-${q1} > p.text-bs-muted`).first().innerText()
check('W4 odpowiedź zapisana: wersja, autor i źródło w metadanych pytania', meta.includes('odpowiedź v1') && meta.includes('Od klienta'), meta)
const c2 = ws2.locator(`#q-${q1}`)
await c2.getByLabel('Nie wiadomo', { exact: true }).check()
const wConf = await clickNav(ws2, c2.getByRole('button', { name: /Zapisz odpowiedź/ }))
check('W5 równoległy zapis odpowiedzi → 409, aktualna odpowiedź v1 pokazana, mój stan zachowany', wConf.status() === 409 && (await ws2.locator(`#q-${q1} [data-state="stale"]`).count()) === 1
  && await ws2.locator(`#q-${q1}`).getByLabel('Nie wiadomo', { exact: true }).isChecked(), wConf.status())
await shot(ws2, 's06-warsztat-konflikt-1440')
await ws2.close()
const c3 = page.locator(`#q-${q3}`)
await c3.getByLabel('Nie dotyczy', { exact: true }).focus()
await page.keyboard.press('Space')
await submitVia(page, c3.getByRole('button', { name: /Zapisz odpowiedź/ }), /odpowiedz-zapisana/)
await page.goto(ws)
check('W6 radio z klawiatury („Nie dotyczy”), stany po przeładowaniu zachowane', await page.locator(`#q-${q3}`).getByLabel('Nie dotyczy', { exact: true }).isChecked()
  && (await page.locator(`#q-${q1} textarea`).inputValue()).startsWith('Więcej zapytań'))

/*--- Braki i sugestie ---*/
await page.goto(session)
check('G1 braki: obszary bez wiedzy oznaczone, sugestie bez wymuszania', (await page.getByText(/odpowiedzi nie są wymagane/).count()) === 1 && (await page.getByRole('button', { name: /^Dodaj do sesji/ }).count()) >= 1)
await submitVia(page, page.getByRole('button', { name: /^Dodaj do sesji/ }).first(), /sugestia-dodana/)
check('G2 sugestia dodana → pytanie z pochodzeniem „Z sugestii braków”, zestaw wraca do szkicu', (await page.getByText('Z sugestii braków', { exact: false }).count()) >= 1 && (await page.getByRole('button', { name: 'Zatwierdź zestaw' }).count()) === 1
  && (await page.locator('[data-state="stale"]').count()) >= 1)
await shot(page, 's06-sesja-szkic-po-zmianie-1440')

/*--- Eksport ---*/
await page.goto(`${session}/eksport`)
check('X1 eksport niezatwierdzonego zestawu: stan partial, brak formularza', (await page.locator('[data-state="partial"]').count()) === 1 && (await page.locator('input[name="sections[]"]').count()) === 0)
await page.goto(session)
await submitVia(page, page.getByRole('button', { name: 'Zatwierdź zestaw' }), /zestaw-zatwierdzony/)
await page.goto(`${session}/eksport`)
await page.locator('label', { hasText: 'Klienci' }).locator('input[name="sections[]"]').uncheck()
await page.getByLabel('Dołącz bieżące odpowiedzi').check()
await submitVia(page, page.getByRole('button', { name: 'Przygotuj snapshot' }), /eksport-gotowy/)
const exportUrl = page.url().split('?')[0]
const pre = await page.locator('pre').innerText()
check('X2 podgląd: wersja 1, format, SHA, integralność zgodna, wyłącznie wybrany zakres', (await page.getByText('brainstormer.discovery.v1').count()) >= 1 && (await page.getByText('zgodna', { exact: true }).count()) === 1
  && pre.includes(q1) && !pre.includes(q3) && !pre.includes(q4))
await shot(page, 's06-eksport-1440')
await page.goto(`${session}/eksport`)
check('X3 lista eksportów: wersja i link pobrania', (await page.getByRole('link', { name: 'v1' }).count()) === 1 && (await page.getByRole('link', { name: /Pobierz JSON/ }).count()) === 1)
await shot(page, 's06-eksporty-1440')

/*--- Duplikacja ---*/
await page.goto(`${session}/duplikuj`)
check('D1 duplikacja: kopiowanie odpowiedzi odznaczone domyślnie, opis powiązany', !(await page.getByLabel(/Skopiuj także bieżące odpowiedzi/).isChecked())
  && (await page.getByLabel(/Skopiuj także bieżące odpowiedzi/).getAttribute('aria-describedby')) === 'dup-answers-hint')
await shot(page, 's06-duplikuj-1440')
await submitVia(page, page.getByRole('button', { name: 'Utwórz kopię' }), /sesja-zduplikowana/)
const copyUrl = page.url().split('?')[0]
const copyOrder = await qOrder(page)
check('D2 kopia: nowe UUID pytań, link do oryginału, zestaw do zatwierdzenia', copyUrl !== session && copyOrder.length === 5 && !copyOrder.includes(q1) && (await page.getByRole('button', { name: 'Zatwierdź zestaw' }).count()) === 1)
await page.goto(`${copyUrl}/warsztat`)
check('D3 kopia bez odpowiedzi (brak świadomego wyboru)', (await page.locator('main textarea').evaluateAll((t) => t.every((x) => x.value === ''))))

/*--- AI fixture ---*/
await page.goto(session)
check('I1 panel AI: tryb FIXTURE, formularz z wyjaśnieniem kontekstu', (await page.getByRole('button', { name: 'Zaproponuj pytania (AI)' }).count()) === 1 && (await page.getByText(/trafią do sesji dopiero po Twojej akceptacji/).count()) === 1)
await submitVia(page, page.getByRole('button', { name: 'Zaproponuj pytania (AI)' }), /\/ai\/[0-9a-f-]{36}\?komunikat=zlecono/)
drain()
await page.goto(session)
const props = page.locator('main a[href*="/ai/propozycje/"]')
check('I2 propozycje czekające widoczne w sesji (3)', (await props.count()) === 3)
const propUrl = await props.first().getAttribute('href')
await page.goto(propUrl)
check('I3 propozycja: sesja docelowa i pole pytania do poprawki', (await page.getByText(/^Sesja:/).count()) === 1 && (await page.locator('#proposal-text').count()) === 1)
await shot(page, 's06-propozycja-ai-1440')
await page.fill('#proposal-text', 'Jakie trzy cele biznesowe (AI, poprawione)?')
await submitVia(page, page.getByRole('button', { name: 'Dodaj pytanie do sesji' }), /zaakceptowano/)
await page.getByRole('link', { name: 'Przejdź do pytania' }).click()
await page.waitForURL(/pytania\//)
const ident = await page.locator('main dl').first().innerText()
check('I4 akceptacja → pytanie w sesji (v1, pochodzenie FIXTURE, link do propozycji)', ident.includes('Propozycja AI (FIXTURE)') && /Wersja\s+1/.test(ident) && (await page.getByRole('link', { name: 'propozycja' }).count()) === 1
  && (await page.inputValue('#q-text')) === 'Jakie trzy cele biznesowe (AI, poprawione)?')
const aiQuestionUrl = page.url().split('?')[0]

/*--- Szerokości i zoom ---*/
const routes = { lista: disc, sesja: session, pytanie: `${session}/pytania/${q1}`, nowe: `${session}/pytania/nowe`, edycja: `${session}/edycja`, warsztat: ws, eksporty: `${session}/eksport`, eksport: exportUrl, duplikuj: `${session}/duplikuj`, ai: aiQuestionUrl }
for (const width of [1440, 1280, 768, 390]) {
  await page.setViewportSize({ width, height: 900 })
  for (const [name, url] of Object.entries(routes)) {
    await page.goto(url)
    check(`H ${name} @${width} bez poziomego scrolla`, await noHScroll(page))
    if (width === 390 || (width === 768 && ['sesja', 'warsztat', 'eksport'].includes(name))) await shot(page, `s06-${name}-${width}`)
  }
}
for (const width of [1280, 390]) {
  await page.setViewportSize({ width, height: 900 })
  for (const name of ['sesja', 'pytanie', 'warsztat', 'eksport']) {
    await page.goto(routes[name])
    await page.evaluate(() => { document.documentElement.style.fontSize = '200%' })
    check(`Z ${name} tekst 200% @${width} bez poziomego scrolla`, await noHScroll(page))
  }
}
await shot(page, 's06-zoom200-warsztat-390')

/*--- Kontrast ---*/
await page.setViewportSize({ width: 1440, height: 900 })
await page.goto(session)
for (const [label, sel] of Object.entries({
  'status odpowiedzi': 'main li[id^="q-"] span.rounded-full',
  'metadane pytania': 'main li[id^="q-"] p.text-bs-muted',
  'znacznik „poza zestawem”': `#q-${q4} span.border`,
})) {
  const r = await contrast(page, sel)
  check(`C ${label} ≥ 4.5`, r !== null && r >= 4.5, r)
}
await page.goto(ws)
const rWs = await contrast(page, 'main fieldset legend')
check('C legenda stanów odpowiedzi ≥ 4.5', rWs !== null && rWs >= 4.5, rWs)

/*--- Viewer ---*/
const v = await login('bstorm_test_viewer', 1280)
const nm = await v.page.goto(session)
check('U1 viewer bez członkostwa → 404 bez ujawniania danych', nm.status() === 404 && !(await v.page.content()).includes('TEST-S06UI'))
await page.goto(`${projectUrl}/czlonkowie`)
await page.selectOption('#member-user', String(accounts.bstorm_test_viewer.id))
await page.selectOption('#member-role', 'viewer')
await Promise.all([page.waitForURL(/dodano-czlonka/), page.locator('form:has(#member-user) [type="submit"]').click()])
await v.page.goto(session)
check('U2 viewer-członek: sesja bez formularzy (brak akcji), pytania widoczne', (await v.page.locator('main form').count()) === 0 && (await v.page.locator('main li[id^="q-"]').count()) >= 5)
await shot(v.page, 's06-viewer-sesja-1280')
await v.page.goto(ws)
check('U3 viewer-członek: warsztat bez formularzy, odpowiedź widoczna', (await v.page.locator('main form').count()) === 0 && (await v.page.getByText(/Więcej zapytań B2B/).count()) === 1)
await v.page.goto(`${session}/eksport`)
check('U4 viewer-członek: eksport tylko do pobrania', (await v.page.locator('main form').count()) === 0 && (await v.page.getByRole('link', { name: /Pobierz JSON/ }).count()) === 1)
await v.context.close()

await context.close()
await browser.close()
if (!process.env.BSTORM_KEEP) wp('eval-file', new URL('./cleanup_test_projects.php', import.meta.url).pathname, 'TEST-S06UI')
else console.error('KEEP', JSON.stringify(routes))

console.log(JSON.stringify(results, null, 1))
process.exit(results.every((r) => r.status === 'PASS') ? 0 : 1)
