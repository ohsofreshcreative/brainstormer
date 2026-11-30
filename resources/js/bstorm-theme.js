// Motyw plansz — lustrzana implementacja App\Brainstormer\Strategy\Theme (resolve / pageBackground / paint).
// Ten sam wynik w edytorze (podgląd) i w PDF; zgodność sprawdza tests/brainstormer/theme_integration.php (+ theme_parity.mjs).
export const SLOTS = ['cover', 'content']
export const LIGHT = '#ffffff'
export const DARK = '#211d32'
export const AA = 4.5
export const MIN = 3.0

export function resolve(presets, presetDefault, project = {}, doc = {}) {
  project = project || {}
  doc = doc || {}
  const preset = presets[doc.preset ?? project.preset ?? ''] || presets[presetDefault]
  const source = { preset: doc.preset !== undefined ? 'document' : project.preset !== undefined ? 'project' : 'preset' }
  const out = { preset }
  for (const slot of SLOTS) {
    out[slot] = doc[slot] ?? project[slot] ?? preset[slot]
    source[slot] = doc[slot] !== undefined ? 'document' : project[slot] !== undefined ? 'project' : 'preset'
  }
  out.brand = {}
  for (const key of ['name', 'footer', 'numbering']) {
    out.brand[key] = doc.brand?.[key] ?? project.brand?.[key] ?? preset.brand[key]
    source[`brand.${key}`] = doc.brand?.[key] !== undefined ? 'document' : project.brand?.[key] !== undefined ? 'project' : 'preset'
  }
  out.source = source
  return out
}

export const slotFor = (page) => (['cover', 'section'].includes(page.type || 'content') ? 'cover' : 'content')

export function pageBackground(effective, page) {
  const slot = slotFor(page)
  return page.background ? [page.background, 'page'] : [effective[slot], effective.source[slot]]
}

export function luminance(hex) {
  const c = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255).map((v) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4))
  return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]
}

export function samples(bg, luma) {
  let out
  if (bg.kind === 'gradient') out = bg.gradient.stops.map((s) => luminance(s.color))
  else if (bg.kind === 'image') {
    const l = luma[bg.image.asset]
    out = [...(l ? [l[0], l[2]] : [0, 1]), ...(bg.image.fit === 'contain' ? [luminance(bg.color)] : [])]
  } else out = [luminance(bg.color)]
  if (bg.overlay) {
    const a = bg.overlay.opacity / 100
    const o = luminance(bg.overlay.color)
    out = out.map((l) => l * (1 - a) + o * a)
  }
  return out
}

export function worst(fg, list) {
  const l = luminance(fg)
  return Math.min(...list.map((b) => (Math.max(l, b) + 0.05) / (Math.min(l, b) + 0.05)))
}

const rgba = (hex, alpha) => {
  const [r, g, b] = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16))
  return `rgba(${r}, ${g}, ${b}, ${String(Number(alpha.toFixed(2)))})`
}

export function paint(bg, preset, luma, url) {
  const list = samples(bg, luma)
  const light = worst(LIGHT, list)
  const dark = worst(DARK, list)
  const text = bg.text === 'auto' ? (light > dark ? 'light' : 'dark') : bg.text
  const ratio = text === 'light' ? light : dark
  const onDark = text === 'light'
  const layers = []
  if (bg.overlay) {
    const c = rgba(bg.overlay.color, bg.overlay.opacity / 100)
    layers.push(`linear-gradient(${c}, ${c})`)
  }
  if (bg.kind === 'gradient') layers.push(`linear-gradient(${bg.gradient.angle}deg, ${bg.gradient.stops.map((s) => `${s.color} ${s.at}%`).join(', ')})`)
  if (bg.kind === 'image') layers.push(`url("${url(bg.image.asset)}") ${bg.image.x}% ${bg.image.y}% / ${bg.image.fit} no-repeat`)
  layers.push(bg.color)
  const vars = {
    '--s-bg': layers.join(', '),
    '--s-fg': onDark ? LIGHT : DARK,
    '--s-muted': onDark ? '#ddd8ea' : '#5d5870',
    '--s-accent': onDark ? preset.accent_on_dark : preset.accent,
    '--s-line': onDark ? 'rgba(255, 255, 255, 0.35)' : '#e5e1ed',
    '--s-ok': onDark ? '#9be3bb' : '#1d7044',
    '--s-warn': onDark ? '#ffd28a' : '#8a5300',
  }
  return {
    style: Object.entries(vars).map(([k, v]) => `${k}: ${v}`).join('; '),
    text,
    contrast: Math.round(ratio * 100) / 100,
    level: ratio >= AA ? 'ok' : ratio >= MIN ? 'low' : 'fail',
  }
}

export const SOURCE_LABELS = { preset: 'szablon', project: 'ustawienia projektu', document: 'ten dokument', page: 'ta plansza' }
