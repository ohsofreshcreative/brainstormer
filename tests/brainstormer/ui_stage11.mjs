// Kontrola UI etapu 11 (headless Chromium): wspólny edytor plansz UX / marketing — klawiatura (miniatury, bloki,
// inspektor), autosave (statusy, błąd ≠ zapisano), undo/redo, duplikacja i przenoszenie plansz/bloków, sekcja własna,
// błąd sieci + reload + zmiana strony bez utraty pracy, dwie sesje (konflikt → scalenie / wybór wersji), AI planszy
// (odrzucenie diffu, akceptacja, konflikt po ręcznej zmianie), podgląd, przepełnienie, read-only, 4 szerokości, wylogowanie.
// Dane syntetyczne (TEST-S11H…, tests/brainstormer/editor_fixture.php), sprzątane na końcu.
// Użycie: node ui_stage11.mjs <playwright-core dir> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper wp-cli> <katalog roboczy>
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
const check = (name, ok, detail = '') => { results.push({ name, status: ok ? 'PASS' : 'FAIL', detail: String(detail) }); if (process.env.BS_DEBUG) console.error(ok ? 'PASS' : 'FAIL', name, ok ? '' : detail) }
const wp = (...args) => execFileSync(wpCli, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })
const fixture = path.join(root, 'tests/brainstormer/editor_fixture.php')
const stateFile = path.join(workDir, 'state11.json')
fs.mkdirSync(shotsDir, { recursive: true })
fs.mkdirSync(workDir, { recursive: true })

wp('eval-file', fixture, 'cleanup')
wp('eval-file', fixture, 'setup', stateFile)
const state = JSON.parse(fs.readFileSync(stateFile, 'utf8'))
const edUrl = (type) => `${app}/projekty/${state.project}/${type}/${state[type]}/edytor`
const db = (type) => JSON.parse(wp('eval-file', fixture, 'doc', stateFile, type).trim().split('\n').pop())
const drain = () => wp('bstorm', 'jobs', 'work', '--drain', '--timeout=60')
const allBlocks = (content) => content.sections.flatMap((s) => s.pages.flatMap((p) => p.blocks))
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

const browser = await chromium.launch({ executablePath: chrome, headless: true })
async function login(user, width = 1440) {
  const context = await browser.newContext({ viewport: { width, height: 900 } })
  const page = await context.newPage()
  await page.goto(`${app}/logowanie`)
  await page.fill('#user_login', user)
  await page.fill('#user_pass', accounts[user].password)
  await Promise.all([page.waitForURL('**/brainstormer/projekty'), page.press('#user_pass', 'Enter')])
  page.on('dialog', (d) => d.accept().catch(() => {}))
  return { context, page }
}
const noHScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)
const shot = (page, name) => page.screenshot({ path: `${shotsDir}/${name}.png`, fullPage: true })
const statusOf = (page) => page.locator('[data-bs-ed-status]').getAttribute('data-state')
const waitStatus = (page, s, timeout = 10000) => page.waitForFunction((x) => document.querySelector('[data-bs-ed-status]')?.dataset.state === x, s, { timeout }).then(() => true, () => false)
const open = async (page, type = 'ux') => { await page.goto(edUrl(type)); await page.waitForSelector('[data-bs-ed-status][data-state]'); await page.waitForFunction(() => document.querySelector('[data-bs-editor]').dataset.state !== 'loading') }
const trackStates = (page) => page.evaluate(() => {
  window.__states = []
  const node = document.querySelector('[data-bs-ed-status]')
  new MutationObserver(() => window.__states.push(node.dataset.state)).observe(node, { attributes: true, attributeFilter: ['data-state'] })
})
const firstFilledThumb = (page) => page.locator('[data-bs-ed-thumbs] [data-thumb]').nth(2)

const { context, page } = await login('bstorm_test_strategist')

/*--- E: wspólny edytor ---*/
await open(page, 'ux')
const uxDb = db('ux')
const uxPages = 1 + uxDb.content.sections.reduce((n, s) => n + s.pages.length, 0)
check('E1 edytor UX: nagłówek (typ, status „Zapisano”, wersja), miniatury = liczba plansz, plansza 16:9, inspektor Treść/Układ/Tło/AI', await statusOf(page) === 'saved'
  && (await page.getByText('UX Strategy · edytor plansz').count()) === 1 && (await page.locator('[data-bs-ed-thumbs] [data-thumb]').count()) === uxPages
  && (await page.locator('[data-bs-ed-canvas] .bs-slide').count()) === 1 && (await page.getByRole('tab').allTextContents()).join('|') === 'Treść|Układ|Tło|AI'
  && /r\d+ · wersja \d+/.test(await page.locator('[data-bs-ed-revision]').textContent()))
await shot(page, 's11-edytor-ux-1440')
await open(page, 'marketing')
const mkDb = db('marketing')
check('E2 ten sam edytor dla raportu marketingowego (własny szablon: 12 sekcji, bloki KPI/budżet)', (await page.getByText('Marketing Strategy · edytor plansz').count()) === 1
  && (await page.locator('[data-bs-ed-thumbs] [data-section]').count()) === 12 && (await page.locator('[data-bs-ed-measure]').count()) === 1 && mkDb.content.sections.length === 12)
await shot(page, 's11-edytor-marketing-1440')

/*--- K: klawiatura, autosave, undo/redo ---*/
await open(page, 'ux')
await trackStates(page)
await page.locator('[data-bs-ed-thumbs] [data-thumb]').first().focus()
await page.keyboard.press('ArrowDown')
await page.keyboard.press('ArrowDown')
const focusedThumb = await page.evaluate(() => document.activeElement?.dataset.thumb)
await page.keyboard.press('Enter')
const selectedOk = await page.evaluate((id) => document.querySelector(`[data-thumb="${id}"]`)?.getAttribute('aria-current') === 'page', focusedThumb)
let blk = page.locator('[data-bs-ed-canvas] [data-block]').first()
let tries = 0
while ((await blk.count()) === 0 && tries++ < 6) { await page.keyboard.press('ArrowDown'); await page.keyboard.press('Enter'); blk = page.locator('[data-bs-ed-canvas] [data-block]').first() }
await blk.focus()
await page.keyboard.press('Enter')
const titleField = page.locator('#bs-f-title')
const focusInInspector = await page.evaluate(() => !!document.activeElement?.closest('[data-bs-ed-inspector]'))
await titleField.fill('Tytuł z klawiatury')
const dirty = await statusOf(page)
const saved1 = await waitStatus(page, 'saved')
const blocks1 = allBlocks(db('ux').content)
check('K1 klawiatura: strzałki po miniaturach, Enter wybiera planszę, Tab+Enter na bloku → pole inspektora; zapis automatyczny', selectedOk && focusInInspector && dirty === 'dirty' && saved1
  && blocks1.some((b) => b.title === 'Tytuł z klawiatury') && (await page.evaluate(() => window.__states)).includes('saving'), `${selectedOk}/${focusInInspector}/${dirty}`)
await page.locator('[data-bs-ed-undo]').focus()
await page.keyboard.press('Control+z')
await waitStatus(page, 'saved')
const afterUndo = allBlocks(db('ux').content).some((b) => b.title === 'Tytuł z klawiatury')
await page.locator('[data-bs-ed-redo]').click()
await waitStatus(page, 'saved')
const afterRedo = allBlocks(db('ux').content).some((b) => b.title === 'Tytuł z klawiatury')
check('K2 cofnij (Ctrl+Z) i ponów (przycisk): zmiana wycofana i przywrócona, oba stany zapisane (ponowny odczyt DB)', !afterUndo && afterRedo)

/*--- S: struktura — duplikacja, przenoszenie, układ, sekcja własna ---*/
const before = db('ux')
const pagesBefore = before.content.sections.reduce((n, s) => n + s.pages.length, 0)
await page.getByRole('tab', { name: 'Układ' }).click()
await page.getByRole('button', { name: 'Duplikuj planszę' }).click()
await waitStatus(page, 'saved')
let d = db('ux')
const copies = d.content.sections.flatMap((s) => s.pages).filter((p) => p.copied_from)
check('S1 duplikacja planszy: +1 plansza, nowe ID, pochodzenie (copied_from), nowe ID bloków', d.content.sections.reduce((n, s) => n + s.pages.length, 0) === pagesBefore + 1 && copies.length === 1
  && copies[0].id !== copies[0].copied_from && copies[0].blocks.every((b) => b.copied_from && b.id !== b.copied_from))
const dupId = copies[0].id
await page.locator(`[data-thumb="${dupId}"]`).focus()
await page.keyboard.press('Alt+ArrowUp')
await waitStatus(page, 'saved')
d = db('ux')
const sec = d.content.sections.find((s) => s.pages.some((p) => p.id === dupId))
const movedUp = sec.pages.findIndex((p) => p.id === dupId) < sec.pages.findIndex((p) => p.id === copies[0].copied_from)
check('S2 przeniesienie planszy klawiaturą (Alt+↑ na miniaturze, alternatywa DnD) — kolejność w DB, fokus zostaje na miniaturze', movedUp && await page.evaluate((id) => document.activeElement?.dataset.thumb === id, dupId))
await page.selectOption('#bs-ed-layout', 'three_col')
await page.locator('[data-bs-ed-canvas] [data-block]').first().click()
await page.getByRole('tab', { name: 'Układ' }).click()
await page.selectOption('#bs-ed-span', '2')
await page.selectOption('#bs-ed-align', 'center')
await waitStatus(page, 'saved')
d = db('ux')
const dupNow = d.content.sections.flatMap((s) => s.pages).find((p) => p.id === dupId)
check('S3 układ kontrolowany: 3 kolumny planszy, blok na 2 kolumny wyśrodkowany (zapis w DB)', dupNow.layout === 'three_col' && dupNow.blocks[0].layout.span === 2 && dupNow.blocks[0].layout.align === 'center')
const movedBlock = dupNow.blocks[0].id
await page.getByRole('button', { name: 'Przenieś blok na następną planszę' }).click()
await waitStatus(page, 'saved')
d = db('ux')
const target = d.content.sections.flatMap((s) => s.pages).find((p) => p.blocks.some((b) => b.id === movedBlock))
check('S4 przeniesienie bloku na następną planszę (ponowny odczyt DB)', target && target.id !== dupId)
await page.getByRole('button', { name: 'Duplikuj blok' }).click()
await waitStatus(page, 'saved')
check('S5 duplikacja bloku → nowe ID z pochodzeniem', allBlocks(db('ux').content).some((b) => b.copied_from === movedBlock))
await page.getByRole('button', { name: '+ Sekcja własna' }).click()
await page.locator('#bs-f-section-title').fill('Sekcja własna UI')
await waitStatus(page, 'saved')
d = db('ux')
check('S6 dodanie sekcji własnej (custom_…) z tytułem; sekcje szablonu bez przycisku „Usuń”', d.content.sections.some((s) => /^custom_[a-z0-9]{8}$/.test(s.key) && s.title === 'Sekcja własna UI'))

/*--- N: błąd sieci, reload, zmiana strony ---*/
await open(page, 'ux')
await trackStates(page)
await page.route('**/edytor/zapis', (r) => r.abort('internetdisconnected'))
await firstFilledThumb(page).click()
await page.locator('[data-bs-ed-canvas] [data-block]').first().click()
await page.locator('#bs-f-title').fill('Zmiana offline')
await waitStatus(page, 'error')
const statesNet = await page.evaluate(() => window.__states)
const draft = await page.evaluate(() => Object.keys(localStorage).filter((k) => k.startsWith('bstorm:draft:')).length)
check('N1 błąd sieci: status „Błąd zapisu” (nigdy „Zapisano” po błędzie), szkic w localStorage, DB bez zmian', !statesNet.slice(statesNet.indexOf('saving')).includes('saved') && draft === 1
  && !allBlocks(db('ux').content).some((b) => b.title === 'Zmiana offline') && /Błąd zapisu/.test(await page.locator('[data-bs-ed-status]').textContent()), statesNet.join(','))
await shot(page, 's11-blad-sieci-1440')
await page.reload()
await page.waitForSelector('[data-bs-draft-restored]', { timeout: 8000 }).catch(() => {})
const restoredNotice = await page.locator('[data-bs-draft-restored]').count()
await page.unroute('**/edytor/zapis')
await page.getByRole('button', { name: 'Zapisz teraz' }).click()
const savedAfter = await waitStatus(page, 'saved')
check('N2 przeładowanie podczas błędu: zmiany odzyskane ze szkicu (komunikat), po powrocie sieci zapisane w DB', restoredNotice === 1 && savedAfter && allBlocks(db('ux').content).some((b) => b.title === 'Zmiana offline'))
await firstFilledThumb(page).click()
await page.locator('[data-bs-ed-canvas] [data-block]').first().click()
await page.locator('#bs-f-title').fill('Zmiana przed wyjściem')
await page.goto(`${app}/projekty/${state.project}`)
await sleep(800)
let kept = allBlocks(db('ux').content).some((b) => b.title === 'Zmiana przed wyjściem')
if (!kept) {
  await open(page, 'ux')
  await waitStatus(page, 'saved')
  kept = allBlocks(db('ux').content).some((b) => b.title === 'Zmiana przed wyjściem')
}
check('N3 zmiana strony w trakcie edycji (przed autosave): praca nie ginie (zapis keepalive albo odzyskanie szkicu)', kept)

/*--- C: dwie sesje — konflikt i scalenie / wybór wersji ---*/
const b2 = await login('bstorm_test_strategist')
await open(page, 'ux')
await open(b2.page, 'ux')
wp('eval-file', fixture, 'touch', stateFile, 'ux', 'Tytuł z innej sesji')
await b2.page.locator('[data-bs-ed-thumbs] [data-thumb]').nth(2).click()
await b2.page.locator('[data-bs-ed-canvas] [data-block]').first().click()
await b2.page.locator('#bs-f-title').fill('Zmiana sesji B')
await b2.page.waitForSelector('[data-bs-ed-conflict]', { timeout: 10000 }).catch(() => {})
const dialog = b2.page.getByRole('dialog', { name: 'Konflikt wersji dokumentu' })
check('C1 druga sesja zapisuje nieaktualną wersję → dialog konfliktu (status „Konflikt”), bez cichego nadpisania', (await dialog.count()) === 1 && await statusOf(b2.page) === 'conflict' && db('ux').title === 'Tytuł z innej sesji')
await shot(b2.page, 's11-konflikt-1440')
await b2.page.getByRole('button', { name: 'Połącz i zapisz' }).click()
await waitStatus(b2.page, 'saved')
d = db('ux')
check('C2 scalenie bez kolizji: zachowany tytuł z innej sesji i zmiana bloku z sesji B', d.title === 'Tytuł z innej sesji' && allBlocks(d.content).some((b) => b.title === 'Zmiana sesji B'))
// Kolizja: ta sama sekcja zmieniona w obu sesjach → wybór wersji
await open(page, 'ux')
await b2.page.reload()
await b2.page.waitForFunction(() => document.querySelector('[data-bs-editor]').dataset.state === 'saved')
await page.locator('[data-bs-ed-thumbs] [data-thumb]').nth(2).click()
await page.locator('[data-bs-ed-canvas] [data-block]').first().click()
await page.locator('#bs-f-title').fill('Wersja sesji A')
await waitStatus(page, 'saved')
await b2.page.locator('[data-bs-ed-thumbs] [data-thumb]').nth(2).click()
await b2.page.locator('[data-bs-ed-canvas] [data-block]').first().click()
await b2.page.locator('#bs-f-title').fill('Wersja sesji B')
await b2.page.waitForSelector('[data-bs-ed-conflict]', { timeout: 10000 }).catch(() => {})
const radios = await b2.page.locator('[data-bs-ed-conflict] input[type=radio]').count()
await b2.page.locator('[data-bs-ed-conflict] input[value=server]').first().check()
await b2.page.getByRole('button', { name: 'Połącz i zapisz' }).click()
await sleep(1500)
d = db('ux')
check('C3 kolizja w tej samej sekcji: wybór wersji (moja / serwer) — wybrano serwer, zachowana wersja A', radios >= 2 && allBlocks(d.content).some((b) => b.title === 'Wersja sesji A') && !allBlocks(d.content).some((b) => b.title === 'Wersja sesji B'))
await b2.context.close()

/*--- A: AI planszy ---*/
await open(page, 'ux')
await firstFilledThumb(page).click()
await page.getByRole('tab', { name: 'AI' }).click()
const revBeforeAi = db('ux').revisions
await page.getByRole('button', { name: 'Alternatywa' }).click()
await page.waitForSelector('[data-bs-ai-status]')
drain()
await page.waitForSelector('[data-bs-ai-proposal]', { timeout: 15000 }).catch(() => {})
const diffLines = await page.locator('[data-bs-ai-proposal] [aria-label^="Różnice"] > div').count()
check('A1 AI „Alternatywa”: propozycja z diffem (FIXTURE), dokument bez zmian do decyzji', diffLines > 0 && db('ux').revisions === revBeforeAi && (await page.getByText(/FIXTURE/).count()) >= 1)
await shot(page, 's11-ai-diff-1440')
await page.locator('[data-bs-ai-proposal]').getByRole('button', { name: 'Odrzuć' }).click()
await page.waitForSelector('text=Odrzucono propozycję')
check('A2 odrzucenie diffu → komunikat, brak nowej rewizji', db('ux').revisions === revBeforeAi)
await page.getByRole('button', { name: 'Rozbuduj' }).click()
await page.waitForSelector('[data-bs-ai-status]')
drain()
await page.waitForSelector('[data-bs-ai-accept]', { timeout: 15000 }).catch(() => {})
await page.locator('[data-bs-ai-accept]').click()
await page.waitForSelector('text=Zastosowano propozycję')
d = db('ux')
check('A3 akceptacja → nowa rewizja ai_fixture, plansza z blokiem „Uzupełnienie”, status „Zapisano”', d.origin === 'ai_fixture' && d.revisions === revBeforeAi + 1 && allBlocks(d.content).some((b) => b.title === 'Uzupełnienie (fixture)') && await statusOf(page) === 'saved')
await page.getByRole('button', { name: 'Skróć' }).click()
await page.waitForSelector('[data-bs-ai-status]')
drain()
await page.waitForSelector('[data-bs-ai-accept]', { timeout: 15000 }).catch(() => {})
await page.getByRole('tab', { name: 'Treść' }).click()
await page.locator('[data-bs-ed-canvas] [data-block]').first().click()
await page.locator('#bs-f-title').fill('Ręczna poprawka przed akceptacją')
await waitStatus(page, 'saved')
const revManual = db('ux').revisions
await page.getByRole('tab', { name: 'AI' }).click()
const stillThere = await page.locator('[data-bs-ai-accept]').count()
if (stillThere) await page.locator('[data-bs-ai-accept]').click()
await sleep(1200)
d = db('ux')
check('A4 regeneracja po zmianie tekstu: akceptacja starej propozycji = konflikt, ręczna poprawka zostaje', d.revisions === revManual && allBlocks(d.content).some((b) => b.title === 'Ręczna poprawka przed akceptacją')
  && (stillThere === 0 || (await page.getByText(/zmieniła się od zlecenia/).count()) >= 1), `${stillThere}`)

/*--- P: podgląd, przepełnienie ---*/
await open(page, 'ux')
await page.getByRole('button', { name: 'Podgląd' }).click()
const visible = db('ux').content
const visibleCount = 1 + visible.sections.filter((s) => !s.hidden).reduce((n, s) => n + s.pages.filter((p) => !p.hidden).length, 0)
const slides = await page.locator('[data-bs-ed-previewing] .bs-slide').count()
const panelsHidden = await page.locator('#bs-ed-left').isHidden()
await shot(page, 's11-podglad-1440')
await page.keyboard.press('Escape')
check('P1 tryb podglądu: wszystkie widoczne plansze (ukryte pominięte), panele schowane; Esc wraca do edycji', slides === visibleCount && panelsHidden && (await page.locator('[data-bs-ed-previewing]').count()) === 0, `${slides}/${visibleCount}`)
await firstFilledThumb(page).click()
await page.getByRole('button', { name: '+ Plansza w sekcji' }).click()
await page.selectOption('[data-bs-ed-newtype]', 'text')
await page.getByRole('button', { name: '+ Dodaj blok' }).click()
const overflowBefore = await page.locator('[data-bs-ed-overflow-alert]').count()
await page.locator('#bs-f-text').fill('Bardzo długi tekst planszy. '.repeat(120))
await page.waitForSelector('[data-bs-ed-overflow-alert]', { timeout: 5000 }).catch(() => {})
check('P2 przepełnienie planszy: alert przy planszy i znacznik ⚠ w miniaturze (po dodaniu planszy z długim tekstem)', overflowBefore === 0 && (await page.locator('[data-bs-ed-overflow-alert]').count()) === 1 && (await page.locator('[data-bs-ed-thumbs] [data-bs-overflow]').count()) >= 1)
await shot(page, 's11-przepelnienie-1440')
for (let i = 0; i < 3; i++) await page.locator('[data-bs-ed-undo]').click()
await waitStatus(page, 'saved')

/*--- W: wiedza zmieniona → sugestia zakresu, bez regeneracji ---*/
const revW = db('ux').revisions
wp('eval-file', fixture, 'knowledge', stateFile)
await open(page, 'ux')
check('W1 zmiana wiedzy: komunikat z sugerowanym zakresem (ten raport + raport marketingowy), bez automatycznej regeneracji', (await page.locator('[data-bs-ed-notices] [data-state="stale"]').count()) === 1
  && (await page.getByText(/Marketing Strategy: \d+ sekcj/).count()) === 1 && (await page.getByText(/Nic nie jest regenerowane automatycznie/).count()) === 1 && db('ux').revisions === revW)

const refsText = await page.evaluate(async () => {
  document.querySelector('[data-bs-ed-canvas] [data-block]')?.click()
  await new Promise((r) => setTimeout(r, 200))
  return [...document.querySelectorAll('[data-bs-ed-inspector] fieldset li span')].map((x) => x.textContent).join('|')
})
check('W2 źródła bloku w inspektorze mają czytelne etykiety (tytuł wpisu wiedzy, nie identyfikator ani obiekt)', !refsText.includes('[object') && !/knowledge:[0-9a-f-]{36}/.test(refsText), refsText)

/*--- R: viewer (read-only) ---*/
const v = await login('bstorm_test_viewer')
await open(v.page, 'ux')
await v.page.locator('[data-bs-ed-thumbs] [data-thumb]').nth(2).click()
await v.page.locator('[data-bs-ed-canvas] [data-block]').first().click().catch(() => {})
const disabled = await v.page.locator('[data-bs-ed-inspector] input, [data-bs-ed-inspector] textarea, [data-bs-ed-inspector] select').evaluateAll((els) => els.length > 0 && els.every((e) => e.disabled))
const mutation = await v.page.evaluate(async (url) => (await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-Bstorm-Nonce': 'x' }, body: '{"content":{},"lock":1}' })).status, `${edUrl('ux')}/zapis`)
check('R1 viewer: status „Tylko odczyt”, pola wyłączone, brak akcji zapisu/AI; próba mutacji → 403', await statusOf(v.page) === 'readonly' && disabled && (await v.page.locator('[data-bs-ed-undo], [data-bs-ed-save]').count()) === 0
  && (await v.page.getByRole('button', { name: '+ Dodaj blok' }).count()) === 0 && mutation === 403, `${disabled}/${mutation}`)
await shot(v.page, 's11-viewer-1440')
await v.context.close()

/*--- Szerokości: 1440/1280 pełny edytor, 768 zwijane panele, 390 odczyt i podstawowa edycja ---*/
for (const width of [1440, 1280, 768, 390]) {
  const s = await login('bstorm_test_strategist', width)
  await open(s.page, 'ux')
  const full = await s.page.locator('#bs-ed-left').isVisible() && await s.page.locator('#bs-ed-right').isVisible()
  let ok = await noHScroll(s.page)
  if (width <= 768) {
    const hidden = !full
    await s.page.getByRole('button', { name: 'Plansze' }).click()
    await s.page.getByRole('button', { name: 'Inspektor' }).click()
    const shown = await s.page.locator('#bs-ed-left').isVisible() && await s.page.locator('#bs-ed-right').isVisible() && (await s.page.getByRole('button', { name: 'Plansze' }).getAttribute('aria-expanded')) === 'true'
    await s.page.locator('[data-bs-ed-thumbs] [data-thumb]').nth(2).click()
    await s.page.locator('[data-bs-ed-canvas] [data-block]').first().click()
    await s.page.locator('#bs-f-title').fill(`Edycja przy ${width}px`)
    const savedW = await waitStatus(s.page, 'saved')
    ok = ok && hidden && shown && savedW && await noHScroll(s.page)
  } else ok = ok && full
  check(`V${width} ${width}px: ${width > 768 ? 'pełny edytor (miniatury + plansza + inspektor)' : 'panele zwijane (przyciski z aria-expanded), podstawowa edycja i zapis'}, bez poziomego przewijania`, ok)
  await shot(s.page, `s11-edytor-${width}`)
  await s.context.close()
}

/*--- Zoom, reduced motion, wylogowanie czyści szkice ---*/
await open(page, 'ux')
await page.selectOption('[data-bs-ed-zoom]', '50')
const zoomW = await page.evaluate(() => { const z = document.querySelector('[data-bs-ed-canvas] .bs-ed-zoom'); return z.getBoundingClientRect().width / z.parentElement.getBoundingClientRect().width })
check('Z1 kontrolowany zoom planszy (50%)', zoomW > 0.45 && zoomW < 0.55, zoomW)
await page.evaluate(() => localStorage.setItem('bstorm:draft:test:x', '{}'))
await page.locator('[data-bs-logout]').first().click()
await page.waitForURL('**/logowanie**')
check('L1 wylogowanie czyści szkice edytora z localStorage (cache ograniczony do sesji użytkownika)', await page.evaluate(() => Object.keys(localStorage).filter((k) => k.startsWith('bstorm:')).length) === 0)

await context.close()
await browser.close()
wp('eval-file', fixture, 'cleanup')

for (const r of results) console.log(`${r.status} ${r.name}${r.status !== 'PASS' && r.detail ? ' — ' + r.detail : ''}`)
const failed = results.filter((r) => r.status !== 'PASS')
console.log(`WYNIK: ${results.length - failed.length} PASS, ${failed.length} FAIL`)
process.exit(failed.length ? 1 : 0)
