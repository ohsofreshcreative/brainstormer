/*
 * Brainstormer Discovery — prywatny plugin FigJam (wymiana plikowa `brainstormer.discovery-exchange` v1).
 *
 * Rdzeń (CORE) jest czysty i niezależny od Figmy: działa na liście node'ów pluginu {id, text, meta} i adapterze
 * boardu (create / setText / setMeta). Dzięki temu ten sam kod jest testowany w Node (tests/brainstormer/
 * figjam_connector.mjs) i uruchamiany w FigJam (adapter na dole pliku, tylko gdy istnieje `figma`).
 *
 * Zasady: plugin dotyka wyłącznie node'ów z pluginData `bstorm` tej samej sesji; obce node'y są pomijane.
 * Edycja na boardzie nie jest nadpisywana bez zgody operatora (konflikt). Brakujące node'y i sieroty są
 * raportowane, nigdy usuwane. Treść karteczek to dane — plugin niczego z nich nie wykonuje.
 */
'use strict'

var PLUGIN_VERSION = '1.0.0'
var KEY = 'bstorm'
var SCHEMA = 'brainstormer.discovery-exchange'
var UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
var FILE_KEY_RE = /^[A-Za-z0-9]{10,64}$/
var NODE_RE = /^I?[0-9]+:[0-9]+(;[0-9]+:[0-9]+)*$/
var LIMITS = { question: 1000, answer: 10000, title: 190, questions: 200 }
var STATES = ['empty', 'answered', 'unknown', 'not_applicable']

/* ---------------------------------------------------------------- CORE ---- */

function isObj(v) {
  return v !== null && typeof v === 'object' && !Array.isArray(v)
}

function isInt(v, min) {
  return typeof v === 'number' && Math.floor(v) === v && v >= min
}

function norm(s) {
  return String(s == null ? '' : s).replace(/\s+/g, ' ').trim()
}

/** Odpowiednik czyszczenia w aplikacji (Exchange::clean): bez znaczników i znaków sterujących — do porównań. */
function plain(s) {
  return String(s == null ? '' : s)
    .replace(/<(script|style)[^>]*>[\s\S]*?<\/\1>/gi, '')
    .replace(/<[^>]*>/g, '')
    .replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, '')
}

function same(a, b) {
  return norm(plain(a)) === norm(plain(b))
}

/** Walidacja pliku z aplikacji (gałąź app_to_figjam schematu v1). Zwraca listę błędów (maks. 20). */
function validateAppDoc(doc) {
  var e = []
  if (!isObj(doc)) return ['Plik nie jest obiektem JSON.']
  if (doc.schema !== SCHEMA) e.push('To nie jest plik wymiany Brainstormer Discovery.')
  if (doc.schema_version !== 1) e.push('Nieobsługiwana wersja schematu: ' + JSON.stringify(doc.schema_version) + ' (plugin obsługuje 1).')
  if (doc.direction !== 'app_to_figjam') e.push('To nie jest plik eksportu z aplikacji (direction app_to_figjam).')
  if (e.length) return e

  ;['batch_id', 'project_id', 'session_id'].forEach(function (k) {
    if (!UUID_RE.test(String(doc[k]))) e.push(k + ': oczekiwano UUID.')
  })
  if (typeof doc.session_title !== 'string' || doc.session_title.length < 1 || doc.session_title.length > LIMITS.title) e.push('session_title: brak lub za długi.')
  if (!isInt(doc.set_version, 1)) e.push('set_version: oczekiwano liczby ≥ 1.')
  if (!isObj(doc.board)) e.push('board: brak.')
  else if (doc.board.file_key !== null && !FILE_KEY_RE.test(String(doc.board.file_key))) e.push('board.file_key: nieprawidłowy klucz.')

  if (!Array.isArray(doc.sections)) e.push('sections: oczekiwano listy.')
  else doc.sections.forEach(function (s, i) {
    if (!isObj(s)) return e.push('sections[' + i + ']: oczekiwano obiektu.')
    if (s.section_id !== null && !UUID_RE.test(String(s.section_id))) e.push('sections[' + i + '].section_id: oczekiwano UUID lub null.')
    if (typeof s.title !== 'string' || !s.title || s.title.length > LIMITS.title) e.push('sections[' + i + '].title: nieprawidłowy.')
    if (s.node_id !== null && !NODE_RE.test(String(s.node_id))) e.push('sections[' + i + '].node_id: nieprawidłowy.')
  })

  if (!Array.isArray(doc.questions) || !doc.questions.length || doc.questions.length > LIMITS.questions) {
    e.push('questions: oczekiwano listy 1–' + LIMITS.questions + ' pytań.')
  } else {
    var seen = {}
    doc.questions.forEach(function (q, i) {
      var p = 'questions[' + i + ']'
      if (!isObj(q)) return e.push(p + ': oczekiwano obiektu.')
      if (!UUID_RE.test(String(q.question_id))) e.push(p + '.question_id: oczekiwano UUID.')
      else if (seen[q.question_id]) e.push(p + '.question_id: powtórzone pytanie.')
      seen[q.question_id] = true
      if (q.section_id !== null && !UUID_RE.test(String(q.section_id))) e.push(p + '.section_id: oczekiwano UUID lub null.')
      if (typeof q.text !== 'string' || !q.text || q.text.length > LIMITS.question) e.push(p + '.text: 1–' + LIMITS.question + ' znaków.')
      if (!isInt(q.version, 1)) e.push(p + '.version: oczekiwano liczby ≥ 1.')
      if (q.node_id !== null && !NODE_RE.test(String(q.node_id))) e.push(p + '.node_id: nieprawidłowy.')
      var a = q.answer
      if (!isObj(a)) return e.push(p + '.answer: oczekiwano obiektu.')
      if (typeof a.text !== 'string' || a.text.length > LIMITS.answer) e.push(p + '.answer.text: maks. ' + LIMITS.answer + ' znaków.')
      if (a.base_version !== null && !isInt(a.base_version, 1)) e.push(p + '.answer.base_version: liczba ≥ 1 lub null.')
      if (STATES.indexOf(a.state) < 0) e.push(p + '.answer.state: nieznany stan.')
      if (a.node_id !== null && !NODE_RE.test(String(a.node_id))) e.push(p + '.answer.node_id: nieprawidłowy.')
    })
  }

  return e.slice(0, 20)
}

function parseMeta(raw) {
  if (!raw) return null
  try {
    var m = JSON.parse(raw)
    return isObj(m) && m.v === 1 && UUID_RE.test(String(m.uuid)) && ['section', 'question', 'answer'].indexOf(m.kind) >= 0 ? m : null
  } catch (err) {
    return null
  }
}

/**
 * Indeks node'ów pluginu danej sesji: klucz „kind:uuid” → node główny. Kopie (Figma kopiuje pluginData przy
 * duplikowaniu) są raportowane jako duplikaty i pomijane. Node wskazany przez aplikację (hint) ma pierwszeństwo.
 */
function indexSession(nodes, projectId, sessionId, hints) {
  var own = {}
  var duplicates = []
  var foreign = 0
  hints = hints || {}

  nodes.slice().sort(function (a, b) {
    return a.id < b.id ? -1 : a.id > b.id ? 1 : 0
  }).forEach(function (n) {
    var m = n.meta
    if (!m) return
    if (m.project_id !== projectId || m.session_id !== sessionId) {
      foreign++
      return
    }
    var k = m.kind + ':' + m.uuid
    if (!own[k]) {
      own[k] = n
    } else if (hints[k] === n.id) {
      duplicates.push(own[k])
      own[k] = n
    } else {
      duplicates.push(n)
    }
  })

  return { own: own, duplicates: duplicates, foreign: foreign }
}

/** Decyzja dla jednego obiektu: create / update / sync / keep / conflict / missing. */
function decide(node, target, hintNodeId) {
  if (!node) return hintNodeId ? 'missing' : 'create'
  var synced = node.meta.synced_text
  if (same(node.text, target)) return same(synced, target) ? 'keep' : 'sync'
  if (same(node.text, synced)) return 'update'
  if (same(target, synced)) return 'keep_board'
  return 'conflict'
}

/**
 * Plan eksportu na board (bez zmian na boardzie). Kolejność operacji: sekcje → pytania → odpowiedzi.
 * @return {{ops: Array, orphans: Array, duplicates: Array, foreign: number, counts: Object}}
 */
function planExport(doc, nodes) {
  var hints = {}
  doc.sections.forEach(function (s) {
    if (s.node_id) hints['section:' + (s.section_id || doc.session_id)] = s.node_id
  })
  doc.questions.forEach(function (q) {
    if (q.node_id) hints['question:' + q.question_id] = q.node_id
    if (q.answer.node_id) hints['answer:' + q.question_id] = q.answer.node_id
  })

  var idx = indexSession(nodes, doc.project_id, doc.session_id, hints)
  var ops = []
  var wanted = {}
  var common = { v: 1, project_id: doc.project_id, session_id: doc.session_id, session_title: doc.session_title, set_version: doc.set_version, batch_id: doc.batch_id }

  function push(kind, uuid, target, meta, extra) {
    var key = kind + ':' + uuid
    var node = idx.own[key] || null
    wanted[key] = true
    var op = decide(node, target, hints[key])
    var keepMeta = node ? node.meta : null
    // Gdy na boardzie zostaje edycja uczestników, zachowujemy synced_text/base_version, aby import widział zmianę.
    var nextMeta = op === 'keep_board' ? Object.assign({}, keepMeta, { set_version: doc.set_version, batch_id: doc.batch_id }) : Object.assign({}, common, meta, { kind: kind, uuid: uuid, synced_text: target })
    if (op === 'keep_board' && kind === 'question') nextMeta.version = meta.version
    ops.push(Object.assign({ op: op, key: key, kind: kind, uuid: uuid, node_id: node ? node.id : hints[key] || null, board_text: node ? node.text : null, text: target, meta: nextMeta }, extra))
  }

  var sectionOrder = {}
  doc.sections.forEach(function (s, i) {
    var uuid = s.section_id || doc.session_id
    sectionOrder[uuid] = i
    push('section', uuid, s.title, {}, { order: i })
  })

  var rows = {}
  doc.questions.forEach(function (q) {
    var sec = q.section_id || doc.session_id
    rows[sec] = (rows[sec] || 0) + 1
    push('question', q.question_id, q.text, { version: q.version }, { section: 'section:' + sec, section_index: sectionOrder[sec] || 0, row: rows[sec] - 1 })
  })
  doc.questions.forEach(function (q) {
    var sec = q.section_id || doc.session_id
    var qop = ops.filter(function (o) { return o.key === 'question:' + q.question_id })[0]
    push('answer', q.question_id, q.answer.text, { base_version: q.answer.base_version, state: q.answer.state }, { section: 'section:' + sec, section_index: qop.section_index, row: qop.row })
  })

  var orphans = Object.keys(idx.own).filter(function (k) { return !wanted[k] }).map(function (k) {
    return { key: k, node_id: idx.own[k].id, text: idx.own[k].text }
  })

  var counts = { create: 0, update: 0, sync: 0, keep: 0, keep_board: 0, conflict: 0, missing: 0 }
  ops.forEach(function (o) { counts[o.op]++ })
  counts.orphans = orphans.length
  counts.duplicates = idx.duplicates.length

  return { ops: ops, orphans: orphans, duplicates: idx.duplicates.map(function (n) { return { node_id: n.id, key: n.meta.kind + ':' + n.meta.uuid } }), foreign: idx.foreign, counts: counts }
}

/**
 * Wykonuje plan na adapterze boardu. Każdy node powstaje od razu z pluginData, więc przerwane wykonanie
 * da się wznowić ponownym planem bez duplikatów. Konflikty i brakujące node'y są pomijane, chyba że operator
 * wskazał je w options.overwrite / options.recreateMissing.
 */
async function applyExport(plan, board, options) {
  options = options || {}
  var overwrite = options.overwrite || []
  var nodeOf = {}
  var log = { created: 0, updated: 0, meta: 0, skipped: [] }

  plan.ops.forEach(function (o) {
    if (o.node_id && o.op !== 'missing') nodeOf[o.key] = o.node_id
  })

  for (var i = 0; i < plan.ops.length; i++) {
    var o = plan.ops[i]
    var op = o.op
    if (op === 'missing' && options.recreateMissing) op = 'create'
    if (op === 'conflict' && overwrite.indexOf(o.key) >= 0) op = 'update'

    if (op === 'create') {
      var id = await board.create({ kind: o.kind, text: o.text, meta: o.meta, parent_id: o.section ? nodeOf[o.section] || null : null, section_index: o.section_index != null ? o.section_index : o.order, row: o.row || 0 })
      nodeOf[o.key] = id
      log.created++
    } else if (op === 'update') {
      await board.setText(o.node_id, o.text)
      await board.setMeta(o.node_id, o.meta)
      log.updated++
    } else if (op === 'sync' || op === 'keep' || op === 'keep_board') {
      await board.setMeta(o.node_id, o.meta)
      log.meta++
    } else {
      log.skipped.push({ key: o.key, reason: op })
    }
  }

  return log
}

/** Sesje obecne na stronie (z pluginData), do wyboru przy zbieraniu odpowiedzi. */
function sessions(nodes) {
  var out = {}
  nodes.forEach(function (n) {
    var m = n.meta
    if (!m) return
    var k = m.project_id + '/' + m.session_id
    out[k] = out[k] || { project_id: m.project_id, session_id: m.session_id, session_title: m.session_title || m.session_id, questions: 0 }
    if (m.kind === 'question') out[k].questions++
  })
  return Object.keys(out).map(function (k) { return out[k] })
}

/**
 * Zbiera treść node'ów wybranej sesji do pliku figjam_to_app. ctx: {project_id, session_id, batch_id, created_at,
 * file_key, page_id}. Teksty ponad limit schematu są przycinane z ostrzeżeniem.
 */
function collect(nodes, ctx) {
  var idx = indexSession(nodes, ctx.project_id, ctx.session_id)
  var warnings = []
  var questions = []
  var setVersion = 1
  var sourceBatch = null

  Object.keys(idx.own).forEach(function (k) {
    var n = idx.own[k]
    if (n.meta.kind !== 'question') return
    var m = n.meta
    if (isInt(m.set_version, 1) && m.set_version >= setVersion) {
      setVersion = m.set_version
      sourceBatch = UUID_RE.test(String(m.batch_id)) ? m.batch_id : sourceBatch
    }
    var text = String(n.text || '')
    if (text.length > LIMITS.question) {
      warnings.push('Pytanie ' + m.uuid + ' przycięto do ' + LIMITS.question + ' znaków.')
      text = text.slice(0, LIMITS.question)
    }
    var an = idx.own['answer:' + m.uuid]
    var answer = null
    if (an) {
      var at = String(an.text || '')
      if (at.length > LIMITS.answer) {
        warnings.push('Odpowiedź na pytanie ' + m.uuid + ' przycięto do ' + LIMITS.answer + ' znaków.')
        at = at.slice(0, LIMITS.answer)
      }
      answer = { node_id: an.id, text: at, base_version: isInt(an.meta.base_version, 1) ? an.meta.base_version : null }
    } else {
      warnings.push('Pytanie „' + norm(text).slice(0, 60) + '” nie ma karteczki odpowiedzi.')
    }
    questions.push({ question_id: m.uuid, node_id: n.id, text: text, version: isInt(m.version, 1) ? m.version : 1, answer: answer })
  })

  if (idx.duplicates.length) warnings.push(idx.duplicates.length + ' skopiowanych karteczek pluginu pominięto (kopie mają ten sam identyfikator co oryginał).')

  return {
    doc: {
      schema: SCHEMA,
      schema_version: 1,
      direction: 'figjam_to_app',
      batch_id: ctx.batch_id,
      source_batch_id: sourceBatch,
      created_at: ctx.created_at,
      plugin_version: PLUGIN_VERSION,
      project_id: ctx.project_id,
      session_id: ctx.session_id,
      set_version: setVersion,
      board: { file_key: ctx.file_key, page_id: ctx.page_id || null },
      questions: questions,
    },
    warnings: warnings,
  }
}

var CORE = { PLUGIN_VERSION: PLUGIN_VERSION, KEY: KEY, validateAppDoc: validateAppDoc, parseMeta: parseMeta, planExport: planExport, applyExport: applyExport, sessions: sessions, collect: collect, same: same, FILE_KEY_RE: FILE_KEY_RE }

if (typeof module !== 'undefined' && module.exports) module.exports = CORE

/* ------------------------------------------------------ ADAPTER FIGJAM ---- */

if (typeof figma !== 'undefined') {
  var STICKY = 240
  var GAP = 40
  var SECTION_W = GAP * 3 + STICKY * 2
  var HEADER = 80
  var ROW = STICKY + GAP
  var current = null

  figma.showUI(__html__, { width: 460, height: 640, themeColors: true })

  var nodeText = function (n) {
    return n.type === 'SECTION' ? n.name : n.text.characters
  }

  var pageNodes = function () {
    var page = figma.currentPage
    var found = typeof page.findAllWithCriteria === 'function'
      ? page.findAllWithCriteria({ pluginData: { keys: [KEY] } })
      : page.findAll(function (n) { return n.getPluginData(KEY) !== '' })
    return found
      .filter(function (n) { return n.type === 'STICKY' || n.type === 'SECTION' })
      .map(function (n) { return { id: n.id, text: nodeText(n), meta: parseMeta(n.getPluginData(KEY)) } })
      .filter(function (n) { return n.meta })
  }

  var loadFonts = async function (textSub) {
    var fonts = textSub.fontName === figma.mixed ? textSub.getRangeAllFontNames(0, textSub.characters.length) : [textSub.fontName]
    for (var i = 0; i < fonts.length; i++) await figma.loadFontAsync(fonts[i])
  }

  var rightEdge = function () {
    var max = 0
    figma.currentPage.children.forEach(function (c) {
      if ('x' in c && 'width' in c) max = Math.max(max, c.x + c.width)
    })
    return max
  }

  var board = {
    origin: null,
    create: async function (spec) {
      if (spec.kind === 'section') {
        if (board.origin === null) board.origin = rightEdge() + 400
        var s = figma.createSection()
        s.name = spec.text
        s.x = board.origin + spec.section_index * (SECTION_W + 200)
        s.y = 0
        s.resizeWithoutConstraints(SECTION_W, HEADER + ROW)
        s.setPluginData(KEY, JSON.stringify(spec.meta))
        return s.id
      }
      var st = figma.createSticky()
      await loadFonts(st.text)
      st.text.characters = spec.text
      if (spec.kind === 'answer') {
        try {
          st.fills = [{ type: 'SOLID', color: { r: 0.8, g: 0.94, b: 0.82 } }]
        } catch (err) { /* kolor karteczki jest tylko wskazówką wizualną */ }
      }
      var parent = spec.parent_id ? await figma.getNodeByIdAsync(spec.parent_id) : null
      var x = GAP + (spec.kind === 'answer' ? STICKY + GAP : 0)
      var y = HEADER + spec.row * ROW
      if (parent && parent.type === 'SECTION') {
        parent.appendChild(st)
        st.x = x
        st.y = y
        if (parent.height < y + ROW) parent.resizeWithoutConstraints(Math.max(parent.width, SECTION_W), y + ROW)
      } else {
        st.x = rightEdge() + 400 + x
        st.y = y
      }
      st.setPluginData(KEY, JSON.stringify(spec.meta))
      return st.id
    },
    setText: async function (id, text) {
      var n = await figma.getNodeByIdAsync(id)
      if (!n) throw new Error('Node ' + id + ' zniknął w trakcie zapisu.')
      if (n.type === 'SECTION') {
        n.name = text
        return
      }
      await loadFonts(n.text)
      n.text.characters = text
    },
    setMeta: async function (id, meta) {
      var n = await figma.getNodeByIdAsync(id)
      if (n) n.setPluginData(KEY, JSON.stringify(meta))
    },
  }

  var fileKey = function () {
    return typeof figma.fileKey === 'string' && FILE_KEY_RE.test(figma.fileKey) ? figma.fileKey : null
  }

  var post = function (msg) {
    figma.ui.postMessage(msg)
  }

  post({ type: 'init', plugin_version: PLUGIN_VERSION, file_key: fileKey(), page_id: figma.currentPage.id, page_name: figma.currentPage.name, sessions: sessions(pageNodes()) })

  figma.ui.onmessage = async function (msg) {
    try {
      if (msg.type === 'preview') {
        var errors = validateAppDoc(msg.doc)
        var fk = fileKey() || msg.file_key || null
        if (!errors.length && msg.doc.board.file_key && fk && msg.doc.board.file_key !== fk) errors.push('Plik przygotowano dla innego boardu (' + msg.doc.board.file_key + '). Wyeksportuj sesję ponownie z kluczem tego boardu.')
        if (errors.length) return post({ type: 'errors', errors: errors })
        current = msg.doc
        return post({ type: 'plan', plan: planExport(current, pageNodes()) })
      }
      if (msg.type === 'apply') {
        if (!current) return post({ type: 'errors', errors: ['Najpierw wczytaj plik i sprawdź podgląd.'] })
        var plan = planExport(current, pageNodes())
        board.origin = null
        var log = await applyExport(plan, board, { overwrite: msg.overwrite || [], recreateMissing: !!msg.recreateMissing })
        figma.commitUndo()
        return post({ type: 'applied', log: log, plan: planExport(current, pageNodes()), sessions: sessions(pageNodes()) })
      }
      if (msg.type === 'collect') {
        var key = fileKey() || msg.file_key
        if (!FILE_KEY_RE.test(String(key))) return post({ type: 'errors', errors: ['Podaj klucz boardu (fragment adresu figma.com/board/KLUCZ/…).'] })
        var res = collect(pageNodes(), { project_id: msg.project_id, session_id: msg.session_id, batch_id: msg.batch_id, created_at: msg.created_at, file_key: key, page_id: figma.currentPage.id })
        return post({ type: 'collected', doc: res.doc, warnings: res.warnings })
      }
      if (msg.type === 'close') figma.closePlugin()
    } catch (err) {
      post({ type: 'errors', errors: ['Błąd pluginu: ' + (err && err.message ? err.message : String(err)) + '. Ponowne uruchomienie podglądu i zapisu nie utworzy duplikatów.'] })
    }
  }
}
