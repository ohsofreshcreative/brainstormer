/*--- BRAINSTORMER — wspólny edytor plansz raportów UX i marketingowych (etap 11) ---*/
/*
 * Serwer jest źródłem prawdy: autosave wysyła cały dokument z lock_version; 409 = konflikt (porównanie i wybór
 * wersji per sekcja), nigdy cichy last-write-wins. Szkic w localStorage (klucz per użytkownik i dokument) chroni
 * pracę przy błędzie sieci, przeładowaniu i zmianie strony; jest czyszczony po zapisie i przy wylogowaniu.
 * Cały tekst użytkownika trafia do DOM przez textContent (bez innerHTML).
 */

import { resolve, pageBackground, paint, slotFor, SOURCE_LABELS } from './bstorm-theme.js'

const root = document.querySelector('[data-bs-editor]')
const boot = JSON.parse(document.getElementById('bs-editor-data').textContent)
const base = root.dataset.base
const nonce = root.dataset.nonce
const readonly = boot.readonly || !nonce
const aiState = root.dataset.ai
const draftKey = `bstorm:draft:${boot.user}:${boot.doc}`
const SAVE_DELAY = 1200
const UNDO_LIMIT = 100

const $ = (sel) => root.querySelector(sel)
const clone = (v) => JSON.parse(JSON.stringify(v))
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b)

let doc = clone(boot.content)
let server = clone(boot.content)
let lock = boot.lock
let revision = boot.revision
let warnings = boot.warnings || {}
let undo = []
let redo = []
let lastKey = ''
let lastAt = 0
let status = readonly ? 'readonly' : 'saved'
let statusDetail = ''
let saving = false
let pending = false
let timer = null
let retryDelay = 2000
let retryTimer = null
let preview = false
let zoom = 100
let tab = 'content'
let selPage = doc.cover.id
{ // deep link z raportu eksportu (?plansza=<id>&tab=background) — np. plansza z przepełnieniem
  const q = new URLSearchParams(window.location.search)
  const wanted = q.get('plansza')
  const all = [doc.cover, ...doc.sections.flatMap((s) => s.pages)]
  if (wanted && all.some((p) => p.id === wanted)) selPage = wanted
}
let selBlock = null
let overflow = {}
let ai = { run: null, state: '', error: '', proposals: [] }
let draftId = null
let draftJson = ''

/*--- POMOCNICZE ---*/
function uuid() {
  const b = crypto.getRandomValues(new Uint8Array(16))
  b[6] = (b[6] & 0x0f) | 0x40
  b[8] = (b[8] & 0x3f) | 0x80
  const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('')
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`
}

function el(tag, attrs = {}, ...children) {
  const node = document.createElement(tag)
  for (const [k, v] of Object.entries(attrs)) {
    if (v === null || v === undefined || v === false) continue
    if (k === 'class') node.className = v
    else if (k === 'text') node.textContent = v
    else if (k.startsWith('on')) node.addEventListener(k.slice(2), v)
    else if (k === 'dataset') Object.assign(node.dataset, v)
    else node.setAttribute(k, v === true ? '' : v)
  }
  for (const c of children.flat()) if (c !== null && c !== undefined && c !== false) node.append(c instanceof Node ? c : document.createTextNode(String(c)))
  return node
}

const BTN = 'inline-flex min-h-11 min-w-11 items-center justify-center gap-1 rounded-lg border border-bs-border-strong bg-bs-surface px-2 text-sm hover:bg-bs-workspace disabled:cursor-not-allowed disabled:opacity-50'
const BTN_SM = 'inline-flex min-h-9 min-w-9 items-center justify-center rounded-md border border-bs-border px-1.5 text-sm hover:bg-bs-workspace disabled:cursor-not-allowed disabled:opacity-40'
const button = (label, onclick, attrs = {}) => el('button', { type: 'button', class: attrs.small ? BTN_SM : BTN, onclick, disabled: attrs.disabled, 'aria-label': attrs.aria, title: attrs.aria, dataset: attrs.dataset }, label)
const label = (key) => boot.labels[key] || key
const enumLabel = (key, value) => (boot.enumLabels[key] || {})[value] || value
const pad = (n) => String(n).padStart(2, '0')

/** Wszystkie plansze w kolejności: okładka (00) + plansze sekcji; numeracja tylko widocznych. */
function pages() {
  const out = [{ page: doc.cover, section: null, si: -1, pi: 0, sectionNo: null }]
  let sn = 0
  doc.sections.forEach((section, si) => {
    if (!section.hidden) sn++
    section.pages.forEach((page, pi) => out.push({ page, section, si, pi, sectionNo: section.hidden ? null : sn }))
  })
  let n = 0
  out.forEach((p) => { p.hidden = !!(p.page.hidden || p.section?.hidden); p.no = p.hidden ? null : n++ })
  out.total = n
  return out
}

const findPage = (id) => pages().find((p) => p.page.id === id) || pages()[0]
const findBlock = (page, id) => page.blocks.find((b) => b.id === id) || null
const allowedFor = (section) => (section ? (boot.template.find((t) => t.key === section.key)?.blocks || Object.keys(boot.blockTypes)) : ['text', 'list', 'card', 'image'])
const knowledgeType = Object.fromEntries(boot.knowledge.map((k) => [k.token, k.type]))
const refLabel = (t) => {
  const r = boot.refLabels[t]
  if (r && typeof r === 'object') return r.title || t
  if (r) return r
  const k = boot.knowledge.find((x) => x.token === t)
  if (k) return k.label
  return t.startsWith('answer:') ? 'Odpowiedź Discovery' : t.startsWith('note:') ? 'Notatka projektu' : t.startsWith('chunk:') ? 'Fragment materiału' : t
}

/** Ocena podstaw jak na serwerze (Blocks::assess) — natychmiastowa informacja; serwer i tak przelicza przy zapisie. */
function assess(block) {
  const types = (block.refs || []).map((t) => knowledgeType[t] || 'hypothesis')
  if (!types.length) return ['none', 'none']
  const facts = types.filter((t) => t === 'fact').length
  if (facts === types.length) return ['evidence', facts >= 2 ? 'high' : 'medium']
  return facts ? ['mixed', 'medium'] : ['hypothesis', 'low']
}

/*--- ZMIANY, COFNIJ / PONÓW ---*/
function commit(key, fn, { structural = true } = {}) {
  if (readonly) return
  const now = Date.now()
  if (key !== lastKey || now - lastAt > 1500 || structural) {
    undo.push(JSON.stringify(doc))
    if (undo.length > UNDO_LIMIT) undo.shift()
    redo = []
  }
  lastKey = key
  lastAt = now
  fn(doc)
  persistDraft()
  scheduleSave()
  render(structural ? 'all' : 'live')
}

function step(from, to) {
  if (readonly || !from.length) return
  to.push(JSON.stringify(doc))
  doc = JSON.parse(from.pop())
  lastKey = ''
  if (!pages().some((p) => p.page.id === selPage)) selPage = doc.cover.id
  selBlock = null
  persistDraft()
  scheduleSave()
  render('all')
  announce(from === undo ? 'Cofnięto zmianę.' : 'Ponowiono zmianę.')
}

/*--- SZKIC LOKALNY (nie jest źródłem prawdy) ---*/
function persistDraft() {
  try {
    const json = JSON.stringify(doc)
    if (json !== draftJson || !draftId) { draftId = uuid(); draftJson = json } // ID = konkretna treść szkicu; serwer pamięta ID treści, którą zapisał
    localStorage.setItem(draftKey, JSON.stringify({ id: draftId, lock, base: server, content: doc, at: Date.now() }))
  } catch (e) {
    /* brak miejsca / tryb prywatny — autosave nadal działa */
  }
}

function clearDraft() {
  try { localStorage.removeItem(draftKey) } catch (e) { /* ignoruj */ }
}

function readDraft() {
  try { return JSON.parse(localStorage.getItem(draftKey) || 'null') } catch (e) { return null }
}

/*--- AUTOSAVE (debounce + optimistic lock) ---*/
function setStatus(next, detail = '') {
  status = next
  statusDetail = detail
  const node = $('[data-bs-ed-status]')
  const text = {
    readonly: 'Tylko odczyt — zmiany nie są zapisywane',
    saved: 'Zapisano',
    dirty: 'Niezapisane zmiany…',
    saving: 'Zapisywanie…',
    error: 'Błąd zapisu — zmiany zachowane w tej przeglądarce',
    conflict: 'Konflikt wersji — wybierz, co zachować',
  }[next]
  node.textContent = detail ? `${text}. ${detail}` : text
  node.dataset.state = next
  node.className = 'inline-flex min-h-9 items-center gap-2 rounded-full border px-3 ' + ({
    saved: 'border-bs-success text-bs-success', error: 'border-bs-danger bg-bs-danger-soft text-bs-danger', conflict: 'border-bs-warning bg-bs-warning-soft text-bs-warning',
  }[next] || 'border-bs-border')
  root.dataset.state = next
  $('[data-bs-ed-revision]').textContent = `r${revision} · wersja ${lock}`
}

function scheduleSave() {
  if (readonly || status === 'conflict') return
  setStatus('dirty')
  clearTimeout(timer)
  timer = setTimeout(save, SAVE_DELAY)
}

async function api(path, body = null, extra = {}) {
  const res = await fetch(`${base}/edytor/${path}`, {
    method: body ? 'POST' : 'GET',
    credentials: 'same-origin',
    headers: body ? { 'Content-Type': 'application/json', 'X-Bstorm-Nonce': nonce } : {},
    body: body ? JSON.stringify(body) : undefined,
    ...extra,
  })
  let data = {}
  try { data = await res.json() } catch (e) { data = { message: 'Niepoprawna odpowiedź serwera.' } }
  return { status: res.status, data }
}

async function save() {
  clearTimeout(timer)
  clearTimeout(retryTimer)
  if (readonly || status === 'conflict') return false
  if (saving) { pending = true; return false }
  if (same(doc, server)) { clearDraft(); setStatus('saved'); return true }
  saving = true
  persistDraft()
  const sent = JSON.stringify(doc)
  setStatus('saving')
  try {
    const { status: code, data } = await api('zapis', { content: JSON.parse(sent), lock, draft: draftId })
    if (code === 200) {
      lock = data.lock
      revision = data.revision
      server = data.content
      warnings = data.warnings || {}
      retryDelay = 2000
      if (JSON.stringify(doc) === sent) {
        doc = clone(data.content) // postać po walidacji serwera (np. przeliczona podstawa)
        clearDraft()
        setStatus('saved')
      } else {
        persistDraft()
        setStatus('dirty')
        pending = true
      }
      render('live')
      return true
    }
    if (code === 409 && data.server) {
      persistDraft()
      openConflict(data.server, data.message)
      return false
    }
    persistDraft()
    setStatus('error', data.message || `HTTP ${code}`)
    if (code >= 500) retry()
    return false
  } catch (e) {
    persistDraft()
    setStatus('error', `Brak połączenia — ponowię za ${Math.round(retryDelay / 1000)} s`)
    retry()
    return false
  } finally {
    saving = false
    if (pending) { pending = false; if (status === 'dirty') timer = setTimeout(save, 300) }
  }
}

function retry() {
  clearTimeout(retryTimer)
  retryTimer = setTimeout(save, retryDelay)
  retryDelay = Math.min(retryDelay * 2, 30000)
}

/*--- KONFLIKT: scalanie trójstronne per sekcja (baza = ostatnia zapisana wersja tej sesji) ---*/
function units(content) {
  const out = { title: content.title, cover: content.cover }
  content.sections.forEach((s) => { out[`s:${s.key}`] = s })
  return out
}

function merge(baseContent, mine, theirs) {
  const b = units(baseContent)
  const m = units(mine)
  const t = units(theirs)
  const keys = [...new Set([...Object.keys(t), ...Object.keys(m)])]
  const result = {}
  const conflicts = []
  const auto = []
  for (const k of keys) {
    const [bs, ms, ts] = [b[k], m[k], t[k]].map((v) => (v === undefined ? undefined : JSON.stringify(v)))
    if (ms === ts) result[k] = t[k] ?? m[k]
    else if (ms === bs) { if (t[k] !== undefined) result[k] = t[k]; auto.push([k, 'server']) }
    else if (ts === bs) { if (m[k] !== undefined) result[k] = m[k]; auto.push([k, 'mine']) }
    else conflicts.push(k)
  }
  const orderMine = mine.sections.map((s) => s.key)
  const orderBase = baseContent.sections.map((s) => s.key)
  const orderTheirs = theirs.sections.map((s) => s.key)
  const order = same(orderTheirs, orderBase) ? orderMine : orderTheirs
  const all = [...new Set([...order, ...orderTheirs, ...orderMine])]
  return { result, conflicts, auto, all, mine: m, theirs: t }
}

function unitLabel(k, m, t) {
  if (k === 'title') return 'Tytuł dokumentu'
  if (k === 'cover') return 'Okładka'
  return `Sekcja: ${(t[k] || m[k])?.title || k.slice(2)}`
}

function unitText(v) {
  if (v === undefined) return '(usunięta)'
  if (typeof v === 'string') return v
  const blocks = (v.pages || [v]).flatMap((p) => (p.blocks || []).map((b) => `• ${b.title || boot.blockTypes[b.type]}: ${(b.text || (b.items || []).join('; ') || '').slice(0, 120)}`))
  return [`${v.title || ''}${v.hidden ? ' (ukryta)' : ''}`, `${(v.pages || [v]).length} plansz(e)`, ...blocks].join('\n')
}

function openConflict(srv, message) {
  setStatus('conflict')
  const draft = readDraft()
  const baseContent = server
  const plan = merge(baseContent, doc, srv.content)
  const choice = Object.fromEntries(plan.conflicts.map((k) => [k, 'mine']))
  const host = $('[data-bs-ed-dialog]')
  host.replaceChildren()
  const apply = (useServerOnly) => {
    const res = {}
    const resolved = { ...plan.result }
    if (!useServerOnly) for (const k of plan.conflicts) { const v = (choice[k] === 'mine' ? plan.mine : plan.theirs)[k]; if (v !== undefined) resolved[k] = v }
    const content = useServerOnly ? clone(srv.content) : clone(srv.content)
    if (!useServerOnly) {
      content.title = resolved.title ?? content.title
      content.cover = resolved.cover ?? content.cover
      content.sections = plan.all.filter((key) => resolved[`s:${key}`] !== undefined).map((key) => resolved[`s:${key}`])
    }
    Object.assign(res, content)
    undo.push(JSON.stringify(doc))
    server = srv.content
    lock = srv.lock
    revision = srv.revision
    doc = res
    host.replaceChildren()
    if (!pages().some((p) => p.page.id === selPage)) selPage = doc.cover.id
    selBlock = null
    setStatus('dirty')
    render('all')
    if (same(doc, server)) { clearDraft(); setStatus('saved') } else { persistDraft(); save() }
    $('[data-bs-ed-status]').focus?.()
    announce(useServerOnly ? 'Wczytano wersję z serwera.' : 'Scalono wersje — zapisuję wynik.')
  }
  const rows = plan.conflicts.map((k) => el('fieldset', { class: 'rounded-lg border border-bs-border p-3' },
    el('legend', { class: 'px-1 font-semibold', text: unitLabel(k, plan.mine, plan.theirs) }),
    el('div', { class: 'grid gap-3 md:grid-cols-2' },
      ...['mine', 'server'].map((side) => el('label', { class: 'flex min-w-0 flex-col gap-1 rounded-lg border border-bs-border p-2' },
        el('span', { class: 'inline-flex items-center gap-2 font-medium' },
          el('input', { type: 'radio', name: `bs-cf-${k}`, value: side, checked: side === 'mine', onchange: () => { choice[k] = side } }),
          side === 'mine' ? 'Moja wersja (niezapisana)' : `Wersja z serwera (r${srv.revision}, ${srv.author || 'inna sesja'})`),
        el('pre', { class: 'max-h-40 overflow-auto whitespace-pre-wrap break-words text-xs', text: unitText((side === 'mine' ? plan.mine : plan.theirs)[k]) })))),
  ))
  const autoList = plan.auto.length ? el('ul', { class: 'list-disc pl-5 text-sm' }, plan.auto.map(([k, side]) => el('li', { text: `${unitLabel(k, plan.mine, plan.theirs)} — ${side === 'mine' ? 'Twoja zmiana' : 'zmiana z serwera'} (bez kolizji)` }))) : null
  const dialog = el('div', { role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'bs-cf-title', class: 'fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-bs-sidebar/60 p-4', 'data-bs-ed-conflict': '' },
    el('div', { class: 'my-8 w-full max-w-3xl rounded-xl bg-bs-surface p-5 shadow-xl' },
      el('h2', { id: 'bs-cf-title', class: 'text-lg font-bold', text: 'Konflikt wersji dokumentu' }),
      el('p', { class: 'mt-1 text-bs-muted', text: message || 'Dokument zmienił się w innej sesji.' }),
      el('p', { class: 'mt-2 text-sm', text: plan.conflicts.length ? `Te same elementy zmieniono w obu miejscach (${plan.conflicts.length}) — wybierz wersję dla każdego. Pozostałe zmiany zostaną połączone.` : 'Zmiany nie kolidują — można je połączyć.' }),
      autoList,
      el('div', { class: 'mt-3 flex flex-col gap-3' }, rows),
      el('div', { class: 'mt-4 flex flex-wrap gap-2' },
        el('button', { type: 'button', class: 'inline-flex min-h-11 items-center rounded-lg bg-bs-accent px-4 font-medium text-white hover:bg-bs-accent-hover', 'data-bs-cf-apply': '', onclick: () => apply(false) }, 'Połącz i zapisz'),
        el('button', { type: 'button', class: BTN, 'data-bs-cf-server': '', onclick: () => apply(true) }, 'Odrzuć moje zmiany (wczytaj wersję z serwera)'))))
  host.append(dialog)
  dialog.querySelector('input, button')?.focus()
  dialog.addEventListener('keydown', (e) => {
    if (e.key !== 'Tab') return
    const items = [...dialog.querySelectorAll('input, button')]
    if (e.shiftKey && document.activeElement === items[0]) { e.preventDefault(); items.at(-1).focus() }
    else if (!e.shiftKey && document.activeElement === items.at(-1)) { e.preventDefault(); items[0].focus() }
  })
  void draft
}

/*--- KOMUNIKATY ---*/
function announce(text) {
  const live = $('[data-bs-ed-live]') || root.appendChild(el('p', { class: 'sr-only', 'aria-live': 'polite', 'data-bs-ed-live': '' }))
  live.textContent = ''
  setTimeout(() => { live.textContent = text }, 30)
}

function notice(type, title, text, actions = []) {
  const box = el('div', { class: `flex min-w-0 flex-col gap-3 rounded-xl border p-4 ${type === 'stale' ? 'border-bs-warning bg-bs-warning-soft' : type === 'error' ? 'border-bs-danger bg-bs-danger-soft' : 'border-bs-info bg-bs-info-soft'}`, 'data-state': type },
    el('div', { class: 'min-w-0' }, el('p', { class: 'font-semibold', text: title }), el('div', { class: 'mt-1 break-words text-sm' }, text)),
    el('div', { class: 'flex flex-wrap gap-2' }, actions))
  $('[data-bs-ed-notices]').append(box)
  return box
}

/*--- RENDER ---*/
function render(scope = 'all') {
  if (scope === 'live' && tab === 'background') {
    liveBg()
    $('[data-bs-ed-undo]')?.toggleAttribute('disabled', !undo.length)
    $('[data-bs-ed-redo]')?.toggleAttribute('disabled', !redo.length)
    scheduleMeasure()
    return
  }
  renderThumbs()
  renderCanvas()
  if (scope === 'all') renderInspector()
  else refreshInspectorMeta()
  $('[data-bs-ed-undo]')?.toggleAttribute('disabled', !undo.length)
  $('[data-bs-ed-redo]')?.toggleAttribute('disabled', !redo.length)
  $('[data-bs-ed-title]').textContent = doc.title
  scheduleMeasure()
}

function restoreFocus(key) {
  if (!key) return
  root.querySelector(`[data-focus="${CSS.escape(key)}"]`)?.focus()
}

/* Miniatury: sekcje z planszami (numer, tytuł, przepełnienie); DnD + alternatywa klawiaturowa (Alt+↑/↓, przyciski) */
function renderThumbs() {
  const host = $('[data-bs-ed-thumbs]')
  const focusKey = document.activeElement?.dataset?.focus
  const list = pages()
  const eff = previewEff()
  const scopeIds = new Set(docDraft ? scopeOf(docDraft.slot, docDraft.bg).changed.map((x) => x.page.id) : [])
  const thumb = (p) => {
    const current = p.page.id === selPage
    const item = el('li', { class: 'min-w-0', draggable: readonly || !p.section ? null : 'true', dataset: { page: p.page.id } },
      el('button', {
        type: 'button',
        class: `bs-ed-thumb flex w-full min-w-0 items-start gap-2 rounded-lg border p-2 text-left text-sm ${current ? 'border-bs-accent bg-bs-accent-soft' : 'border-bs-border bg-bs-surface hover:bg-bs-workspace'} ${p.hidden ? 'opacity-60' : ''}`,
        'aria-current': current ? 'page' : null,
        dataset: { focus: `thumb:${p.page.id}`, thumb: p.page.id },
        'aria-keyshortcuts': readonly ? null : 'Alt+ArrowUp Alt+ArrowDown',
        onclick: () => select(p.page.id),
        onkeydown: (e) => thumbKey(e, p),
      },
      el('span', { class: `bs-ed-mini ${docDraft && scopeIds.has(p.page.id) ? 'is-scope' : ''}`, 'aria-hidden': 'true', style: `${pagePaint(p.page, eff).style}; background: var(--s-bg); color: var(--s-fg)` }, p.page.blocks.slice(0, 4).map((b) => el('span', { text: boot.blockTypes[b.type] || b.type }))),
      el('span', { class: 'min-w-0 flex-1' },
        el('span', { class: 'block font-semibold text-bs-link', text: p.no === null ? 'ukryta' : pad(p.no) }),
        el('span', { class: 'block break-words', text: p.page.title || (p.section ? p.section.title : 'Okładka') }),
        overflow[p.page.id] ? el('span', { class: 'mt-1 block font-medium text-bs-danger', 'data-bs-overflow': '' }, '⚠ treść nie mieści się') : null,
        docDraft && scopeIds.has(p.page.id) ? el('span', { class: 'block font-medium text-bs-warning', 'data-bs-in-scope': '' }, 'zmieni się') : null,
        p.page.background ? el('span', { class: 'block text-bs-muted', 'data-bs-own-bg': '' }, 'własne tło') : null,
        p.page.hidden ? el('span', { class: 'block text-bs-muted', text: 'plansza ukryta' }) : null)))
    if (!readonly && p.section) {
      item.addEventListener('dragstart', (e) => { e.dataTransfer.setData('text/plain', p.page.id); e.dataTransfer.effectAllowed = 'move' })
      item.addEventListener('dragover', (e) => e.preventDefault())
      item.addEventListener('drop', (e) => { e.preventDefault(); movePageTo(e.dataTransfer.getData('text/plain'), p.page.id) })
    }
    return item
  }
  const sections = doc.sections.map((s, si) => el('li', { class: 'min-w-0', dataset: { section: s.key } },
    el('div', { class: 'flex min-w-0 items-center gap-1 pt-2' },
      el('span', { class: `min-w-0 flex-1 break-words text-xs font-semibold uppercase tracking-wide ${s.hidden ? 'text-bs-muted line-through' : 'text-bs-muted'}`, text: `${pad(si + 1)} ${s.title}` }),
      readonly ? null : button('↑', () => moveSection(si, -1), { small: true, aria: `Przesuń sekcję „${s.title}” wyżej`, disabled: si === 0, dataset: { focus: `sec-up:${s.key}` } }),
      readonly ? null : button('↓', () => moveSection(si, 1), { small: true, aria: `Przesuń sekcję „${s.title}” niżej`, disabled: si === doc.sections.length - 1, dataset: { focus: `sec-down:${s.key}` } })),
    el('ol', { class: 'mt-1 flex flex-col gap-1' }, list.filter((p) => p.si === si).map(thumb))))
  host.replaceChildren(
    el('h3', { class: 'mb-2 text-sm font-semibold', text: 'Sekcje i plansze' }),
    el('ol', { class: 'flex flex-col gap-1' }, thumb(list[0]), sections),
    readonly ? '' : el('div', { class: 'mt-3 flex flex-col gap-2' },
      button('+ Plansza w sekcji', () => addPage(), { disabled: !findPage(selPage).section, dataset: { focus: 'add-page' } }),
      button('+ Sekcja własna', () => addSection(), { dataset: { focus: 'add-section' } })))
  restoreFocus(focusKey)
}

function thumbKey(e, p) {
  const ids = pages().map((x) => x.page.id)
  const i = ids.indexOf(p.page.id)
  if (e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
    e.preventDefault()
    if (p.section) movePage(p.page.id, e.key === 'ArrowUp' ? -1 : 1)
    return
  }
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault()
    const next = ids[Math.max(0, Math.min(ids.length - 1, i + (e.key === 'ArrowDown' ? 1 : -1)))]
    root.querySelector(`[data-thumb="${next}"]`)?.focus()
  }
}

function select(pageId, blockId = null) {
  selPage = pageId
  selBlock = blockId
  ai = { run: null, state: '', error: '', proposals: [] }
  render('all')
}

/* Plansza 16:9: nagłówek z numerem/tytułem, siatka bloków (kolumny, rozmiar, pozycja, wyrównanie) */
/*--- MOTYW (dziedziczenie: szablon → projekt → dokument → plansza; ten sam algorytm co Theme.php) ---*/
const T = boot.theme
const effective = () => resolve(T.presets, T.presetDefault, T.project, doc.theme)
const bgUrl = (id) => `${T.assetBase}/${id}`
const pagePaint = (page, eff = effective()) => paint(pageBackground(eff, page)[0], eff.preset, T.luma, bgUrl)

function footNode(p, total, brand) {
  const left = [brand.name, brand.footer].filter((x) => x).join(' · ')
  const right = brand.numbering && p.page.type !== 'cover' ? (p.no === null ? '—' : `${p.no + 1} / ${total}`) : ''
  return el('div', { class: 'bs-slide-foot' }, left || right ? [el('span', { text: left }), el('span', { text: right })] : [])
}

function slide(p, { interactive = false, eff = effective(), total = pages().total } = {}) {
  const page = p.page
  const cols = { single: 1, two_col: 2, three_col: 3 }[page.layout] || 1
  const body = el('div', { class: 'bs-slide-body' },
    el('div', { class: 'bs-slide-head' },
      el('span', { class: 'bs-slide-no', text: p.sectionNo === null || p.sectionNo === undefined ? '—' : pad(p.sectionNo) }),
      page.type === 'cover' ? el('span', { class: 'bs-slide-kicker', text: T.typeLabel }) : null,
      el('span', { class: 'bs-slide-title', text: page.title || (p.section ? p.section.title : doc.title) })),
    el('div', { class: 'bs-slide-grid', style: `--cols:${cols}` }, page.blocks.map((b) => blockNode(b, p, interactive, cols))),
    footNode(p, total, eff.brand))
  return el('div', { class: `bs-slide ${page.type === 'cover' ? 'is-cover' : ''} ${page.type === 'section' ? 'is-section' : ''}`, dataset: { slide: page.id }, style: pagePaint(page, eff).style }, body)
}

function blockNode(b, p, interactive, cols) {
  const lay = b.layout || { span: 1, size: 'auto', align: 'start' }
  const selected = interactive && b.id === selBlock
  const proposal = boot.proposalTypes.includes(b.type) || b.basis !== 'evidence'
  const missing = warnings[b.id]
  const node = el('article', {
    class: `bs-b size-${lay.size} align-${lay.align} ${selected ? 'is-selected' : ''}`,
    style: `--span:${Math.min(lay.span, cols)}`,
    dataset: interactive ? { block: b.id, focus: `block:${b.id}` } : { block: b.id },
    tabindex: interactive ? '0' : null,
    'aria-label': interactive ? `${boot.blockTypes[b.type] || b.type}${b.title ? ': ' + b.title : ''} — Enter: edytuj, Alt+strzałki: przesuń` : null,
    onclick: interactive ? (e) => { e.stopPropagation(); selectBlock(b.id) } : null,
    onkeydown: interactive ? (e) => blockKey(e, b, p) : null,
  },
  el('p', { class: 'bs-b-meta' },
    el('span', { text: boot.blockTypes[b.type] || b.type }),
    el('span', { class: proposal ? 'is-proposal' : 'is-base', text: proposal ? 'Propozycja strategii (moduł)' : 'Baza wiedzy' }),
    el('span', { text: `${enumLabel('basisBlock', b.basis)} · pewność: ${enumLabel('confidence', b.confidence)}` }),
    missing ? el('span', { class: 'is-missing', text: `uzupełnij: ${missing.join(', ')}` }) : null),
  b.title ? el('h4', { class: 'bs-b-title', text: b.title }) : null,
  blockBody(b))
  return node
}

const lines = (arr) => el('ul', { class: 'bs-b-list' }, (arr || []).filter((x) => String(x).trim()).map((x) => el('li', { text: x })))
// Liczby po polsku jak SlideRenderer::money (przecinek; spacja nierozdzielająca od 10 000) — identycznie w PDF.
const money = (n) => {
  if (n === null || n === undefined || n === '') return 'brak'
  const v = Number(n)
  let [int, frac = ''] = Math.abs(v).toFixed(2).replace(/\.?0+$/, '').split('.')
  if (int.length > 4) int = int.replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0')
  return `${v < 0 ? '-' : ''}${int}${frac ? ',' + frac : ''}`
}

function blockBody(b) {
  switch (b.type) {
    case 'text': case 'card': return el('p', { class: 'bs-b-text', text: b.text || '' })
    case 'list': return lines(b.items)
    case 'flow': return el('ol', { class: 'bs-b-list is-steps' }, (b.steps || []).map((s) => el('li', { text: s })))
    case 'table': return el('table', { class: 'bs-b-table' },
      el('thead', {}, el('tr', {}, (b.columns || []).map((c) => el('th', { scope: 'col', text: c })))),
      el('tbody', {}, (b.rows || []).map((r) => el('tr', {}, r.map((c) => el('td', { text: c }))))))
    case 'persona': return el('div', {}, el('p', { class: 'bs-b-strong', text: `${b.persona?.name || ''}${b.persona?.role ? ' — ' + b.persona.role : ''}` }),
      el('p', { class: 'bs-b-note', text: b.persona?.basis === 'research' ? 'Persona z badań' : 'Proto-persona (hipoteza)' }),
      ['goals', 'needs', 'pains'].map((k) => (b.persona?.[k] || []).length ? el('div', {}, el('p', { class: 'bs-b-strong', text: label(k) }), lines(b.persona[k])) : null))
    case 'swot': return el('div', { class: 'bs-b-swot' }, ['strengths', 'weaknesses', 'opportunities', 'threats'].map((k) => el('div', {}, el('p', { class: 'bs-b-strong', text: label(k) }), lines(b.quadrants?.[k]))))
    case 'journey': return el('div', { class: 'bs-b-cols' }, (b.stages || []).map((s) => el('div', {}, el('p', { class: 'bs-b-strong', text: s.name }), lines(s.actions), s.emotion ? el('p', { class: 'bs-b-note', text: enumLabel('emotion', s.emotion) }) : null)))
    case 'ia': {
      const tree = (nodes) => el('ul', { class: 'bs-b-list' }, (nodes || []).map((n) => el('li', {}, n.label, n.children?.length ? tree(n.children) : null)))
      return tree(b.tree)
    }
    case 'recommendation': return el('div', {}, el('p', { class: 'bs-b-text', text: b.rationale || '' }), el('p', { class: 'bs-b-note', text: `Priorytet: ${enumLabel('priority', b.priority) || '—'} · Miernik: ${b.metric || '—'}` }))
    case 'kpi': return el('table', { class: 'bs-b-table' },
      el('thead', {}, el('tr', {}, ['Metryka', 'Okres', 'Baseline', 'Cel', 'Wynik'].map((c) => el('th', { scope: 'col', text: c })))),
      el('tbody', {}, (b.kpis || []).map((k) => el('tr', {}, el('td', { text: `${k.metric} (${k.unit})` }), el('td', { text: enumLabel('period', k.period) }),
        el('td', { text: k.baseline === null || k.baseline === undefined ? 'brak danych' : money(k.baseline) }), el('td', { text: money(k.target) }), el('td', { text: k.actual === null || k.actual === undefined ? '—' : money(k.actual) })))))
    case 'budget': return el('div', {}, el('p', { class: 'bs-b-note', text: `${b.currency || '—'} · ${enumLabel('period', b.period) || '—'} · prognoza, nie gwarancja wyniku` }),
      el('ul', { class: 'bs-b-list' }, (b.scenarios || []).map((s) => el('li', { text: `${s.name}: ${money(s.amount)} ${b.currency || ''}` }))))
    case 'funnel': return el('div', { class: 'bs-b-cols' }, ['tofu', 'mofu', 'bofu'].map((k) => el('div', {}, el('p', { class: 'bs-b-strong', text: label(k) }), el('p', { class: 'bs-b-text', text: b.funnel?.[k]?.goal || '' }), lines(b.funnel?.[k]?.channels))))
    case 'campaign': case 'channel': return el('dl', { class: 'bs-b-dl' }, ['objective', 'role', 'audience', 'timing', 'message', 'cadence'].filter((k) => b[k]).map((k) => el('div', {}, el('dt', { text: label(k) }), el('dd', { text: b[k] }))),
      (b.channels || b.content || []).length ? el('div', {}, el('dt', { text: label(b.channels ? 'channels' : 'content') }), el('dd', { text: (b.channels || b.content).join(', ') })) : null,
      (b.assumptions || []).length ? el('div', {}, el('dt', { text: 'Założenia' }), el('dd', { text: b.assumptions.join('; ') })) : null)
    case 'image': return b.asset_id ? el('img', { class: 'bs-b-img', src: `${base}/obraz/${b.asset_id}`, alt: b.alt || '', loading: 'lazy' }) : el('p', { class: 'bs-b-note', text: 'Wybierz obraz z materiałów projektu w inspektorze.' })
    default: return null
  }
}

function blockKey(e, b, p) {
  if (e.target !== e.currentTarget) return
  if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); selectBlock(b.id, true); return }
  if (readonly || !e.altKey) return
  if (e.key === 'ArrowUp' || e.key === 'ArrowLeft') { e.preventDefault(); moveBlock(b.id, -1) }
  if (e.key === 'ArrowDown' || e.key === 'ArrowRight') { e.preventDefault(); moveBlock(b.id, 1) }
}

function selectBlock(id, focusInspector = false) {
  selBlock = id
  tab = 'content'
  render('all')
  if (focusInspector) {
    openPanel('bs-ed-right')
    $('[data-bs-ed-inspector] input, [data-bs-ed-inspector] textarea, [data-bs-ed-inspector] select')?.focus()
  } else restoreFocus(`block:${id}`)
}

function renderCanvas() {
  const host = $('[data-bs-ed-canvas]')
  const focusKey = document.activeElement?.dataset?.focus
  if (preview) {
    host.replaceChildren(el('div', { class: 'flex flex-col gap-6', 'data-bs-ed-previewing': '' },
      el('p', { class: 'text-sm text-bs-muted', text: 'Podgląd raportu — plansze widoczne w PDF (ukryte pominięte). Esc lub „Podgląd” wraca do edycji.' }),
      pages().filter((p) => !p.hidden).map((p) => el('div', { class: 'bs-ed-zoom', style: `--zoom:${zoom}%` }, slide(p)))))
    return
  }
  const p = findPage(selPage)
  const toolbar = readonly ? null : blockToolbar(p)
  host.replaceChildren(
    el('div', { class: 'mb-2 flex flex-wrap items-center justify-between gap-2' },
      el('h3', { class: 'min-w-0 break-words font-semibold', 'data-bs-ed-page-heading': '' }, `Plansza ${p.no === null ? '(ukryta)' : pad(p.no)} · ${p.page.title || p.section?.title || 'Okładka'}`),
      overflow[p.page.id] ? el('div', { role: 'alert', class: 'flex flex-wrap items-center gap-2 text-sm font-medium text-bs-danger', 'data-bs-ed-overflow-alert': '' },
        el('span', { text: '⚠ Treść nie mieści się na planszy 16:9 — eksport PDF zostanie zablokowany. Skróć tekst, zmień układ albo podziel planszę.' }),
        !readonly && p.section ? button('Podziel planszę', () => splitPage(p.page.id), { dataset: { focus: 'split' } }) : null) : null),
    el('div', { class: 'bs-ed-zoom', style: `--zoom:${zoom}%`, onclick: () => { if (selBlock) { selBlock = null; render('all') } } }, slide(p, { interactive: true, eff: previewEff() })),
    toolbar)
  restoreFocus(focusKey)
}

function blockToolbar(p) {
  const b = selBlock ? findBlock(p.page, selBlock) : null
  const allowed = allowedFor(p.section)
  const typeSel = el('select', { class: 'min-h-11 rounded-lg border border-bs-border-strong bg-bs-surface px-2', 'aria-label': 'Typ nowego bloku', 'data-bs-ed-newtype': '' }, allowed.map((t) => el('option', { value: t, text: boot.blockTypes[t] || t })))
  const full = p.page.blocks.length >= 6
  return el('div', { class: 'mt-3 flex flex-wrap items-center gap-2', role: 'toolbar', 'aria-label': 'Bloki planszy' },
    typeSel, button('+ Dodaj blok', () => addBlock(typeSel.value), { disabled: full, dataset: { focus: 'add-block' } }),
    full ? el('span', { class: 'text-sm text-bs-muted', text: 'Limit 6 bloków na planszy.' }) : null,
    b ? el('span', { class: 'ml-auto flex flex-wrap gap-2' },
      button('↑ Wcześniej', () => moveBlock(b.id, -1), { aria: 'Przesuń blok wcześniej', dataset: { focus: 'blk-up' } }),
      button('↓ Później', () => moveBlock(b.id, 1), { aria: 'Przesuń blok później', dataset: { focus: 'blk-down' } }),
      button('← Poprzednia plansza', () => moveBlockPage(b.id, -1), { aria: 'Przenieś blok na poprzednią planszę', dataset: { focus: 'blk-prev' } }),
      button('Następna plansza →', () => moveBlockPage(b.id, 1), { aria: 'Przenieś blok na następną planszę', dataset: { focus: 'blk-next' } }),
      button('Duplikuj blok', () => duplicateBlock(b.id), { disabled: full, dataset: { focus: 'blk-dup' } }),
      button('Usuń blok', () => removeBlock(b.id), { dataset: { focus: 'blk-del' } })) : null)
}

/*--- INSPEKTOR: Treść / Układ / Tło / AI ---*/
/*--- TŁO: plansza (wyjątek), dokument (zmiana globalna z podglądem zakresu), stopka i numeracja ---*/
let docDraft = null // { slot, bg } — zmiana tła dokumentu przed zastosowaniem (podgląd zakresu)
let pageDraft = null // { id, bg } — tło planszy jeszcze niekompletne (np. obraz bez wybranego pliku); zapis dopiero po uzupełnieniu
const CONTRAST = { ok: 'dobry (≥ 4,5:1)', low: 'słaby — tylko duży tekst (3–4,5:1)', fail: 'niewystarczający (< 3:1)' }
const fmtRatio = (r) => `${String(r.toFixed(1)).replace('.', ',')}:1`
const defaultBg = (kind, from) => {
  const color = from?.color || '#ffffff'
  if (kind === 'gradient') return { kind, color, gradient: { angle: 135, stops: [{ color, at: 0 }, { color: '#7452e8', at: 100 }] }, text: from?.text || 'auto' }
  if (kind === 'image') return { kind, color, image: { asset: T.assets[0]?.id || '', fit: 'cover', x: 50, y: 50 }, overlay: { color: '#000000', opacity: 40 }, text: 'auto' }
  return { kind: 'color', color, text: from?.text || 'auto', ...(from?.overlay ? { overlay: from.overlay } : {}) }
}
const shapeOf = (bg) => `${bg.kind}:${bg.gradient?.stops.length || 0}:${bg.overlay ? 1 : 0}`
const validBg = (bg) => bg.kind !== 'image' || T.assets.some((a) => a.id === bg.image?.asset) || !!T.luma[bg.image?.asset]

function contrastNote(bg, eff = effective()) {
  const r = paint(bg, eff.preset, T.luma, bgUrl)
  return el('p', { class: `text-sm ${r.level === 'ok' ? 'text-bs-success' : 'font-medium text-bs-danger'}`, role: r.level === 'ok' ? null : 'alert', 'data-bs-contrast': r.level },
    `Kontrast tekstu (${r.text === 'light' ? 'jasny' : 'ciemny'}): ${fmtRatio(r.contrast)} — ${CONTRAST[r.level]}`)
}

function colorInput(id, value, onChange, labelText) {
  const node = el('input', { id, type: 'color', class: 'h-11 w-16 cursor-pointer rounded-lg border border-bs-border-strong bg-bs-surface p-1', disabled: readonly, dataset: { focus: id } })
  node.value = value
  node.addEventListener('input', () => onChange(node.value))
  return el('div', { class: 'flex items-center gap-2' }, el('label', { for: id, class: 'text-sm font-medium', text: labelText }), node, el('span', { class: 'font-mono text-xs text-bs-muted', text: value }))
}

function rangeInput(id, value, min, max, onChange, labelText, unit = '%') {
  const node = el('input', { id, type: 'range', min: String(min), max: String(max), step: '1', class: 'w-full accent-bs-accent', disabled: readonly, 'aria-valuetext': `${value}${unit}`, dataset: { focus: id } })
  const lab = el('label', { for: id, class: 'text-sm font-medium', text: `${labelText}: ${value}${unit}` })
  node.value = String(value)
  node.addEventListener('input', () => { lab.textContent = `${labelText}: ${node.value}${unit}`; node.setAttribute('aria-valuetext', `${node.value}${unit}`); onChange(Number(node.value)) })
  return el('div', { class: 'flex min-w-0 flex-col gap-1' }, lab, node)
}

function selectInput(id, value, options, onChange, labelText) {
  const node = el('select', { id, class: INPUT, disabled: readonly, dataset: { focus: id } }, Object.entries(options).map(([v, t]) => el('option', { value: v, text: t })))
  node.value = value
  node.addEventListener('change', () => onChange(node.value))
  return field(labelText, node)
}

/** Formularz tła (kontrolowane wartości: kolor, gradient 2–4 punkty, obraz z biblioteki, kadr, focal point, nakładka). */
function bgForm(bg, onChange, prefix) {
  // Zmiany na żywo (input) nie przebudowują formularza — kolejne pola muszą liczyć od ostatniej wartości, nie od renderu.
  let current = bg
  const set = (fn) => { const next = clone(current); fn(next); current = next; onChange(next) }
  const out = [selectInput(`${prefix}-kind`, bg.kind, T.kinds, (k) => onChange(defaultBg(k, bg)), 'Rodzaj tła')]
  if (bg.kind === 'color') out.push(colorInput(`${prefix}-color`, bg.color, (c) => set((n) => { n.color = c }), 'Kolor'))
  if (bg.kind === 'gradient') {
    out.push(rangeInput(`${prefix}-angle`, bg.gradient.angle, 0, 360, (v) => set((n) => { n.gradient.angle = v }), 'Kąt', '°'))
    bg.gradient.stops.forEach((stop, i) => out.push(el('fieldset', { class: 'flex min-w-0 flex-col gap-1 rounded-lg border border-bs-border p-2' },
      el('legend', { class: 'px-1 text-sm font-medium', text: `Punkt ${i + 1}` }),
      colorInput(`${prefix}-stop${i}`, stop.color, (c) => set((n) => { n.gradient.stops[i].color = c; n.color = n.gradient.stops[0].color }), 'Kolor'),
      rangeInput(`${prefix}-at${i}`, stop.at, 0, 100, (v) => set((n) => { n.gradient.stops[i].at = v }), 'Pozycja'),
      bg.gradient.stops.length > 2 && !readonly ? button('Usuń punkt', () => set((n) => { n.gradient.stops.splice(i, 1) }), { small: true }) : null)))
    if (bg.gradient.stops.length < 4 && !readonly) out.push(button('+ Punkt gradientu', () => set((n) => { n.gradient.stops.push({ color: '#ffffff', at: 100 }) })))
  }
  if (bg.kind === 'image') {
    const opts = Object.fromEntries([['', '— wybierz obraz —'], ...T.assets.map((a) => [a.id, `${a.label} (${a.width}×${a.height})`])])
    if (bg.image.asset && !opts[bg.image.asset]) opts[bg.image.asset] = 'Obraz użyty wcześniej (zarchiwizowany)'
    out.push(selectInput(`${prefix}-asset`, bg.image.asset, opts, (v) => set((n) => { n.image.asset = v }), 'Obraz z biblioteki teł'))
    if (!readonly) out.push(uploadControl(prefix, (asset) => set((n) => { n.image.asset = asset.id })))
    out.push(selectInput(`${prefix}-fit`, bg.image.fit, T.fits, (v) => set((n) => { n.image.fit = v }), 'Dopasowanie'),
      rangeInput(`${prefix}-x`, bg.image.x, 0, 100, (v) => set((n) => { n.image.x = v }), 'Punkt ostrości — poziomo'),
      rangeInput(`${prefix}-y`, bg.image.y, 0, 100, (v) => set((n) => { n.image.y = v }), 'Punkt ostrości — pionowo'),
      colorInput(`${prefix}-color`, bg.color, (c) => set((n) => { n.color = c }), 'Kolor wypełnienia'))
  }
  out.push(colorInput(`${prefix}-ovc`, bg.overlay?.color || '#000000', (c) => set((n) => { n.overlay = { color: c, opacity: n.overlay?.opacity ?? 40 } }), 'Nakładka'),
    rangeInput(`${prefix}-ovo`, bg.overlay?.opacity ?? 0, 0, 90, (v) => set((n) => { if (v > 0) n.overlay = { color: n.overlay?.color || '#000000', opacity: v }; else delete n.overlay }), 'Krycie nakładki'),
    selectInput(`${prefix}-text`, bg.text, T.texts, (v) => set((n) => { n.text = v }), 'Kolor tekstu'))
  return out
}

function uploadControl(prefix, onDone) {
  const id = `${prefix}-upload`
  const file = el('input', { id, type: 'file', accept: 'image/png,image/jpeg,image/webp', class: 'block w-full text-sm', dataset: { focus: id } })
  const msg = el('p', { class: 'text-xs text-bs-muted', role: 'status', 'aria-live': 'polite', text: 'PNG, JPEG lub WebP do 10 MB. Plik trafia do prywatnej biblioteki projektu.' })
  file.addEventListener('change', async () => {
    if (!file.files[0]) return
    const body = new FormData()
    body.append('file', file.files[0])
    msg.textContent = 'Przesyłanie…'
    try {
      const res = await fetch(T.assetBase, { method: 'POST', credentials: 'same-origin', headers: { 'X-Bstorm-Nonce': nonce, Accept: 'application/json' }, body })
      const data = await res.json().catch(() => ({}))
      if (!res.ok) { msg.textContent = data.message || 'Nie udało się przesłać obrazu.'; return }
      if (!T.assets.some((a) => a.id === data.asset.id)) T.assets.unshift(data.asset)
      T.luma[data.asset.id] = data.luma
      onDone(data.asset)
      announce('Obraz dodany do biblioteki teł.')
    } catch { msg.textContent = 'Błąd sieci — obraz nie został przesłany.' }
  })
  return field('Prześlij nowy obraz', file, null)
}

/** Odświeżenie podglądu bez przebudowy inspektora (suwaki i kolory zachowują fokus). */
function liveBg() {
  renderThumbs()
  renderCanvas()
  const p = findPage(selPage)
  const eff = effective()
  const target = docDraft ? docDraft.bg : pageBackground(eff, p.page)[0]
  const host = docDraft ? $(`[data-bs-doc-slot="${docDraft.slot}"]`) : $('[data-bs-ed-inspector] [role=tabpanel]')
  host?.querySelector('[data-bs-contrast]')?.replaceWith(contrastNote(target, eff))
  if (docDraft) {
    const sc = scopeOf(docDraft.slot, docDraft.bg)
    const note = host?.querySelector('[data-bs-scope]')
    if (note) note.textContent = `Podgląd zakresu: zmieni się ${sc.changed.length} z ${sc.list.length} plansz (zaznaczone na liście). ${sc.exceptions.length ? `${sc.exceptions.length} plansz z własnym tłem pozostaje bez zmian (wyjątki).` : 'Brak wyjątków.'}`
  }
}

const previewEff = () => (docDraft ? resolve(T.presets, T.presetDefault, T.project, { ...(doc.theme || {}), [docDraft.slot]: docDraft.bg }) : effective())

function scopeOf(slot, bg) {
  const eff = effective()
  const next = resolve(T.presets, T.presetDefault, T.project, { ...(doc.theme || {}), [slot]: bg })
  const list = pages().filter((p) => slotFor(p.page) === slot)
  const exceptions = list.filter((p) => p.page.background)
  const changed = list.filter((p) => !p.page.background && JSON.stringify(eff[slot]) !== JSON.stringify(next[slot]))
  return { changed, exceptions, list }
}

function backgroundPanel(p) {
  const eff = effective()
  const slot = slotFor(p.page)
  const [saved, source] = pageBackground(eff, p.page)
  const bg = pageDraft?.id === p.page.id && source === 'page' ? pageDraft.bg : saved
  const out = [el('h3', { class: 'font-semibold', text: 'Tło tej planszy' }),
    el('p', { class: 'text-sm text-bs-muted', 'data-bs-bg-source': source },
      `${T.slots[slot]} · ${source === 'page' ? 'własne tło tej planszy (wyjątek od ustawień dokumentu)' : `dziedziczone z: ${SOURCE_LABELS[source]}`}`),
    contrastNote(bg, eff)]
  if (source === 'page') {
    out.push(...bgForm(bg, (next) => {
      if (validBg(next)) {
        pageDraft = null
        commit(`bg:${p.page.id}`, (d) => { findPageIn(d, p.page.id).background = next }, { structural: shapeOf(next) !== shapeOf(saved) })
      } else {
        pageDraft = { id: p.page.id, bg: next }
        const f = document.activeElement?.dataset?.focus
        render('all')
        restoreFocus(f)
      }
    }, 'bs-bg-page'))
    if (pageDraft?.id === p.page.id) out.push(el('p', { class: 'rounded-lg bg-bs-warning-soft p-2 text-sm', role: 'status', text: 'Wybierz lub prześlij obraz — do tego czasu plansza zachowuje poprzednie tło (nic nie zapisano).' }))
    if (!readonly) out.push(button('Przywróć dziedziczenie', () => { pageDraft = null; commit(`bg-reset:${p.page.id}`, (d) => { delete findPageIn(d, p.page.id).background }) }, { dataset: { focus: 'bg-reset' } }))
  } else if (!readonly) {
    out.push(button('Ustaw własne tło tej planszy', () => commit(`bg-own:${p.page.id}`, (d) => { findPageIn(d, p.page.id).background = clone(bg) }), { dataset: { focus: 'bg-own' } }))
  }
  out.push(el('hr', { class: 'border-bs-border' }), el('h3', { class: 'font-semibold', text: 'Cały dokument' }))
  const presetOpts = Object.fromEntries([['', `Z ustawień projektu (${T.presets[(T.project.preset) || T.presetDefault]?.label || ''})`], ...Object.values(T.presets).map((x) => [x.id, x.label])])
  out.push(selectInput('bs-bg-preset', doc.theme?.preset || '', presetOpts, (v) => commit('theme-preset', (d) => { d.theme = { ...(d.theme || {}) }; if (v) d.theme.preset = v; else delete d.theme.preset; if (!Object.keys(d.theme).length) delete d.theme }), 'Szablon wizualny'),
    el('p', { class: 'text-xs text-bs-muted', text: eff.preset.description }))
  for (const s of Object.keys(T.slots)) {
    const own = doc.theme?.[s]
    const draft = docDraft?.slot === s ? docDraft.bg : null
    const box = el('fieldset', { class: 'flex min-w-0 flex-col gap-2 rounded-lg border border-bs-border p-2', 'data-bs-doc-slot': s },
      el('legend', { class: 'px-1 text-sm font-semibold', text: T.slots[s] }),
      el('p', { class: 'text-xs text-bs-muted', text: own ? 'Ustawienie tego dokumentu' : `Dziedziczone z: ${SOURCE_LABELS[eff.source[s]]}` }))
    if (draft) {
      const sc = scopeOf(s, draft)
      box.append(...bgForm(draft, (next) => {
        const reshape = shapeOf(next) !== shapeOf(draft)
        docDraft = { slot: s, bg: next }
        if (reshape) { const f = document.activeElement?.dataset?.focus; render('all'); restoreFocus(f) } else liveBg()
      }, `bs-bg-doc-${s}`),
        contrastNote(draft, eff),
        el('p', { class: 'rounded-lg bg-bs-warning-soft p-2 text-sm', role: 'status', 'data-bs-scope': '' },
          `Podgląd zakresu: zmieni się ${sc.changed.length} z ${sc.list.length} plansz (zaznaczone na liście). ${sc.exceptions.length ? `${sc.exceptions.length} plansz z własnym tłem pozostaje bez zmian (wyjątki).` : 'Brak wyjątków.'}`),
        el('div', { class: 'flex flex-wrap gap-2' },
          button('Zastosuj do dokumentu', () => {
            const latest = docDraft?.slot === s ? docDraft.bg : draft // bieżący szkic (zmiany na żywo nie przebudowują panelu)
            if (!validBg(latest)) return announce('Wybierz obraz tła przed zastosowaniem.')
            commit(`theme:${s}`, (d) => { d.theme = { ...(d.theme || {}), [s]: latest } })
            docDraft = null
            render('all')
            announce('Zastosowano tło dokumentu.')
          }, { dataset: { focus: `bg-apply-${s}` } }),
          button('Anuluj', () => { docDraft = null; render('all') })))
    } else if (!readonly) {
      box.append(el('div', { class: 'flex flex-wrap gap-2' },
        button('Zmień dla dokumentu…', () => { docDraft = { slot: s, bg: clone(own || eff[s]) }; render('all'); restoreFocus(`bs-bg-doc-${s}-kind`) }, { dataset: { focus: `bg-edit-${s}` } }),
        own ? button('Przywróć ustawienia projektu', () => commit(`theme-reset:${s}`, (d) => { delete d.theme[s]; if (!Object.keys(d.theme).length) delete d.theme }), { dataset: { focus: `bg-docreset-${s}` } }) : null))
    }
    out.push(box)
  }
  out.push(el('hr', { class: 'border-bs-border' }), el('h3', { class: 'font-semibold', text: 'Stopka i numeracja' }),
    el('p', { class: 'text-xs text-bs-muted', text: `Dotyczy wszystkich ${pages().total} widocznych plansz dokumentu.` }))
  const brand = (key, value) => commit(`brand:${key}`, (d) => {
    d.theme = { ...(d.theme || {}), brand: { ...(d.theme?.brand || {}), [key]: value } }
  }, { structural: key === 'numbering' })
  out.push(field('Marka (nazwa w stopce)', input(['brand', 'name'], eff.brand.name, (v) => brand('name', v), { max: 60 })),
    field('Tekst stopki', input(['brand', 'footer'], eff.brand.footer, (v) => brand('footer', v), { max: 120 })))
  const num = el('input', { id: 'bs-f-brand-numbering', type: 'checkbox', class: 'h-5 w-5 accent-bs-accent', disabled: readonly, dataset: { focus: 'bs-f-brand-numbering' } })
  num.checked = !!eff.brand.numbering
  num.addEventListener('change', () => brand('numbering', num.checked))
  out.push(el('label', { class: 'flex items-center gap-2 text-sm', for: 'bs-f-brand-numbering' }, num, 'Numeracja plansz (n / razem)'))
  if (!readonly && doc.theme?.brand) out.push(button('Przywróć stopkę z ustawień projektu', () => commit('brand-reset', (d) => { delete d.theme.brand; if (!Object.keys(d.theme).length) delete d.theme })))
  return out
}

/** Podział przepełnionej planszy: ostatni blok na nową planszę albo — przy jednym bloku listy/tabeli — połowa pozycji jako „(cd.)”. */
function splitPage(id) {
  const s = sectionOf(doc, id)
  if (!s) return
  const newId = uuid()
  commit('split', (d) => {
    const sec = d.sections.find((x) => x.key === s.key)
    const i = sec.pages.findIndex((x) => x.id === id)
    const page = sec.pages[i]
    const next = { id: newId, type: 'content', title: page.title ? `${page.title.replace(/ \(cd\.\)$/, '')} (cd.)` : '', layout: page.layout, blocks: [] }
    if (page.blocks.length > 1) next.blocks = [page.blocks.pop()]
    else if (page.blocks.length === 1) {
      const b = page.blocks[0]
      const field = ['items', 'rows', 'steps', 'kpis', 'scenarios', 'stages'].find((f) => Array.isArray(b[f]) && b[f].length > 1)
      if (!field) return
      const half = Math.ceil(b[field].length / 2)
      next.blocks = [{ ...freshBlock(b), title: b.title ? `${b.title.replace(/ \(cd\.\)$/, '')} (cd.)` : '', [field]: b[field].slice(half) }]
      b[field] = b[field].slice(0, half)
    }
    if (next.blocks.length) sec.pages.splice(i + 1, 0, next)
  })
  announce('Plansza podzielona — treść kontynuowana na następnej planszy.')
}

function renderInspector() {
  const host = $('[data-bs-ed-inspector]')
  const focusKey = document.activeElement?.dataset?.focus
  const p = findPage(selPage)
  const b = selBlock ? findBlock(p.page, selBlock) : null
  const tabs = [['content', 'Treść'], ['layout', 'Układ'], ['background', 'Tło'], ['ai', 'AI']]
  const list = el('div', { role: 'tablist', 'aria-label': 'Inspektor', class: 'mb-3 grid grid-cols-4 gap-1' }, tabs.map(([k, t], i) => el('button', {
    type: 'button', role: 'tab', id: `bs-ed-tab-${k}`, 'aria-controls': `bs-ed-panel-${k}`, 'aria-selected': String(tab === k), tabindex: tab === k ? '0' : '-1',
    class: `min-h-11 rounded-lg px-1 text-sm font-medium ${tab === k ? 'bg-bs-accent text-white' : 'hover:bg-bs-workspace'}`, dataset: { focus: `tab:${k}` },
    onclick: () => { tab = k; renderInspector(); restoreFocus(`tab:${k}`) },
    onkeydown: (e) => {
      const map = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }
      if (!(e.key in map)) return
      e.preventDefault()
      tab = tabs[(map[e.key] + tabs.length) % tabs.length][0]
      renderInspector()
      restoreFocus(`tab:${tab}`)
    },
  }, t)))
  const panel = el('div', { role: 'tabpanel', id: `bs-ed-panel-${tab}`, 'aria-labelledby': `bs-ed-tab-${tab}`, class: 'flex min-w-0 flex-col gap-3' })
  if (tab === 'content') panel.append(...contentPanel(p, b))
  if (tab === 'layout') panel.append(...layoutPanel(p, b))
  if (tab === 'background') panel.append(...backgroundPanel(p))
  if (tab === 'ai') panel.append(...aiPanel(p))
  host.replaceChildren(list, panel)
  restoreFocus(focusKey)
}

function refreshInspectorMeta() {
  const p = findPage(selPage)
  const b = selBlock ? findBlock(p.page, selBlock) : null
  const meta = $('[data-bs-ed-blockmeta]')
  if (meta && b) meta.textContent = blockMetaText(b)
}

const blockMetaText = (b) => { const [basis, conf] = assess(b); return `Podstawa: ${enumLabel('basisBlock', basis)} · pewność: ${enumLabel('confidence', conf)}${warnings[b.id] ? ` · do uzupełnienia: ${warnings[b.id].join(', ')}` : ''}` }

const fieldId = (path) => `bs-f-${path.join('-')}`
const INPUT = 'min-h-11 w-full min-w-0 rounded-lg border border-bs-border-strong bg-bs-surface px-3 py-2 disabled:bg-bs-workspace'

function input(path, value, onChange, { multiline = false, max = 300, numeric = false, focus } = {}) {
  const attrs = { id: fieldId(path), class: INPUT, disabled: readonly, maxlength: numeric ? null : String(max), inputmode: numeric ? 'decimal' : null, dataset: { focus: focus || fieldId(path) } }
  const node = multiline ? el('textarea', { ...attrs, rows: '4' }) : el('input', { ...attrs, type: 'text' })
  node.value = value ?? ''
  node.addEventListener('input', () => onChange(node.value))
  return node
}

function field(text, control, hint = null) {
  return el('div', { class: 'flex min-w-0 flex-col gap-1' }, el('label', { for: control.id, class: 'text-sm font-medium', text }), control, hint ? el('p', { class: 'text-xs text-bs-muted', text: hint }) : null)
}

const parseNumber = (v) => { const s = String(v).replace(/[\s ]/g, '').replace(',', '.'); return s === '' || Number.isNaN(Number(s)) ? null : Number(s) }

/** Formularz z węzła schematu bloku (tekst, enum, liczba, listy, obiekty, listy obiektów). */
function schemaField(block, path, node, key) {
  const get = () => path.reduce((o, k) => (o ? o[k] : undefined), block)
  const set = (value, structural = false) => commit(`f:${block.id}:${path.join('.')}`, (d) => {
    const target = findBlock(findPageIn(d, selPage), block.id)
    let o = target
    path.slice(0, -1).forEach((k) => { o = o[k] })
    o[path.at(-1)] = value
    const [basis, conf] = assess(target)
    target.basis = basis
    target.confidence = conf
  }, { structural })
  const value = get()
  const type = node.type
  if (key === 'baseline_ref') {
    const sel = el('select', { id: fieldId(path), class: INPUT, disabled: readonly, dataset: { focus: fieldId(path) }, onchange: (e) => set(e.target.value, true) },
      el('option', { value: '', text: '— brak (baseline = brak danych) —' }), (block.refs || []).filter((t) => knowledgeType[t] === 'fact').map((t) => el('option', { value: t, text: refLabel(t), selected: t === value })))
    return field(label(key), sel, 'Tylko fakt z odwołań bloku (dodaj go w „Źródłach”).')
  }
  if (key === 'asset_id') {
    const sel = el('select', { id: fieldId(path), class: INPUT, disabled: readonly, dataset: { focus: fieldId(path) }, onchange: (e) => set(e.target.value, true) },
      el('option', { value: '', text: boot.images.length ? '— wybierz obraz —' : '— brak obrazów w materiałach —' }), boot.images.map((i) => el('option', { value: i.id, text: i.label, selected: i.id === value })))
    return field(label(key), sel, 'PNG, JPG lub WebP dodany w zakładce Materiały.')
  }
  if (node.enum) {
    const sel = el('select', { id: fieldId(path), class: INPUT, disabled: readonly, dataset: { focus: fieldId(path) }, onchange: (e) => set(e.target.value, true) },
      node.enum.map((v) => el('option', { value: v, text: v === '' ? '— wybierz —' : enumLabel(key, v), selected: v === value })))
    return field(label(key), sel)
  }
  if (type === 'string') return field(label(key), input(path, value, (v) => set(v), { multiline: (node.maxLength || 0) > 300 || key === 'message', max: node.maxLength || 300 }))
  if (Array.isArray(type) || type === 'number') {
    return field(label(key), input(path, value === null || value === undefined ? '' : String(value).replace('.', ','), (v) => set(parseNumber(v)), { numeric: true }), key === 'baseline' ? 'Puste = brak danych (nie zero).' : null)
  }
  if (type === 'array' && node.items.type === 'string') {
    return field(label(key), input(path, (value || []).join('\n'), (v) => set(v.split('\n').map((x) => x.trim()).filter(Boolean).slice(0, node.maxItems || 20)), { multiline: true, max: 20000 }))
  }
  if (type === 'array' && node.items.type === 'array') {
    return field(label(key), input(path, (value || []).map((r) => r.join(' | ')).join('\n'), (v) => set(v.split('\n').filter((x) => x.trim()).map((r) => r.split('|').map((c) => c.trim())).slice(0, node.maxItems || 20)), { multiline: true, max: 40000 }), 'Jeden wiersz w linii, komórki rozdzielone znakiem |.')
  }
  if (type === 'array' && node.items.type === 'object') {
    const items = value || []
    return el('fieldset', { class: 'min-w-0 rounded-lg border border-bs-border p-2' },
      el('legend', { class: 'px-1 text-sm font-semibold', text: label(key) }),
      items.map((item, i) => el('fieldset', { class: 'mb-2 min-w-0 rounded-lg border border-bs-border p-2' },
        el('legend', { class: 'px-1 text-xs font-semibold', text: `${label(key)} ${i + 1}` }),
        el('div', { class: 'flex flex-col gap-2' }, Object.entries(node.items.properties).map(([k, child]) => schemaField(block, [...path, i, k], child, k))),
        readonly ? null : el('div', { class: 'mt-2 flex flex-wrap gap-1' },
          button('↑', () => set(swap(items, i, i - 1), true), { small: true, aria: `Przesuń ${label(key)} ${i + 1} wyżej`, disabled: i === 0 }),
          button('↓', () => set(swap(items, i, i + 1), true), { small: true, aria: `Przesuń ${label(key)} ${i + 1} niżej`, disabled: i === items.length - 1 }),
          button('Usuń', () => set(items.filter((_, j) => j !== i), true), { small: true, aria: `Usuń ${label(key)} ${i + 1}` })))),
      readonly ? null : button(`+ ${label(key)}`, () => set([...items, starter(node.items)], true), { small: true, disabled: items.length >= (node.maxItems || 20) }))
  }
  if (type === 'object') {
    return el('fieldset', { class: 'min-w-0 rounded-lg border border-bs-border p-2' }, el('legend', { class: 'px-1 text-sm font-semibold', text: label(key) }),
      el('div', { class: 'flex flex-col gap-2' }, Object.entries(node.properties).map(([k, child]) => schemaField(block, [...path, k], child, k))))
  }
  return null
}

const swap = (arr, i, j) => { const a = clone(arr); [a[i], a[j]] = [a[j], a[i]]; return a }

function starter(node) {
  if (node.type === 'object') return Object.fromEntries(Object.entries(node.properties).filter(([k]) => (node.required || []).includes(k)).map(([k, c]) => [k, starter(c)]))
  if (node.enum) return node.enum.includes('') ? '' : node.enum[0]
  if (node.type === 'string') return ''
  if (node.type === 'array') return []
  if (node.type === 'boolean') return false
  return null
}

function contentPanel(p, b) {
  if (!b) {
    return [
      field('Tytuł planszy', input(['page-title'], p.page.title, (v) => commit(`pt:${p.page.id}`, (d) => { findPageIn(d, p.page.id).title = v.slice(0, 190) }, { structural: false }), { max: 190 })),
      p.section ? field('Tytuł sekcji', input(['section-title'], p.section.title, (v) => commit(`st:${p.section.key}`, (d) => { d.sections.find((s) => s.key === p.section.key).title = v.slice(0, 190) || p.section.title }, { structural: false }), { max: 190 })) : null,
      !p.section ? field('Tytuł dokumentu', input(['doc-title'], doc.title, (v) => commit('doc-title', (d) => { d.title = v.slice(0, 190) }, { structural: false }), { max: 190 })) : null,
      el('p', { class: 'text-sm text-bs-muted', text: p.page.blocks.length ? 'Wybierz blok na planszy (kliknięcie albo Tab + Enter), aby edytować jego treść.' : 'Plansza jest pusta — dodaj blok pod planszą albo użyj zakładki AI.' }),
    ].filter(Boolean)
  }
  const fields = boot.fields[b.type] || []
  const out = [el('p', { class: 'text-sm font-semibold', text: boot.blockTypes[b.type] || b.type }), el('p', { class: 'text-xs text-bs-muted', 'data-bs-ed-blockmeta': '', text: blockMetaText(b) })]
  fields.forEach((f) => out.push(schemaField(b, [f.key], f.node, f.key)))
  out.push(refsEditor(b))
  return out.filter(Boolean)
}

function refsEditor(b) {
  const free = boot.knowledge.filter((k) => !(b.refs || []).includes(k.token))
  const add = el('select', { id: `bs-ref-add-${b.id}`, class: INPUT, disabled: readonly || !free.length, dataset: { focus: 'ref-add' } }, el('option', { value: '', text: free.length ? '— wybierz wpis wiedzy —' : '— brak kolejnych wpisów w snapshocie —' }), free.map((k) => el('option', { value: k.token, text: `${k.label} (${k.type === 'fact' ? 'fakt' : k.type === 'gap' ? 'brak' : 'hipoteza'})` })))
  const setRefs = (refs) => commit(`refs:${b.id}`, (d) => {
    const t = findBlock(findPageIn(d, selPage), b.id)
    t.refs = refs
    const [basis, conf] = assess(t)
    t.basis = basis
    t.confidence = conf
  })
  return el('fieldset', { class: 'min-w-0 rounded-lg border border-bs-border p-2' },
    el('legend', { class: 'px-1 text-sm font-semibold', text: 'Źródła (wiedza ze snapshotu)' }),
    (b.refs || []).length ? el('ul', { class: 'flex flex-col gap-1 text-sm' }, b.refs.map((t) => el('li', { class: 'flex min-w-0 items-center gap-2' }, el('span', { class: 'min-w-0 flex-1 break-words', text: refLabel(t) }), readonly ? null : button('Usuń', () => setRefs(b.refs.filter((x) => x !== t)), { small: true, aria: `Usuń źródło ${refLabel(t)}` })))) : el('p', { class: 'text-sm text-bs-muted', text: 'Brak źródeł — blok jest założeniem bez źródła.' }),
    readonly ? null : el('div', { class: 'mt-2 flex flex-col gap-1' }, el('label', { for: add.id, class: 'text-sm', text: 'Dodaj źródło' }), add, button('Dodaj', () => add.value && setRefs([...(b.refs || []), add.value]), { small: true, disabled: !free.length })))
}

function layoutPanel(p, b) {
  const out = [el('p', { class: 'text-sm font-semibold', text: 'Plansza' })]
  const layout = el('select', { id: 'bs-ed-layout', class: INPUT, disabled: readonly, dataset: { focus: 'layout' }, onchange: (e) => commit(`pl:${p.page.id}`, (d) => { findPageIn(d, p.page.id).layout = e.target.value }) },
    [['single', 'Jedna kolumna'], ['two_col', 'Dwie kolumny'], ['three_col', 'Trzy kolumny']].map(([v, t]) => el('option', { value: v, text: t, selected: p.page.layout === v })))
  out.push(field('Układ kolumn', layout))
  if (p.section && !readonly) {
    const hidden = el('input', { type: 'checkbox', id: 'bs-ed-hide-page', checked: !!p.page.hidden, dataset: { focus: 'hide-page' }, onchange: (e) => commit(`ph:${p.page.id}`, (d) => { const pg = findPageIn(d, p.page.id); if (e.target.checked) pg.hidden = true; else delete pg.hidden }) })
    out.push(el('label', { for: 'bs-ed-hide-page', class: 'inline-flex min-h-11 items-center gap-2 text-sm' }, hidden, 'Ukryj planszę w raporcie'))
    out.push(el('div', { class: 'flex flex-wrap gap-2' },
      button('↑ Wyżej', () => movePage(p.page.id, -1), { dataset: { focus: 'pg-up' }, aria: 'Przesuń planszę wyżej' }),
      button('↓ Niżej', () => movePage(p.page.id, 1), { dataset: { focus: 'pg-down' }, aria: 'Przesuń planszę niżej' }),
      button('Duplikuj planszę', () => duplicatePage(p.page.id), { dataset: { focus: 'pg-dup' } }),
      button('Usuń planszę', () => removePage(p.page.id), { disabled: p.section.pages.length < 2, dataset: { focus: 'pg-del' } })))
    const s = p.section
    const custom = s.key.startsWith('custom_')
    const hideSec = el('input', { type: 'checkbox', id: 'bs-ed-hide-section', checked: !!s.hidden, dataset: { focus: 'hide-section' }, onchange: (e) => commit(`sh:${s.key}`, (d) => { d.sections.find((x) => x.key === s.key).hidden = e.target.checked }) })
    out.push(el('p', { class: 'mt-2 text-sm font-semibold', text: `Sekcja: ${s.title}` }),
      el('label', { for: 'bs-ed-hide-section', class: 'inline-flex min-h-11 items-center gap-2 text-sm' }, hideSec, 'Ukryj sekcję w raporcie'),
      el('div', { class: 'flex flex-wrap gap-2' },
        button('Duplikuj sekcję', () => duplicateSection(s.key), { dataset: { focus: 'sec-dup' } }),
        custom ? button('Usuń sekcję własną', () => removeSection(s.key), { dataset: { focus: 'sec-del' } }) : el('p', { class: 'text-xs text-bs-muted', text: 'Sekcji szablonu nie można usunąć — można ją ukryć.' })))
  }
  if (b) {
    const lay = b.layout || { span: 1, size: 'auto', align: 'start' }
    const cols = { single: 1, two_col: 2, three_col: 3 }[p.page.layout] || 1
    const setLay = (k, v) => commit(`bl:${b.id}:${k}`, (d) => { const t = findBlock(findPageIn(d, p.page.id), b.id); t.layout = { ...(t.layout || lay), [k]: v } })
    out.push(el('p', { class: 'mt-2 text-sm font-semibold', text: `Blok: ${boot.blockTypes[b.type]}` }),
      field('Szerokość (kolumny)', el('select', { id: 'bs-ed-span', class: INPUT, disabled: readonly, dataset: { focus: 'span' }, onchange: (e) => setLay('span', Number(e.target.value)) }, [1, 2, 3].map((n) => el('option', { value: n, text: `${n}${n > cols ? ' (więcej niż kolumn planszy)' : ''}`, selected: lay.span === n })))),
      field('Rozmiar', el('select', { id: 'bs-ed-size', class: INPUT, disabled: readonly, dataset: { focus: 'size' }, onchange: (e) => setLay('size', e.target.value) }, ['auto', 's', 'm', 'l'].map((v) => el('option', { value: v, text: enumLabel('size', v), selected: lay.size === v })))),
      field('Wyrównanie', el('select', { id: 'bs-ed-align', class: INPUT, disabled: readonly, dataset: { focus: 'align' }, onchange: (e) => setLay('align', e.target.value) }, ['start', 'center', 'end'].map((v) => el('option', { value: v, text: enumLabel('align', v), selected: lay.align === v })))),
      el('p', { class: 'text-xs text-bs-muted', text: 'Pozycja w siatce: przyciski „Wcześniej / Później” pod planszą albo Alt+strzałki na bloku.' }))
  }
  return out
}

/*--- OPERACJE NA STRUKTURZE (nowe ID przy duplikacji, pochodzenie w copied_from) ---*/
function findPageIn(d, id) {
  if (d.cover.id === id) return d.cover
  for (const s of d.sections) for (const p of s.pages) if (p.id === id) return p
  return null
}
const sectionOf = (d, id) => d.sections.find((s) => s.pages.some((p) => p.id === id))
const freshBlock = (b) => ({ ...clone(b), id: uuid(), copied_from: b.id })

function addBlock(type) {
  const id = uuid()
  commit('add-block', (d) => { findPageIn(d, selPage).blocks.push({ ...clone(boot.skeletons[type]), id }) })
  selectBlock(id, true)
}
function duplicateBlock(id) {
  let nid
  commit('dup-block', (d) => { const pg = findPageIn(d, selPage); const i = pg.blocks.findIndex((b) => b.id === id); const copy = freshBlock(pg.blocks[i]); nid = copy.id; pg.blocks.splice(i + 1, 0, copy) })
  selBlock = nid
  render('all')
  restoreFocus(`block:${nid}`)
}
function removeBlock(id) {
  commit('del-block', (d) => { const pg = findPageIn(d, selPage); pg.blocks = pg.blocks.filter((b) => b.id !== id) })
  selBlock = null
  render('all')
  announce('Usunięto blok (Cofnij przywraca).')
  restoreFocus('add-block')
}
function moveBlock(id, dir) {
  const pg = findPage(selPage).page
  const i = pg.blocks.findIndex((b) => b.id === id)
  if (i + dir < 0 || i + dir >= pg.blocks.length) return
  commit('move-block', (d) => { const x = findPageIn(d, selPage); x.blocks = swap(x.blocks, i, i + dir) })
  restoreFocus(`block:${id}`)
  announce(`Blok na pozycji ${i + dir + 1} z ${pg.blocks.length}.`)
}
function moveBlockPage(id, dir) {
  const list = pages().filter((p) => p.section)
  const i = list.findIndex((p) => p.page.id === selPage)
  const target = list[i + dir]
  if (!target) return announce('Brak planszy w tym kierunku.')
  if (target.page.blocks.length >= 6) return announce('Docelowa plansza ma już 6 bloków.')
  commit('block-page', (d) => { const from = findPageIn(d, selPage); const b = from.blocks.find((x) => x.id === id); from.blocks = from.blocks.filter((x) => x.id !== id); findPageIn(d, target.page.id).blocks.push(b) })
  selPage = target.page.id
  render('all')
  restoreFocus(`block:${id}`)
  announce(`Przeniesiono blok na planszę ${target.no === null ? '(ukrytą)' : pad(target.no)}.`)
}
function addPage() {
  const s = findPage(selPage).section
  if (!s) return
  const id = uuid()
  commit('add-page', (d) => { const sec = d.sections.find((x) => x.key === s.key); const i = sec.pages.findIndex((p) => p.id === selPage); sec.pages.splice(i + 1, 0, { id, type: 'content', title: sec.title, layout: 'single', blocks: [] }) })
  select(id)
  restoreFocus(`thumb:${id}`)
}
function duplicatePage(id) {
  const nid = uuid()
  commit('dup-page', (d) => { const sec = sectionOf(d, id); const i = sec.pages.findIndex((p) => p.id === id); const src = sec.pages[i]; sec.pages.splice(i + 1, 0, { ...clone(src), id: nid, copied_from: src.id, type: 'content', blocks: src.blocks.map(freshBlock) }) })
  select(nid)
  restoreFocus(`thumb:${nid}`)
  announce('Zduplikowano planszę (nowe identyfikatory).')
}
function removePage(id) {
  const s = sectionOf(doc, id)
  if (!s || s.pages.length < 2) return
  commit('del-page', (d) => { const sec = sectionOf(d, id); sec.pages = sec.pages.filter((p) => p.id !== id) })
  select(s.pages.find((p) => p.id !== id).id)
  announce('Usunięto planszę (Cofnij przywraca).')
}
function movePage(id, dir) {
  const all = pages().filter((p) => p.section)
  const i = all.findIndex((p) => p.page.id === id)
  const j = i + dir
  if (j < 0 || j >= all.length) return
  commit('move-page', (d) => {
    const from = sectionOf(d, id)
    const page = from.pages.find((p) => p.id === id)
    const target = all[j]
    if (target.section.key === from.key) { const a = from.pages.findIndex((p) => p.id === id); from.pages = swap(from.pages, a, a + dir); return }
    if (from.pages.length < 2) return
    from.pages = from.pages.filter((p) => p.id !== id)
    const to = d.sections.find((s) => s.key === target.section.key)
    dir < 0 ? to.pages.push(page) : to.pages.unshift(page)
  })
  restoreFocus(`thumb:${id}`)
  const now = pages().find((p) => p.page.id === id)
  announce(`Plansza teraz: ${now.no === null ? 'ukryta' : pad(now.no)} (${now.section.title}).`)
}
function movePageTo(id, beforeId) {
  if (!id || id === beforeId) return
  commit('dnd-page', (d) => {
    const from = sectionOf(d, id)
    const to = sectionOf(d, beforeId)
    if (!from || !to || (from !== to && from.pages.length < 2)) return
    const page = from.pages.find((p) => p.id === id)
    from.pages = from.pages.filter((p) => p.id !== id)
    to.pages.splice(to.pages.findIndex((p) => p.id === beforeId), 0, page)
  })
  restoreFocus(`thumb:${id}`)
}
function addSection() {
  const key = `custom_${uuid().replace(/-/g, '').slice(0, 8)}`
  const id = uuid()
  const at = Math.max(0, doc.sections.findIndex((s) => s.key === findPage(selPage).section?.key)) + 1
  commit('add-section', (d) => { d.sections.splice(at, 0, { key, title: 'Nowa sekcja', hidden: false, origin: 'custom', edited: true, snapshot: '', run: '', confidence: 'none', gaps: [], assumptions: [], pages: [{ id, type: 'section', title: 'Nowa sekcja', layout: 'single', blocks: [] }] }) })
  select(id)
  tab = 'content'
  renderInspector()
  restoreFocus('bs-f-section-title')
  announce('Dodano sekcję własną — nadaj jej tytuł.')
}
function duplicateSection(key) {
  const nkey = `custom_${uuid().replace(/-/g, '').slice(0, 8)}`
  let first
  commit('dup-section', (d) => {
    const i = d.sections.findIndex((s) => s.key === key)
    const src = d.sections[i]
    const copy = { ...clone(src), key: nkey, title: `${src.title} (kopia)`, origin: 'custom', copied_from: src.key, pages: src.pages.map((p) => ({ ...clone(p), id: uuid(), copied_from: p.id, blocks: p.blocks.map(freshBlock) })) }
    first = copy.pages[0].id
    d.sections.splice(i + 1, 0, copy)
  })
  select(first)
  announce('Zduplikowano sekcję jako sekcję własną (nowe identyfikatory).')
}
function removeSection(key) {
  commit('del-section', (d) => { d.sections = d.sections.filter((s) => s.key !== key) })
  select(doc.cover.id)
  announce('Usunięto sekcję własną (Cofnij przywraca).')
}
function moveSection(i, dir) {
  if (i + dir < 0 || i + dir >= doc.sections.length) return
  const key = doc.sections[i].key
  commit('move-section', (d) => { d.sections = swap(d.sections, i, i + dir) })
  restoreFocus(`sec-${dir < 0 ? 'up' : 'down'}:${key}`)
  announce(`Sekcja na pozycji ${i + dir + 1} z ${doc.sections.length}.`)
}

/*--- AI PLANSZY: zawsze propozycja z diffem; akceptacja po zapisie, z kontrolą wersji planszy ---*/
function aiPanel(p) {
  const out = []
  if (!p.section) return [el('p', { class: 'text-sm text-bs-muted', text: 'AI działa na planszach sekcji (nie na okładce).' })]
  if (aiState === 'unconfigured') out.push(el('p', { class: 'text-sm', text: 'AI nie jest skonfigurowane — akcje są niedostępne (nic nie jest wysyłane). Treść możesz edytować ręcznie.' }))
  else if (aiState === 'fixture') out.push(el('p', { class: 'text-sm text-bs-muted', text: 'Tryb FIXTURE: przykładowe propozycje bez połączenia z dostawcą AI.' }))
  out.push(el('p', { class: 'text-xs text-bs-muted', text: 'Wynik to propozycja do przejrzenia — nic nie zmienia się bez Twojej decyzji. Niezapisane zmiany są najpierw zapisywane.' }))
  out.push(el('div', { class: 'grid grid-cols-2 gap-2' }, Object.entries(boot.actions).map(([k, t]) => button(t, () => requestAi(p.page.id, k), { disabled: readonly || aiState === 'unconfigured' || ['queued', 'running', 'sending'].includes(ai.state), dataset: { focus: `ai:${k}`, aiAction: k } }))))
  if (ai.state) {
    out.push(el('p', { role: 'status', class: `text-sm ${ai.state === 'failed' || ai.state === 'error' ? 'text-bs-danger' : ''}`, 'data-bs-ai-status': ai.state, text: {
      sending: 'Wysyłanie zlecenia…', queued: 'W kolejce…', running: 'Generowanie…', succeeded: 'Propozycja gotowa.', failed: `Nie udało się: ${ai.error || 'błąd przebiegu'}`, error: ai.error, done: ai.error,
    }[ai.state] || ai.state }))
  }
  ai.proposals.forEach((prop) => {
    const diff = el('div', { class: 'max-h-72 overflow-auto rounded-lg border border-bs-border p-2 font-mono text-xs', 'aria-label': 'Różnice: bieżąca plansza → propozycja' },
      prop.diff.map((l) => el('div', { class: l.op === 'add' ? 'bg-bs-success-soft' : l.op === 'del' ? 'bg-bs-danger-soft line-through' : '' }, el('span', { 'aria-hidden': 'true', text: l.op === 'add' ? '+ ' : l.op === 'del' ? '− ' : '  ' }), el('span', { class: 'sr-only', text: l.op === 'add' ? 'dodane: ' : l.op === 'del' ? 'usunięte: ' : '' }), el('span', { class: 'whitespace-pre-wrap break-words', text: l.text }))))
    out.push(el('div', { class: 'flex flex-col gap-2 rounded-lg border border-bs-border p-2', 'data-bs-ai-proposal': prop.uuid },
      el('p', { class: 'text-sm font-semibold', text: `${boot.actions[prop.action] || prop.action} · ${prop.mode === 'live' ? 'LIVE' : 'FIXTURE'} · ${prop.status === 'pending' ? 'do decyzji' : prop.status}` }),
      prop.flags.includes('possible_injection') ? el('p', { class: 'text-sm text-bs-danger', text: '⚠ Odpowiedź zawierała podejrzane instrukcje — oflagowano, adresy URL usunięto. Sprawdź treść.' }) : null,
      prop.changed_since ? el('p', { class: 'text-sm text-bs-warning', text: 'Plansza zmieniła się od zlecenia — akceptacja nic nie nadpisze (konflikt). Zleć nową propozycję.' }) : null,
      prop.notes?.length ? lines(prop.notes) : null,
      diff,
      prop.status === 'pending' && !readonly ? el('div', { class: 'flex flex-wrap gap-2' },
        el('button', { type: 'button', class: 'inline-flex min-h-11 items-center rounded-lg bg-bs-accent px-3 text-sm font-medium text-white hover:bg-bs-accent-hover', 'data-bs-ai-accept': '', onclick: () => decide(prop, 'accept') }, 'Akceptuj'),
        button('Odrzuć', () => decide(prop, 'reject'), { dataset: { bsAiReject: '' } })) : null))
  })
  return out
}

async function flush() {
  if (status === 'conflict') return false
  if (same(doc, server)) return true
  return save()
}

async function requestAi(pageId, action) {
  ai = { run: null, state: 'sending', error: '', proposals: [] }
  renderInspector()
  if (!(await flush())) { ai.state = 'error'; ai.error = 'Najpierw zapisz zmiany (albo rozstrzygnij konflikt wersji).'; renderInspector(); return }
  try {
    const { status: code, data } = await api('ai', { page: pageId, action, token: uuid() })
    if (code !== 202) { ai.state = 'error'; ai.error = data.message || `HTTP ${code}`; renderInspector(); return }
    ai.run = data.run
    ai.state = data.status
    renderInspector()
    poll(pageId)
  } catch (e) {
    ai.state = 'error'
    ai.error = 'Brak połączenia — spróbuj ponownie.'
    renderInspector()
  }
}

async function poll(pageId, tries = 0) {
  if (!ai.run || selPage !== pageId) return
  try {
    const { data } = await api(`ai/${ai.run}`)
    ai.state = data.status
    ai.error = data.error || ''
    ai.proposals = data.proposals || []
    if (selPage === pageId && tab === 'ai') renderInspector()
    if (['queued', 'running'].includes(data.status) && tries < 120) setTimeout(() => poll(pageId, tries + 1), 1500)
  } catch (e) {
    if (tries < 120) setTimeout(() => poll(pageId, tries + 1), 3000)
  }
}

async function decide(prop, decision) {
  if (decision === 'accept' && !(await flush())) { ai.error = 'Najpierw zapisz zmiany (albo rozstrzygnij konflikt).'; ai.state = 'error'; renderInspector(); return }
  try {
    const { status: code, data } = await api('decyzja', { proposal: prop.uuid, decision, lock })
    if (decision === 'reject' && code === 200) {
      prop.status = 'rejected'
      ai.state = 'done'
      ai.error = 'Odrzucono propozycję — plansza bez zmian.'
    } else if (code === 200 && data.outcome === 'accepted') {
      undo.push(JSON.stringify(doc))
      redo = []
      server = data.content
      doc = clone(data.content)
      lock = data.lock
      revision = data.revision
      warnings = data.warnings || {}
      prop.status = 'accepted'
      ai.state = 'done'
      ai.error = 'Zastosowano propozycję — nowa rewizja dokumentu.'
      clearDraft()
      setStatus('saved')
      render('all')
    } else if (code === 409 && data.code === 'document_changed') {
      openConflict(data.server, data.message)
      return
    } else if (data.outcome === 'conflict') {
      prop.status = 'conflict'
      ai.state = 'done'
      ai.error = 'Plansza zmieniła się od zlecenia (ręczna poprawka) — nic nie nadpisano.'
    } else {
      ai.state = 'error'
      ai.error = data.message || (data.outcome === 'already' ? 'Decyzja była już zapisana.' : `HTTP ${code}`)
    }
  } catch (e) {
    ai.state = 'error'
    ai.error = 'Brak połączenia — decyzja nie została zapisana.'
  }
  tab = 'ai'
  renderInspector()
  restoreFocus('ai:expand')
}

/*--- PRZEPEŁNIENIE: pomiar wszystkich plansz w tej samej geometrii (niezależnie od szerokości ekranu) ---*/
let measureTimer = null
function scheduleMeasure() {
  clearTimeout(measureTimer)
  measureTimer = setTimeout(measure, 120)
}
function measure() {
  const host = $('[data-bs-ed-measure]')
  const next = {}
  host.replaceChildren(...pages().map((p) => slide(p)))
  host.querySelectorAll('[data-slide]').forEach((s) => {
    const body = s.querySelector('.bs-slide-body')
    next[s.dataset.slide] = body.scrollHeight > body.clientHeight + 1 || body.scrollWidth > body.clientWidth + 1
  })
  host.replaceChildren()
  if (!same(next, overflow)) { overflow = next; renderThumbs(); renderCanvas() }
}

/*--- PANELE (768: zwijane), PODGLĄD, ZOOM, SKRÓTY ---*/
function openPanel(id, open = true) {
  const panel = document.getElementById(id)
  const trigger = root.querySelector(`[data-bs-ed-toggle="${id}"]`)
  panel.dataset.open = String(open)
  trigger?.setAttribute('aria-expanded', String(open))
}

root.querySelectorAll('[data-bs-ed-toggle]').forEach((t) => t.addEventListener('click', () => openPanel(t.dataset.bsEdToggle, document.getElementById(t.dataset.bsEdToggle).dataset.open !== 'true')))
$('[data-bs-ed-undo]')?.addEventListener('click', () => step(undo, redo))
$('[data-bs-ed-redo]')?.addEventListener('click', () => step(redo, undo))
$('[data-bs-ed-save]')?.addEventListener('click', () => { if (status === 'error' || status === 'dirty') save(); else announce(status === 'saved' ? 'Wszystko zapisane.' : 'Trwa zapis.') })
$('[data-bs-ed-zoom]').addEventListener('change', (e) => { zoom = Number(e.target.value); renderCanvas() })
const previewBtn = $('[data-bs-ed-preview]')
const togglePreview = (on = !preview) => {
  preview = on
  previewBtn.setAttribute('aria-pressed', String(on))
  previewBtn.textContent = on ? 'Wróć do edycji' : 'Podgląd'
  root.classList.toggle('is-preview', on)
  renderCanvas()
}
previewBtn.addEventListener('click', () => togglePreview())

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && preview) { togglePreview(false); previewBtn.focus(); return }
  const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)
  if (typing || !(e.ctrlKey || e.metaKey)) return
  const k = e.key.toLowerCase()
  if (k === 'z' && !e.shiftKey) { e.preventDefault(); step(undo, redo) }
  if ((k === 'z' && e.shiftKey) || k === 'y') { e.preventDefault(); step(redo, undo) }
  if (k === 's') { e.preventDefault(); save() }
})

/* Zmiana strony / zamknięcie: szkic jest już w localStorage; próba zapisu w tle (keepalive) i ostrzeżenie przeglądarki. */
window.addEventListener('beforeunload', (e) => {
  if (readonly || same(doc, server)) return
  persistDraft()
  if (status !== 'conflict') {
    const body = JSON.stringify({ content: doc, lock, draft: draftId })
    if (body.length < 60000) {
      try { fetch(`${base}/edytor/zapis`, { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-Bstorm-Nonce': nonce }, body }) } catch (err) { /* szkic zostaje */ }
    }
  }
  e.preventDefault()
  e.returnValue = ''
})
/* Eksport PDF dotyczy zapisanej rewizji — przed przejściem zapisujemy bieżące zmiany (przy błędzie zostajemy w edytorze). */
$('[data-bs-ed-export]')?.addEventListener('click', async (e) => {
  if (readonly || same(doc, server)) return
  e.preventDefault()
  if (await save()) window.location.href = e.currentTarget?.href || `${base}/eksport`
})
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden' && !readonly && !same(doc, server)) { persistDraft(); save() } })
window.addEventListener('online', () => { if (status === 'error') save() })

/*--- START: odzyskanie szkicu (reload / restart / dwie sesje) i sugestie po zmianie wiedzy ---*/
function start() {
  let draft = readonly ? null : readDraft()
  if (readonly || (draft && (boot.savedDrafts || []).includes(draft.id))) { clearDraft(); draft = null } // szkic już zapisany na serwerze
  setStatus(readonly ? 'readonly' : 'saved')
  render('all')
  if (draft && !same(draft.content, boot.content)) {
    if (draft.lock === boot.lock) {
      doc = draft.content
      persistDraft()
      render('all')
      const box = notice('partial', 'Przywrócono niezapisane zmiany z tej przeglądarki', 'Zmiany z poprzedniej sesji edytora nie zdążyły się zapisać. Zapisuję je teraz.', [
        button('Odrzuć te zmiany', () => { doc = clone(server); clearDraft(); setStatus('saved'); render('all'); box.remove() }, { dataset: { bsDraftDiscard: '' } }),
      ])
      box.dataset.bsDraftRestored = ''
      save()
    } else if (draft.base) {
      server = draft.base
      doc = draft.content
      render('all')
      openConflict({ lock: boot.lock, revision: boot.revision, author: '', content: boot.content }, 'Masz niezapisane zmiany z wcześniejszej sesji, a w międzyczasie dokument zapisano gdzie indziej.')
    }
  }
  const sug = boot.suggestions
  if (sug.sections.length || sug.other.length) {
    const titles = sug.sections.map((s) => doc.sections.find((x) => x.key === s.key)?.title || s.key)
    notice('stale', 'Wiedza zmieniła się od wygenerowania treści', el('span', {},
      sug.sections.length ? `Sugerowany zakres przeglądu w tym raporcie: ${titles.join(', ')}. ` : '',
      sug.other.map((o) => `${o.label}: ${o.sections} sekcj(e) do przejrzenia. `).join(''),
      'Nic nie jest regenerowane automatycznie — zleć propozycję dla wybranej sekcji na stronie dokumentu albo użyj AI planszy.'),
    sug.sections.slice(0, 3).map((s, i) => el('a', { href: `${base}?sekcja=${encodeURIComponent(s.key)}#generuj`, class: 'inline-flex min-h-11 items-center rounded-lg border border-bs-border-strong bg-bs-surface px-3 text-sm' }, `Propozycja: ${titles[i]}`)))
  }
}

start()
