// Testy konektora FigJam (etap 07): rdzeń pluginu connectors/figjam/code.js na sztucznym boardzie (bez Figmy)
// oraz — gdy podano wrapper WP-CLI — round-trip fixture: eksport z aplikacji → plugin tworzy node'y → uczestnicy
// piszą odpowiedzi → collect → import w aplikacji (podgląd + zapis) → ponowny eksport bez duplikatów.
// To NIE jest dowód live: Figma Plugin API jest tu zastąpione adapterem w pamięci.
// Użycie: node figjam_connector.mjs [wrapper wp-cli] [katalog roboczy]
import vm from 'node:vm'
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const root = path.resolve(here, '../..')
// Plik pluginu ładowany jak w sandboxie Figmy (skrypt, nie moduł ES); `module` udostępnia rdzeń testom.
const sandbox = { module: { exports: {} }, console }
vm.runInNewContext(fs.readFileSync(path.join(root, 'connectors/figjam/code.js'), 'utf8'), sandbox, { filename: 'code.js' })
const core = sandbox.module.exports
const [wpCli, workDir] = process.argv.slice(2)
const results = []
const check = (name, ok, detail = '') => results.push({ name, status: ok ? 'PASS' : 'FAIL', detail: String(detail) })

/** Board w pamięci: node'y {id, type, text, meta(json), parent}; opcjonalna awaria po N utworzeniach. */
function fakeBoard(seed = []) {
  let seq = 100
  const nodes = new Map(seed.map((n) => [n.id, { ...n }]))
  const api = {
    failAfter: Infinity,
    creates: 0,
    nodes,
    list: () => [...nodes.values()].map((n) => ({ id: n.id, text: n.text, meta: core.parseMeta(n.meta || '') })).filter((n) => n.meta),
    async create(spec) {
      if (api.creates >= api.failAfter) throw new Error('symulowana awaria (zamknięty plugin)')
      api.creates++
      const id = `1:${++seq}`
      nodes.set(id, { id, type: spec.kind === 'section' ? 'SECTION' : 'STICKY', text: spec.text, meta: JSON.stringify(spec.meta), parent: spec.parent_id })
      return id
    },
    async setText(id, text) {
      if (!nodes.has(id)) throw new Error('brak node ' + id)
      nodes.get(id).text = text
    },
    async setMeta(id, meta) {
      if (nodes.has(id)) nodes.get(id).meta = JSON.stringify(meta)
    },
    byKey(key) {
      return [...nodes.values()].filter((n) => { const m = core.parseMeta(n.meta || ''); return m && m.session_id !== FOREIGN_SESSION && `${m.kind}:${m.uuid}` === key })
    },
  }
  return api
}

const FOREIGN_SESSION = '00000000-0000-4000-8000-000000000099'
const uuid = (n) => `00000000-0000-4000-8000-${String(n).padStart(12, '0')}`
const P = uuid(1), S = uuid(2), SEC = uuid(3), Q1 = uuid(11), Q2 = uuid(12), Q3 = uuid(13)
const mkDoc = (over = {}) => ({
  schema: 'brainstormer.discovery-exchange', schema_version: 1, direction: 'app_to_figjam', batch_id: uuid(900 + (over.n || 0)), created_at: '2026-11-10T08:00:00Z',
  project_id: P, session_id: S, session_title: 'Warsztat', set_version: over.set || 2, board: { file_key: null, page_id: null },
  sections: [{ section_id: SEC, title: 'Cele', order: 1, node_id: null }, { section_id: null, title: 'Bez sekcji', order: 2, node_id: null }],
  questions: [
    { question_id: Q1, section_id: SEC, order: 1, category: 'goals', text: over.q1 || 'Jakie są cele?', version: over.q1v || 1, node_id: null, answer: { node_id: null, text: over.a1 || '', base_version: over.a1v || null, state: over.a1 ? 'answered' : 'empty' } },
    { question_id: Q2, section_id: SEC, order: 2, category: 'goals', text: 'Jakie KPI?', version: 1, node_id: null, answer: { node_id: null, text: '', base_version: null, state: 'empty' } },
    ...(over.noQ3 ? [] : [{ question_id: Q3, section_id: null, order: 3, category: 'audience', text: 'Kto decyduje?', version: 1, node_id: null, answer: { node_id: null, text: 'Zarząd.', base_version: 1, state: 'answered' } }]),
  ],
  ...(over.raw || {}),
})
const ctx = (n) => ({ project_id: P, session_id: S, batch_id: uuid(800 + n), created_at: '2026-11-10T09:00:00Z', file_key: 'TESTs07Board0001', page_id: '0:1' })
const ownCount = (b) => b.list().filter((n) => n.meta.session_id === S).length

/*--- Walidacja pliku z aplikacji ---*/
check('V1 poprawny plik app_to_figjam przechodzi walidację pluginu', core.validateAppDoc(mkDoc()).length === 0, core.validateAppDoc(mkDoc()).join('; '))
check('V2 nieznana wersja schematu / plik zwrotny / obcy format → odrzucone', core.validateAppDoc(mkDoc({ raw: { schema_version: 2 } }))[0].includes('wersja schematu')
  && core.validateAppDoc(mkDoc({ raw: { direction: 'figjam_to_app' } })).length === 1 && core.validateAppDoc({ foo: 1 }).length > 0)
const bad = mkDoc(); bad.questions[0].text = 'x'.repeat(1001); bad.questions[1].question_id = Q1
check('V3 za długa treść i powtórzone pytanie → błędy', core.validateAppDoc(bad).length === 2, core.validateAppDoc(bad).join('; '))

/*--- Pierwszy eksport, obce node'y ---*/
const foreignMeta = JSON.stringify({ v: 1, project_id: P, session_id: uuid(99), kind: 'question', uuid: Q1, synced_text: 'Obca' })
const board = fakeBoard([{ id: '5:1', type: 'STICKY', text: 'Notatka uczestnika' }, { id: '5:2', type: 'STICKY', text: 'Obca sesja', meta: foreignMeta }, { id: '5:3', type: 'STICKY', text: 'zły meta', meta: '{"v":2' }])
const doc1 = mkDoc()
let plan = core.planExport(doc1, board.list())
check('X1 podgląd pierwszego eksportu: 2 sekcje + 3 pytania + 3 odpowiedzi do utworzenia, obca sesja policzona i pomijana', plan.counts.create === 8 && plan.foreign === 1, JSON.stringify(plan.counts))
board.failAfter = 4
let crashed = false
try { await core.applyExport(plan, board) } catch { crashed = true }
check('X2 przerwany eksport (awaria po 4 node) zostawia node z pluginData — da się wznowić', crashed && ownCount(board) === 4)
board.failAfter = Infinity
plan = core.planExport(doc1, board.list())
await core.applyExport(plan, board)
check('X3 wznowienie: dotworzono tylko brakujące 4, razem 8 node sesji, brak duplikatów', plan.counts.create === 4 && ownCount(board) === 8 && board.byKey('question:' + Q1).length === 1, JSON.stringify(plan.counts))
check('X4 obce node bez zmian (tekst, meta)', board.nodes.get('5:1').text === 'Notatka uczestnika' && board.nodes.get('5:2').meta === foreignMeta && board.nodes.get('5:3').text === 'zły meta')
const a3 = board.byKey('answer:' + Q3)[0]
check('X5 metadane: UUID, wersja pytania, base_version odpowiedzi, synced_text; odpowiedź z aplikacji na karteczce', a3.text === 'Zarząd.' && core.parseMeta(a3.meta).base_version === 1 && core.parseMeta(board.byKey('question:' + Q1)[0].meta).version === 1)
plan = core.planExport(doc1, board.list())
check('X6 ponowne uruchomienie tego samego pliku: nic do utworzenia ani zmiany', plan.counts.create === 0 && plan.counts.update === 0 && plan.counts.keep === 8, JSON.stringify(plan.counts))

/*--- Odpowiedzi na boardzie i ponowny eksport ---*/
const nodeOf = (k) => board.byKey(k)[0]
nodeOf('answer:' + Q1).text = 'Więcej leadów B2B.'
nodeOf('answer:' + Q3).text = 'Prezes.'
const doc2 = mkDoc({ n: 2, q1: 'Jakie są cele strony?', q1v: 2, set: 3 })
plan = core.planExport(doc2, board.list())
const op = (k) => plan.ops.find((o) => o.key === k)
check('R1 re-eksport: pytanie zmienione w aplikacji (board nietknięty) → update', op('question:' + Q1).op === 'update')
check('R2 odpowiedź wpisana na boardzie, aplikacja bez zmian → keep_board (nie nadpisuje uczestników)', op('answer:' + Q1).op === 'keep_board' && op('answer:' + Q3).op === 'keep_board')
await core.applyExport(plan, board)
check('R3 po re-eksporcie odpowiedzi uczestników zostały, pytanie zaktualizowane', nodeOf('answer:' + Q1).text === 'Więcej leadów B2B.' && nodeOf('answer:' + Q3).text === 'Prezes.' && nodeOf('question:' + Q1).text === 'Jakie są cele strony?')

/*--- Konflikt, brakujący node, duplikat, sierota ---*/
const doc3 = mkDoc({ n: 3, q1: 'Jakie są cele strony?', q1v: 2, a1: 'Cel z aplikacji.', a1v: 1 })
plan = core.planExport(doc3, board.list())
check('C1 odpowiedź zmieniona po obu stronach → conflict, bez zgody nie nadpisuje', op('answer:' + Q1).op === 'conflict')
await core.applyExport(plan, board)
check('C2 bez zgody operatora treść z boardu zostaje', nodeOf('answer:' + Q1).text === 'Więcej leadów B2B.')
plan = core.planExport(doc3, board.list())
await core.applyExport(plan, board, { overwrite: ['answer:' + Q1] })
check('C3 zgoda na nadpisanie konkretnej karteczki → treść z aplikacji', nodeOf('answer:' + Q1).text === 'Cel z aplikacji.')

const goneId = nodeOf('answer:' + Q2).id
board.nodes.delete(goneId)
const doc4 = mkDoc({ n: 4, q1: 'Jakie są cele strony?', q1v: 2, a1: 'Cel z aplikacji.', a1v: 1 })
doc4.questions[1].answer.node_id = goneId
plan = core.planExport(doc4, board.list())
check('M1 node usunięty z boardu (znany aplikacji) → missing, nie jest odtwarzany automatycznie', op('answer:' + Q2).op === 'missing')
await core.applyExport(plan, board)
check('M2 po zastosowaniu nadal brak (bez zgody)', board.byKey('answer:' + Q2).length === 0)
await core.applyExport(core.planExport(doc4, board.list()), board, { recreateMissing: true })
check('M3 „odtwórz brakujące” → jedna nowa karteczka', board.byKey('answer:' + Q2).length === 1)

const orig = nodeOf('question:' + Q2)
board.nodes.set('9:9', { ...orig, id: '9:9', text: 'Kopia pytania' })
plan = core.planExport(mkDoc({ n: 5, q1: 'Jakie są cele strony?', q1v: 2, a1: 'Cel z aplikacji.', a1v: 1, noQ3: true }), board.list())
check('D1 skopiowana karteczka pluginu → duplikat raportowany, nie modyfikowany', plan.duplicates.length === 1 && plan.duplicates[0].node_id === '9:9')
check('D2 pytanie usunięte z pliku → sierota raportowana, nie usuwana', plan.orphans.some((o) => o.key === 'question:' + Q3) && board.byKey('question:' + Q3).length === 1)

/*--- Collect ---*/
nodeOf('answer:' + Q2).text = 'KPI: 30 leadów/mies. <img src=x onerror=alert(1)>'
nodeOf('answer:' + Q3).text = 'y'.repeat(10050)
const col = core.collect(board.list(), ctx(1))
const cq = (id) => col.doc.questions.find((q) => q.question_id === id)
check('K1 collect: figjam_to_app, batch_id z UI, file_key, source_batch_id z ostatniego eksportu', col.doc.direction === 'figjam_to_app' && col.doc.batch_id === uuid(801) && col.doc.board.file_key === 'TESTs07Board0001' && col.doc.questions.length === 3 && core.validateAppDoc(col.doc).length > 0)
check('K2 collect: tekst przekazany bez interpretacji (czyszczenie po stronie aplikacji), duplikat pominięty', cq(Q2).answer.text.includes('<img') && col.doc.questions.filter((q) => q.question_id === Q2).length === 1 && cq(Q2).node_id === orig.id)
check('K3 collect: tekst ponad limit przycięty z ostrzeżeniem', cq(Q3).answer.text.length === 10000 && col.warnings.some((w) => w.includes('przycięto')))
check('K4 collect: base_version zachowany dla edycji uczestników (Q3: 1)', cq(Q3).answer.base_version === 1)
check('K5 sesje na stronie (wybór przy zbieraniu): tylko poprawne meta, obca sesja osobno', core.sessions(board.list()).length === 2)

/*--- Bezpieczeństwo artefaktu ---*/
const ui = fs.readFileSync(path.join(root, 'connectors/figjam/ui.html'), 'utf8')
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'connectors/figjam/manifest.json'), 'utf8'))
const code = fs.readFileSync(path.join(root, 'connectors/figjam/code.js'), 'utf8')
check('S1 UI bez innerHTML/eval/fetch — dane z pliku i boardu tylko przez textContent', !/innerHTML|outerHTML|insertAdjacentHTML|eval\(|new Function|fetch\(|XMLHttpRequest/.test(ui))
check('S2 manifest: tylko FigJam, brak dostępu do sieci, dynamic-page', manifest.editorType.join() === 'figjam' && manifest.networkAccess.allowedDomains.join() === 'none' && manifest.documentAccess === 'dynamic-page')
check('S3 plugin nie usuwa node (brak .remove())', !/\.remove\(\)/.test(code))

/*--- Round-trip fixture z aplikacją ---*/
if (wpCli) {
  const dir = workDir || fs.mkdtempSync(path.join(root, '.figjam-e2e-'))
  fs.mkdirSync(dir, { recursive: true })
  const state = path.join(dir, 'state.json')
  const helper = path.join(here, 'figjam_e2e.php')
  const wp = (...a) => JSON.parse(execFileSync(wpCli, ['eval-file', helper, ...a], { encoding: 'utf8' }).trim().split('\n').pop())
  try {
    const setup = wp('setup', state)
    const [e1, e2, e3] = setup.questions
    const exp1 = path.join(dir, 'export1.json')
    wp('export', state, exp1, '')
    const app1 = JSON.parse(fs.readFileSync(exp1, 'utf8'))
    const rb = fakeBoard([{ id: '7:1', type: 'STICKY', text: 'Karteczka spoza pluginu' }])
    check('E1 plik z aplikacji przechodzi walidację pluginu', core.validateAppDoc(app1).length === 0, core.validateAppDoc(app1).join('; '))
    await core.applyExport(core.planExport(app1, rb.list()), rb)
    check('E2 plugin utworzył 2 sekcje + 3 pytania + 3 miejsca na odpowiedź', rb.list().length === 8)
    const rnode = (k) => rb.byKey(k)[0]
    rnode('answer:' + e1).text = 'Więcej zapytań ofertowych.'
    rnode('answer:' + e2).text = 'Leady i konwersja <b>formularza</b>.'
    const ctxApp = { project_id: app1.project_id, session_id: app1.session_id, created_at: '2026-11-10T10:00:00Z', file_key: 'TESTs07E2EBoard01', page_id: '0:1' }
    const imp1 = path.join(dir, 'import1.json')
    fs.writeFileSync(imp1, JSON.stringify(core.collect(rb.list(), { ...ctxApp, batch_id: uuid(701) }).doc))
    const r1 = wp('import', state, imp1)
    check('E3 import 1: 2 nowe, 1 bez zmian, zapisane jako źródło figjam, znaczniki usunięte', r1.ok && r1.status === 'applied' && r1.counts.new === 2 && r1.counts.unchanged === 1
      && r1.answers[e1].source === 'figjam' && r1.answers[e2].text === 'Leady i konwersja formularza.' && r1.answer_rows === 3, JSON.stringify(r1))
    const r1b = wp('import', state, imp1)
    check('E4 ten sam plik ponownie: no-op, liczba wersji odpowiedzi bez zmian', r1b.ok && r1b.noop && r1b.answer_rows === 3, JSON.stringify(r1b))
    const exp2 = path.join(dir, 'export2.json')
    wp('export', state, exp2, ctxApp.file_key)
    const app2 = JSON.parse(fs.readFileSync(exp2, 'utf8'))
    const p2 = core.planExport(app2, rb.list())
    check('E5 re-eksport z kluczem boardu: node ID z mapy, 0 do utworzenia, 0 nadpisań', app2.questions[0].node_id === rnode('question:' + e1).id && p2.counts.create === 0 && p2.counts.conflict === 0 && p2.counts.update === 0, JSON.stringify(p2.counts))
    await core.applyExport(p2, rb)
    wp('answer', state, '', JSON.stringify([e3, 'Zarząd i CMO.']))
    rnode('answer:' + e3).text = 'Prezes.'
    rnode('answer:' + e1).text = 'Więcej zapytań ofertowych z rynku DACH.'
    const imp2 = path.join(dir, 'import2.json')
    fs.writeFileSync(imp2, JSON.stringify(core.collect(rb.list(), { ...ctxApp, batch_id: uuid(702) }).doc))
    const r2 = wp('import', state, imp2)
    check('E6 import 2: konflikt (zmiana po obu stronach) blokuje zapis bez decyzji', !r2.ok && r2.error === 'decision_required', JSON.stringify(r2))
    const r3 = wp('import', state, imp2, JSON.stringify({ ['a:' + e3]: 'app' }))
    check('E7 decyzja „app”: Q3 zostaje z aplikacji; Q1 (kolejna edycja tej samej karteczki) → zmieniona, nie konflikt', r3.ok && r3.counts.changed === 1 && r3.counts.conflict === 1 && r3.answers[e3].text === 'Zarząd i CMO.'
      && r3.answers[e1].text === 'Więcej zapytań ofertowych z rynku DACH.' && r3.answer_rows === 5, JSON.stringify(r3))
    check('E8 karteczka spoza pluginu nietknięta przez cały round-trip', rb.nodes.get('7:1').text === 'Karteczka spoza pluginu' && !rb.nodes.get('7:1').meta)
    fs.writeFileSync(path.join(dir, 'roundtrip-evidence.json'), JSON.stringify({ note: 'FIXTURE — adapter boardu w pamięci, nie Figma', export1_batch: app1.batch_id, import1: r1, import2_resolved: r3 }, null, 2))
  } finally {
    wp('cleanup', state)
    if (!workDir) fs.rmSync(dir, { recursive: true, force: true })
  }
}

for (const r of results) console.log(`${r.status} ${r.name}${r.status !== 'PASS' && r.detail ? ' — ' + r.detail : ''}`)
const failed = results.filter((r) => r.status !== 'PASS').length
console.log(`RESULT ${results.length - failed}/${results.length} PASS`)
process.exit(failed ? 1 : 0)
