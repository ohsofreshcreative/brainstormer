// Parzystość PHP ↔ JS motywu (resources/js/bstorm-theme.js): wejście JSON {presets, presetDefault, cases:[{project, doc, page, luma}]},
// wyjście: [{resolved źródła, paint}] dla porównania z Theme.php. Użycie: node theme_parity.mjs <plik.json>
import fs from 'node:fs'
import { resolve, pageBackground, paint } from '../../resources/js/bstorm-theme.js'

const input = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'))
const out = input.cases.map((c) => {
  const eff = resolve(input.presets, input.presetDefault, c.project, c.doc)
  const [bg, source] = pageBackground(eff, c.page)
  return { source, brand: eff.brand, preset: eff.preset.id, paint: paint(bg, eff.preset, c.luma, (id) => `asset:${id}`) }
})
console.log(JSON.stringify(out))
