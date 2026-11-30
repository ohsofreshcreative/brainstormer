#!/usr/bin/env bash
# Testy HTTP etapu 05: Propozycje AI (tryb fixture) — zgoda materiału na AI, zlecenie z nonce i tokenem żądania
# (powtórzenie = ten sam przebieg), worker w izolowanym procesie, przegląd i akceptacja propozycji, konflikt
# base_revision, anulowanie/ponowienie, walidacja formularza, role i IDOR. Dane syntetyczne (TEST-S05H…).
# Użycie: bash tests/brainstormer/http_ai.sh <plik_kont> <katalog_fixture> <katalog_roboczy> <wrapper_wp_cli>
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
post() {
  local jar="$1" url="$2"; shift 2
  curl -s -o "$WORK/page.html" -D "$WORK/headers.txt" -w '%{http_code}' -b "$jar" "$@" "$url" >"$WORK/code.txt"
  echo "$(cat "$WORK/code.txt") $(grep -i '^location:' "$WORK/headers.txt" | tr -d '\r' | cut -d' ' -f2)"
}
loc() { echo "$1" | cut -d' ' -f2 | sed 's/?.*//'; }
has() { grep -q -- "$1" "$WORK/page.html"; }
drain() { "$WPC" bstorm jobs work --drain --timeout=60 >/dev/null 2>&1; }
sql() { "$WPC" eval "global \$wpdb; echo \$wpdb->get_var(\"$1\");" 2>/dev/null; }

ST="$WORK/st.jar"; OP="$WORK/op.jar"; VI="$WORK/vi.jar"
login bstorm_test_strategist "$ST"; login bstorm_test_operator "$OP"; login bstorm_test_viewer "$VI"
VIEWER_ID=$(acc bstorm_test_viewer id)

get "$ST" "$APP/projekty/nowy" >/dev/null
A=$(loc "$(post "$ST" "$APP/projekty/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "name=TEST-S05H AI A" -d "industry=Test" --data-urlencode "brief=Brief syntetyczny.")")
get "$OP" "$APP/projekty/nowy" >/dev/null
B=$(loc "$(post "$OP" "$APP/projekty/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "name=TEST-S05H AI B" -d "industry=Test")")
get "$ST" "$A/materialy" >/dev/null; post "$ST" "$A/materialy" -F "_bstorm_nonce=$(nonce)" -F "file=@$FIX/notes.txt" >/dev/null
drain
AI="$A/ai"

c=$(get "$ST" "$AI"); [ "$c" = 200 ] && has "Tryb testowy FIXTURE" && has "AI live: <strong>nieskonfigurowane" && ok=1 || ok=0; result "Q1 widok AI: stan FIXTURE + live nieskonfigurowane" $ok "$c"
! has "SECRET" && ! has "api_key" && ok=1 || ok=0; result "Q2 widok nie zawiera nazw/wartości sekretów" $ok ""
TOKEN=$(field request_token)
r=$(post "$ST" "$AI" -d "kind=knowledge_synthesis&request_token=$TOKEN"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "Q3 CSRF: zlecenie bez nonce → 403" $ok "${r%% *}"
r=$(post "$ST" "$AI" --data-urlencode "_bstorm_nonce=$(get "$ST" "$AI" >/dev/null; nonce)" -d "kind=knowledge_synthesis&request_token=$(field request_token)")
[[ "$r" == 422* ]] && has "dopuść materiał do AI" && ok=1 || ok=0; result "Q4 brak materiałów z zgodą na AI → 422 z instrukcją" $ok "${r%% *}"

get "$ST" "$A/materialy" >/dev/null; SRC=$(grep -o "/materialy/[0-9a-f-]\{36\}" "$WORK/page.html" | head -1)
get "$ST" "$A$SRC" >/dev/null; has "Zezwól na użycie w AI" && ok=1 || ok=0; result "Q5 materiał: domyślnie bez zgody na AI" $ok ""
r=$(post "$ST" "$A$SRC" --data-urlencode "_bstorm_nonce=$(nonce)" -d "do=ai_allow"); [[ "$r" == 303*ai-dozwolone* ]] && ok=1 || ok=0; result "Q6 nadanie zgody na AI (POST + nonce)" $ok "${r%% *}"

# Wiedza zatwierdzona + snapshot
get "$ST" "$A/wiedza/nowy" >/dev/null; CH=$(grep -o 'option value="chunk:[^"]*"' "$WORK/page.html" | sed -n 2p | sed 's/option value="//;s/"$//')
r=$(post "$ST" "$A/wiedza/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" -d "type=fact&category=goals" --data-urlencode "title=Cel: 30% leadów" --data-urlencode "body=Cel syntetyczny." --data-urlencode "refs[]=$CH"); ITEM=$(loc "$r")
get "$ST" "$ITEM" >/dev/null; post "$ST" "$ITEM/przeglad" --data-urlencode "_bstorm_nonce=$(nonce)" -d "decision=approve&lock_version=$(field lock_version)" >/dev/null
get "$ST" "$A/wiedza/snapshoty" >/dev/null; SNAP=$(loc "$(post "$ST" "$A/wiedza/snapshoty" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "label=TEST snapshot")"); SNAP=${SNAP##*/}

get "$ST" "$AI" >/dev/null; N=$(nonce); TOKEN=$(field request_token)
r=$(post "$ST" "$AI" --data-urlencode "_bstorm_nonce=$N" -d "kind=section_ux&section=personas&request_token=$TOKEN")
[[ "$r" == 422* ]] && has 'id="ai-snapshot-error"' && ok=1 || ok=0; result "Q7 sekcja bez snapshotu → 422 przy polu snapshotu" $ok "${r%% *}"
r=$(post "$ST" "$AI" --data-urlencode "_bstorm_nonce=$N" -d "kind=knowledge_synthesis&snapshot=$SNAP&request_token=$TOKEN"); RUN=$(loc "$r")
[[ "$r" == 303*"/ai/"*zlecono* ]] && ok=1 || ok=0; result "Q8 zlecenie generowania → 303 na przebieg" $ok "${r%% *}"
r2=$(post "$ST" "$AI" --data-urlencode "_bstorm_nonce=$N" -d "kind=knowledge_synthesis&snapshot=$SNAP&request_token=$TOKEN")
[ "$(loc "$r2")" = "$RUN" ] && [ "$(sql "SELECT COUNT(*) FROM {\$wpdb->prefix}bstorm_jobs WHERE type = 'ai_generate' AND idempotency_key = 'ai:${RUN##*/}'")" = 1 ] && ok=1 || ok=0
result "Q9 ponowny POST (ten sam token) → ten sam przebieg, jeden job" $ok "$(loc "$r2")"
c=$(get "$ST" "$RUN"); [ "$c" = 200 ] && has 'data-state="loading"' && has "W kolejce" && has "Anuluj generowanie" && ok=1 || ok=0; result "Q10 przebieg przed workerem: stan loading z trwałym statusem" $ok "$c"
drain
c=$(get "$ST" "$RUN"); has "Zakończony" && has "knowledge_synthesis v1" && has "knowledge_synthesis.v1" && has "FIXTURE" && ok=1 || ok=0; result "Q11 po workerze (izolowany proces): zakończony, prompt v1, schemat, tryb FIXTURE" $ok "$c"
PROPS=$(grep -o "/ai/propozycje/[0-9a-f-]\{36\}" "$WORK/page.html" | sort -u)
[ "$(echo "$PROPS" | wc -l | tr -d ' ')" = 3 ] && ok=1 || ok=0; result "Q12 trzy propozycje w przebiegu" $ok ""
P_NEW=$(echo "$PROPS" | sed -n 1p); P_UPD=""
for p in $PROPS; do get "$ST" "$A$p" >/dev/null; has "Zmiana istniejącego wpisu" && P_UPD=$p; done
for p in $PROPS; do get "$ST" "$A$p" >/dev/null; has "Nowy wpis" && P_NEW=$p && break; done
c=$(get "$ST" "$A$P_NEW"); [ "$c" = 200 ] && has "FIXTURE — wynik syntetyczny" && has "Źródła zweryfikowano" && has "Zastosuj jako rewizję do przeglądu" && ok=1 || ok=0; result "Q13 propozycja: tryb, źródła z cytatem, akcja akceptacji" $ok "$c"
r=$(post "$ST" "$A$P_NEW" --data-urlencode "_bstorm_nonce=$(nonce)" -d "do=accept" --data-urlencode "title=Poprawiony tytuł z propozycji" --data-urlencode "body=$(grep -o '<textarea[^>]*id="proposal-body"[^>]*>[^<]*' "$WORK/page.html" | sed 's/.*>//')")
[[ "$r" == 303*zaakceptowano* ]] && ok=1 || ok=0; result "Q14 akceptacja z poprawką → 303" $ok "${r%% *}"
get "$ST" "$A$P_NEW" >/dev/null; NEWITEM=$(grep -o "/wiedza/[0-9a-f-]\{36\}" "$WORK/page.html" | head -1)
c=$(get "$ST" "$A$NEWITEM"); has "Poprawiony tytuł z propozycji" && has "Do przeglądu" && has "Propozycja AI" && ok=1 || ok=0; result "Q15 zastosowano jako rewizję do przeglądu (nie zatwierdzono)" $ok "$c"
get "$ST" "$A$P_NEW" >/dev/null; ! has 'name="do" value="accept"' && ok=1 || ok=0; result "Q16a po akceptacji brak akcji akceptacji w UI" $ok ""
r=$(post "$ST" "$A$P_NEW" --data-urlencode "_bstorm_nonce=$(get "$ST" "$AI" >/dev/null; nonce)" -d "do=accept"); [[ "$r" == 409* ]] && ok=1 || ok=0; result "Q16b ponowna akceptacja (podmieniony POST) → 409" $ok "${r%% *}"

# Konflikt base_revision: ręczna edycja wpisu po wygenerowaniu
get "$ST" "$ITEM/edycja" >/dev/null
post "$ST" "$ITEM/edycja" --data-urlencode "_bstorm_nonce=$(nonce)" -d "lock_version=$(field lock_version)&base_revision=1&type=fact&category=goals" --data-urlencode "title=Cel: ręczny" --data-urlencode "body=RĘCZNA ZMIANA." --data-urlencode "refs[]=$CH" >/dev/null
c=$(get "$ST" "$A$P_UPD"); has "akceptacja zakończy się konfliktem" && ok=1 || ok=0; result "Q17 propozycja zmiany pokazuje nieaktualną bazę przed akcją" $ok "$c"
r=$(post "$ST" "$A$P_UPD" --data-urlencode "_bstorm_nonce=$(nonce)" -d "do=accept"); [[ "$r" == 409* ]] && has "nic nie zostało nadpisane" && has 'data-state="stale"' && ok=1 || ok=0
result "Q18 akceptacja po zmianie base_revision → 409 konflikt" $ok "${r%% *}"
get "$ST" "$ITEM" >/dev/null; has "RĘCZNA ZMIANA." && ok=1 || ok=0; result "Q19 ręczna zmiana nienadpisana" $ok ""
r=$(post "$ST" "$A$P_UPD" --data-urlencode "_bstorm_nonce=$(get "$ST" "$A$P_UPD" >/dev/null; nonce)" -d "do=reject" --data-urlencode "note=nieaktualna"); [[ "$r" == 303*odrzucono-propozycje* ]] && ok=1 || ok=0; result "Q20 odrzucenie propozycji w konflikcie" $ok "${r%% *}"

# Anulowanie i ponowienie
get "$ST" "$AI" >/dev/null
r=$(post "$ST" "$AI" --data-urlencode "_bstorm_nonce=$(nonce)" -d "kind=discovery_questions&snapshot=$SNAP&request_token=$(field request_token)"); RUN2=$(loc "$r")
get "$ST" "$RUN2" >/dev/null; r=$(post "$ST" "$RUN2" --data-urlencode "_bstorm_nonce=$(nonce)" -d "do=cancel"); [[ "$r" == 303*anulowano* ]] && ok=1 || ok=0; result "Q21 anulowanie zakolejkowanego" $ok "${r%% *}"
drain; get "$ST" "$RUN2" >/dev/null; has "Anulowany" && has "Ponów (ten sam przebieg)" && ok=1 || ok=0; result "Q22 worker nie wykonał anulowanego; dostępne ponowienie" $ok ""
r=$(post "$ST" "$RUN2" --data-urlencode "_bstorm_nonce=$(nonce)" -d "do=retry"); drain; get "$ST" "$RUN2" >/dev/null
[[ "$r" == 303*ponowiono-ai* ]] && has "Zakończony" && [ "$(sql "SELECT COUNT(*) FROM {\$wpdb->prefix}bstorm_jobs WHERE idempotency_key = 'ai:${RUN2##*/}'")" = 1 ] && ok=1 || ok=0
result "Q23 ponowienie: ten sam job zakończony" $ok "${r%% *}"
P_Q=$(grep -o "/ai/propozycje/[0-9a-f-]\{36\}" "$WORK/page.html" | head -1)
get "$ST" "$A$P_Q" >/dev/null; has "Brak sesji Discovery" && ! has "Dodaj pytanie do sesji" && ok=1 || ok=0; result "Q24 pytanie Discovery bez sesji w projekcie: wyjaśnienie zamiast akceptacji" $ok ""

# Role i IDOR
c=$(get "$VI" "$AI"); [ "$c" = 404 ] && ok=1 || ok=0; result "Q25 viewer bez członkostwa → 404" $ok "$c"
get "$ST" "$A/czlonkowie" >/dev/null; post "$ST" "$A/czlonkowie" --data-urlencode "_bstorm_nonce=$(nonce)" -d "user_id=$VIEWER_ID&role=viewer" >/dev/null
c=$(get "$VI" "$AI"); [ "$c" = 200 ] && ! has 'name="request_token"' && has "Masz dostęp tylko do odczytu" && ok=1 || ok=0; result "Q26 viewer-członek: odczyt bez formularza" $ok "$c"
r=$(post "$VI" "$AI" --data-urlencode "_bstorm_nonce=$(nonce)" -d "kind=knowledge_synthesis&snapshot=$SNAP&request_token=$(python3 -c 'import uuid;print(uuid.uuid4())')"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "Q27 viewer-członek: POST zlecenia → 403" $ok "${r%% *}"
get "$VI" "$A$P_Q" >/dev/null; ! has 'name="do"' && ok=1 || ok=0; result "Q28 viewer-członek: brak akcji decyzji" $ok ""
c=$(get "$ST" "$B/ai"); [ "$c" = 404 ] && ok=1 || ok=0; result "Q29 IDOR: AI cudzego projektu → 404" $ok "$c"
c=$(get "$OP" "$B/ai/propozycje/${P_Q##*/}"); c2=$(get "$OP" "$B/ai/${RUN##*/}"); [ "$c" = 404 ] && [ "$c2" = 404 ] && ok=1 || ok=0; result "Q30 IDOR: propozycja/przebieg A przez URL projektu B → 404" $ok "$c/$c2"
r=$(post "$ST" "$AI" --data-urlencode "_bstorm_nonce=$(get "$ST" "$AI" >/dev/null; nonce)" -d "kind=run_shell&request_token=$(field request_token)"); [[ "$r" == 422* ]] && ok=1 || ok=0; result "Q31 nieznany generator (podmieniony POST) → 422" $ok "${r%% *}"

"$WPC" eval-file "$TESTS/cleanup_test_projects.php" TEST-S05H >/dev/null 2>&1
echo "SUMMARY pass=$PASS fail=$FAIL"
[ "$FAIL" = 0 ]
