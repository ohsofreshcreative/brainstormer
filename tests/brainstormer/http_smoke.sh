#!/usr/bin/env bash
# Smoke HTTP etapu 01: logowanie/wylogowanie, odrzucenie nieautoryzowanych requestów, read-only, import operatora.
# Użycie: bash tests/brainstormer/http_smoke.sh <plik_kont_testowych> <katalog_roboczy_poza_repo>
# Hasła czytane z pliku prywatnego, nigdy nie są wypisywane.
set -u

ACCOUNTS="$1"
WORK="$2"
BASE="${BSTORM_BASE_URL:-http://brainstormer.local}"
mkdir -p "$WORK"
PASS=0
FAIL=0

result() { # name ok detail
  if [ "$2" = 1 ]; then PASS=$((PASS + 1)); echo "PASS $1 $3"; else FAIL=$((FAIL + 1)); echo "FAIL $1 $3"; fi
}

pw() { python3 -I -c "import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]]['password'])" "$ACCOUNTS" "$1"; }

login() { # login jar
  rm -f "$2"
  curl -s -o /dev/null -c "$2" -b "wordpress_test_cookie=WP%20Cookie%20check" \
    --data-urlencode "log=$1" --data-urlencode "pwd=$(pw "$1")" \
    --data-urlencode "redirect_to=$BASE/brainstormer/postep" -d "testcookie=1&wp-submit=Zaloguj" \
    -w '%{http_code} %{redirect_url}' "$BASE/wp-login.php"
}

code() { curl -s -o "$WORK/body.html" -w '%{http_code}' "$@"; }

# 1. Anonim
c=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$BASE/brainstormer/postep")
[[ "$c" == "302 $BASE/brainstormer/logowanie" ]] && ok=1 || ok=0; result "S1 anonim /postep -> logowanie" $ok "$c"
c=$(code "$BASE/brainstormer/logowanie"); grep -q 'id="bstorm-login"' "$WORK/body.html" && [ "$c" = 200 ] && ok=1 || ok=0
result "S2 widok logowania 200 z formularzem" $ok "$c"
c=$(code "$BASE/wp-json/brainstormer/v1/progress"); [ "$c" = 401 ] && ok=1 || ok=0; result "S3 anonim REST GET -> 401" $ok "$c"
c=$(code -X POST "$BASE/wp-json/brainstormer/v1/progress/import"); [ "$c" = 401 ] && ok=1 || ok=0; result "S4 anonim REST import -> 401" $ok "$c"
c=$(code -X POST -d '_bstorm_nonce=x' "$BASE/brainstormer/postep"); [ "$c" = 302 ] && ok=1 || ok=0; result "S5 anonim POST import -> przekierowanie do logowania" $ok "$c"
c=$(code "$BASE/brainstormer/nieistnieje"); [ "$c" = 302 ] || [ "$c" = 404 ] && ok=1 || ok=0; result "S6 nieznana trasa bez wycieku" $ok "$c"

# 2. Złe hasło
rm -f "$WORK/bad.jar"
c=$(curl -s -o /dev/null -c "$WORK/bad.jar" -b "wordpress_test_cookie=WP%20Cookie%20check" -d "log=bstorm_test_viewer&pwd=zle-haslo&testcookie=1" -w '%{http_code}' "$BASE/wp-login.php")
grep -q wordpress_logged_in "$WORK/bad.jar" && ok=0 || ok=1; result "S7 złe hasło nie loguje" $ok "$c"

# 3. Viewer (read-only)
c=$(login bstorm_test_viewer "$WORK/viewer.jar"); [[ "$c" == 302* ]] && grep -q wordpress_logged_in "$WORK/viewer.jar" && ok=1 || ok=0
result "S8 logowanie viewer" $ok "${c%% *}"
c=$(code -b "$WORK/viewer.jar" "$BASE/brainstormer/postep")
n=$(grep -o 'data-stage="[0-9][0-9]"' "$WORK/body.html" | sort -u | wc -l | tr -d ' ')
[ "$c" = 200 ] && [ "$n" = 14 ] && ok=1 || ok=0; result "S9 viewer widzi panel z 14 etapami" $ok "$c etapy=$n"
grep -q '_bstorm_nonce' "$WORK/body.html" && ok=0 || ok=1; result "S10 viewer nie ma formularza importu" $ok ""
# Treść raportów (podsumowanie, testy, blokery) może zawierać „%” — sprawdzamy elementy panelu, nie cytowane raporty.
grep -q '%' <(sed -n '/bstorm-stages/,$p' "$WORK/body.html" | grep -v 'href=' | grep -v 'class="mt-2 break-words"' | grep -v 'class="break-words"') && ok=0 || ok=1; result "S11 brak procentów w panelu" $ok ""
VN=$(grep -o 'name="bstorm-rest-nonce" content="[^"]*"' "$WORK/body.html" | sed 's/.*content="//;s/"//')
c=$(code -b "$WORK/viewer.jar" -H "X-WP-Nonce: $VN" "$BASE/wp-json/brainstormer/v1/progress"); [ "$c" = 200 ] && ok=1 || ok=0
result "S12 viewer REST GET z nonce -> 200" $ok "$c"
c=$(code -b "$WORK/viewer.jar" "$BASE/wp-json/brainstormer/v1/progress"); [ "$c" = 401 ] && ok=1 || ok=0
result "S13 viewer REST GET bez nonce (CSRF) -> 401" $ok "$c"
before=$(curl -s -b "$WORK/viewer.jar" -H "X-WP-Nonce: $VN" "$BASE/wp-json/brainstormer/v1/progress" | python3 -I -c "import json,sys; print(json.load(sys.stdin)['last_import'])")
c=$(code -b "$WORK/viewer.jar" -H "X-WP-Nonce: $VN" -X POST "$BASE/wp-json/brainstormer/v1/progress/import"); [ "$c" = 403 ] && ok=1 || ok=0
result "S14 viewer REST import -> 403" $ok "$c"
c=$(code -b "$WORK/viewer.jar" -X POST -d "_bstorm_nonce=$VN" "$BASE/brainstormer/postep"); [ "$c" = 403 ] && ok=1 || ok=0
result "S15 viewer POST import formularzem -> 403" $ok "$c"
after=$(curl -s -b "$WORK/viewer.jar" -H "X-WP-Nonce: $VN" "$BASE/wp-json/brainstormer/v1/progress" | python3 -I -c "import json,sys; print(json.load(sys.stdin)['last_import'])")
[ "$before" = "$after" ] && ok=1 || ok=0; result "S16 viewer nie zmienił statusów" $ok ""

# 4. Strateg nie zapisuje statusu
login bstorm_test_strategist "$WORK/strat.jar" >/dev/null
code -b "$WORK/strat.jar" "$BASE/brainstormer/postep" >/dev/null
SN=$(grep -o 'name="bstorm-rest-nonce" content="[^"]*"' "$WORK/body.html" | sed 's/.*content="//;s/"//')
c=$(code -b "$WORK/strat.jar" -H "X-WP-Nonce: $SN" -X POST "$BASE/wp-json/brainstormer/v1/progress/import"); [ "$c" = 403 ] && ok=1 || ok=0
result "S17 strateg REST import -> 403" $ok "$c"

# 5. Konto bez dostępu
login bstorm_test_noaccess "$WORK/noacc.jar" >/dev/null
c=$(code -b "$WORK/noacc.jar" "$BASE/brainstormer/postep"); [ "$c" = 403 ] && ok=1 || ok=0; result "S18 subscriber /postep -> 403" $ok "$c"

# 6. Operator
login bstorm_test_operator "$WORK/op.jar" >/dev/null
c=$(code -b "$WORK/op.jar" "$BASE/brainstormer/postep")
FN=$(grep -o 'name="_bstorm_nonce" value="[^"]*"' "$WORK/body.html" | sed 's/.*value="//;s/"//')
[ -n "$FN" ] && ok=1 || ok=0; result "S19 operator widzi formularz importu" $ok "$c"
c=$(code -b "$WORK/op.jar" -X POST -d "_bstorm_nonce=zly" "$BASE/brainstormer/postep"); [ "$c" = 403 ] && ok=1 || ok=0
result "S20 operator POST ze złym nonce (CSRF) -> 403" $ok "$c"
c=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$WORK/op.jar" -X POST -d "_bstorm_nonce=$FN" "$BASE/brainstormer/postep")
[[ "$c" == "303 $BASE/brainstormer/postep?import=ok" ]] && ok=1 || ok=0; result "S21 operator import formularzem -> 303 ok" $ok "$c"
c=$(code -b "$WORK/op.jar" "$BASE/brainstormer/postep?import=ok")
grep -q 'data-stage="00" data-status="done"' "$WORK/body.html" && grep -q 'data-stage="13" data-status="pending"' "$WORK/body.html" && ok=1 || ok=0
result "S22 po imporcie: 00 done, 13 pending" $ok "$c"

# 7. Wylogowanie
LOGOUT=$(grep -o 'href="[^"]*action=logout[^"]*"' "$WORK/body.html" | head -1 | sed 's/href="//;s/"$//;s/&amp;/\&/g')
curl -s -o /dev/null -b "$WORK/op.jar" -c "$WORK/op.jar" "$LOGOUT"
c=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$WORK/op.jar" "$BASE/brainstormer/postep")
[[ "$c" == "302 $BASE/brainstormer/logowanie" ]] && ok=1 || ok=0; result "S23 po wylogowaniu /postep -> logowanie" $ok "$c"

echo "SUMMARY pass=$PASS fail=$FAIL"
[ "$FAIL" = 0 ]
