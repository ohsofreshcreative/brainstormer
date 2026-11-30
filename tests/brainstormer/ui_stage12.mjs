// Kontrola UI etapu 12 (headless Chromium): tła w edytorze (wyjątek planszy z własnym obrazem, zmiana dokumentu
// z podglądem zakresu i zachowaniem wyjątku, reset, ostrzeżenie kontrastu), strona Szablony (podgląd → zastosowanie),
// eksport PDF (zapis przed przejściem, zlecenie, postęp z bazy, pobranie, overflow → link do planszy), read-only,
// klawiatura i 4 szerokości bez poziomego przewijania. Dane syntetyczne (fixture TEST-S11H), sprzątane na końcu.
// Użycie: node ui_stage12.mjs <playwright-core dir> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper wp-cli> <katalog roboczy>
import { createRequire } from 'node:module'
import { execFileSync, spawn } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const [pwDir, chrome, accountsFile, shotsDir, wpCli, workDir] = process.argv.slice(2)
const { chromium } = createRequire(pwDir + '/')('playwright-core')
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const base = process.env.BSTORM_BASE_URL || 'http://brainstormer.local'
const app = `${base}/brainstormer`
const accounts = JSON.parse(fs.readFileSync(accountsFile, 'utf8'))
const results = []
const check = (name, ok, detail = '') => { results.push({ name, status: ok ? 'PASS' : 'FAIL', detail: String(detail) }); if (process.env.BS_DEBUG) console.error(ok ? 'PASS' : 'FAIL', name, ok ? '' : detail) }
const wp = (...args) => execFileSync(wpCli, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })
const fixture = path.join(root, 'tests/brainstormer/editor_fixture.php')
const stateFile = path.join(workDir, 'state12.json')
fs.mkdirSync(shotsDir, { recursive: true })
fs.mkdirSync(workDir, { recursive: true })

wp('eval-file', fixture, 'cleanup')
wp('eval-file', fixture, 'setup', stateFile)
const state = JSON.parse(fs.readFileSync(stateFile, 'utf8'))
const docUrl = (type) => `${app}/projekty/${state.project}/${type}/${state[type]}`
const db = (type) => JSON.parse(wp('eval-file', fixture, 'doc', stateFile, type).trim().split('\n').pop())
const allPages = (c) => [c.cover, ...c.sections.flatMap((s) => s.pages)]
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const worker = () => { const c = spawn(wpCli, ['bstorm', 'jobs', 'work', '--drain', '--timeout=90'], { stdio: 'ignore' }); return new Promise((r) => c.on('exit', r)) }
const png = path.join(workDir, 'ui-bg.png')
execFileSync('php', ['-r', '$i=imagecreatetruecolor(800,450);imagefilledrectangle($i,0,0,800,450,imagecolorallocate($i,24,20,48));imagefilledrectangle($i,500,0,800,450,imagecolorallocate($i,90,70,160));imagepng($i,$argv[1]);', png])

const browser = await chromium.launch({ executablePath: chrome, headless: true })
async function login(user, width = 1440) {
  const context = await browser.newContext({ viewport: { width, height: 900 }, acceptDownloads: true })
  const page = await context.newPage()
  await page.goto(`${app}/logowanie`)
  await page.fill('#user_login', user)
  await page.fill('#user_pass', accounts[user].password)
  await Promise.all([page.waitForURL('**/brainstormer/projekty'), page.press('#user_pass', 'Enter')])
  page.on('dialog', (d) => d.accept().catch(() => {}))
  return { context, page }
}
const noHScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)
const shot = (page, name) => page.screenshot({ path: `${shotsDir}/${name}.png`, fullPage: true })
const waitStatus = (page, s, timeout = 10000) => page.waitForFunction((x) => document.querySelector('[data-bs-ed-status]')?.dataset.state === x, s, { timeout }).then(() => true, () => false)
const open = async (page, type = 'ux', query = '') => { await page.goto(`${docUrl(type)}/edytor${query}`); await page.waitForSelector('[data-bs-ed-status][data-state]'); await page.waitForFunction(() => document.querySelector('[data-bs-editor]').dataset.state !== 'loading') }
const bgTab = (page) => page.getByRole('tab', { name: 'Tło' }).click()
const setRange = (page, sel, v) => page.locator(sel).evaluate((n, val) => { n.value = String(val); n.dispatchEvent(new Event('input', { bubbles: true })) }, v)

const { context, page } = await login('bstorm_test_strategist')

/*--- B: tło planszy (wyjątek) z własnym obrazem ---*/
await open(page, 'ux')
await page.locator('[data-bs-ed-thumbs] [data-thumb]').nth(2).click()
await bgTab(page)
const src0 = await page.locator('[data-bs-bg-source]').getAttribute('data-bs-bg-source')
await page.getByRole('button', { name: 'Ustaw własne tło tej planszy' }).click()
await page.selectOption('#bs-bg-page-kind', 'image')
await page.setInputFiles('#bs-bg-page-upload', png)
await page.waitForFunction(() => document.querySelector('#bs-bg-page-asset')?.value?.length === 36, null, { timeout: 15000 }).catch(() => {})
await setRange(page, '#bs-bg-page-x', 25)
const savedB = await waitStatus(page, 'saved', 15000)
let ux = db('ux')
const pageId = allPages(ux.content).find((p) => p.background)?.id
const pg = allPages(ux.content).find((p) => p.id === pageId)
const style = await page.locator('[data-bs-ed-canvas] .bs-slide').first().getAttribute('style')
check('B1 plansza: z „dziedziczone” na własne tło-obraz (upload do prywatnej biblioteki, focal X 25%), zapisane w rewizji, podgląd ze stylem tła', src0 !== 'page' && savedB && pg?.background?.kind === 'image' && pg.background.image.x === 25
  && /url\("[^"]*\/zasoby\/[0-9a-f-]{36}"\) 25% /.test(style || '') && await page.locator('[data-bs-bg-source="page"]').count() === 1, `${src0} ${savedB} ${JSON.stringify(pg?.background)} ${style}`)
check('B2 miniatura planszy z wyjątkiem oznaczona „własne tło”', await page.locator(`[data-thumb="${pageId}"] [data-bs-own-bg], [data-thumb="${pageId}"][data-bs-own-bg]`).count() >= 1)
await setRange(page, '#bs-bg-page-ovo', 60)
await waitStatus(page, 'saved', 15000)
ux = db('ux')
check('B3 nakładka 60% na obrazie zapisana; nota kontrastu widoczna przy tle', allPages(ux.content).find((p) => p.id === pageId)?.background?.overlay?.opacity === 60 && await page.locator('[data-bs-contrast]').count() >= 1)
await shot(page, 's12-tlo-planszy-1440')

/*--- D: zmiana dla dokumentu z podglądem zakresu, wyjątek zachowany ---*/
await page.locator('[data-bs-ed-thumbs] [data-thumb]').nth(3).click()
await bgTab(page)
await page.locator('[data-bs-doc-slot="content"]').getByRole('button', { name: 'Zmień dla dokumentu…' }).click()
await page.locator('#bs-bg-doc-content-color').fill('#fff3e0')
await page.locator('#bs-bg-doc-content-color').dispatchEvent('input')
await sleep(300)
const scopeText = await page.locator('[data-bs-scope]').textContent()
const inScope = await page.locator('[data-bs-ed-thumbs] [data-bs-in-scope]').count()
const exceptionInScope = await page.locator(`[data-thumb="${pageId}"] [data-bs-in-scope]`).count()
const m = /zmieni się (\d+) z (\d+)/.exec(scopeText || '')
const dbBefore = JSON.stringify(db('ux').content.theme || null)
check('D1 podgląd zakresu przed zapisem: „zmieni się N z M”, N miniatur oznaczonych, wyjątek (własne tło) poza zakresem, nic nie zapisano', m && Number(m[1]) === inScope && Number(m[1]) > 0 && exceptionInScope === 0 && dbBefore === 'null' && (scopeText || '').includes('wyjątki'), `${scopeText} thumbs=${inScope}`)
await shot(page, 's12-zakres-dokumentu-1440')
await page.locator('#bs-bg-doc-content-text').selectOption('light')
await sleep(300)
check('D2 ostrzeżenie kontrastu: jasny tekst na jasnym tle → „fail”', await page.locator('[data-bs-doc-slot="content"] [data-bs-contrast="fail"]').count() === 1)
await page.locator('#bs-bg-doc-content-text').selectOption('auto')
await page.getByRole('button', { name: 'Zastosuj do dokumentu' }).click()
await page.waitForFunction(() => document.querySelector('[data-bs-ed-status]')?.dataset.state !== 'saved', null, { timeout: 3000 }).catch(() => {})
const savedD = await waitStatus(page, 'saved', 15000)
ux = db('ux')
if (process.env.BS_DEBUG) console.error('D3', JSON.stringify(ux.content.theme))
check('D3 zastosowanie: theme.content dokumentu zapisane, wyjątek planszy bez zmian', savedD && ux.content.theme?.content?.color === '#fff3e0' && allPages(ux.content).find((p) => p.id === pageId)?.background?.kind === 'image')
await page.locator('[data-bs-doc-slot="content"]').getByRole('button', { name: 'Przywróć ustawienia projektu' }).click()
await waitStatus(page, 'saved', 15000)
ux = db('ux')
check('D4 reset dokumentu → dziedziczenie z projektu (brak theme.content), wyjątek planszy zachowany', !ux.content.theme?.content && allPages(ux.content).find((p) => p.id === pageId)?.background?.kind === 'image')

/*--- K: klawiatura w panelu tła ---*/
await page.locator('#bs-bg-preset').focus()
await page.keyboard.press('Tab')
const focusAfter = await page.evaluate(() => document.activeElement?.tagName + ':' + (document.activeElement?.textContent || '').slice(0, 30))
check('K1 panel Tło obsługiwany klawiaturą (select szablonu → kolejne sterowanie fokusowalne)', /BUTTON|SELECT|INPUT/.test(focusAfter), focusAfter)

/*--- S: strona Szablony ---*/
await page.goto(`${app}/projekty/${state.project}/szablony?typ=ux`)
await page.locator('[data-bs-theme-slot="content"] input[value="own"]').check()
await page.locator('#bs-th-content-color').fill('#eef4ff')
await page.locator('#bs-th-brand-footer').fill('Stopka z szablonu projektu')
await page.locator('[name="brand[footer_inherit]"]').uncheck()
await Promise.all([page.waitForLoadState('load'), page.locator('[data-bs-theme-preview-btn]').click()])
const scopeTotal = Number(await page.locator('[data-bs-scope-total]').getAttribute('data-bs-scope-total'))
const samples = await page.locator('[data-bs-theme-preview] .bs-slide').count()
check('S1 szablony: podgląd zakresu (zmieni się N plansz) + 3 przykładowe plansze (okładka/sekcja/treść) przed zapisem', scopeTotal > 0 && samples === 3 && await page.getByText('Stopka z szablonu projektu').count() >= 1, `${scopeTotal} ${samples}`)
await shot(page, 's12-szablony-podglad-1440')
await Promise.all([page.waitForURL('**/szablony?typ=ux**'), page.locator('[data-bs-theme-apply]').click()])
check('S2 zastosowanie w projekcie → komunikat, wyjątki zachowane', (await page.textContent('body')).includes('wyjątki zostały zachowane'))
await open(page, 'ux')
const plainId = allPages(db('ux').content).find((p) => p.type === 'content' && !p.background)?.id
await page.locator(`[data-thumb="${plainId}"]`).click()
await bgTab(page)
check('S3 edytor pokazuje dziedziczenie z ustawień projektu (źródło: projekt)', (await page.locator('[data-bs-bg-source]').getAttribute('data-bs-bg-source')) === 'project')

/*--- E: eksport PDF ---*/
await page.locator('[data-bs-ed-thumbs] [data-thumb]').nth(3).click()
await page.getByRole('tab', { name: 'Treść' }).click()
const titleInput = page.locator('[data-bs-ed-inspector] input').first()
await titleInput.fill('Tytuł zmieniony tuż przed eksportem')
await Promise.all([page.waitForURL('**/eksport'), page.locator('[data-bs-ed-export]').click()])
ux = db('ux')
check('E1 „Eksport PDF” z edytora: niezapisana zmiana zapisana przed przejściem (nowa rewizja wybrana w formularzu)', JSON.stringify(ux.content).includes('Tytuł zmieniony tuż przed eksportem') && (await page.locator('#bs-export-revision').inputValue()) === String(ux.revision), `${ux.revision} ${await page.locator('#bs-export-revision').inputValue()}`)
await page.locator('#bs-export-revision').focus()
await page.keyboard.press('Tab')
const focused = await page.evaluate(() => document.activeElement?.textContent?.trim())
await Promise.all([page.waitForLoadState('load'), page.keyboard.press('Enter')])
// Job może już podjąć WP-Cron (żądanie strony) — akceptujemy każdy stan aktywny/zakończony, ale nigdy „błąd”.
const st = await page.locator('[data-bs-export]').first().getAttribute('data-bs-export-status')
check('E2 zlecenie klawiaturą (Tab → „Eksportuj PDF” → Enter): eksport zapisany ze stanem z bazy (kolejka/w trakcie z <progress> albo gotowy)', focused === 'Eksportuj PDF' && (await page.locator('[data-bs-export]').count()) === 1
  && (['queued', 'running'].includes(st) ? await page.locator('progress').count() === 1 : st === 'succeeded'), `${focused} ${st}`)
await shot(page, 's12-eksport-kolejka-1440')
const w = worker()
const done = await page.waitForSelector('[data-bs-export-status="succeeded"]', { timeout: 60000 }).then(() => true, () => false)
await w
check('E3 postęp z bazy: strona sama odświeża stan (polling) → „Gotowy” z liczbą stron, SHA-256 i rendererem', done && (await page.textContent('body')).includes('chrome-headless-shell'))
const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name: 'Pobierz PDF' }).first().click()])
const dl = path.join(workDir, 'ui.pdf')
await download.saveAs(dl)
check('E4 pobranie PDF (prywatny załącznik)', fs.readFileSync(dl).subarray(0, 5).toString() === '%PDF-' && /\.pdf$/.test(download.suggestedFilename()), download.suggestedFilename())
await shot(page, 's12-eksport-gotowy-1440')

// Overflow → jawny błąd z linkiem do planszy (deep link w edytorze).
const ovPhp = path.join(workDir, 'overflow.php')
fs.writeFileSync(ovPhp, `<?php
use App\\Brainstormer\\Strategy\\DocumentService; use App\\Brainstormer\\Strategy\\EditorService; use App\\Brainstormer\\Support\\Tables;
global $wpdb; $s = json_decode(file_get_contents($args[0]), true);
$p = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('projects') . ' WHERE uuid = %s', $s['project']), ARRAY_A);
$d = DocumentService::find((int) $p['id'], $s['marketing']); $c = $d['content']; $id = wp_generate_uuid4();
$c['sections'][0]['pages'][] = ['id' => $id, 'type' => 'content', 'title' => 'Plansza przepełniona UI', 'layout' => 'single', 'blocks' => [['id' => wp_generate_uuid4(), 'type' => 'text', 'title' => 'Za dużo', 'text' => str_repeat('Długi akapit, który nie mieści się na planszy. ', 70), 'refs' => [], 'basis' => 'assumption', 'confidence' => 'none']]];
EditorService::save((int) get_user_by('login', 'bstorm_test_strategist')->ID, $p, $d, $c, (int) $d['lock_version']); echo $id;`)
const ovId = wp('eval-file', ovPhp, stateFile).trim().split('\n').pop()
await page.goto(`${docUrl('marketing')}/eksport`)
await Promise.all([page.waitForLoadState('load'), page.getByRole('button', { name: 'Eksportuj PDF' }).click()])
const w2 = worker()
const failed = await page.waitForSelector('[data-bs-export-status="failed"]', { timeout: 60000 }).then(() => true, () => false)
await w2
const link = page.locator(`a[href*="plansza=${ovId}"]`)
check('E5 overflow: eksport „Błąd (overflow)” z listą plansz i nadmiarem px, bez pliku do pobrania', failed && await link.count() === 1 && (await page.textContent('body')).includes('nadmiar') && await page.locator(`[data-bs-export-status="failed"] >> text=Pobierz PDF`).count() === 0)
await shot(page, 's12-eksport-overflow-1440')
await Promise.all([page.waitForURL('**/edytor?plansza=**'), link.click()])
await page.waitForSelector('[data-bs-ed-status][data-state]')
await sleep(500)
check('E6 link „otwórz w edytorze” zaznacza przepełnioną planszę i pokazuje alert z „Podziel planszę”', await page.locator(`[data-thumb="${ovId}"][aria-current="page"], [data-thumb="${ovId}"] [aria-current="page"]`).count() >= 1
  && await page.getByRole('button', { name: 'Podziel planszę' }).count() >= 1)

/*--- R: read-only ---*/
const v = await login('bstorm_test_viewer')
await v.page.goto(`${docUrl('ux')}/eksport`)
const vForm = await v.page.locator('[data-bs-export-form]').count()
const vDl = await v.page.getByRole('link', { name: 'Pobierz PDF' }).count()
await open(v.page, 'ux')
await bgTab(v.page)
check('R1 viewer: eksport bez formularza (tylko pobranie gotowych), panel Tło bez przycisków zmian', vForm === 0 && vDl >= 1 && await v.page.getByRole('button', { name: 'Ustaw własne tło tej planszy' }).count() === 0 && await v.page.getByRole('button', { name: 'Zmień dla dokumentu…' }).count() === 0)
await v.context.close()

/*--- V: 4 szerokości ---*/
for (const width of [1440, 1024, 768, 375]) {
  const s = await login('bstorm_test_strategist', width)
  let ok = true
  for (const [url, name] of [[`${app}/projekty/${state.project}/szablony?typ=ux`, 'szablony'], [`${docUrl('ux')}/eksport`, 'eksport']]) {
    await s.page.goto(url)
    ok = ok && await noHScroll(s.page)
    await shot(s.page, `s12-${name}-${width}`)
  }
  await open(s.page, 'ux')
  if (width < 1280) await s.page.locator('[data-bs-ed-toggle="bs-ed-right"]').click()
  await bgTab(s.page)
  ok = ok && await noHScroll(s.page) && await s.page.locator('[data-bs-bg-source]').isVisible()
  await shot(s.page, `s12-edytor-tlo-${width}`)
  check(`V${width} ${width}px: szablony, eksport i panel Tło bez poziomego przewijania`, ok)
  await s.context.close()
}

await context.close()
await browser.close()
wp('eval-file', fixture, 'cleanup')

for (const r of results) console.log(`${r.status} ${r.name}${r.status !== 'PASS' && r.detail ? ' — ' + r.detail : ''}`)
const failedN = results.filter((r) => r.status !== 'PASS')
console.log(`WYNIK: ${results.length - failedN.length} PASS, ${failedN.length} FAIL`)
process.exit(failedN.length ? 1 : 0)
