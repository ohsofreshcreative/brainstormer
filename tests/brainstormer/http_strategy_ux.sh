#!/usr/bin/env bash
# Testy HTTP etapu 09: UX Strategy — zakładka UX, utworzenie raportu (idempotentne), dokument z brakami i źródłami,
# generowanie całości (fixture) przez kolejkę, podgląd propozycji, akceptacja zbiorcza i podwójne kliknięcie,
# poprawka sekcji (bez zmian, konflikt wersji 409), historia i suma rewizji, CSRF, role, IDOR, metody, XSS.
# Dane syntetyczne (TEST-S09H…), usuwane na końcu.
# Użycie: bash tests/brainstormer/http_strategy_ux.sh <plik_kont> <katalog_roboczy> <wrapper_wp_cli>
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

"$WPC" eval-file "$TESTS/strategy_fixture.php" setup "$WORK/state.json" >/dev/null 2>&1
P=$(st project); PB=$(st project_b); SNAP=$(st snapshot); SNAPB=$(st snapshot_b)
UX="$APP/projekty/$P/ux"

ST="$WORK/st.jar"; VI="$WORK/vi.jar"
login bstorm_test_strategist "$ST"; login bstorm_test_viewer "$VI"

c=$(get "$ST" "$UX"); [ "$c" = 200 ] && has 'aria-current="page"[^>]*>UX Strategy' && has "Brak raportu UX" && has "Raport marketingowy nie jest potrzebny" && has "value=\"$SNAP\"" && ok=1 || ok=0
result "U1 zakładka UX Strategy: stan pusty, wybór snapshotu, bez wymogu marketingu" $ok "$c"
r=$(post "$ST" "$UX" -d "request_token=$(uuid)&snapshot=$SNAP"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "U2 CSRF: utworzenie bez nonce → 403" $ok "${r%% *}"
get "$ST" "$UX" >/dev/null; N=$(nonce); TOK=$(field request_token)
r=$(post "$ST" "$UX" --data-urlencode "_bstorm_nonce=$N" -d "request_token=$(uuid)&snapshot=$SNAPB"); [[ "$r" == 422* ]] && ok=1 || ok=0; result "U3 snapshot innego projektu → 422, nic nie utworzono" $ok "${r%% *}"
r1=$(post "$ST" "$UX" --data-urlencode "_bstorm_nonce=$N" -d "request_token=$TOK&snapshot=$SNAP"); r2=$(post "$ST" "$UX" --data-urlencode "_bstorm_nonce=$N" -d "request_token=$TOK&snapshot=$SNAP")
DOC_URL=$(loc "$r1"); DOC="${DOC_URL##*/}"
[[ "$r1" == 303* ]] && [ "$(loc "$r2")" = "$DOC_URL" ] && [[ "$r1" == *komunikat=ux-utworzono* ]] && [ "$(doc revisions)" = 1 ] && ok=1 || ok=0
result "U4 utworzenie raportu; podwójne wysłanie → ten sam dokument, rewizja 1" $ok "${r1%% *} ${r2%% *}"

c=$(get "$ST" "$DOC_URL"); [ "$c" = 200 ] && [ "$(grep -c 'href="#s-' "$WORK/page.html")" = 9 ] && has "Brak danych o ruchu mobilnym" && has "Cele, metoda i źródła" && has "Wygeneruj propozycję sekcji" && has 'id="generuj"' && ok=1 || ok=0
result "U5 dokument: 9 sekcji w spisie, braki widoczne, sekcja metody, akcje sekcji" $ok "$c"
! has '<img src=x' && ! has 'onerror=alert' && has "Cel zapytania" && ok=1 || ok=0; result "U6 XSS: znaczniki z tytułu wiedzy usunięte przy zapisie, w dokumencie tylko tekst" $ok ""
c=$(get "$VI" "$DOC_URL"); [ "$c" = 200 ] && ! has 'name="_bstorm_nonce"' && ! has "Popraw sekcję" && ok=1 || ok=0; result "U7 viewer-członek: odczyt bez formularzy" $ok "$c"

get "$ST" "$DOC_URL" >/dev/null; N=$(nonce); GT=$(field request_token)
r=$(post "$VI" "$DOC_URL" --data-urlencode "_bstorm_nonce=$N" -d "do=generate&section=all&snapshot=$SNAP&request_token=$(uuid)"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "U8 viewer nie zleca generowania (403)" $ok "${r%% *}"
r=$(post "$ST" "$DOC_URL" --data-urlencode "_bstorm_nonce=$N" -d "do=generate&section=all&snapshot=$SNAP&request_token=$GT")
RUN_URL=$(loc "$r"); [[ "$r" == 303* ]] && [[ "$r" == *komunikat=ux-zlecono* ]] && [[ "$RUN_URL" == "$DOC_URL/generowanie/"* ]] && ok=1 || ok=0; result "U9 zlecenie generowania całości → przebieg w kolejce" $ok "${r%% *}"
c=$(get "$ST" "$RUN_URL"); [ "$c" = 200 ] && has "Generowanie w kolejce" && ok=1 || ok=0; result "U10 podgląd przed wykonaniem: stan kolejki z bazy, dokument bez zmian" $ok "$c"
"$WPC" bstorm jobs work --drain --timeout=60 >/dev/null 2>&1
c=$(get "$ST" "$RUN_URL"); [ "$c" = 200 ] && [ "$(grep -c '<article id="p-' "$WORK/page.html")" = 9 ] && has "Zastosuj wszystkie oczekujące" && has "proto-persona" && has "Zmiany względem bieżącej treści" && [ "$(doc revisions)" = 1 ] && ok=1 || ok=0
result "U11 podgląd: 9 propozycji sekcji z diffem, persona oznaczona jako proto-persona, dokument nadal r1" $ok "$c"
N=$(nonce)
r=$(post "$VI" "$RUN_URL" --data-urlencode "_bstorm_nonce=$N" -d "do=accept_all"); [[ "$r" == 403* ]] && [ "$(doc revisions)" = 1 ] && ok=1 || ok=0; result "U12 viewer nie akceptuje (403)" $ok "${r%% *}"
r1=$(post "$ST" "$RUN_URL" --data-urlencode "_bstorm_nonce=$N" -d "do=accept_all"); r2=$(post "$ST" "$RUN_URL" --data-urlencode "_bstorm_nonce=$N" -d "do=accept_all")
[[ "$r1" == 303* ]] && [[ "$r1" == *ux-zaakceptowano* ]] && [[ "$r2" == 303* ]] && [ "$(doc revisions)" = 2 ] && ok=1 || ok=0; result "U13 akceptacja zbiorcza → r2; podwójne kliknięcie bez nowej rewizji" $ok "${r1%% *} ${r2%% *}"

c=$(get "$ST" "$DOC_URL/sekcje/personas"); [ "$c" = 200 ] && has 'name="lock_version"' && has 'name="blocks\[0\]\[basis\]"' && ok=1 || ok=0; result "U14 formularz poprawki sekcji z wersją i polami bloków" $ok "$c"
python3 -I "$TESTS/form_post.py" "$WORK/page.html" "$WORK/form.txt" >/dev/null
r=$(post "$ST" "$DOC_URL/sekcje/personas" --data "@$WORK/form.txt"); [[ "$r" == 303* ]] && [[ "$r" == *bez-zmian* ]] && [ "$(doc revisions)" = 2 ] && ok=1 || ok=0; result "U15 zapis bez zmian → brak nowej rewizji" $ok "${r%% *}"
python3 -I "$TESTS/form_post.py" "$WORK/page.html" "$WORK/form.txt" "blocks[0][name]=Persona poprawiona ręcznie" >/dev/null 2>&1 || true
get "$ST" "$DOC_URL/sekcje/personas" >/dev/null; python3 -I "$TESTS/form_post.py" "$WORK/page.html" "$WORK/form.txt" "blocks[0][name]=Persona poprawiona ręcznie" >/dev/null
cp "$WORK/form.txt" "$WORK/form_old.txt"
r=$(post "$ST" "$DOC_URL/sekcje/personas" --data "@$WORK/form.txt"); [[ "$r" == 303* ]] && [[ "$r" == *ux-zapisano* ]] && [ "$(doc revisions)" = 3 ] && ok=1 || ok=0; result "U16 poprawka sekcji → nowa rewizja r3" $ok "${r%% *}"
python3 -I - "$WORK/form_old.txt" <<'PY'
import sys
p = sys.argv[1]; s = open(p).read().replace('Persona%20poprawiona%20r%C4%99cznie', 'Inna%20wersja')
open(p, 'w').write(s)
PY
r=$(post "$ST" "$DOC_URL/sekcje/personas" --data "@$WORK/form_old.txt"); [[ "$r" == 409* ]] && has "Porównanie z bieżącą wersją" && has "Inna wersja" && [ "$(doc revisions)" = 3 ] && ok=1 || ok=0
result "U17 zapis na nieaktualnej wersji → 409 z porównaniem, treść zachowana w formularzu, nic nie zapisano" $ok "${r%% *}"
python3 -I "$TESTS/form_post.py" "$WORK/page.html" "$WORK/form.txt" "blocks[0][basis]=research" >/dev/null
r=$(post "$ST" "$DOC_URL/sekcje/personas" --data "@$WORK/form.txt"); [[ "$r" == 422* ]] && has 'href="#block-0"' && [ "$(doc revisions)" = 3 ] && ok=1 || ok=0; result "U18 persona z hipotez jako „badania” → 422 z odnośnikiem do bloku" $ok "${r%% *}"
get "$ST" "$DOC_URL/sekcje/summary" >/dev/null; python3 -I "$TESTS/form_post.py" "$WORK/page.html" "$WORK/form.txt" "new_title=Notatka <b>ręczna</b>" 'new_text=Tekst <script>alert(1)</script> & "cudzysłów"' >/dev/null
r=$(post "$ST" "$DOC_URL/sekcje/summary" --data "@$WORK/form.txt"); get "$ST" "$DOC_URL" >/dev/null
[[ "$r" == 303* ]] && ! has '<script>alert(1)' && ! has '<b>ręczna' && has 'Bez odwołań do wiedzy' && [ "$(doc revisions)" = 4 ] && ok=1 || ok=0; result "U18b XSS: ręczny blok bez znaczników HTML; blok bez źródeł oznaczony jako założenie" $ok "${r%% *}"
c=$(get "$VI" "$DOC_URL/sekcje/personas"); [ "$c" = 200 ] && ! has 'name="lock_version"' && has "Tylko odczyt" && ok=1 || ok=0; result "U19 viewer: formularz poprawki niedostępny" $ok "$c"

c=$(get "$ST" "$DOC_URL/historia"); [ "$c" = 200 ] && has ">r4<" && has ">r1<" && ok=1 || ok=0; result "U20 historia rewizji r1…r4" $ok "$c"
c=$(get "$ST" "$DOC_URL/historia/1"); [ "$c" = 200 ] && has "Suma SHA-256 zgodna" && has "tylko odczyt" && ok=1 || ok=0; result "U21 rewizja r1 tylko do odczytu, suma zgodna" $ok "$c"
c=$(get "$ST" "$DOC_URL/historia/99"); [ "$c" = 404 ] && ok=1 || ok=0; result "U22 nieistniejąca rewizja → 404" $ok "$c"

c=$(get "$ST" "$APP/projekty/$PB/ux/$DOC"); [ "$c" = 404 ] && ok=1 || ok=0; result "U23 IDOR: dokument A pod adresem projektu B → 404" $ok "$c"
c=$(get "$ST" "$APP/projekty/$PB/ux/$DOC/generowanie/${RUN_URL##*/}"); [ "$c" = 404 ] && ok=1 || ok=0; result "U24 IDOR: przebieg A pod adresem projektu B → 404" $ok "$c"
login bstorm_test_noaccess "$WORK/na.jar"; c=$(get "$WORK/na.jar" "$DOC_URL"); { [ "$c" = 404 ] || [ "$c" = 403 ]; } && ok=1 || ok=0; result "U25 użytkownik bez dostępu → 403/404" $ok "$c"
c=$(get "$ST" "$UX/$(uuid)"); c2=$(get "$ST" "$DOC_URL/sekcje/nieznana"); [ "$c" = 404 ] && [ "$c2" = 404 ] && ok=1 || ok=0; result "U26 nieznany dokument / sekcja → 404" $ok "$c $c2"
c=$(curl -s -o "$WORK/page.html" -w '%{http_code}' -b "$ST" -X DELETE "$DOC_URL"); c2=$(curl -s -o /dev/null -w '%{http_code}' -b "$ST" -X PUT --data "@$WORK/form.txt" "$DOC_URL/sekcje/personas")
[ "$(doc revisions)" = 4 ] && [ "$c" != 500 ] && [ "$c2" != 500 ] && ok=1 || ok=0; result "U27 metody DELETE/PUT nie zmieniają dokumentu (tylko POST z nonce zapisuje)" $ok "$c $c2"

"$WPC" eval-file "$TESTS/strategy_fixture.php" cleanup >/dev/null 2>&1
echo "WYNIK: PASS=$PASS FAIL=$FAIL"
[ "$FAIL" = 0 ]
