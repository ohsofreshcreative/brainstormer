#!/usr/bin/env bash
# Testy HTTP etapu 12: szablony projektu (podgląd zakresu → zastosowanie z lock, reset, read-only), biblioteka teł
# (upload JSON/formularz, prywatny podgląd, IDOR, CSRF, SVG), eksport PDF (CSRF, zlecenie, stan JSON bez treści,
# pobranie z nagłówkami prywatności i SHA-256, viewer, IDOR między projektami/dokumentami, niezalogowany, metoda).
# Dane syntetyczne (fixture TEST-S11H). Użycie: bash tests/brainstormer/http_export.sh <plik_kont> <katalog_roboczy> <wrapper_wp_cli>
set -u

ACCOUNTS="$1"
WORK="$2"
WPC="$3"
BASE="${BSTORM_BASE_URL:-http://brainstormer.local}"
APP="$BASE/brainstormer"
TESTS="$(cd "$(dirname "$0")" && pwd)"
mkdir -p "$WORK"
PASS=0
FAIL=0

result() { if [ "$2" = 1 ]; then PASS=$((PASS + 1)); echo "PASS $1 $3"; else FAIL=$((FAIL + 1)); echo "FAIL $1 $3"; fi; }
acc() { python3 -I -c "import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]][sys.argv[3]])" "$ACCOUNTS" "$1" "$2"; }
login() { curl -s -o /dev/null -c "$2" -b "wordpress_test_cookie=WP%20Cookie%20check" --data-urlencode "log=$1" --data-urlencode "pwd=$(acc "$1" password)" -d "testcookie=1" "$BASE/wp-login.php"; }
get() { curl -s -o "$WORK/page.html" -D "$WORK/headers.txt" -w '%{http_code}' -b "$1" "$2"; }
post() { local jar="$1" url="$2"; shift 2; curl -s -o "$WORK/page.html" -D "$WORK/headers.txt" -w '%{http_code}' -b "$jar" "$@" "$url"; }
has() { grep -q -- "$1" "$WORK/page.html"; }
hdr() { grep -i "^$1:" "$WORK/headers.txt" | head -1 | cut -d' ' -f2- | tr -d '\r'; }
st() { python3 -I -c "import json,sys;print(json.load(open(sys.argv[1]))[sys.argv[2]])" "$WORK/state.json" "$1"; }
js() { python3 -I -c "import json,sys;d=json.load(open(sys.argv[1]));print(eval(sys.argv[2],{'d':d}))" "$WORK/page.html" "$1"; }
formnonce() { grep -o 'name="_bstorm_nonce" value="[^"]*"' "$WORK/page.html" | head -1 | sed 's/.*value="//;s/"$//'; }
field() { grep -o "name=\"$1\" value=\"[^\"]*\"" "$WORK/page.html" | head -1 | sed 's/.*value="//;s/"$//'; }
db() { "$WPC" eval "global \$wpdb; echo \$wpdb->get_var(\"$1\");" 2>/dev/null | tail -1; }
X() { "$WPC" eval "echo App\\Brainstormer\\Support\\Tables::name('$1');" 2>/dev/null | tail -1; }

"$WPC" eval-file "$TESTS/editor_fixture.php" cleanup >/dev/null 2>&1
"$WPC" eval-file "$TESTS/editor_fixture.php" setup "$WORK/state.json" >/dev/null 2>&1
P=$(st project); PB=$(st project_b); UX=$(st ux); MK=$(st marketing)
EX="$APP/projekty/$P/ux/$UX/eksport"
TH="$APP/projekty/$P/szablony"
AS="$APP/projekty/$P/zasoby"
TEXP=$(X exports); TTH=$(X project_themes); TAS=$(X assets)
ST="$WORK/st.jar"; VI="$WORK/vi.jar"; NA="$WORK/na.jar"; ANON="$WORK/anon.jar"
login bstorm_test_strategist "$ST"
login bstorm_test_viewer "$VI"
login bstorm_test_noaccess "$NA"
: > "$ANON"

# ---------- Szablony ----------
code=$(get "$ST" "$TH?typ=ux"); N=$(formnonce)
result H1 $([ "$code" = 200 ] && has 'data-bs-theme-form' && has 'Biblioteka teł projektu' && has 'UX Studio' && [ -n "$N" ] && echo 1 || echo 0) "szablony UX: 200, formularz, biblioteka, preset UX Studio ($code)"
code=$(get "$ST" "$TH?typ=marketing")
result H2 $([ "$code" = 200 ] && has 'Marketing Studio' && has 'aria-current="page"' && echo 1 || echo 0) "szablony marketing: osobne presety marketingowe ($code)"
code=$(get "$ST" "$APP/szablony")
result H3 $([ "$code" = 200 ] && has "projekty/$P/szablony" && echo 1 || echo 0) "moduł Szablony w nawigacji: wybór projektu ($code)"

code=$(post "$ST" "$TH?typ=ux" -d "action=preview" -d "content[mode]=own" -d "content[kind]=color" -d "content[color]=%23eef4ff" -d "content[text]=auto")
result H4 $([ "$code" = 403 ] && has 'Formularz wygasł' && [ "$(db "SELECT COUNT(*) FROM $TTH t JOIN $(X projects) p ON p.id=t.project_id WHERE p.uuid='$P'")" = 0 ] && echo 1 || echo 0) "CSRF: podgląd bez nonce → 403, brak zapisu ($code)"

code=$(post "$ST" "$TH?typ=ux" -d "_bstorm_nonce=$N" -d "action=preview" -d "content[mode]=own" -d "content[kind]=color" -d "content[color]=%23eef4ff" -d "content[text]=auto" -d "cover[mode]=inherit" -d "brand[footer]=Stopka testowa" -d "brand[name_inherit]=1")
TOTAL=$(grep -o 'data-bs-scope-total="[0-9]*"' "$WORK/page.html" | grep -o '[0-9]*'); LOCK=$(field lock_version); SJ=$(python3 -I -c "import re,sys,html;t=open(sys.argv[1]).read();m=re.search(r'name=\"settings_json\" value=\"([^\"]*)\"',t);print(html.unescape(m.group(1)) if m else '')" "$WORK/page.html")
result H5 $([ "$code" = 200 ] && has 'data-bs-theme-preview' && [ "${TOTAL:-0}" -gt 0 ] && has 'class="bs-slide' && has 'Stopka testowa' && [ "$(db "SELECT COUNT(*) FROM $TTH t JOIN $(X projects) p ON p.id=t.project_id WHERE p.uuid='$P'")" = 0 ] && echo 1 || echo 0) "podgląd zakresu: $TOTAL plansz zmieni się, przykładowe plansze z nową stopką, nic nie zapisano ($code)"
code=$(post "$ST" "$TH?typ=ux" -d "_bstorm_nonce=$N" -d "action=apply" -d "lock_version=$LOCK" --data-urlencode "settings_json=$SJ")
SAVED=$(db "SELECT settings FROM $TTH t JOIN $(X projects) p ON p.id=t.project_id WHERE p.uuid='$P' AND t.doc_type='ux'")
result H6 $([ "$code" = 303 ] && echo "$SAVED" | grep -q 'eef4ff' && echo "$SAVED" | grep -q 'Stopka testowa' && echo 1 || echo 0) "zastosowanie po podglądzie: 303, ustawienia projektu zapisane ($code)"
code=$(post "$ST" "$TH?typ=ux" -d "_bstorm_nonce=$N" -d "action=apply" -d "lock_version=$LOCK" --data-urlencode "settings_json=$SJ")
result H7 $([ "$code" = 409 ] && has 'Nie można zastosować' && echo 1 || echo 0) "drugi zapis ze starym lock → 409 (konflikt, bez nadpisania) ($code)"
code=$(get "$ST" "$TH?typ=ux"); N=$(formnonce)
code=$(post "$ST" "$TH?typ=ux" -d "_bstorm_nonce=$N" -d "action=preview" -d "cover[mode]=inherit" -d "content[mode]=inherit" -d "brand[name_inherit]=1" -d "brand[footer_inherit]=1")
LOCK=$(field lock_version); SJ=$(python3 -I -c "import re,sys,html;t=open(sys.argv[1]).read();m=re.search(r'name=\"settings_json\" value=\"([^\"]*)\"',t);print(html.unescape(m.group(1)) if m else '')" "$WORK/page.html")
code=$(post "$ST" "$TH?typ=ux" -d "_bstorm_nonce=$N" -d "action=apply" -d "lock_version=$LOCK" --data-urlencode "settings_json=$SJ")
SAVED=$(db "SELECT settings FROM $TTH t JOIN $(X projects) p ON p.id=t.project_id WHERE p.uuid='$P' AND t.doc_type='ux'")
result H8 $([ "$code" = 303 ] && ! echo "$SAVED" | grep -q 'eef4ff' && ! echo "$SAVED" | grep -q 'footer' && echo 1 || echo 0) "reset: przywrócone dziedziczenie z szablonu ($code, $SAVED)"
code=$(post "$ST" "$TH?typ=ux" -d "_bstorm_nonce=$N" -d "action=preview" -d "content[mode]=own" -d "content[kind]=color" -d "content[color]=javascript:alert(1)")
result H9 $([ "$code" = 422 ] && ! has 'javascript:alert' && echo 1 || echo 0) "wstrzyknięcie w kolor tła → 422, wartość nie trafia do HTML ($code)"

code=$(get "$VI" "$TH?typ=ux"); NV=$(formnonce)
result H10 $([ "$code" = 200 ] && has 'Tylko odczyt' && ! has 'data-bs-theme-preview-btn' && echo 1 || echo 0) "viewer: szablony tylko do odczytu ($code)"
code=$(post "$VI" "$TH?typ=ux" -d "_bstorm_nonce=$NV" -d "action=apply" -d "lock_version=0" -d 'settings_json={}')
result H11 $([ "$code" = 403 ] && echo 1 || echo 0) "viewer: zapis szablonu → 403 ($code)"

# ---------- Biblioteka teł ----------
php -r '$i=imagecreatetruecolor(400,225);imagefilledrectangle($i,0,0,400,225,imagecolorallocate($i,30,30,60));imagepng($i,$argv[1]);' "$WORK/bg.png"
printf '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' > "$WORK/x.svg"
code=$(get "$ST" "$APP/projekty/$P/ux/$UX/edytor"); EN=$(grep -o 'data-nonce="[^"]*"' "$WORK/page.html" | head -1 | sed 's/data-nonce="//;s/"$//')
result H12 $([ "$code" = 200 ] && has 'data-bs-ed-export' && has '/eksport' && echo 1 || echo 0) "edytor: przycisk Eksport PDF (z zapisem przed przejściem) ($code)"
code=$(post "$ST" "$AS" -H "X-Bstorm-Nonce: $EN" -F "file=@$WORK/bg.png;type=image/png" -F "label=Tło testowe")
ASSET=$(js "d['asset']['id']" 2>/dev/null)
result H13 $([ "$code" = 201 ] && [ -n "$ASSET" ] && [ "$(js "len(d['luma'])")" = 3 ] && echo 1 || echo 0) "upload tła z edytora (JSON + nagłówek nonce) → 201, id i luminancja ($code)"
code=$(post "$ST" "$AS" -H "X-Bstorm-Nonce: zly" -F "file=@$WORK/bg.png;type=image/png")
result H14 $([ "$code" = 403 ] && echo 1 || echo 0) "upload z błędnym nonce → 403 ($code)"
code=$(post "$ST" "$AS" -H "X-Bstorm-Nonce: $EN" -F "file=@$WORK/x.svg;type=image/svg+xml")
result H15 $([ "$code" -ge 400 ] && [ "$code" -lt 500 ] && echo 1 || echo 0) "upload SVG (skrypt) → odrzucony ($code)"
code=$(get "$ST" "$AS/$ASSET")
result H16 $([ "$code" = 200 ] && [ "$(hdr Content-Type)" = image/png ] && hdr Content-Security-Policy | grep -q sandbox && [ "$(hdr X-Content-Type-Options)" = nosniff ] && hdr Cache-Control | grep -q private && echo 1 || echo 0) "podgląd assetu: 200 image/png, CSP sandbox, nosniff, private ($code)"
code=$(get "$VI" "$AS/$ASSET")
result H17 $([ "$code" = 200 ] && echo 1 || echo 0) "viewer (członek) widzi asset projektu ($code)"
code=$(get "$ST" "$APP/projekty/$PB/zasoby/$ASSET"); c2=$(get "$NA" "$AS/$ASSET"); c3=$(get "$ANON" "$AS/$ASSET")
result H18 $([ "$code" = 404 ] && [ "$c2" != 200 ] && [ "$c3" != 200 ] && ! grep -q 'PNG' "$WORK/page.html" && echo 1 || echo 0) "IDOR assetu: przez projekt B → 404; bez dostępu ($c2), niezalogowany ($c3) → brak pliku"
KEY=$(db "SELECT storage_key FROM $TAS WHERE uuid='$ASSET'")
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/wp-content/uploads/$KEY"); c2=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/../bstorm-storage/$KEY")
result H19 $([ "$code" != 200 ] && [ "$c2" != 200 ] && echo 1 || echo 0) "plik assetu niedostępny przez standardowe URL uploads/storage ($code/$c2)"
code=$(post "$VI" "$AS" -H "X-Bstorm-Nonce: $EN" -F "file=@$WORK/bg.png;type=image/png")
result H20 $([ "$code" = 403 ] && echo 1 || echo 0) "viewer: upload → 403 ($code)"

# ---------- Eksport PDF ----------
code=$(get "$ST" "$EX"); N=$(formnonce); TOK=$(field request_token); REV=$(grep -o 'option value="[0-9]*" selected' "$WORK/page.html" | grep -o '[0-9]*' | head -1)
result E1 $([ "$code" = 200 ] && has 'data-bs-export-form' && [ -n "$TOK" ] && [ -n "$REV" ] && has 'Brak eksportów' && echo 1 || echo 0) "strona eksportu: formularz z rewizją r$REV i tokenem ($code)"
code=$(post "$ST" "$EX" -d "revision=$REV" -d "request_token=$TOK")
result E2 $([ "$code" = 403 ] && [ "$(db "SELECT COUNT(*) FROM $TEXP e JOIN $(X projects) p ON p.id=e.project_id WHERE p.uuid='$P'")" = 0 ] && echo 1 || echo 0) "CSRF: zlecenie bez nonce → 403, brak eksportu ($code)"
code=$(post "$VI" "$EX" -d "_bstorm_nonce=$N" -d "revision=$REV" -d "request_token=$TOK")
result E3 $([ "$code" = 403 ] && echo 1 || echo 0) "viewer: zlecenie eksportu → 403 ($code)"
code=$(post "$ST" "$EX" -d "_bstorm_nonce=$N" -d "revision=$REV" -d "request_token=$TOK"); LOC=$(hdr Location)
code2=$(post "$ST" "$EX" -d "_bstorm_nonce=$N" -d "revision=$REV" -d "request_token=$TOK")
EUUID=$(db "SELECT e.uuid FROM $TEXP e JOIN $(X projects) p ON p.id=e.project_id WHERE p.uuid='$P' ORDER BY e.id DESC LIMIT 1")
result E4 $([ "$code" = 303 ] && [ "$code2" = 303 ] && echo "$LOC" | grep -q "eksport-$EUUID" && [ "$(db "SELECT COUNT(*) FROM $TEXP e JOIN $(X projects) p ON p.id=e.project_id WHERE p.uuid='$P'")" = 1 ] && echo 1 || echo 0) "zlecenie → 303; powtórka tego samego tokenu (podwójny klik) nie tworzy drugiego eksportu"
code=$(get "$ST" "$EX/$EUUID/stan")
result E5 $([ "$code" = 200 ] && [ "$(js "d['status']")" = queued ] && [ "$(js "d['steps']")" = 4 ] && ! has 'snapshot' && ! has 'Najważniejszy' && echo 1 || echo 0) "stan JSON z bazy (queued, etapy), bez treści dokumentu ($code)"
code=$(get "$ST" "$EX")
result E6 $([ "$code" = 200 ] && has 'data-bs-export-poll' && has '<progress' && has '/anuluj' && echo 1 || echo 0) "lista: eksport w kolejce z postępem i anulowaniem ($code)"
"$WPC" bstorm jobs work --drain --timeout=90 >/dev/null 2>&1
code=$(get "$ST" "$EX/$EUUID/stan")
SHA=$(js "d['sha256']"); PAGES=$(js "d['pages']")
result E7 $([ "$code" = 200 ] && [ "$(js "d['status']")" = succeeded ] && [ "$PAGES" -gt 5 ] && [ ${#SHA} = 64 ] && echo 1 || echo 0) "po workerze: succeeded, $PAGES stron, SHA-256 ($code)"
code=$(curl -s -o "$WORK/out.pdf" -D "$WORK/headers.txt" -w '%{http_code}' -b "$ST" "$EX/$EUUID/pobierz")
result E8 $([ "$code" = 200 ] && [ "$(hdr Content-Type)" = application/pdf ] && hdr Content-Disposition | grep -q 'attachment; filename="test-s11h-ux-r' && hdr Cache-Control | grep -q no-store && [ "$(hdr X-Content-Type-Options)" = nosniff ] && [ "$(head -c 5 "$WORK/out.pdf")" = '%PDF-' ] && [ "$(shasum -a 256 "$WORK/out.pdf" | cut -d' ' -f1)" = "$SHA" ] && [ "$(hdr X-Bstorm-Sha256)" = "$SHA" ] && echo 1 || echo 0) "pobranie: 200 PDF jako załącznik, no-store, nosniff, SHA-256 pliku = zapisana ($code)"
code=$(curl -s -o "$WORK/v.pdf" -w '%{http_code}' -b "$VI" "$EX/$EUUID/pobierz")
result E9 $([ "$code" = 200 ] && cmp -s "$WORK/v.pdf" "$WORK/out.pdf" && echo 1 || echo 0) "viewer (członek projektu) pobiera gotowy PDF ($code)"
c1=$(curl -s -o "$WORK/x1" -w '%{http_code}' -b "$ST" "$APP/projekty/$PB/ux/$UX/eksport/$EUUID/pobierz")
c2=$(curl -s -o "$WORK/x2" -w '%{http_code}' -b "$ST" "$APP/projekty/$P/marketing/$MK/eksport/$EUUID/pobierz")
c3=$(curl -s -o "$WORK/x3" -w '%{http_code}' -b "$NA" "$EX/$EUUID/pobierz")
c4=$(curl -s -o "$WORK/x4" -w '%{http_code}' -b "$ANON" "$EX/$EUUID/pobierz")
c5=$(curl -s -o "$WORK/x5" -w '%{http_code}' -b "$ST" "$EX/$(uuidgen | tr A-Z a-z)/pobierz")
c6=$(curl -s -o "$WORK/x6" -w '%{http_code}' -b "$ST" "$EX/../../../wp-config.php")
NOPDF=1; for f in x1 x2 x3 x4 x5 x6; do [ "$(head -c 5 "$WORK/$f")" = '%PDF-' ] && NOPDF=0; done
result E10 $([ "$c1" = 404 ] && [ "$c2" = 404 ] && [ "$c3" != 200 ] && [ "$c4" != 200 ] && [ "$c5" = 404 ] && [ "$c6" != 200 ] && [ "$NOPDF" = 1 ] && echo 1 || echo 0) "IDOR pobrania: inny projekt ($c1), inny dokument ($c2), bez dostępu ($c3), niezalogowany ($c4), obcy UUID ($c5), traversal ($c6) → brak PDF"
code=$(get "$ST" "$APP/projekty/$PB/ux/$UX/eksport/$EUUID/stan")
result E11 $([ "$code" = 404 ] && echo 1 || echo 0) "stan eksportu przez inny projekt → 404 ($code)"
code=$(get "$ST" "$EX/$EUUID/anuluj")
result E12 $([ "$code" = 405 ] && echo 1 || echo 0) "anulowanie GET → 405 ($code)"
code=$(post "$ST" "$EX/$EUUID/anuluj" -d "_bstorm_nonce=$N")
result E13 $([ "$code" = 409 ] && echo 1 || echo 0) "anulowanie zakończonego eksportu → 409 ($code)"
code=$(get "$ST" "$EX")
result E14 $([ "$code" = 200 ] && has 'Pobierz PDF' && has "$SHA" && has 'chrome-headless-shell 158' && has '960x540' && echo 1 || echo 0) "lista: gotowy eksport z sumą, rendererem i formatem ($code)"
# Anulowanie w kolejce + ponowienie przez formularz
code=$(get "$ST" "$EX"); TOK=$(field request_token)
post "$ST" "$EX" -d "_bstorm_nonce=$N" -d "revision=$REV" -d "request_token=$TOK" >/dev/null
E2UUID=$(db "SELECT e.uuid FROM $TEXP e JOIN $(X projects) p ON p.id=e.project_id WHERE p.uuid='$P' ORDER BY e.id DESC LIMIT 1")
code=$(post "$VI" "$EX/$E2UUID/anuluj" -d "_bstorm_nonce=$NV")
c2=$(post "$ST" "$EX/$E2UUID/anuluj" -d "_bstorm_nonce=$N")
"$WPC" bstorm jobs work --drain --timeout=90 >/dev/null 2>&1
S1=$(db "SELECT status FROM $TEXP WHERE uuid='$E2UUID'")
c3=$(post "$ST" "$EX/$E2UUID/ponow" -d "_bstorm_nonce=$N")
"$WPC" bstorm jobs work --drain --timeout=90 >/dev/null 2>&1
S2=$(db "SELECT status FROM $TEXP WHERE uuid='$E2UUID'")
result E15 $([ "$code" = 403 ] && [ "$c2" = 303 ] && [ "$S1" = cancelled ] && [ "$c3" = 303 ] && [ "$S2" = succeeded ] && echo 1 || echo 0) "viewer nie anuluje ($code); anulowanie w kolejce ($S1) → ponowienie → $S2"
code=$(get "$ST" "$APP/projekty/$P/ux/$UX")
result E16 $([ "$code" = 200 ] && has '/eksport"' && echo 1 || echo 0) "dokument: link do eksportu PDF ($code)"

echo "SUMMARY pass=$PASS fail=$FAIL"
[ "$FAIL" = 0 ]
