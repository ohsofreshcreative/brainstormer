// Przegląd PDF (test, nie aplikacja): rasteryzacja każdej strony do PNG i tekst stron przez pdf.js w headless Chromium.
// Użycie: node pdf_pages.mjs <katalog z node_modules (playwright-core, pdfjs-dist)> <chrome-headless-shell> <plik.pdf> <katalog wyjściowy> [skala]
// Wynik (stdout, JSON): { pages, sizes: [[w,h] pt], text: [..], png: [...] }
import { createRequire } from 'node:module'
import fs from 'node:fs'
import path from 'node:path'

export async function pdfPages(modDir, chrome, pdfPath, outDir, scale = 1) {
  const require = createRequire(modDir + '/')
  const { chromium } = require('playwright-core')
  const pdfjs = path.join(modDir, 'node_modules/pdfjs-dist/legacy/build')
  outDir = path.resolve(outDir)
  fs.mkdirSync(outDir, { recursive: true })
  const html = path.join(outDir, '_viewer.html')
  fs.writeFileSync(html, `<!doctype html><meta charset="utf-8"><body><script type="module">
    import * as pdfjs from 'file://${pdfjs}/pdf.mjs'
    pdfjs.GlobalWorkerOptions.workerSrc = 'file://${pdfjs}/pdf.worker.mjs'
    window.render = async (b64, scale) => {
      const bytes = Uint8Array.from(atob(b64), (c) => c.charCodeAt(0))
      const doc = await pdfjs.getDocument({ data: bytes, disableFontFace: false }).promise
      const out = { pages: doc.numPages, sizes: [], text: [], png: [] }
      for (let i = 1; i <= doc.numPages; i++) {
        const page = await doc.getPage(i)
        const vp = page.getViewport({ scale })
        out.sizes.push([Math.round(page.view[2] - page.view[0]), Math.round(page.view[3] - page.view[1])])
        const canvas = document.createElement('canvas')
        canvas.width = Math.round(vp.width); canvas.height = Math.round(vp.height)
        await page.render({ canvasContext: canvas.getContext('2d'), viewport: vp }).promise
        out.png.push(canvas.toDataURL('image/png'))
        out.text.push((await page.getTextContent()).items.map((t) => t.str + (t.hasEOL ? '\\n' : '')).join(''))
      }
      return out
    }
  </script>`)
  const browser = await chromium.launch({ executablePath: chrome, headless: true, args: ['--allow-file-access-from-files'] })
  const page = await browser.newPage()
  await page.goto('file://' + html)
  await page.waitForFunction(() => typeof window.render === 'function')
  const res = await page.evaluate(([b64, s]) => window.render(b64, s), [fs.readFileSync(pdfPath).toString('base64'), scale])
  await browser.close()
  fs.unlinkSync(html)
  res.files = res.png.map((d, i) => {
    const f = path.join(outDir, `page-${String(i + 1).padStart(2, '0')}.png`)
    fs.writeFileSync(f, Buffer.from(d.split(',')[1], 'base64'))
    return f
  })
  delete res.png
  return res
}

if (process.argv[1] && process.argv[1].endsWith('pdf_pages.mjs')) {
  const [modDir, chrome, pdf, out, scale] = process.argv.slice(2)
  console.log(JSON.stringify(await pdfPages(modDir, chrome, pdf, out, Number(scale || 1))))
}
