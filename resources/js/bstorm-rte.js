/*--- BRAINSTORMER — edytor WYSIWYG (Tiptap) dla textarea[data-bs-rte] ---*/
/*
 * Textarea zostaje w formularzu (ukryta) i dostaje HTML przy każdej zmianie — zapis działa zwykłym POST-em,
 * a serwer czyści HTML do listy dozwolonych znaczników. Bez JS textarea działa jak dotąd.
 * Skróty Markdown: „- ” lista, „1. ” lista numerowana, „### ” nagłówek, „---” linia, Ctrl/⌘+B pogrubienie.
 */
import { Editor } from '@tiptap/core'
import StarterKit from '@tiptap/starter-kit'

const TOOLS = [
  { label: 'Nagłówek', text: 'H', run: (c) => c.toggleHeading({ level: 3 }), active: ['heading', { level: 3 }] },
  { label: 'Pogrubienie', text: 'B', run: (c) => c.toggleBold(), active: ['bold'], style: 'font-weight:700' },
  { label: 'Kursywa', text: 'I', run: (c) => c.toggleItalic(), active: ['italic'], style: 'font-style:italic' },
  { label: 'Lista punktowana', text: '•', run: (c) => c.toggleBulletList(), active: ['bulletList'] },
  { label: 'Lista numerowana', text: '1.', run: (c) => c.toggleOrderedList(), active: ['orderedList'] },
  { label: 'Linia oddzielająca', text: '―', run: (c) => c.setHorizontalRule() },
  { label: 'Cofnij', text: '↶', run: (c) => c.undo() },
  { label: 'Ponów', text: '↷', run: (c) => c.redo() },
]

document.querySelectorAll('textarea[data-bs-rte]').forEach((textarea) => {
  const label = document.querySelector(`label[for="${textarea.id}"]`)
  const wrap = document.createElement('div')
  const toolbar = document.createElement('div')
  const area = document.createElement('div')

  wrap.className = 'bs-rte'
  toolbar.className = 'bs-rte-toolbar'
  toolbar.setAttribute('role', 'toolbar')
  toolbar.setAttribute('aria-label', `Formatowanie: ${label?.textContent.trim() || 'treść'}`)
  wrap.append(toolbar, area)
  textarea.after(wrap)
  textarea.hidden = true

  const editor = new Editor({
    element: area,
    extensions: [StarterKit.configure({ heading: { levels: [3] }, code: false, codeBlock: false, blockquote: false, link: false })],
    content: textarea.value,
    editorProps: {
      attributes: {
        class: 'bs-rte-content',
        role: 'textbox',
        'aria-multiline': 'true',
        'aria-label': label?.textContent.trim() || 'Treść',
        ...(textarea.getAttribute('aria-describedby') ? { 'aria-describedby': textarea.getAttribute('aria-describedby') } : {}),
      },
    },
    onUpdate: ({ editor }) => {
      textarea.value = editor.isEmpty ? '' : editor.getHTML()
    },
  })

  const buttons = TOOLS.map((tool) => {
    const button = document.createElement('button')
    button.type = 'button'
    button.className = 'bs-rte-button'
    button.textContent = tool.text
    button.title = tool.label
    button.setAttribute('aria-label', tool.label)
    if (tool.style) button.style.cssText = tool.style
    if (tool.active) button.setAttribute('aria-pressed', 'false')
    button.addEventListener('click', () => tool.run(editor.chain().focus()).run())
    toolbar.append(button)

    return [button, tool]
  })

  const refresh = () => buttons.forEach(([button, tool]) => {
    if (tool.active) button.setAttribute('aria-pressed', String(editor.isActive(...tool.active)))
  })

  editor.on('transaction', refresh)
  refresh()

  label?.addEventListener('click', (event) => {
    event.preventDefault()
    editor.commands.focus()
  })
})
