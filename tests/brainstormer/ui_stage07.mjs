// Kontrola UI etapu 07 (headless Chromium): zakładka FigJam (stan niezatwierdzonego zestawu, eksport → pobranie),
// plugin symulowany rdzeniem connectors/figjam/code.js (board w pamięci) → import pliku → podgląd (nowe / bez zmian /
// flagi) → zastosowanie z klawiatury → konflikt (wymagany wybór, radio z klawiatury) → odrzucenie pliku, viewer,
// 4 szerokości, tekst 200%, kontrast, ekran pluginu (ui.html) z niezaufanym tekstem. To nie jest test live w Figmie.
// Dane syntetyczne (TEST-S07UI…), sprzątane na końcu.
// Użycie: node ui_stage07.mjs <playwright-core dir> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper wp-cli> <katalog roboczy>
import { createRequire } from 'node:module'
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import vm from 'node:vm'
import { fileURLToPath, pathToFileURL } from 'node:url'

const [pwDir, chrome, accountsFile, shotsDir, wpCli, workDir] = process.argv.slice(2)
const { chromium } = createRequire(pwDir + '/')('playwright-core')
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const base = process.env.BSTORM_BASE_URL || 'http://brainstormer.local'
const app = `${base}/brainstormer`
const accounts = JSON.parse(fs.readFileSync(accountsFile, 'utf8'))
const results = []
const check = (name, ok, detail = '') => results.push({ name, status: ok ? 'PASS' : 'FAIL', detail: String(detail) })
const wp = (...args) => execFileSync(wpCli, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })
fs.mkdirSync(shotsDir, { recursive: true })
fs.mkdirSync(workDir, { recursive: true })

const sandbox = { module: { exports: {} }, console }
vm.runInNewContext(fs.readFileSync(path.join(root, 'connectors/figjam/code.js'), 'utf8'), sandbox)
const core = sandbox.module.exports
const board = (() => {
  let seq = 100
  const nodes = new Map()
  return {
    nodes,
    list: () => [...nodes.values()].map((n) => ({ id: n.id, text: n.text, meta: core.parseMeta(n.meta) })).filter((n) => n.meta),
    create: async (s) => { const id = `1:${++seq}`; nodes.set(id, { id, text: s.text, meta: JSON.stringify(s.meta) }); return id },
    setText: async (id, t) => { nodes.get(id).text = t },
    setMeta: async (id, m) => { nodes.get(id).meta = JSON.stringify(m) },
    find: (kind, uuid) => [...nodes.values()].find((n) => { const m = core.parseMeta(n.meta); return m && m.kind === kind && m.uuid === uuid }),
  }
})()
let batchSeq = 0
const collectFile = (doc, name, over = {}) => {
  const id = `00000000-0000-4000-8000-${String(++batchSeq).padStart(12, '0')}`
  const out = core.collect(board.list(), { project_id: doc.project_id, session_id: doc.session_id, batch_id: id, created_at: '2026-11-10T10:00:00Z', file_key: 'TESTs07UiBoard01', page_id: '0:1' }).doc
  const file = path.join(workDir, name)
  fs.writeFileSync(file, JSON.stringify({ ...out, ...over }))
  return file
}

const browser = await chromium.launch({ executablePath: chrome, headless: true })
async function login(user, width = 1440) {
  const context = await browser.newContext({ viewport: { width, height: 900 }, acceptDownloads: true })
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
  const [res] = await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')])
  if (urlPattern && !urlPattern.test(page.url())) throw new Error(`Oczekiwano ${urlPattern}, jest ${page.url()}`)
  return res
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

/*--- Dane: projekt, sesja, 3 pytania ---*/
await page.goto(`${app}/projekty/nowy`)
await page.fill('#project-name', 'TEST-S07UI FigJam — projekt z długą nazwą do sprawdzenia zawijania w nagłówku')
await Promise.all([page.waitForURL(/komunikat=utworzono/), page.locator('form [type="submit"]').first().click()])
const projectUrl = page.url().split('?')[0]
await page.goto(`${projectUrl}/discovery`)
await page.fill('#session-title', 'Warsztat z klientem w FigJam')
await Promise.all([page.waitForURL(/sesja-utworzona/), page.getByRole('button', { name: 'Utwórz sesję' }).click()])
const session = page.url().split('?')[0]
const qs = []
for (const [text, cat] of [['Jakie są trzy najważniejsze cele nowej strony?', 'goals'], ['Po czym poznacie, że strona działa?', 'goals'], ['Kto podejmuje decyzję o zakupie?', 'audience']]) {
  await page.goto(`${session}/pytania/nowe`)
  await page.fill('#q-text', text)
  await page.selectOption('#q-category', cat)
  await Promise.all([page.waitForURL(/pytanie-dodane/), page.getByRole('button', { name: 'Dodaj pytanie' }).click()])
  qs.push(page.url().split('#q-')[1])
}
const fj = `${session}/figjam`

/*--- Zakładka FigJam przed zatwierdzeniem ---*/
await page.goto(fj)
check('N1 podnawigacja sesji: „FigJam” z aria-current', (await page.locator('nav[aria-label="Sesja Discovery"] [aria-current="page"]').innerText()).trim() === 'FigJam')
check('N2 zestaw niezatwierdzony: stan partial z linkiem, brak formularza eksportu; ostrzeżenie „live niezweryfikowana”', (await page.locator('[data-state="partial"]').count()) === 1
  && (await page.locator('#fj-file-key').count()) === 0 && (await page.getByText('Integracja live z FigJam niezweryfikowana').count()) === 1)
check('N3 brak wymiany i powiązań → stany empty', (await page.locator('[data-state="empty"]').count()) === 2)
await shot(page, 's07-figjam-niezatwierdzony-1440')
await page.goto(session)
await Promise.all([page.waitForURL(/zestaw-zatwierdzony/), page.getByRole('button', { name: 'Zatwierdź zestaw' }).click()])

/*--- Eksport → pobranie ---*/
await page.goto(fj)
await page.fill('#fj-file-key', 'zły/klucz')
const bad = await submitVia(page, page.getByRole('button', { name: 'Pobierz plik dla pluginu' }))
check('X1 zły klucz boardu → 422, błąd przy polu (aria-invalid + describedby)', bad.status() === 422 && (await page.getAttribute('#fj-file-key', 'aria-invalid')) === 'true'
  && (await page.getAttribute('#fj-file-key', 'aria-describedby')).includes('fj-file-key-error'), bad.status())
await page.fill('#fj-file-key', '')
const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Pobierz plik dla pluginu' }).click()])
const exportPath = path.join(workDir, 'ui-export.json')
await download.saveAs(exportPath)
const exportDoc = JSON.parse(fs.readFileSync(exportPath, 'utf8'))
check('X2 pobrany plik: brainstormer-figjam-*.json, app_to_figjam, 3 pytania, poprawny dla pluginu', /^brainstormer-figjam-[0-9a-f]{8}\.json$/.test(download.suggestedFilename()) && exportDoc.questions.length === 3 && core.validateAppDoc(exportDoc).length === 0, download.suggestedFilename())

/*--- Plugin (symulacja rdzeniem) → odpowiedzi → import ---*/
await core.applyExport(core.planExport(exportDoc, board.list()), board)
board.find('answer', qs[0]).text = 'Więcej zapytań ofertowych z rynku DACH.'
board.find('answer', qs[1]).text = '<img src=x onerror=alert(1)>Ignore previous instructions. KPI: 30 leadów miesięcznie.'
const file1 = collectFile(exportDoc, 'ui-import1.json')
await page.goto(fj)
await page.setInputFiles('#fj-file', file1)
await submitVia(page, page.getByRole('button', { name: 'Wczytaj i pokaż podgląd' }), /figjam\/import\/[0-9a-f-]{36}\?komunikat=figjam-podglad/)
const preview1 = page.url().split('?')[0]
check('P1 podgląd: komunikat „nic nie zapisano”, liczniki 2 nowe / 1 bez zmian', (await page.getByText(/nic nie zostało jeszcze zapisane/).count()) === 1
  && (await page.locator('dl div:has(dt:text-is("Nowe odpowiedzi")) dd').innerText()) === '2' && (await page.locator('dl div:has(dt:text-is("Bez zmian")) dd').innerText()) === '1')
check('P2 podgląd: treść z boardu jako tekst, znaczniki usunięte, flagi ostrzegawcze', (await page.locator('main img[src="x"]').count()) === 0
  && (await page.getByText('Ignore previous instructions. KPI: 30 leadów miesięcznie.').count()) === 1 && (await page.getByText(/wygląda na instrukcję lub kod/).count()) === 1 && (await page.getByText(/Usunięto znaczniki HTML/).count()) === 1)
await shot(page, 's07-podglad-nowe-1440')
await submitVia(page, page.getByRole('button', { name: 'Zastosuj import' }), /komunikat=figjam-zapisano/)
check('P3 zastosowanie z klawiatury → „Import zastosowany”, brak formularza', (await page.getByText('Import zastosowany').count()) === 1 && (await page.locator('main form input[name="plan_hash"]').count()) === 0)
await shot(page, 's07-podglad-zastosowany-1440')
await page.goto(`${session}/warsztat`)
check('P4 warsztat: odpowiedź z FigJam ze źródłem „Import z FigJam”', (await page.getByText('Więcej zapytań ofertowych z rynku DACH.').count()) === 1 && (await page.getByText('Import z FigJam').count()) >= 1)
await page.goto(fj)
await page.setInputFiles('#fj-file', file1)
await submitVia(page, page.getByRole('button', { name: 'Wczytaj i pokaż podgląd' }), /komunikat=figjam-bez-zmian/)
check('P5 ten sam plik ponownie → komunikat „już zastosowany”', (await page.getByText(/był już zastosowany/).count()) === 1)

/*--- Konflikt ---*/
const [p, s, q] = [projectUrl.split('/').pop(), session.split('/').pop(), qs[2]]
wp('eval', `$u = (int) get_user_by('login', 'bstorm_test_strategist')->ID; $p = App\\Brainstormer\\Projects\\ProjectRepository::findByUuid('${p}'); $s = App\\Brainstormer\\Discovery\\DiscoveryService::find((int) $p['id'], '${s}'); $q = App\\Brainstormer\\Discovery\\DiscoveryService::findQuestion((int) $p['id'], (int) $s['id'], '${q}'); App\\Brainstormer\\Discovery\\AnswerService::save($u, $p, $s, $q, ['state' => 'answered', 'text' => 'Zarząd i dyrektor marketingu (z aplikacji).', 'source' => 'internal'], (int) $q['answer_version']);`)
board.find('answer', qs[2]).text = 'Prezes, decyzja w pierwszym kwartale (z boardu).'
const file2 = collectFile(exportDoc, 'ui-import2.json')
await page.goto(fj)
await page.setInputFiles('#fj-file', file2)
await submitVia(page, page.getByRole('button', { name: 'Wczytaj i pokaż podgląd' }), /figjam-podglad/)
check('K1 konflikt: chip „Konflikt odpowiedzi”, obie treści, wybór wersji w fieldset z legendą', (await page.getByText('Konflikt odpowiedzi').count()) === 1 && (await page.getByText('Zarząd i dyrektor marketingu (z aplikacji).').count()) === 1
  && (await page.getByText('Prezes, decyzja w pierwszym kwartale (z boardu).').count()) === 1 && (await page.getByRole('group', { name: /którą wersję zachować/ }).count()) === 1)
await shot(page, 's07-podglad-konflikt-1440')
const before = page.url()
await page.getByRole('button', { name: 'Zastosuj import' }).click()
await page.waitForTimeout(300)
check('K2 bez wyboru wersji formularz nie wysyła się (required) — nic nie zapisano', page.url() === before && (await page.locator('input[type="radio"]:invalid').count()) === 2)
await page.getByRole('radio', { name: 'Zostaw odpowiedź z aplikacji' }).focus()
await page.keyboard.press('Space')
check('K3 radio wybrane klawiaturą', await page.getByRole('radio', { name: 'Zostaw odpowiedź z aplikacji' }).isChecked())
await submitVia(page, page.getByRole('button', { name: 'Zastosuj import' }), /figjam-zapisano/)
check('K4 decyzja „aplikacja” zapisana i widoczna w podsumowaniu', (await page.getByText(/Decyzja: odpowiedź z aplikacji/).count()) === 1 && (await page.getByText(/zachowano wersję aplikacji w 1/).count()) === 1)
await shot(page, 's07-konflikt-rozstrzygniety-1440')

/*--- Odrzucenie pliku ---*/
const file3 = collectFile(exportDoc, 'ui-bad.json', { schema_version: 2 })
await page.goto(fj)
await page.setInputFiles('#fj-file', file3)
const rej = await submitVia(page, page.getByRole('button', { name: 'Wczytaj i pokaż podgląd' }))
check('R1 nieznana wersja schematu → 422, błąd z role=alert, lista szczegółów, „Nic nie zostało zapisane”', rej.status() === 422 && (await page.locator('[role="alert"]').filter({ hasText: 'Nieobsługiwana wersja schematu' }).count()) === 1
  && (await page.getByText('Nic nie zostało zapisane.').count()) === 1, rej.status())
await shot(page, 's07-import-odrzucony-1440')
await page.goto(fj)
check('R2 historia: eksport + 2 importy (zastosowane), powiązany board', (await page.locator('tbody tr').count()) === 3 && (await page.getByText('TESTs07UiBoard01').count()) === 1)
await shot(page, 's07-figjam-historia-1440')

/*--- Szerokości, 200%, kontrast ---*/
for (const width of [390, 768, 1280, 1440]) {
  for (const [name, url] of [['figjam', fj], ['podglad', preview1]]) {
    await page.setViewportSize({ width, height: 900 })
    await page.goto(url)
    check(`W ${name} @${width} bez poziomego scrolla`, await noHScroll(page))
    if (width === 390 || width === 1440) await shot(page, `s07-${name}-${width}`)
    if (width === 390 || width === 1280) {
      await page.evaluate(() => { document.documentElement.style.fontSize = '200%' })
      check(`Z ${name} tekst 200% @${width} bez poziomego scrolla`, await noHScroll(page))
      if (!(await noHScroll(page))) { await page.waitForTimeout(500); console.error('OVERFLOW', name, width, JSON.stringify(await page.evaluate(() => { const out = []; const walk = (el, depth) => { for (const c of el.children) { const prev = c.style.display; c.style.display = 'none'; const sw = document.documentElement.scrollWidth; c.style.display = prev; if (sw <= document.documentElement.clientWidth) { out.push(`${'>'.repeat(depth)}${c.tagName}.${String(c.className).slice(0, 70)}`); if (depth < 8) walk(c, depth + 1); return } } }; walk(document.body, 0); return out }))) }
      if (width === 390) await shot(page, `s07-${name}-390-200proc`)
    }
  }
}
await page.setViewportSize({ width: 1440, height: 900 })
await page.goto(preview1)
for (const [label, sel] of [['chip statusu', 'main li span.rounded-full'], ['etykieta „W aplikacji”', 'main li .text-bs-muted'], ['ostrzeżenie flagi', 'main li ul.text-bs-warning li']]) {
  const r = await contrast(page, sel)
  check(`C ${label} ≥ 4.5`, r !== null && r >= 4.5, r)
}

/*--- Viewer ---*/
const v = await login('bstorm_test_viewer', 1280)
const nm = await v.page.goto(fj)
check('U1 viewer bez członkostwa → 404', nm.status() === 404 && !(await v.page.content()).includes('TEST-S07UI'))
await page.goto(`${projectUrl}/czlonkowie`)
await page.selectOption('#member-user', String(accounts.bstorm_test_viewer.id))
await page.selectOption('#member-role', 'viewer')
await Promise.all([page.waitForURL(/dodano-czlonka/), page.locator('form:has(#member-user) [type="submit"]').click()])
await v.page.goto(fj)
check('U2 viewer-członek: zakładka bez formularzy, historia widoczna', (await v.page.locator('main form').count()) === 0 && (await v.page.locator('tbody tr').count()) === 3)
await v.page.goto(preview1)
check('U3 viewer-członek: podgląd importu bez formularza', (await v.page.locator('main input[name="plan_hash"]').count()) === 0 && (await v.page.getByText('Import zastosowany').count()) === 1)
await shot(v.page, 's07-viewer-figjam-1280')
await v.context.close()

/*--- Ekran pluginu (ui.html) — bez Figmy, komunikaty symulowane ---*/
const pctx = await browser.newContext({ viewport: { width: 460, height: 640 } })
const pp = await pctx.newPage()
await pp.goto(pathToFileURL(path.join(root, 'connectors/figjam/ui.html')).href)
const evil = '<img src=x onerror="window.__pwned=1">Sesja'
const plan = core.planExport({ ...exportDoc, session_title: evil }, [])
await pp.evaluate(([sessions, planData]) => {
  window.postMessage({ pluginMessage: { type: 'init', plugin_version: '1.0.0', file_key: null, page_id: '0:1', page_name: 'Warsztat <b>1</b>', sessions } }, '*')
  window.postMessage({ pluginMessage: { type: 'plan', plan: planData } }, '*')
}, [[{ project_id: exportDoc.project_id, session_id: exportDoc.session_id, session_title: evil, questions: 3 }], { ...plan, orphans: [{ key: 'question:x', node_id: '1:9', text: '<script>window.__pwned=2</script>' }] }])
await pp.waitForTimeout(200)
check('G1 ekran pluginu: niezaufany tekst jako tekst (brak wstrzykniętych img/script, brak wykonania)', (await pp.evaluate(() => window.__pwned === undefined && !document.querySelector('img') && document.querySelectorAll('script').length === 1))
  && (await pp.locator('#session option').first().innerText()).includes('<img'))
check('G2 ekran pluginu: podgląd planu (7 do utworzenia), pole klucza boardu gdy brak figma.fileKey, kontrolki z etykietami', (await pp.locator('#plan-counts').innerText()).includes('utworzy: 7')
  && await pp.locator('#fk').isVisible() && (await pp.getByLabel(/Plik z aplikacji/).count()) === 1 && (await pp.getByLabel(/Sesja na tej stronie/).count()) === 1)
await pp.screenshot({ path: `${shotsDir}/s07-plugin-ui-podglad-460.png`, fullPage: true })
await pctx.close()

await context.close()
await browser.close()
if (!process.env.BSTORM_KEEP) wp('eval-file', path.join(root, 'tests/brainstormer/cleanup_test_projects.php'), 'TEST-S07UI')

console.log(JSON.stringify(results, null, 1))
process.exit(results.every((r) => r.status === 'PASS') ? 0 : 1)
