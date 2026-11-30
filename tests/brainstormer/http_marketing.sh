#!/usr/bin/env bash
# Testy HTTP etapu 10: Marketing Strategy — zakładka i moduł, utworzenie raportu bez UX (idempotentne), brak baseline
# widoczny, generowanie całości (fixture) przez kolejkę, podgląd z KPI/budżetem/kampanią, akceptacja zbiorcza,
# poprawka KPI (wartość rzeczywista bez źródła / ręczny baseline → 422), zapis budżetu bez zmian, CSRF, role,
# adres typu (raport marketingowy pod /ux i UX pod /marketing → 404), IDOR. Dane syntetyczne (TEST-S10H…).
# Użycie: bash tests/brainstormer/http_marketing.sh <plik_kont> <katalog_roboczy> <wrapper_wp_cli>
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
nonce() { grep -o 'name="_bstorm_nonce" value="[^"]*"' "$WORK/page.html" | head -1 | sed 's/.*value="//;s/"$//'; }
field() { grep -o "name=\"$1\" value=\"[^\"]*\"" "$WORK/page.html" | head -1 | sed 's/.*value="//;s/"$//'; }
get() { curl -s -o "$WORK/page.html" -D "$WORK/headers.txt" -w '%{http_code}' -b "$1" "$2"; }
post() {
  local jar="$1" url="$2"; shift 2
  curl -s -o "$WORK/page.html" -D "$WORK/headers.txt" -w '%{http_code}' -b "$jar" "$@" "$url" >"$WORK/code.txt"
  echo "$(cat "$WORK/code.txt") $(grep -i '^location:' "$WORK/headers.txt" | tr -d '\r' | cut -d' ' -f2)"
}
loc() { echo "$1" | cut -d' ' -f2 | sed 's/[?#].*//'; }
has() { grep -q -- "$1" "$WORK/page.html"; }
uuid() { python3 -I -c 'import uuid;print(uuid.uuid4())'; }
st() { python3 -I -c "import json,sys;print(json.load(open(sys.argv[1]))[sys.argv[2]])" "$WORK/state.json" "$1"; }
doc() { "$WPC" eval-file "$TESTS/strategy_fixture.php" state "$WORK/state.json" "$DOC" 2>/dev/null | python3 -I -c "import json,sys;print(json.load(sys.stdin)[sys.argv[1]])" "$1"; }

"$WPC" eval-file "$TESTS/marketing_fixture.php" setup "$WORK/state.json" >/dev/null 2>&1
P=$(st project); PB=$(st project_b); SNAP=$(st snapshot); SNAPB=$(st snapshot_b)
MK="$APP/projekty/$P/marketing"

ST="$WORK/st.jar"; VI="$WORK/vi.jar"
login bstorm_test_strategist "$ST"; login bstorm_test_viewer "$VI"

c=$(get "$ST" "$APP/marketing"); [ "$c" = 200 ] && has "TEST-S10H MKT A" && has "Raporty marketingowe: 0" && ok=1 || ok=0; result "H1 moduł Marketing Strategy: wybór projektu (licznik raportów)" $ok "$c"
c=$(get "$ST" "$MK"); [ "$c" = 200 ] && has 'aria-current="page"[^>]*>Marketing Strategy' && has "Brak raportu marketingowego" && has "Raport UX nie jest potrzebny" && has "value=\"$SNAP\"" && ok=1 || ok=0
result "H2 zakładka Marketing Strategy: stan pusty, wybór snapshotu, bez wymogu raportu UX" $ok "$c"
r=$(post "$ST" "$MK" -d "request_token=$(uuid)&snapshot=$SNAP"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "H3 CSRF: utworzenie bez nonce → 403" $ok "${r%% *}"
get "$ST" "$MK" >/dev/null; N=$(nonce); TOK=$(field request_token)
r=$(post "$ST" "$MK" --data-urlencode "_bstorm_nonce=$N" -d "request_token=$(uuid)&snapshot=$SNAPB"); [[ "$r" == 422* ]] && ok=1 || ok=0; result "H4 snapshot innego projektu → 422" $ok "${r%% *}"
r1=$(post "$ST" "$MK" --data-urlencode "_bstorm_nonce=$N" -d "request_token=$TOK&snapshot=$SNAP"); r2=$(post "$ST" "$MK" --data-urlencode "_bstorm_nonce=$N" -d "request_token=$TOK&snapshot=$SNAP")
DOC_URL=$(loc "$r1"); DOC="${DOC_URL##*/}"
[[ "$r1" == 303* ]] && [[ "$DOC_URL" == "$MK/"* ]] && [ "$(loc "$r2")" = "$DOC_URL" ] && [ "$(doc revisions)" = 1 ] && ok=1 || ok=0
result "H5 utworzenie raportu pod /marketing; podwójne wysłanie → ten sam dokument, r1" $ok "${r1%% *} ${r2%% *}"

c=$(get "$ST" "$DOC_URL"); [ "$c" = 200 ] && [ "$(grep -c 'href="#s-' "$WORK/page.html")" = 12 ] && has "Marketing Strategy · dokument" && has "Cele i baseline" && has "Brak baseline" && has "Brak danych o liczbie zapytań z WWW" && has "nie zero" && ok=1 || ok=0
result "H6 dokument: 12 sekcji, brak baseline jawny (nie zero), braki ze snapshotu" $ok "$c"
UXDOC=$("$WPC" eval-file "$TESTS/marketing_fixture.php" ux "$WORK/state.json" 2>/dev/null | tail -1)
c=$(get "$ST" "$APP/projekty/$P/ux/$DOC"); c2=$(get "$ST" "$MK/$UXDOC"); c3=$(get "$ST" "$APP/projekty/$P/ux/$UXDOC")
[ "$c" = 404 ] && [ "$c2" = 404 ] && [ "$c3" = 200 ] && ok=1 || ok=0; result "H7 typ w adresie: raport marketingowy pod /ux i raport UX pod /marketing → 404" $ok "$c $c2 $c3"
c=$(get "$ST" "$MK"); [ "$c" = 200 ] && [ "$(grep -c "href=\"$MK/" "$WORK/page.html")" -ge 1 ] && ! grep -q "$UXDOC" "$WORK/page.html" && ok=1 || ok=0; result "H8 lista raportów marketingowych nie zawiera raportu UX" $ok "$c"

get "$ST" "$DOC_URL" >/dev/null; N=$(nonce); GT=$(field request_token)
r=$(post "$VI" "$DOC_URL" --data-urlencode "_bstorm_nonce=$N" -d "do=generate&section=all&snapshot=$SNAP&request_token=$(uuid)"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "H9 viewer nie zleca generowania (403)" $ok "${r%% *}"
r=$(post "$ST" "$DOC_URL" --data-urlencode "_bstorm_nonce=$N" -d "do=generate&section=all&snapshot=$SNAP&request_token=$GT")
RUN_URL=$(loc "$r"); [[ "$r" == 303* ]] && [[ "$RUN_URL" == "$DOC_URL/generowanie/"* ]] && ok=1 || ok=0; result "H10 zlecenie generowania całości → przebieg w kolejce" $ok "${r%% *}"
"$WPC" bstorm jobs work --drain --timeout=60 >/dev/null 2>&1
c=$(get "$ST" "$RUN_URL"); [ "$c" = 200 ] && [ "$(grep -c '<article id="p-' "$WORK/page.html")" = 12 ] && has "Marketing Strategy · podgląd i akceptacja" && has "15 000 PLN" && has "kwartalnie" && has "Propozycja strategii (moduł)" && has "brak danych" && has "brak pomiaru" && [ "$(doc revisions)" = 1 ] && ok=1 || ok=0
result "H11 podgląd: 12 propozycji; budżet z walutą i okresem, KPI bez baseline i bez wyniku, oznaczenie propozycji modułu; dokument r1" $ok "$c"
N=$(nonce)
r1=$(post "$ST" "$RUN_URL" --data-urlencode "_bstorm_nonce=$N" -d "do=accept_all"); r2=$(post "$ST" "$RUN_URL" --data-urlencode "_bstorm_nonce=$N" -d "do=accept_all")
[[ "$r1" == 303* ]] && [[ "$r1" == *zaakceptowano* ]] && [[ "$r2" == 303* ]] && [ "$(doc revisions)" = 2 ] && ok=1 || ok=0; result "H12 akceptacja zbiorcza → r2; ponowne kliknięcie bez nowej rewizji" $ok "${r1%% *} ${r2%% *}"
c=$(get "$ST" "$DOC_URL"); [ "$c" = 200 ] && has "Lejek TOFU/MOFU/BOFU" && has "nie jest uruchamiana w systemach reklamowych" && has "prognozą, nie gwarancją" && ok=1 || ok=0; result "H13 dokument: lejek, kampania bez uruchamiania w systemach reklamowych, budżet jako prognoza" $ok "$c"

c=$(get "$ST" "$DOC_URL/sekcje/kpi"); [ "$c" = 200 ] && has 'name="blocks\[0\]\[kpis\]"' && has 'name="lock_version"' && ok=1 || ok=0; result "H14 formularz KPI z wersją i polem wierszy KPI" $ok "$c"
python3 -I "$TESTS/form_post.py" "$WORK/page.html" "$WORK/form.txt" "blocks[0][kpis]=Konwersja formularza | % | na czas kampanii |  | 3,5 | Benchmark | 2,1 | " >/dev/null
r=$(post "$ST" "$DOC_URL/sekcje/kpi" --data "@$WORK/form.txt"); [[ "$r" == 422* ]] && has "źródła pomiaru" && has 'href="#block-0"' && [ "$(doc revisions)" = 2 ] && ok=1 || ok=0; result "H15 wartość rzeczywista bez źródła → 422 z odnośnikiem do bloku" $ok "${r%% *}"
get "$ST" "$DOC_URL/sekcje/kpi" >/dev/null
python3 -I "$TESTS/form_post.py" "$WORK/page.html" "$WORK/form.txt" "blocks[0][kpis]=Konwersja formularza | % | na czas kampanii | 0 | 3,5 | Benchmark |  | " >/dev/null
r=$(post "$ST" "$DOC_URL/sekcje/kpi" --data "@$WORK/form.txt"); [[ "$r" == 422* ]] && has "nie zero" && [ "$(doc revisions)" = 2 ] && ok=1 || ok=0; result "H16 ręczny baseline bez faktu (np. 0) → 422" $ok "${r%% *}"
get "$ST" "$DOC_URL/sekcje/kpi" >/dev/null
python3 -I "$TESTS/form_post.py" "$WORK/page.html" "$WORK/form.txt" "blocks[0][kpis]=Konwersja formularza | % | na czas kampanii |  | 3,5 | Benchmark | 2,1 | GA4, marzec (syntetyczne)" >/dev/null
r=$(post "$ST" "$DOC_URL/sekcje/kpi" --data "@$WORK/form.txt"); get "$ST" "$DOC_URL" >/dev/null
[[ "$r" == 303* ]] && has "ręcznie: GA4, marzec (syntetyczne)" && has "3,5" && [ "$(doc revisions)" = 3 ] && ok=1 || ok=0; result "H17 wartość rzeczywista ze źródłem → r3; cel i wynik pokazane osobno" $ok "${r%% *}"
c=$(get "$ST" "$DOC_URL/sekcje/budget"); [ "$c" = 200 ] && has 'name="blocks\[0\]\[currency\]"' && has 'name="blocks\[0\]\[scenarios\]"' && ok=1 || ok=0; result "H18 formularz budżetu: waluta, okres, scenariusze" $ok "$c"
python3 -I "$TESTS/form_post.py" "$WORK/page.html" "$WORK/form.txt" >/dev/null
r=$(post "$ST" "$DOC_URL/sekcje/budget" --data "@$WORK/form.txt"); [[ "$r" == 303* ]] && [[ "$r" == *bez-zmian* ]] && [ "$(doc revisions)" = 3 ] && ok=1 || ok=0; result "H19 budżet bez zmian → brak nowej rewizji (round-trip kwot)" $ok "${r%% *}"
get "$ST" "$DOC_URL/sekcje/budget" >/dev/null
python3 -I "$TESTS/form_post.py" "$WORK/page.html" "$WORK/form.txt" "blocks[0][currency]=" >/dev/null
r=$(post "$ST" "$DOC_URL/sekcje/budget" --data "@$WORK/form.txt"); [[ "$r" == 422* ]] && [ "$(doc revisions)" = 3 ] && ok=1 || ok=0; result "H20 budżet bez waluty → 422" $ok "${r%% *}"
c=$(get "$VI" "$DOC_URL/sekcje/kpi"); [ "$c" = 200 ] && ! has 'name="lock_version"' && has "Tylko odczyt" && ok=1 || ok=0; result "H21 viewer: formularz poprawki niedostępny" $ok "$c"
c=$(get "$ST" "$DOC_URL/historia"); [ "$c" = 200 ] && has ">r3<" && has "Marketing Strategy" && ok=1 || ok=0; result "H22 historia rewizji r1…r3" $ok "$c"
c=$(get "$ST" "$APP/projekty/$PB/marketing/$DOC"); [ "$c" = 404 ] && ok=1 || ok=0; result "H23 IDOR: dokument A pod adresem projektu B → 404" $ok "$c"
login bstorm_test_noaccess "$WORK/na.jar"; c=$(get "$WORK/na.jar" "$DOC_URL"); { [ "$c" = 404 ] || [ "$c" = 403 ]; } && ok=1 || ok=0; result "H24 użytkownik bez dostępu → 403/404" $ok "$c"

"$WPC" eval-file "$TESTS/marketing_fixture.php" cleanup >/dev/null 2>&1
echo "WYNIK: PASS=$PASS FAIL=$FAIL"
[ "$FAIL" = 0 ]
