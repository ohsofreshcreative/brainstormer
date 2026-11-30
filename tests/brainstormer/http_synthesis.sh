#!/usr/bin/env bash
# Testy HTTP etapu 08: Synteza Discovery i przegląd wiedzy — zakładka Synteza, utworzenie syntezy (idempotentne),
# przegląd z pochodzeniem, edycja (wersja, nieznane źródło), akceptacja i podwójne kliknięcie, odrzucenie sprzeczności
# bez uzasadnienia, decyzja zbiorcza, snapshot do strategii, CSRF, role, IDOR, XSS.
# Dane syntetyczne (TEST-S08H…), usuwane na końcu.
# Użycie: bash tests/brainstormer/http_synthesis.sh <plik_kont> <katalog_roboczy> <wrapper_wp_cli>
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
# Propozycja z bieżącej listy: $1 rodzaj, $2 fragment tytułu/treści, $3 pole (uuid|version|status)
prop() { "$WPC" eval-file "$TESTS/synthesis_fixture.php" proposals "$WORK/state.json" "$RUN" 2>/dev/null | python3 -I -c "
import json,sys
for p in json.load(sys.stdin):
    if p['kind']==sys.argv[1] and sys.argv[2] in p['title']+p['body']:
        print(p[sys.argv[3]]); break" "$1" "$2" "$3"; }

"$WPC" eval-file "$TESTS/synthesis_fixture.php" setup "$WORK/state.json" >/dev/null 2>&1
P=$(python3 -I -c "import json,sys;print(json.load(open(sys.argv[1]))['project'])" "$WORK/state.json")
PB=$(python3 -I -c "import json,sys;print(json.load(open(sys.argv[1]))['project_b'])" "$WORK/state.json")
SYN="$APP/projekty/$P/synteza"

ST="$WORK/st.jar"; VI="$WORK/vi.jar"
login bstorm_test_strategist "$ST"; login bstorm_test_viewer "$VI"

c=$(get "$ST" "$SYN"); [ "$c" = 200 ] && has 'aria-current="page"[^>]*>Synteza' && has "FigJam: wymiana plikowa, live niezweryfikowana" && has 'name="sessions\[\]"' && has "Jeszcze nie utworzono syntezy" && ok=1 || ok=0
result "H1 zakładka Synteza: wybór sesji, stan pusty, jawny status FigJam" $ok "$c"
r=$(post "$ST" "$SYN" -d "request_token=$(uuid)"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "H2 CSRF: synteza bez nonce → 403" $ok "${r%% *}"
get "$ST" "$SYN" >/dev/null; N=$(nonce); TOK=$(field request_token)
r1=$(post "$ST" "$SYN" --data-urlencode "_bstorm_nonce=$N" -d "request_token=$TOK"); r2=$(post "$ST" "$SYN" --data-urlencode "_bstorm_nonce=$N" -d "request_token=$TOK")
RUN_URL=$(loc "$r1"); RUN="${RUN_URL##*/}"
[[ "$r1" == 303* ]] && [ "$(loc "$r2")" = "$RUN_URL" ] && [[ "$r1" == *komunikat=synteza-gotowa* ]] && ok=1 || ok=0
result "H3 utworzenie syntezy; podwójne wysłanie → ten sam przebieg" $ok "${r1%% *} ${r2%% *}"
get "$ST" "$SYN" >/dev/null; [ "$(grep -c "$SYN/[0-9a-f-]\{36\}\"" "$WORK/page.html")" = 1 ] && ok=1 || ok=0; result "H4 lista syntez: jeden przebieg" $ok ""

c=$(get "$ST" "$RUN_URL"); [ "$c" = 200 ] && has "Podsumowanie" && has "Sprzeczność: Jaki jest budżet" && has "„120 tys. zł”" && has "FigJam node 11:4" && has "Pochodzenie" && has "Nieznane źródło odpowiedzi" && has "Pytanie uzupełniające" && ok=1 || ok=0
result "H5 przegląd: podsumowanie, sprzeczność z obiema wersjami, pochodzenie z node FigJam, flagi, pytania uzupełniające" $ok "$c"
has '&lt;img src=x onerror=alert(1)&gt;' && ! has '<img src=x' && ok=1 || ok=0; result "H6 XSS: treść odpowiedzi escapowana" $ok ""
c=$(get "$ST" "$RUN_URL?rodzaj=gap"); [ "$c" = 200 ] && has "Brak: Kto podejmuje" && ! has "Sprzeczność: Jaki" && ok=1 || ok=0; result "H7 filtr rodzaju (braki)" $ok "$c"

c=$(get "$VI" "$RUN_URL"); [ "$c" = 200 ] && ! has 'name="single"' && ! has 'name="_bstorm_nonce"' && ok=1 || ok=0; result "H8 viewer-członek: odczyt bez formularzy decyzji" $ok "$c"
GOAL=$(prop insight "Więcej zapytań" uuid)
get "$ST" "$RUN_URL" >/dev/null; N=$(nonce)
r=$(post "$VI" "$RUN_URL" --data-urlencode "_bstorm_nonce=$N" -d "single=accept:$GOAL"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "H9 viewer nie akceptuje (cudzy nonce → 403)" $ok "${r%% *}"
c=$(get "$VI" "$RUN_URL/$GOAL"); [ "$c" = 403 ] && ok=1 || ok=0; result "H10 viewer: formularz edycji → 403" $ok "$c"
c=$(get "$ST" "$APP/projekty/$PB/synteza/$RUN"); [ "$c" = 404 ] && ok=1 || ok=0; result "H11 IDOR: synteza projektu A pod adresem projektu B → 404" $ok "$c"
login bstorm_test_noaccess "$WORK/na.jar"; c=$(get "$WORK/na.jar" "$RUN_URL"); [ "$c" = 404 ] || [ "$c" = 403 ] && ok=1 || ok=0; result "H12 użytkownik bez dostępu → 403/404" $ok "$c"
c=$(get "$ST" "$RUN_URL/$(uuid)"); [ "$c" = 404 ] && ok=1 || ok=0; result "H13 nieznana propozycja → 404" $ok "$c"

c=$(get "$ST" "$RUN_URL/$GOAL"); V=$(field version); [ "$c" = 200 ] && has 'name="refs\[\]"' && [ "$V" = 1 ] && ok=1 || ok=0; result "H14 formularz edycji z wersją i źródłami" $ok "$c"
N=$(nonce)
r=$(post "$ST" "$RUN_URL/$GOAL" --data-urlencode "_bstorm_nonce=$N" -d "version=1&type=fact&category=goals&refs_present=1" --data-urlencode "title=Cel strony" --data-urlencode "body=Więcej zapytań ofertowych z formularza." --data-urlencode "refs[]=answer:$(uuid)")
[[ "$r" == 422* ]] && has "nie istnieje w tym projekcie" && has 'aria-invalid="true"' && ok=1 || ok=0; result "H15 edycja z nieznanym źródłem → 422 z błędem pola" $ok "${r%% *}"
get "$ST" "$RUN_URL/$GOAL" >/dev/null; REF=$(grep -o 'value="answer:[0-9a-f-]*" selected' "$WORK/page.html" | head -1 | sed 's/value="//;s/" selected//')
r=$(post "$ST" "$RUN_URL/$GOAL" --data-urlencode "_bstorm_nonce=$N" -d "version=1&type=fact&category=goals&refs_present=1" --data-urlencode "title=Cel strony: zapytania" --data-urlencode "body=Więcej zapytań ofertowych z formularza." --data-urlencode "refs[]=$REF")
[[ "$r" == 303* ]] && [[ "$r" == *synteza-zapisano* ]] && [ "$(prop insight "Więcej zapytań" version)" = 2 ] && ok=1 || ok=0; result "H16 edycja zapisana (wersja 2)" $ok "${r%% *}"
r=$(post "$ST" "$RUN_URL/$GOAL" --data-urlencode "_bstorm_nonce=$N" -d "version=1&type=fact&category=goals&refs_present=1" --data-urlencode "title=Inny tytuł" --data-urlencode "body=X y z" --data-urlencode "refs[]=$REF")
[[ "$r" == 409* ]] && has "zmieniła się od otwarcia formularza" && ok=1 || ok=0; result "H17 edycja na nieaktualnej wersji → 409" $ok "${r%% *}"

r=$(post "$ST" "$RUN_URL" --data-urlencode "_bstorm_nonce=$N" -d "single=accept:$GOAL&versions[$GOAL]=1"); [[ "$r" == 409* ]] && has "zmieniona od otwarcia strony" && ok=1 || ok=0
result "H18 akceptacja ze starą wersją widoku → 409, nic nie zapisano" $ok "${r%% *}"
r1=$(post "$ST" "$RUN_URL" --data-urlencode "_bstorm_nonce=$N" -d "single=accept:$GOAL&versions[$GOAL]=2")
r2=$(post "$ST" "$RUN_URL" --data-urlencode "_bstorm_nonce=$N" -d "single=accept:$GOAL&versions[$GOAL]=2")
[[ "$r1" == 303*synteza-zaakceptowano* ]] && [[ "$r2" == 303*synteza-juz* ]] && [ "$(prop insight "Więcej zapytań" status)" = accepted ] && ok=1 || ok=0
result "H19 akceptacja + podwójne kliknięcie → „już zapisano”, bez duplikatu" $ok "${r1%% *} ${r2%% *}"
get "$ST" "$APP/projekty/$P/wiedza" >/dev/null; [ "$(grep -c 'Cel strony: zapytania' "$WORK/page.html")" -ge 1 ] && ok=1 || ok=0; result "H20 wpis w module Wiedza (jedna pozycja)" $ok ""

CON=$(prop contradiction "budżet" uuid)
r=$(post "$ST" "$RUN_URL" --data-urlencode "_bstorm_nonce=$N" -d "single=reject:$CON&versions[$CON]=1"); [[ "$r" == 422* ]] && has "wymaga uzasadnienia" && has 'role="alert"' && ok=1 || ok=0
result "H21 odrzucenie sprzeczności bez uzasadnienia → 422" $ok "${r%% *}"
FIG=$(prop insight "120 tys" uuid); F2=$(prop followup "Kto podejmuje" uuid); F3=$(prop followup "Która odpowiedź" uuid); GAP=$(prop gap "Kto podejmuje" uuid)
r=$(post "$ST" "$RUN_URL" --data-urlencode "_bstorm_nonce=$N" -d "single=reject:$FIG&versions[$FIG]=1" --data-urlencode "notes[$FIG]=Bez potwierdzenia klienta"); [[ "$r" == 303*synteza-odrzucono* ]] && ok=1 || ok=0
result "H22 odrzucenie z uzasadnieniem" $ok "${r%% *}"
r=$(post "$ST" "$RUN_URL" --data-urlencode "_bstorm_nonce=$N" -d "action_type=batch_accept&selected[]=$CON&selected[]=$F2&selected[]=$F3&selected[]=$GAP&selected[]=$GOAL&versions[$CON]=1&versions[$F2]=1&versions[$F3]=1&versions[$GAP]=1&versions[$GOAL]=2")
[[ "$r" == 303*wynik=1* ]] && ok=1 || ok=0; result "H23 decyzja zbiorcza → przekierowanie z wynikiem" $ok "${r%% *}"
get "$ST" "$(echo "$r" | cut -d' ' -f2)" >/dev/null; has "Wynik decyzji zbiorczej" && [ "$(grep -c 'Zaakceptowano' "$WORK/page.html")" -ge 4 ] && has "Już rozstrzygnięta" && ok=1 || ok=0
result "H24 wynik zbiorczy: 4 zaakceptowane, wcześniej zaakceptowana bez zmian" $ok ""
get "$ST" "$(echo "$r" | cut -d' ' -f2)" >/dev/null; ! has "Wynik decyzji zbiorczej" && ok=1 || ok=0; result "H25 wynik zbiorczy pokazany jednorazowo" $ok ""

get "$ST" "$RUN_URL" >/dev/null
r=$(post "$ST" "$SYN/snapshot" -d "run=$RUN"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "H26 CSRF: snapshot bez nonce → 403" $ok "${r%% *}"
c=$(get "$ST" "$SYN/snapshot"); [ "$c" = 405 ] && ok=1 || ok=0; result "H27 snapshot przez GET → 405" $ok "$c"
get "$ST" "$RUN_URL" >/dev/null
r=$(post "$ST" "$SYN/snapshot" --data-urlencode "_bstorm_nonce=$(nonce)" -d "run=$RUN" --data-urlencode "label=TEST strategia HTTP"); SNAP=$(echo "$r" | cut -d' ' -f2)
c=$(get "$ST" "$SNAP"); [[ "$r" == 303*snapshot-strategia* ]] && [ "$c" = 200 ] && has "Snapshot do strategii" && has "Sprzeczności (zatwierdzone jako jawne)" && has "Sprzeczność: Jaki jest budżet" && has "Pytania uzupełniające" && has "Kto podejmuje decyzję zakupową?" && ! has "120 tys. zł</div>" && has "suma SHA-256 zgodna" && ok=1 || ok=0
result "H28 snapshot do strategii: zatwierdzona wiedza, sprzeczność, braki; bez odrzuconych" $ok "${r%% *} $c"
get "$ST" "$APP/projekty/$P/wiedza/snapshoty" >/dev/null; has "do strategii" && ok=1 || ok=0; result "H29 lista snapshotów oznacza snapshot do strategii" $ok ""
c=$(get "$VI" "$SNAP"); [ "$c" = 200 ] && has "Snapshot do strategii" && ok=1 || ok=0; result "H30 viewer czyta snapshot" $ok "$c"

"$WPC" eval-file "$TESTS/synthesis_fixture.php" cleanup >/dev/null 2>&1
echo "SUMMARY pass=$PASS fail=$FAIL"
[ "$FAIL" = 0 ]
