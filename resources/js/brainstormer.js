/*--- BRAINSTORMER — zachowania powłoki: drawer, tabs, odświeżanie postępu ---*/

const focusable = 'a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])'

/*--- DRAWER (sidebar mobilny i panele) ---*/
function initDrawers() {
  document.querySelectorAll('[data-bs-drawer-open]').forEach((trigger) => {
    const drawer = document.getElementById(trigger.getAttribute('aria-controls'))

    if (!drawer) return

    const close = () => {
      drawer.dataset.open = 'false'
      trigger.setAttribute('aria-expanded', 'false')
      document.removeEventListener('keydown', onKey)
      trigger.focus()
    }

    const onKey = (event) => {
      if (event.key === 'Escape') close()

      if (event.key === 'Tab') {
        const items = [...drawer.querySelectorAll(focusable)].filter((el) => el.offsetParent !== null)
        if (!items.length) return
        const first = items[0]
        const last = items[items.length - 1]

        if (event.shiftKey && document.activeElement === first) {
          event.preventDefault()
          last.focus()
        } else if (!event.shiftKey && document.activeElement === last) {
          event.preventDefault()
          first.focus()
        }
      }
    }

    trigger.addEventListener('click', () => {
      drawer.dataset.open = 'true'
      trigger.setAttribute('aria-expanded', 'true')
      document.addEventListener('keydown', onKey)
      drawer.querySelector(focusable)?.focus()
    })

    drawer.querySelectorAll('[data-bs-drawer-close]').forEach((button) => button.addEventListener('click', close))
  })
}

/*--- TABS (ARIA, strzałki/Home/End) ---*/
function initTabs() {
  document.querySelectorAll('[role="tablist"]').forEach((list) => {
    const tabs = [...list.querySelectorAll('[role="tab"]')]

    const select = (tab, focus = true) => {
      tabs.forEach((t) => {
        const selected = t === tab
        t.setAttribute('aria-selected', String(selected))
        t.tabIndex = selected ? 0 : -1
        document.getElementById(t.getAttribute('aria-controls'))?.toggleAttribute('hidden', !selected)
      })
      if (focus) tab.focus()
    }

    tabs.forEach((tab, index) => {
      tab.addEventListener('click', () => select(tab))
      tab.addEventListener('keydown', (event) => {
        const map = { ArrowRight: index + 1, ArrowLeft: index - 1, Home: 0, End: tabs.length - 1 }
        if (!(event.key in map)) return
        event.preventDefault()
        select(tabs[(map[event.key] + tabs.length) % tabs.length])
      })
    })
  })
}

/*--- ODŚWIEŻANIE POSTĘPU Z REST (loading / ok / error) ---*/
function initProgressRefresh() {
  const button = document.querySelector('[data-bs-progress-refresh]')
  const status = document.querySelector('[data-bs-progress-status]')
  const nonce = document.querySelector('meta[name="bstorm-rest-nonce"]')?.content

  if (!button || !status || !nonce) return

  button.addEventListener('click', async () => {
    button.disabled = true
    status.dataset.state = 'loading'
    status.textContent = 'Sprawdzam stan raportów…'

    try {
      const response = await fetch(button.dataset.endpoint, { headers: { 'X-WP-Nonce': nonce }, credentials: 'same-origin' })
      if (!response.ok) throw new Error(String(response.status))
      const data = await response.json()
      const stale = data.stages.filter((stage) => stage.stale).map((stage) => stage.id)

      status.dataset.state = stale.length ? 'stale' : 'ok'
      status.textContent = stale.length
        ? `Pliki raportów zmieniły się od importu: ${stale.join(', ')}. Poproś operatora o import.`
        : 'Stan aktualny — zgodny z ostatnim importem.'
    } catch (error) {
      status.dataset.state = 'error'
      status.textContent = 'Nie udało się pobrać stanu (błąd połączenia z API). Spróbuj ponownie.'
    } finally {
      button.disabled = false
    }
  })
}

/*--- SZKICE EDYTORA: czyszczone przy wylogowaniu i na ekranie logowania (cache nie jest źródłem prawdy) ---*/
function clearEditorDrafts() {
  try {
    Object.keys(localStorage).filter((k) => k.startsWith('bstorm:')).forEach((k) => localStorage.removeItem(k))
  } catch (error) {
    /* brak dostępu do localStorage */
  }
}

document.querySelectorAll('[data-bs-logout]').forEach((link) => link.addEventListener('click', clearEditorDrafts))
if (document.getElementById('bstorm-login')) clearEditorDrafts()

/*--- EKSPORT PDF: stan joba z bazy (etap i próba); po zmianie statusu strona przeładowuje się z wynikiem ---*/
function initExportPoll() {
  const list = document.querySelector('[data-bs-export-poll]')
  if (!list) return
  const tick = async () => {
    const active = [...list.querySelectorAll('[data-bs-export-status="queued"], [data-bs-export-status="running"]')]
    if (!active.length) return
    for (const card of active) {
      try {
        const response = await fetch(card.dataset.bsExportStateUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        if (!response.ok) continue
        const state = await response.json()
        if (state.status !== card.dataset.bsExportStatus) {
          window.location.reload()
          return
        }
        const stage = card.querySelector('[data-bs-export-stage]')
        if (stage) stage.textContent = `Etap ${state.step} z ${state.steps}: ${state.stage_label}${state.attempts > 1 ? ` · próba ${state.attempts} z ${state.max_attempts}` : ''}`
        const bar = card.querySelector('progress')
        if (bar) { bar.value = state.step; bar.setAttribute('aria-label', `Postęp eksportu: ${state.stage_label}`) }
      } catch (error) {
        /* chwilowy brak połączenia — kolejna próba za chwilę */
      }
    }
    setTimeout(tick, 2000)
  }
  setTimeout(tick, 1500)
}

// Ustawienia → Wygląd: natychmiastowy podgląd trybu i akcentu (zapis dopiero po wysłaniu formularza).
function initAppearancePreview() {
  document.querySelectorAll('[data-bs-preview]').forEach((input) => {
    input.addEventListener('change', () => {
      if (input.checked) document.documentElement.dataset[input.dataset.bsPreview] = input.value
    })
  })
}

// Menu rozwijane (<details data-bs-menu>): zamknięcie kliknięciem poza menu i klawiszem Escape.
function initMenus() {
  const menus = () => document.querySelectorAll('details[data-bs-menu][open]')
  document.addEventListener('click', (event) => {
    menus().forEach((menu) => { if (!menu.contains(event.target)) menu.open = false })
  })
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return
    menus().forEach((menu) => { menu.open = false; menu.querySelector('summary')?.focus() })
  })
}

// Ustawienia AI: adres API widoczny tylko dla dostawcy „Inny”.
function initAiProvider() {
  const select = document.querySelector('[data-bs-ai-provider]')
  const endpoint = document.querySelector('[data-bs-ai-endpoint]')
  if (!select || !endpoint) return
  select.addEventListener('change', () => endpoint.classList.toggle('hidden', select.value !== 'custom'))
}

// Przyciski długich akcji (np. odczyt strony klienta): po wysłaniu pokazują stan i blokują ponowne kliknięcie.
function initBusyButtons() {
  document.querySelectorAll('[data-bs-busy]').forEach((button) => {
    button.form?.addEventListener('submit', () => {
      button.textContent = button.dataset.bsBusy
      button.setAttribute('aria-disabled', 'true')
      button.classList.add('opacity-60', 'pointer-events-none')
    })
  })
}

// Discovery: odświeżanie strony w trakcie generowania pytań (bez odświeżania podczas edycji pola).
function initAutoRefresh() {
  const el = document.querySelector('[data-bs-autorefresh]')
  if (!el) return
  const seconds = Number(el.dataset.bsAutorefresh) || 5
  setInterval(() => {
    const active = document.activeElement
    if (active && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)) return
    window.location.reload()
  }, seconds * 1000)
}

// Discovery: pole pytania rośnie z treścią; „Zapisz” pojawia się po zmianie, Enter zapisuje (Shift+Enter = nowa linia).
function initQuestionEdit(root = document) {
  root.querySelectorAll('textarea[data-bs-autogrow]').forEach((area) => {
    const save = area.form?.querySelector('[data-bs-save]')
    const initial = area.value
    const grow = () => {
      area.style.height = 'auto'
      area.style.height = `${area.scrollHeight + 2}px`
    }
    grow()
    area.addEventListener('input', () => {
      grow()
      save?.classList.toggle('hidden', area.value === initial)
    })
    if (!area.form) return
    area.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' && !event.shiftKey) {
        event.preventDefault()
        if (area.value !== initial) area.form.requestSubmit()
      }
    })
  })
}

// Wspólna praca na warsztacie: polling co 3 s (obecność, czat), odświeżenie listy gdy ktoś coś zmieni,
// autozapis odpowiedzi klienta. Bez websocketów — działa na zwykłym hostingu.
function initLive() {
  const bar = document.querySelector('[data-bs-live]')
  if (!bar) return
  const root = document.querySelector('[data-bs-live-root]')
  const { bsLive: liveUrl, bsChat: chatUrl, bsAnswer: answerUrl, bsNonce: nonce } = bar.dataset
  let stamp = bar.dataset.bsStamp
  let lastMessage = 0
  let stale = false
  let me = 0
  const chat = document.getElementById('bs-chat')
  const list = chat.querySelector('[data-bs-messages]')
  const unread = document.querySelector('[data-bs-unread]')
  const fab = document.querySelector('[data-bs-chat-fab]')
  const input = chat.querySelector('textarea')
  let unreadCount = 0
  let initialized = false
  const post = (url, data) => fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-Bstorm-Nonce': nonce }, body: JSON.stringify(data) })
  const focusedField = () => document.activeElement?.dataset?.bsField || ''

  const el = (tag, cls, text) => {
    const n = document.createElement(tag)
    if (cls) n.className = cls
    if (text !== undefined) n.textContent = text
    return n
  }

  const renderPeople = (people) => {
    const box = bar.querySelector('[data-bs-people]')
    box.replaceChildren(...people.map((p) => el('span', 'rounded-full bg-bs-accent-soft px-2 py-0.5', p.id === me ? `${p.name} (Ty)` : p.name)))
    chat.querySelector('[data-bs-chat-people]').textContent = people.length > 1 ? `Online: ${people.map((p) => (p.id === me ? 'Ty' : p.name)).join(', ')}` : 'Widzą to tylko członkowie projektu'
    document.querySelectorAll('[data-bs-typing]').forEach((n) => n.remove())
    people.filter((p) => p.id !== me && p.field).forEach((p) => {
      const field = document.querySelector(`[data-bs-field="${p.field}"]`)
      if (!field) return
      const note = el('span', 'block px-3 text-xs text-bs-link', `${p.name} pisze…`)
      note.setAttribute('data-bs-typing', '')
      field.insertAdjacentElement('afterend', note)
    })
  }

  const addMessages = (messages) => {
    messages.forEach((m) => {
      lastMessage = Math.max(lastMessage, m.id)
      const mine = m.user === me
      const li = el('li', `flex flex-col gap-1 ${mine ? 'items-end' : 'items-start'}`)
      li.append(el('span', 'px-1 text-xs text-bs-muted', `${mine ? 'Ty' : m.name} · ${m.time}`))
      li.append(el('span', `max-w-[85%] whitespace-pre-line break-words px-4 py-2 ${mine ? 'rounded-2xl rounded-br-md bg-bs-accent text-white' : 'rounded-2xl rounded-bl-md border border-bs-border bg-bs-surface'}`, m.body))
      list.append(li)
      if (chat.hidden && m.user !== me && initialized) unreadCount++
    })
    if (messages.length) list.scrollTop = list.scrollHeight
    chat.querySelector('[data-bs-chat-empty]').hidden = list.children.length > 0
    unread.textContent = unreadCount > 9 ? '9+' : unreadCount
    unread.classList.toggle('hidden', unreadCount === 0)
  }

  // Odświeżenie listy także w trakcie pisania: pole, w którym ktoś pisze (i niezapisane pola), przenosimy
  // do nowego widoku bez zmian, więc nic nie znika spod palców, a wpisy innych osób pojawiają się obok.
  const refresh = async () => {
    stale = false
    const html = await (await fetch(location.href, { credentials: 'same-origin' })).text()
    const fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-bs-live-root]')
    if (!fresh) return
    const active = document.activeElement
    const keep = [...root.querySelectorAll('[data-bs-dirty]')]
    if (active?.dataset?.bsField && root.contains(active) && !keep.includes(active)) keep.push(active)
    const start = active?.selectionStart
    const end = active?.selectionEnd
    keep.forEach((node) => {
      const twin = fresh.querySelector(`[data-bs-field="${node.dataset.bsField}"]`)
      if (twin) twin.replaceWith(node)
    })
    root.replaceChildren(...fresh.childNodes)
    initQuestionEdit(root)
    document.dispatchEvent(new CustomEvent('bs:live-refreshed'))
    if (keep.includes(active)) { active.focus(); try { active.setSelectionRange(start, end) } catch (e) { /* pole bez zaznaczenia */ } }
  }

  let pollTimer
  const poll = async () => {
    clearTimeout(pollTimer)
    try {
      const res = await fetch(`${liveUrl}?po=${lastMessage}&pole=${encodeURIComponent(focusedField())}`, { credentials: 'same-origin' })
      if (res.ok) {
        const data = await res.json()
        me = data.me
        renderPeople(data.people)
        addMessages(data.messages)
        initialized = true
        if (data.stamp !== stamp || stale) { stamp = data.stamp; await refresh() }
      }
    } catch (e) { /* sieć chwilowo niedostępna — kolejna próba za chwilę */ }
    pollTimer = setTimeout(poll, document.hidden ? 10000 : 3000)
  }
  poll()

  document.querySelectorAll('[data-bs-chat-toggle]').forEach((b) => b.addEventListener('click', () => {
    chat.hidden = !chat.hidden
    fab.setAttribute('aria-expanded', String(!chat.hidden))
    if (!chat.hidden) { unreadCount = 0; addMessages([]); input.focus(); list.scrollTop = list.scrollHeight }
  }))

  input.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && !event.shiftKey) { event.preventDefault(); input.form.requestSubmit() }
  })
  input.addEventListener('input', () => { input.style.height = 'auto'; input.style.height = `${input.scrollHeight}px` })
  document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !chat.hidden) fab.click() })

  chat.querySelector('[data-bs-chat-form]').addEventListener('submit', async (event) => {
    event.preventDefault()
    const body = input.value.trim()
    if (!body) return
    input.value = ''
    input.style.height = ''
    const res = await post(chatUrl, { body })
    if (res.ok) poll()
    if (!res.ok) { input.value = body; alert((await res.json()).message || 'Nie wysłano wiadomości.') }
  })

  // Wspólne notatki warsztatu: dodawanie i usuwanie własnych (delegacja — panel jest podmieniany przy odświeżeniu).
  const notesUrl = bar.dataset.bsNotes
  const sendNote = async (data) => {
    const res = await post(notesUrl, data)
    if (!res.ok) { alert((await res.json().catch(() => ({}))).message || 'Nie zapisano notatki.'); return false }
    stamp = ''
    await poll()
    return true
  }
  root.addEventListener('submit', async (event) => {
    if (!event.target.matches('[data-bs-note-form]')) return
    event.preventDefault()
    const area = event.target.querySelector('textarea')
    const body = area.value.trim()
    if (!body) return
    area.value = ''
    area.removeAttribute('data-bs-dirty')
    area.blur()
    if (!(await sendNote({ body }))) area.value = body
    root.querySelector('[data-bs-notes-list]')?.lastElementChild?.scrollIntoView({ block: 'nearest' })
  })
  root.addEventListener('keydown', (event) => {
    if (event.target.matches('[data-bs-note-form] textarea') && event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault()
      event.target.form.requestSubmit()
    }
  })
  root.addEventListener('click', (event) => {
    const button = event.target.closest('[data-bs-note-delete]')
    if (button && confirm('Usunąć notatkę?')) sendNote({ delete: button.dataset.bsNoteDelete })
  })

  // Autozapis odpowiedzi: 800 ms po ostatnim znaku i przy wyjściu z pola. Konflikt → pokazujemy wersję drugiej osoby.
  const timers = new WeakMap()
  const saveAnswer = async (area) => {
    clearTimeout(timers.get(area))
    if (area.dataset.bsSaved === area.value) { area.removeAttribute('data-bs-dirty'); return }
    const status = area.parentElement.querySelector('[data-bs-answer-status]')
    status.textContent = 'Zapisuję…'
    const value = area.value
    const res = await post(answerUrl, { question: area.dataset.bsAnswerFor, text: value })
    const data = await res.json().catch(() => ({}))
    if (res.ok) {
      area.dataset.bsSaved = value
      if (area.value === value) area.removeAttribute('data-bs-dirty')
      status.textContent = 'Zapisano'
    } else {
      status.textContent = data.message || 'Nie zapisano — spróbuj ponownie.'
    }
  }
  root.addEventListener('input', (event) => {
    const area = event.target.closest('[data-bs-answer-for]')
    if (!area) return
    area.dataset.bsSaved ??= area.defaultValue
    area.setAttribute('data-bs-dirty', '')
    clearTimeout(timers.get(area))
    timers.set(area, setTimeout(() => saveAnswer(area), 800))
  })
  root.addEventListener('focusout', (event) => {
    const area = event.target.closest?.('[data-bs-answer-for]')
    if (area?.hasAttribute('data-bs-dirty')) saveAnswer(area)
  })
}

// Warsztat koncepcyjny: realizacje ‹ 1/3 › w panelu i widok „Powiększ” (iframe ze stroną) do pokazania klientowi.
// Stan (numer, otwarty widok) w zmiennych modułu — panel jest podmieniany przy odświeżaniu na żywo.
const cases = { index: 0, open: false }
function showCase() {
  const total = Number(document.querySelector('[data-bs-cases]')?.dataset.count || 0)
  if (!total) return
  cases.index = (cases.index + total) % total
  document.querySelectorAll('[data-bs-case-slide]').forEach((n) => { n.hidden = Number(n.dataset.bsCaseSlide) !== cases.index })
  document.querySelectorAll('[data-bs-case-go]').forEach((n) => n.setAttribute('aria-selected', String(Number(n.dataset.bsCaseGo) === cases.index)))
  const modal = document.querySelector('[data-bs-case-modal]')
  if (!modal) return
  modal.hidden = !cases.open
  document.documentElement.classList.toggle('overflow-hidden', cases.open)
  modal.querySelectorAll('[data-bs-case-full]').forEach((n) => {
    const active = Number(n.dataset.bsCaseFull) === cases.index
    n.hidden = !active
    const frame = n.querySelector('iframe[data-src]')
    if (active && cases.open && frame && !frame.src) frame.src = frame.dataset.src
  })
  fitFrames()
}
// Strona w podglądzie renderuje się jak na monitorze (1440 px) i jest pomniejszana do ramki.
function fitFrames() {
  document.querySelectorAll('[data-bs-case-full]:not([hidden]) [data-bs-frame-box]').forEach((box) => {
    const frame = box.querySelector('iframe')
    if (!frame || !box.clientWidth) return
    const scale = box.clientWidth / 1440
    frame.style.transform = `scale(${scale})`
    frame.style.height = `${box.clientHeight / scale}px`
  })
}
window.addEventListener('resize', fitFrames)
document.addEventListener('click', (event) => {
  const go = event.target.closest('[data-bs-case-go]')
  if (go) { cases.index = Number(go.dataset.bsCaseGo); showCase(); return }
  const open = event.target.closest('[data-bs-case-open]')
  if (open) { cases.index = Number(open.dataset.bsCaseOpen); cases.open = true; showCase(); document.querySelector('[data-bs-case-close]')?.focus(); return }
  if (event.target.closest('[data-bs-case-close]') || event.target.matches('[data-bs-case-modal]')) { cases.open = false; showCase() }
})
document.addEventListener('keydown', (event) => {
  if (!cases.open) return
  if (event.key === 'Escape') { cases.open = false; showCase() }
  if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') { cases.index += event.key === 'ArrowRight' ? 1 : -1; showCase() }
})
document.addEventListener('bs:live-refreshed', showCase)

initDrawers()
initTabs()
initAutoRefresh()
initQuestionEdit()
initLive()
initBusyButtons()
initAiProvider()
initMenus()
initAppearancePreview()
initExportPoll()
initProgressRefresh()

if (document.querySelector('[data-bs-editor]')) import('./bstorm-editor.js')
if (document.querySelector('[data-bs-summary-pdf]')) import('./bstorm-summary-pdf.js')
if (document.querySelector('textarea[data-bs-rte]')) import('./bstorm-rte.js')
