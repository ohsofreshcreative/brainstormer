#!/usr/bin/env bash
# Testy HTTP etapu 03: projekty, upload multipart (walidacja), CSRF, IDOR, cofnięcie członkostwa,
# prywatne pobieranie, timeout parsera w izolowanym workerze, ponowienie joba bez duplikatów.
# Użycie: bash tests/brainstormer/http_sources.sh <plik_kont> <katalog_fixture> <katalog_roboczy> <wrapper_wp_cli>
# Fixture: php tests/brainstormer/make_source_fixtures.php <katalog_fixture>. Hasła nie są wypisywane.
set -u

ACCOUNTS="$1"
FIX="$2"
WORK="$3"
WPC="$4"
BASE="${BSTORM_BASE_URL:-http://brainstormer.local}"
APP="$BASE/brainstormer"
mkdir -p "$WORK"
PASS=0
FAIL=0

result() { # name ok detail
  if [ "$2" = 1 ]; then PASS=$((PASS + 1)); echo "PASS $1 $3"; else FAIL=$((FAIL + 1)); echo "FAIL $1 $3"; fi
}

acc() { python3 -I -c "import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]][sys.argv[3]])" "$ACCOUNTS" "$1" "$2"; }

login() { # login jar
  curl -s -o /dev/null -c "$2" -b "wordpress_test_cookie=WP%20Cookie%20check" \
    --data-urlencode "log=$1" --data-urlencode "pwd=$(acc "$1" password)" -d "testcookie=1" "$BASE/wp-login.php"
}

nonce() { grep -o 'name="_bstorm_nonce" value="[^"]*"' "$WORK/page.html" | head -1 | sed 's/.*value="//;s/"$//'; }

get() { # jar url -> code (body w page.html)
  curl -s -o "$WORK/page.html" -w '%{http_code}' -b "$1" "$2"
}

post() { # jar url args... -> "code location"
  local jar="$1" url="$2"
  shift 2
  curl -s -o "$WORK/page.html" -D "$WORK/headers.txt" -w '%{http_code}' -b "$jar" "$@" "$url" >"$WORK/code.txt"
  echo "$(cat "$WORK/code.txt") $(grep -i '^location:' "$WORK/headers.txt" | tr -d '\r' | cut -d' ' -f2)"
}

upload() { # jar project_url file [filename] -> "code location"
  get "$1" "$2/materialy" >/dev/null
  local n
  n=$(nonce)
  post "$1" "$2/materialy" -F "_bstorm_nonce=$n" -F "file=@$3;filename=${4:-$(basename "$3")}"
}

create_project() { # jar name industry -> project url
  get "$1" "$APP/projekty/nowy" >/dev/null
  local r
  r=$(post "$1" "$APP/projekty/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "name=$2" --data-urlencode "company=Firma syntetyczna" --data-urlencode "industry=$3")
  echo "$r" | cut -d' ' -f2 | sed 's/?.*//'
}

ST="$WORK/strategist.jar"; VI="$WORK/viewer.jar"; OP="$WORK/operator.jar"
login bstorm_test_strategist "$ST"; login bstorm_test_viewer "$VI"; login bstorm_test_operator "$OP"
VIEWER_ID=$(acc bstorm_test_viewer id)

# 1. Projekty
A=$(create_project "$ST" "TEST-S03H Projekt A" "Produkcja")
B=$(create_project "$OP" "TEST-S03H Projekt B" "Usługi")
[[ "$A" == "$APP/projekty/"* && "$B" == "$APP/projekty/"* ]] && ok=1 || ok=0; result "H1 utworzenie projektów formularzem (303)" $ok ""
c=$(get "$ST" "$APP/projekty?q=S03H&branza=Produkcja"); grep -q "TEST-S03H Projekt A" "$WORK/page.html" && ! grep -q "TEST-S03H Projekt B" "$WORK/page.html" && ok=1 || ok=0
result "H2 lista z filtrem: tylko projekt A stratega" $ok "$c"
r=$(post "$ST" "$APP/projekty/nowy" -d "name=Bez nonce"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "H3 CSRF: tworzenie bez nonce -> 403" $ok "$r"

# 2. Upload — poprawne i odrzucone
r=$(upload "$ST" "$A" "$FIX/notes.txt"); [[ "$r" == "303 $A/materialy/"* ]] && ok=1 || ok=0; result "H4 upload TXT -> 303" $ok "${r%% *}"
SRC_TXT=$(echo "$r" | cut -d' ' -f2 | sed 's/?.*//')
r=$(upload "$ST" "$A" "$FIX/valid.pdf"); [[ "$r" == "303 "* ]] && ok=1 || ok=0; result "H5 upload poprawnego PDF -> 303" $ok "${r%% *}"
SRC_PDF=$(echo "$r" | cut -d' ' -f2 | sed 's/?.*//')

while read -r file name expect label; do
  r=$(upload "$ST" "$A" "$FIX/$file" "$name"); code=${r%% *}
  [ "$code" = "$expect" ] && grep -q 'aria-invalid="true"' "$WORK/page.html" && ok=1 || ok=0
  result "H6 $label -> $expect" $ok "$code"
done <<EOF
spoof-png-as.pdf spoof.pdf 422 MIME: PNG jako .pdf
spoof-pdf-as.png spoof.png 422 MIME: PDF jako .png
huge.png huge.png 413 obraz 30000×30000 (nagłówek)
page.html page.html 422 HTML
image.svg image.svg 422 SVG
svg-as.png logo.png 422 SVG jako .png
html-as.txt notatka.txt 422 HTML jako .txt
big.txt big.txt 413 plik 26 MiB
EOF

r=$(upload "$ST" "$A" "$FIX/notes.txt" "../../../../wp-config.php/..%2F..\\evil name.txt"); [[ "$r" == "303 "* ]] && ok=1 || ok=0
TRAV=$(echo "$r" | cut -d' ' -f2 | sed 's/?.*//'); get "$ST" "$TRAV" >/dev/null
name=$(grep -o 'break-all text-sm text-bs-muted">[^<·]*' "$WORK/page.html" | head -1 | sed 's/.*">//;s/ *$//')
[[ $ok = 1 && "$name" != *"/"* && "$name" != *".."* && "$name" != *"\\"* ]] && ok=1 || ok=0; result "H7 path traversal w nazwie: zapisany pod bezpieczną nazwą" $ok "$name"

r=$(post "$ST" "$A/materialy" -F "file=@$FIX/notes.txt"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "H8 CSRF: upload bez nonce -> 403" $ok "${r%% *}"

# 3. Pobieranie prywatne
curl -s -D "$WORK/dl.h" -o "$WORK/dl.bin" -b "$ST" "$SRC_TXT/wersje/1/pobierz" >/dev/null
cmp -s "$WORK/dl.bin" "$FIX/notes.txt" && grep -qi '^content-disposition: attachment' "$WORK/dl.h" && grep -qi '^x-content-type-options: nosniff' "$WORK/dl.h" \
  && grep -qi "^content-security-policy: sandbox" "$WORK/dl.h" && grep -qi '^content-type: text/plain' "$WORK/dl.h" && grep -qi '^cache-control: private, no-store' "$WORK/dl.h" && ok=1 || ok=0
result "H9 pobranie: identyczny oryginał, attachment, nosniff, sandbox, no-store" $ok ""
c=$(curl -s -o /dev/null -w '%{http_code}' "$SRC_TXT/wersje/1/pobierz"); [ "$c" = 302 ] && ok=1 || ok=0; result "H10 anonim: pobranie -> logowanie" $ok "$c"
SHA=$(shasum -a 256 "$FIX/notes.txt" | cut -c1-64)
leak=$(find /Users/Arek/Websites/brainstormer/app/public -type f -size -10k -newer "$FIX/notes.txt" -exec shasum -a 256 {} + 2>/dev/null | grep -c "$SHA")
[ "$leak" = 0 ] && ok=1 || ok=0; result "H11 oryginał nie trafił do webrootu (uploads/public)" $ok "kopie=$leak"

# 4. IDOR i członkostwo
r=$(upload "$OP" "$B" "$FIX/notes.txt"); SRC_B=$(echo "$r" | cut -d' ' -f2 | sed 's/?.*//')
c=$(get "$ST" "$B"); [ "$c" = 404 ] && ok=1 || ok=0; result "H12 IDOR: strateg -> cudzy projekt 404" $ok "$c"
c=$(get "$ST" "$SRC_B/wersje/1/pobierz"); [ "$c" = 404 ] && ok=1 || ok=0; result "H13 IDOR: pobranie z cudzego projektu 404" $ok "$c"
SRC_B_UUID=${SRC_B##*/}
c=$(get "$ST" "$A/materialy/$SRC_B_UUID/wersje/1/pobierz"); [ "$c" = 404 ] && ok=1 || ok=0; result "H14 IDOR: materiał B przez URL projektu A 404" $ok "$c"
c=$(get "$VI" "$SRC_TXT/wersje/1/pobierz"); [ "$c" = 404 ] && ok=1 || ok=0; result "H15 viewer bez członkostwa: pobranie 404" $ok "$c"

get "$ST" "$A/czlonkowie" >/dev/null
r=$(post "$ST" "$A/czlonkowie" --data-urlencode "_bstorm_nonce=$(nonce)" -d "user_id=$VIEWER_ID&role=viewer"); [[ "$r" == 303* ]] && ok=1 || ok=0; result "H16 właściciel dodaje viewer" $ok "${r%% *}"
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$VI" "$SRC_TXT/wersje/1/pobierz"); [ "$c" = 200 ] && ok=1 || ok=0; result "H17 viewer-członek pobiera plik" $ok "$c"
c=$(get "$VI" "$A/materialy"); ! grep -q 'enctype="multipart/form-data"' "$WORK/page.html" && [ "$c" = 200 ] && ok=1 || ok=0; result "H18 viewer: brak formularza uploadu" $ok "$c"
r=$(post "$VI" "$A/materialy" -F "_bstorm_nonce=x" -F "file=@$FIX/notes.txt"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "H19 viewer: POST uploadu odrzucony" $ok "${r%% *}"
get "$ST" "$A/czlonkowie" >/dev/null
r=$(post "$ST" "$A/czlonkowie" --data-urlencode "_bstorm_nonce=$(nonce)" -d "user_id=$VIEWER_ID&do=remove"); [[ "$r" == 303* ]] && ok=1 || ok=0; result "H20 cofnięcie członkostwa" $ok "${r%% *}"
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$VI" "$SRC_TXT/wersje/1/pobierz"); [ "$c" = 404 ] && ok=1 || ok=0; result "H21 po cofnięciu: pobranie 404" $ok "$c"

# 5. Worker: wykonanie w procesie potomnym, timeout, ponowienie bez duplikatów
"$WPC" bstorm jobs work --drain --timeout=30 >"$WORK/work1.txt" 2>&1
get "$ST" "$SRC_TXT" >/dev/null; grep -q 'Tekst odczytany' "$WORK/page.html" && grep -q 'wiersze 1–' "$WORK/page.html" && ok=1 || ok=0
result "H22 worker: TXT odczytany, fragment z zakresem wierszy" $ok ""
get "$ST" "$SRC_PDF" >/dev/null
if grep -q 'Parser PDF nie jest zainstalowany' "$WORK/page.html"; then pdf="parser_unavailable"; elif grep -q 'Tekst odczytany' "$WORK/page.html"; then pdf="parsed"; else pdf="inny"; fi
[ "$pdf" != inny ] && ok=1 || ok=0; result "H23 PDF: jawny wynik (parsed lub brak parsera, nigdy fałszywy sukces)" $ok "$pdf"

r=$(upload "$ST" "$A" "$FIX/notes.txt" "timeout.txt"); SRC_T=$(echo "$r" | cut -d' ' -f2 | sed 's/?.*//')
: >"$WORK/work2.txt"
for attempt in 1 2 3; do
  BSTORM_TEST_PARSER_SLEEP=6 "$WPC" bstorm jobs work --drain --timeout=2 >>"$WORK/work2.txt" 2>&1
  "$WPC" eval 'global $wpdb; $wpdb->query("UPDATE " . App\Brainstormer\Support\Tables::name("jobs") . " SET available_at = UTC_TIMESTAMP() WHERE status = \"queued\" AND error_code = \"timeout\"");' >/dev/null 2>&1
done
JOB=$("$WPC" eval 'global $wpdb; echo wp_json_encode($wpdb->get_row("SELECT id, status, attempts, error_code FROM " . App\Brainstormer\Support\Tables::name("jobs") . " ORDER BY id DESC LIMIT 1", ARRAY_A));' 2>/dev/null)
echo "$JOB" | grep -q '"status":"failed"' && echo "$JOB" | grep -q '"attempts":"3"' && echo "$JOB" | grep -q '"error_code":"timeout"' && ok=1 || ok=0
result "H24 timeout parsera: proces zabity, 3 próby, potem failed" $ok "$JOB"
grep -c "timeout → " "$WORK/work2.txt" | grep -q '^3$' && ok=1 || ok=0; result "H25 worker raportuje 3× timeout" $ok "$(grep -c 'timeout → ' "$WORK/work2.txt")"
get "$ST" "$SRC_T" >/dev/null; grep -q 'Błąd odczytu' "$WORK/page.html" && grep -q 'limit czasu' "$WORK/page.html" && ok=1 || ok=0; result "H26 UI: status failed z powodem timeout" $ok ""

JOB_ID=$(echo "$JOB" | sed 's/.*"id":"\([0-9]*\)".*/\1/')
r=$(post "$ST" "$SRC_T" --data-urlencode "_bstorm_nonce=$(nonce)" -d "do=retry&version=1"); [[ "$r" == 303* ]] && ok=1 || ok=0; result "H27 ponowienie odczytu z UI" $ok "${r%% *}"
"$WPC" bstorm jobs work --drain --timeout=30 >"$WORK/work3.txt" 2>&1
"$WPC" bstorm jobs work --drain --timeout=30 >/dev/null 2>&1
AFTER=$("$WPC" eval "global \$wpdb; \$t = App\\Brainstormer\\Support\\Tables::name('jobs'); \$j = \$wpdb->get_row(\$wpdb->prepare(\"SELECT id, status, idempotency_key FROM \$t WHERE id = %d\", $JOB_ID), ARRAY_A); \$n = \$wpdb->get_var(\$wpdb->prepare(\"SELECT COUNT(*) FROM \$t WHERE idempotency_key = %s\", \$j['idempotency_key'])); \$v = str_replace('parse:', '', \$j['idempotency_key']); \$vid = \$wpdb->get_var(\$wpdb->prepare('SELECT id FROM ' . App\\Brainstormer\\Support\\Tables::name('source_versions') . ' WHERE uuid = %s', \$v)); \$c = \$wpdb->get_var(\$wpdb->prepare('SELECT COUNT(*) FROM ' . App\\Brainstormer\\Support\\Tables::name('source_chunks') . ' WHERE source_version_id = %d', \$vid)); \$d = \$wpdb->get_var(\$wpdb->prepare('SELECT COUNT(*) FROM (SELECT page, fragment_index FROM ' . App\\Brainstormer\\Support\\Tables::name('source_chunks') . ' WHERE source_version_id = %d GROUP BY page, fragment_index HAVING COUNT(*) > 1) x', \$vid)); echo \$j['status'] . ' jobs=' . \$n . ' chunks=' . \$c . ' dup=' . \$d;" 2>/dev/null)
[[ "$AFTER" == "succeeded jobs=1 chunks="* && "$AFTER" == *"dup=0" ]] && ok=1 || ok=0; result "H28 ponowienie: ten sam job → succeeded, bez duplikatów" $ok "$AFTER"

# 6. Usuwanie z potwierdzeniem
get "$ST" "$SRC_T/usun" >/dev/null
r=$(post "$ST" "$SRC_T/usun" --data-urlencode "_bstorm_nonce=$(nonce)" -d "confirm=zła nazwa"); [[ "$r" == 422* ]] && ok=1 || ok=0; result "H29 usunięcie bez poprawnego potwierdzenia -> 422" $ok "${r%% *}"
r=$(post "$ST" "$SRC_T/usun" --data-urlencode "_bstorm_nonce=$(nonce)" -d "confirm=timeout"); [[ "$r" == 303* ]] && ok=1 || ok=0; result "H30 usunięcie z potwierdzeniem -> 303" $ok "${r%% *}"
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$ST" "$SRC_T/wersje/1/pobierz"); [ "$c" = 404 ] && ok=1 || ok=0; result "H31 po usunięciu pobranie 404" $ok "$c"

echo "SUMMARY pass=$PASS fail=$FAIL"
[ "$FAIL" = 0 ]
