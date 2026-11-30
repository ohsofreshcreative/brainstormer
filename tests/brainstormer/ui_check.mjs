// Kontrola UI etapu 01 (od etapu 02 strona startowa po logowaniu to /projekty) w headless Chromium (bez screenshotów):
// logowanie klawiaturą, skip link, brak poziomego przewijania na 1440/1280/768/390.
// Użycie: node ui_check.mjs <playwright-core dir> <chrome-headless-shell> <plik kont>
import { createRequire } from 'node:module'
import fs from 'node:fs'

const [pwDir, chrome, accountsFile] = process.argv.slice(2)
const { chromium } = createRequire(pwDir + '/')('playwright-core')
const base = process.env.BSTORM_BASE_URL || 'http://brainstormer.local'
const accounts = JSON.parse(fs.readFileSync(accountsFile, 'utf8'))
const results = []
const check = (name, ok, detail = '') => results.push({ name, status: ok ? 'PASS' : 'FAIL', detail })

const browser = await chromium.launch({ executablePath: chrome, headless: true })
const page = await browser.newPage({ viewport: { width: 1280, height: 800 } })

await page.goto(`${base}/brainstormer/postep`)
check('U1 anonim trafia na logowanie', page.url().endsWith('/brainstormer/logowanie'), page.url())

await page.keyboard.press('Tab')
check('U2 pierwszy fokus to skip link', await page.evaluate(() => document.activeElement?.classList.contains('bstorm-skip')))

await page.focus('#user_login')
await page.keyboard.type('bstorm_test_viewer')
await page.keyboard.press('Tab')
check('U3 Tab przechodzi do hasła', await page.evaluate(() => document.activeElement?.id === 'user_pass'))
await page.keyboard.type(accounts.bstorm_test_viewer.password)
await Promise.all([page.waitForURL('**/brainstormer/projekty'), page.keyboard.press('Enter')])
check('U4 logowanie klawiaturą (Enter) prowadzi do Projektów', page.url().endsWith('/brainstormer/projekty'))
await page.goto(`${base}/brainstormer/postep`)

check('U5 14 etapów w DOM', (await page.locator('[data-stage]').count()) === 14)
check('U6 nagłówek h1 i nawigacja z aria-current', (await page.locator('h1').count()) === 1
  && (await page.locator('nav a[aria-current="page"]').count()) === 1)

for (const width of [1440, 1280, 768, 390]) {
  await page.setViewportSize({ width, height: 900 })
  const { sw, cw } = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }))
  check(`U7 brak poziomego scrolla @${width}`, sw <= cw, `${sw}/${cw}`)
}

await page.keyboard.press('Tab')
await page.keyboard.press('Enter')
check('U8 skip link przenosi fokus do main', await page.evaluate(() => document.activeElement?.id === 'bstorm-main'))

check('U9 brak formularza importu dla viewer', (await page.locator('input[name="_bstorm_nonce"]').count()) === 0)

await browser.close()
console.log(JSON.stringify(results, null, 1))
process.exit(results.every((r) => r.status === 'PASS') ? 0 : 1)
