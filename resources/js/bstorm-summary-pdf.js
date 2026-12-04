// PDF podsumowania warsztatu generowany w przeglądarce: każda strona A4 → obraz (html2canvas) → strona PDF (jsPDF).
// Serwer nie uruchamia Chrome. Bez JS link otwiera wersję do druku („Zapisz jako PDF”).
document.addEventListener('click', async (event) => {
  const button = event.target.closest('[data-bs-summary-pdf]')

  if (!button || event.metaKey || event.ctrlKey || event.shiftKey) return
  event.preventDefault()
  if (button.getAttribute('aria-busy') === 'true') return

  const label = button.querySelector('[data-bs-summary-pdf-label]')
  const idle = label.textContent
  button.setAttribute('aria-busy', 'true')
  label.textContent = 'Przygotowuję PDF…'

  const frame = document.createElement('iframe')
  frame.setAttribute('aria-hidden', 'true')
  frame.tabIndex = -1
  frame.style.cssText = 'position:fixed;left:-10000px;top:0;width:794px;height:1123px;border:0'

  try {
    const url = new URL(button.href)
    url.searchParams.set('tryb', 'pdf')
    const response = await fetch(url, { credentials: 'same-origin' })
    if (!response.ok) throw new Error(`HTTP ${response.status}`)

    // srcdoc: dokument w tym samym originie, a X-Frame-Options strony go nie blokuje.
    frame.srcdoc = await response.text()
    document.body.append(frame)
    await new Promise((resolve) => frame.addEventListener('load', resolve, { once: true }))
    await frame.contentDocument.fonts.ready

    const [{ default: html2canvas }, { jsPDF }] = await Promise.all([import('html2canvas'), import('jspdf')])
    const pdf = new jsPDF({ unit: 'mm', format: 'a4', compress: true })
    const pages = [...frame.contentDocument.querySelectorAll('.bs-a4')]

    for (const [i, page] of pages.entries()) {
      label.textContent = `Przygotowuję PDF… ${i + 1}/${pages.length}`
      const canvas = await html2canvas(page, { scale: 2, backgroundColor: '#ffffff', logging: false })
      if (i > 0) pdf.addPage()
      pdf.addImage(canvas.toDataURL('image/jpeg', 0.9), 'JPEG', 0, 0, 210, 297)
    }

    pdf.save(button.dataset.bsSummaryPdf || 'podsumowanie.pdf')
    label.textContent = idle
  } catch (error) {
    console.error(error)
    label.textContent = 'Nie udało się — otwieram wersję do druku'
    window.open(button.href, '_blank', 'noopener')
    setTimeout(() => { label.textContent = idle }, 4000)
  } finally {
    frame.remove()
    button.removeAttribute('aria-busy')
  }
})
