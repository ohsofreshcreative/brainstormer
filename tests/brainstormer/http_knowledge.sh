#!/usr/bin/env bash
# Testy HTTP etapu 04: moduł Wiedza — formularze z nonce, fakt wymaga źródła, source_ref spoza projektu,
# konflikt dwóch sesji (dwa niezależne logowania), odłożony zapis, porównanie rewizji, przegląd,
# snapshot po edycji, konflikt źródeł, IDOR i role. Dane syntetyczne (TEST-S04H…), sprzątane na końcu.
# Użycie: bash tests/brainstormer/http_knowledge.sh <plik_kont> <katalog_fixture> <katalog_roboczy> <wrapper_wp_cli>
set -u

ACCOUNTS="$1"
FIX="$2"
WORK="$3"
WPC="$4"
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
get() { curl -s -o "$WORK/page.html" -w '%{http_code}' -b "$1" "$2"; }
post() { # jar url args… → "kod location"
  local jar="$1" url="$2"; shift 2
  curl -s -o "$WORK/page.html" -D "$WORK/headers.txt" -w '%{http_code}' -b "$jar" "$@" "$url" >"$WORK/code.txt"
  echo "$(cat "$WORK/code.txt") $(grep -i '^location:' "$WORK/headers.txt" | tr -d '\r' | cut -d' ' -f2)"
}
loc() { echo "$1" | cut -d' ' -f2 | sed 's/?.*//'; }
has() { grep -q -- "$1" "$WORK/page.html"; }

create_project() { # jar name → url
  get "$1" "$APP/projekty/nowy" >/dev/null
  loc "$(post "$1" "$APP/projekty/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "name=$2" -d "industry=Test")"
}
upload() { get "$1" "$2/materialy" >/dev/null; post "$1" "$2/materialy" -F "_bstorm_nonce=$(nonce)" -F "file=@$3" >/dev/null; }
first_chunk() { get "$1" "$2/wiedza/nowy" >/dev/null; grep -o 'option value="chunk:[^"]*"' "$WORK/page.html" | sed -n "${3:-1}p" | sed 's/option value="//;s/"$//'; }

ST="$WORK/st.jar"; ST2="$WORK/st2.jar"; OP="$WORK/op.jar"; VI="$WORK/vi.jar"
login bstorm_test_strategist "$ST"; login bstorm_test_strategist "$ST2"; login bstorm_test_operator "$OP"; login bstorm_test_viewer "$VI"
VIEWER_ID=$(acc bstorm_test_viewer id)

A=$(create_project "$ST" "TEST-S04H Wiedza A")
B=$(create_project "$OP" "TEST-S04H Wiedza B")
upload "$ST" "$A" "$FIX/notes.txt"; upload "$OP" "$B" "$FIX/notes.txt"
"$WPC" bstorm jobs work --drain --timeout=30 >/dev/null 2>&1
K="$A/wiedza"

c=$(get "$ST" "$K"); [ "$c" = 200 ] && has 'data-state="empty"' && ok=1 || ok=0; result "W1 pusta baza wiedzy: 200 + stan empty" $ok "$c"
c=$(get "$ST" "$APP/wiedza"); [ "$c" = 200 ] && has "TEST-S04H Wiedza A" && ok=1 || ok=0; result "W2 /wiedza: wybór projektu" $ok "$c"

r=$(post "$ST" "$K/nowy" -d "type=gap&category=value&title=X&body=Y"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "W3 CSRF: zapis bez nonce → 403" $ok "${r%% *}"

get "$ST" "$K/nowy" >/dev/null; N=$(nonce)
r=$(post "$ST" "$K/nowy" --data-urlencode "_bstorm_nonce=$N" -d "type=fact&category=company" --data-urlencode "title=Fakt bez źródła" --data-urlencode "body=Treść")
[[ "$r" == 422* ]] && has 'id="k-refs-error"' && has 'aria-invalid="true"' && ok=1 || ok=0; result "W4 fakt bez źródła → 422 z komunikatem przy polu źródeł" $ok "${r%% *}"

CH_A=$(first_chunk "$ST" "$A" 2); CH_B=$(first_chunk "$OP" "$B" 2)
[ -n "$CH_A" ] && [ -n "$CH_B" ] && ok=1 || ok=0; result "W5 formularz: fragmenty materiałów do wyboru" $ok ""

get "$ST" "$K/nowy" >/dev/null
r=$(post "$ST" "$K/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" -d "type=fact&category=company" --data-urlencode "title=Klient chce skrócić ofertowanie" --data-urlencode "body=Ze spotkania." --data-urlencode "refs[]=$CH_B")
[[ "$r" == 422* ]] && has "nie istnieje w tym projekcie" && ok=1 || ok=0; result "W6 source_ref z innego projektu (podmieniony POST) → 422" $ok "${r%% *}"

get "$ST" "$K/nowy" >/dev/null
r=$(post "$ST" "$K/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" -d "type=fact&category=goals&confidence=high" --data-urlencode "title=Cel: skrócić ofertowanie <script>alert(1)</script>" --data-urlencode "body=Ze spotkania <img src=x onerror=alert(1)>." --data-urlencode "refs[]=$CH_A")
ITEM=$(loc "$r"); [[ "$r" == "303 $K/"* ]] && ok=1 || ok=0; result "W7 fakt ze źródłem zapisany (303)" $ok "${r%% *}"
get "$ST" "$ITEM" >/dev/null
has 'wiersze' && has 'Zażółć' && has 'Do przeglądu' && ok=1 || ok=0; result "W8 wpis: źródło z lokalizacją i cytatem, status do przeglądu" $ok ""
! has '<script>alert' && ! has '<img src=x' && ok=1 || ok=0; result "W9 XSS: znaczniki z tytułu/treści nie trafiają do HTML" $ok ""

# Konflikt dwóch sesji: dwa niezależne logowania otwierają tę samą wersję
get "$ST" "$ITEM/edycja" >/dev/null; N1=$(nonce); L1=$(field lock_version)
get "$ST2" "$ITEM/edycja" >/dev/null; N2=$(nonce); L2=$(field lock_version)
r=$(post "$ST" "$ITEM/edycja" --data-urlencode "_bstorm_nonce=$N1" -d "lock_version=$L1&base_revision=1&type=fact&category=goals" --data-urlencode "title=Cel: skrócić ofertowanie" --data-urlencode "body=SESJA-A: do 3 dni." --data-urlencode "refs[]=$CH_A")
[[ "$r" == 303*nowa-rewizja* ]] && ok=1 || ok=0; result "W10 sesja A zapisuje rewizję 2" $ok "${r%% *}"
r=$(post "$ST2" "$ITEM/edycja" --data-urlencode "_bstorm_nonce=$N2" -d "lock_version=$L2&base_revision=1&type=fact&category=goals" --data-urlencode "title=Cel: skrócić ofertowanie" --data-urlencode "body=SESJA-B: do 5 dni." --data-urlencode "refs[]=$CH_A")
PENDING=$(loc "$r"); [[ "$r" == 303*"/odlozone/"* ]] && ok=1 || ok=0; result "W11 sesja B na starej wersji → odłożony zapis (bez nadpisania)" $ok "${r%% *}"
c=$(get "$ST2" "$PENDING"); [ "$c" = 200 ] && has "SESJA-B" && has "SESJA-A" && has "Usunięto:" && has "Dodano:" && ok=1 || ok=0; result "W12 strona konfliktu: diff obu wersji" $ok "$c"
c=$(get "$ST" "$ITEM"); has "SESJA-A" && ! has "SESJA-B: do 5" && has "Odłożony zapis czeka" && ok=1 || ok=0; result "W13 wpis pokazuje wersję A i ostrzeżenie o odłożonym zapisie" $ok ""
get "$ST2" "$PENDING" >/dev/null
r=$(post "$ST2" "$PENDING" --data-urlencode "_bstorm_nonce=$(nonce)" -d "do=apply&lock_version=$(field lock_version)"); [[ "$r" == 303*zastosowano* ]] && ok=1 || ok=0; result "W14 zastosowanie wersji B jako rewizji 3" $ok "${r%% *}"
c=$(get "$ST" "$ITEM/porownaj?od=2&do=3"); [ "$c" = 200 ] && has "SESJA-A" && has "SESJA-B" && ok=1 || ok=0; result "W15 porównanie rewizji 2→3 (obie wersje w historii)" $ok "$c"

# Przegląd, snapshot, odczyt snapshotu po edycji
get "$ST" "$ITEM" >/dev/null
r=$(post "$ST" "$ITEM/przeglad" --data-urlencode "_bstorm_nonce=$(nonce)" -d "decision=approve&lock_version=1"); [[ "$r" == 409* ]] && ok=1 || ok=0; result "W16 decyzja przeglądu na nieaktualnej wersji → 409" $ok "${r%% *}"
get "$ST" "$ITEM" >/dev/null
r=$(post "$ST" "$ITEM/przeglad" --data-urlencode "_bstorm_nonce=$(nonce)" -d "decision=approve&lock_version=$(field lock_version)")
[[ "$r" == 303*zatwierdzono* ]] && ok=1 || ok=0; result "W17 zatwierdzenie rewizji 3" $ok "${r%% *}"
get "$ST" "$K/snapshoty" >/dev/null
r=$(post "$ST" "$K/snapshoty" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "label=TEST snapshot HTTP"); SNAP=$(loc "$r"); [[ "$r" == 303*"/snapshoty/"* ]] && ok=1 || ok=0; result "W18 utworzenie snapshotu" $ok "${r%% *}"
get "$ST" "$ITEM/edycja" >/dev/null
post "$ST" "$ITEM/edycja" --data-urlencode "_bstorm_nonce=$(nonce)" -d "lock_version=$(field lock_version)&base_revision=3&type=fact&category=goals" --data-urlencode "title=Cel: skrócić ofertowanie" --data-urlencode "body=PO-SNAPSHOCIE: do 2 dni." --data-urlencode "refs[]=$CH_A" >/dev/null
get "$ST" "$ITEM" >/dev/null; post "$ST" "$ITEM/przeglad" --data-urlencode "_bstorm_nonce=$(nonce)" -d "decision=approve&lock_version=$(field lock_version)" >/dev/null
c=$(get "$ST" "$SNAP"); [ "$c" = 200 ] && has "SESJA-B" && ! has "PO-SNAPSHOCIE" && has "Integralność potwierdzona" && has "Wiedza zmieniła się po utworzeniu" && ok=1 || ok=0
result "W19 snapshot po edycji: dawna treść (rew. 3), integralność OK, informacja o zmianie" $ok "$c"

# Konflikt źródeł
get "$ST" "$K/nowy" >/dev/null
r=$(post "$ST" "$K/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" -d "type=fact&category=goals" --data-urlencode "title=Cel: skrócić ofertowanie do tygodnia" --data-urlencode "body=Inne źródło." --data-urlencode "refs[]=$CH_A"); ITEM2=$(loc "$r")
get "$ST" "$ITEM2" >/dev/null
r=$(post "$ST" "$ITEM2/konflikt" --data-urlencode "_bstorm_nonce=$(nonce)" -d "other=${ITEM##*/}" --data-urlencode "description=Różne terminy w dwóch źródłach."); CONF=$(loc "$r")
[[ "$r" == 303*"/konflikty/"* ]] && ok=1 || ok=0; result "W20 zgłoszenie konfliktu źródeł" $ok "${r%% *}"
get "$ST" "$ITEM2" >/dev/null; has 'aria-disabled="true"' && has "Najpierw rozstrzygnij konflikt" && ok=1 || ok=0; result "W21 UI: zatwierdzenie zablokowane z wyjaśnieniem" $ok ""
r=$(post "$ST" "$ITEM2/przeglad" --data-urlencode "_bstorm_nonce=$(nonce)" -d "decision=approve&lock_version=$(field lock_version)"); [[ "$r" == 409* ]] && ok=1 || ok=0; result "W22 serwer: zatwierdzenie w konflikcie → 409" $ok "${r%% *}"
get "$ST" "$CONF" >/dev/null
r=$(post "$ST" "$CONF" --data-urlencode "_bstorm_nonce=$(nonce)" -d "resolution=keep_b&note="); [[ "$r" == 422* ]] && has 'id="resolution-note-error"' && ok=1 || ok=0; result "W23 rozstrzygnięcie bez uzasadnienia → 422" $ok "${r%% *}"
r=$(post "$ST" "$CONF" --data-urlencode "_bstorm_nonce=$(nonce)" -d "resolution=keep_b" --data-urlencode "note=Rewizja zatwierdzona jest nowsza."); [[ "$r" == 303*rozstrzygnieto* ]] && ok=1 || ok=0; result "W24 rozstrzygnięcie keep_b" $ok "${r%% *}"
get "$ST" "$ITEM2" >/dev/null; has "Odrzucony" && ok=1 || ok=0; result "W25 przegrany wpis odrzucony, nie usunięty" $ok ""

# IDOR i role
get "$OP" "$B/wiedza/nowy" >/dev/null
r=$(post "$OP" "$B/wiedza/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" -d "type=gap&category=value" --data-urlencode "title=Wpis B" --data-urlencode "body=B."); ITEM_B=$(loc "$r")
c=$(get "$ST" "$B/wiedza"); [ "$c" = 404 ] && ok=1 || ok=0; result "W26 IDOR: strateg → wiedza cudzego projektu 404" $ok "$c"
c=$(get "$ST" "$K/${ITEM_B##*/}"); [ "$c" = 404 ] && ok=1 || ok=0; result "W27 IDOR: wpis B przez URL projektu A → 404" $ok "$c"
c=$(get "$ST" "$K/snapshoty/${SNAP##*/}"); c2=$(get "$OP" "$B/wiedza/snapshoty/${SNAP##*/}"); [ "$c" = 200 ] && [ "$c2" = 404 ] && ok=1 || ok=0; result "W28 IDOR: snapshot A przez URL projektu B → 404" $ok "$c2"
c=$(get "$VI" "$K"); [ "$c" = 404 ] && ok=1 || ok=0; result "W29 viewer bez członkostwa → 404" $ok "$c"
get "$ST" "$A/czlonkowie" >/dev/null; post "$ST" "$A/czlonkowie" --data-urlencode "_bstorm_nonce=$(nonce)" -d "user_id=$VIEWER_ID&role=viewer" >/dev/null
c=$(get "$VI" "$K"); [ "$c" = 200 ] && ! has "Nowy wpis" && ok=1 || ok=0; result "W30 viewer-członek: odczyt bez akcji zapisu" $ok "$c"
c=$(get "$VI" "$ITEM/edycja"); [ "$c" = 403 ] && ok=1 || ok=0; result "W31 viewer-członek: edycja → 403" $ok "$c"
get "$VI" "$ITEM" >/dev/null; ! has 'name="decision"' && ok=1 || ok=0; result "W32 viewer-członek: brak przycisków przeglądu" $ok ""
r=$(post "$VI" "$ITEM/przeglad" --data-urlencode "_bstorm_nonce=$(nonce)" -d "decision=approve&lock_version=99"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "W33 viewer-członek: POST przeglądu odrzucony" $ok "${r%% *}"

# Materiał w użyciu nie może zostać usunięty
get "$ST" "$A/materialy" >/dev/null; SRC=$(grep -o "/materialy/[0-9a-f-]\{36\}" "$WORK/page.html" | head -1)
get "$ST" "$A$SRC/usun" >/dev/null; has "Nie można usunąć\|używany\|powiązania" && ok=1 || ok=0; result "W34 materiał używany przez wiedzę: usunięcie zablokowane" $ok ""

"$WPC" eval-file "$TESTS/cleanup_test_projects.php" TEST-S04H >/dev/null 2>&1
echo "SUMMARY pass=$PASS fail=$FAIL"
[ "$FAIL" = 0 ]
