#!/usr/bin/env bash
# Testy HTTP etapu 06: Discovery Studio — sesja (cel/zakres/agenda), sekcje, pytania (dodanie, edycja = wersja,
# konflikt lock_version, kolejność, zestaw), zatwierdzenie, warsztat (stany odpowiedzi, konflikt wersji), sugestie braków,
# eksport snapshotu (zakres, SHA-256, nagłówki pobrania), duplikacja z/bez odpowiedzi, AI fixture → pytanie w sesji,
# CSRF, role i IDOR. Dane syntetyczne (TEST-S06H…), usuwane na końcu.
# Użycie: bash tests/brainstormer/http_discovery.sh <plik_kont> <katalog_roboczy> <wrapper_wp_cli>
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
get() { curl -s -o "$WORK/page.html" -w '%{http_code}' -b "$1" "$2"; }
post() {
  local jar="$1" url="$2"; shift 2
  curl -s -o "$WORK/page.html" -D "$WORK/headers.txt" -w '%{http_code}' -b "$jar" "$@" "$url" >"$WORK/code.txt"
  echo "$(cat "$WORK/code.txt") $(grep -i '^location:' "$WORK/headers.txt" | tr -d '\r' | cut -d' ' -f2)"
}
loc() { echo "$1" | cut -d' ' -f2 | sed 's/[?#].*//'; }
frag() { echo "$1" | sed -n 's/.*#q-//p'; }
has() { grep -q -- "$1" "$WORK/page.html"; }
drain() { "$WPC" bstorm jobs work --drain --timeout=60 >/dev/null 2>&1; }
sql() { "$WPC" eval "global \$wpdb; echo \$wpdb->get_var(\"$1\");" 2>/dev/null; }
uuid() { python3 -I -c 'import uuid;print(uuid.uuid4())'; }
# Akcja na stronie sesji: pobiera świeży nonce i wersję zestawu.
act() { local jar="$1"; shift; get "$jar" "$S" >/dev/null; post "$jar" "$S" --data-urlencode "_bstorm_nonce=$(nonce)" -d "set_version=$(field set_version)" "$@"; }
pos() { grep -o 'id="q-[0-9a-f-]\{36\}"' "$WORK/page.html" | sed 's/id="q-//;s/"$//' | grep -n -- "$1" | cut -d: -f1; }

ST="$WORK/st.jar"; OP="$WORK/op.jar"; VI="$WORK/vi.jar"
login bstorm_test_strategist "$ST"; login bstorm_test_operator "$OP"; login bstorm_test_viewer "$VI"
VIEWER_ID=$(acc bstorm_test_viewer id)

get "$ST" "$APP/projekty/nowy" >/dev/null
A=$(loc "$(post "$ST" "$APP/projekty/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "name=TEST-S06H Discovery A" -d "industry=Test" --data-urlencode "brief=Brief syntetyczny.")")
get "$OP" "$APP/projekty/nowy" >/dev/null
B=$(loc "$(post "$OP" "$APP/projekty/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "name=TEST-S06H Discovery B" -d "industry=Test")")
D="$A/discovery"

c=$(get "$ST" "$APP/discovery"); [ "$c" = 200 ] && has "TEST-S06H Discovery A" && ok=1 || ok=0; result "H1 wybór projektu w module Discovery" $ok "$c"
c=$(get "$ST" "$D"); [ "$c" = 200 ] && has "Nowa sesja\|Utwórz sesję" && has 'aria-current="page"' && ok=1 || ok=0; result "H2 zakładka Discovery projektu: lista + formularz sesji" $ok "$c"
r=$(post "$ST" "$D" --data-urlencode "title=Bez nonce"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "H3 CSRF: utworzenie sesji bez nonce → 403" $ok "${r%% *}"
get "$ST" "$D" >/dev/null; r=$(post "$ST" "$D" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "title=  "); [[ "$r" == 422* ]] && has 'aria-invalid="true"' && ok=1 || ok=0; result "H4 pusta nazwa sesji → 422 z błędem pola" $ok "${r%% *}"
get "$ST" "$D" >/dev/null
r=$(post "$ST" "$D" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "title=Warsztat HTTP" --data-urlencode "goal=Cel syntetyczny" --data-urlencode "scope=Strona WWW" --data-urlencode "agenda=10:00 Start")
S=$(loc "$r"); [[ "$r" == 303*sesja-utworzona* ]] && [[ "$S" =~ /discovery/[0-9a-f-]{36}$ ]] && ok=1 || ok=0; result "H5 utworzenie sesji → 303 na stronę sesji" $ok "${r%% *}"
get "$ST" "$S" >/dev/null; has "Cel syntetyczny" && has "10:00 Start" && has "Sesja nie ma jeszcze pytań" && ok=1 || ok=0; result "H6 sesja: cel/zakres/agenda + stan pusty" $ok ""

r=$(act "$ST" -d "do=section_add" --data-urlencode "section_title=Cele"); [[ "$r" == 303*sekcja-zapisana* ]] && ok=1 || ok=0; result "H7 dodanie sekcji" $ok "${r%% *}"
get "$ST" "$S" >/dev/null; SEC=$(grep -o 'id="s-[0-9a-f-]\{36\}"' "$WORK/page.html" | head -1 | sed 's/id="s-//;s/"$//')

get "$ST" "$S/pytania/nowe" >/dev/null; r=$(post "$ST" "$S/pytania/nowe" --data-urlencode "_bstorm_nonce=$(nonce)" -d "set_version=$(field set_version)&category=goals" --data-urlencode "text=")
[[ "$r" == 422* ]] && has "id=\"q-text-error\"\|aria-invalid=\"true\"" && ok=1 || ok=0; result "H8 pytanie bez treści → 422" $ok "${r%% *}"
get "$ST" "$S/pytania/nowe" >/dev/null; r=$(post "$ST" "$S/pytania/nowe" --data-urlencode "_bstorm_nonce=$(nonce)" -d "set_version=$(field set_version)&category=goals&section=$SEC" --data-urlencode "text=Jakie są cele strony?")
Q1=$(frag "$r"); get "$ST" "$S/pytania/nowe" >/dev/null; r2=$(post "$ST" "$S/pytania/nowe" --data-urlencode "_bstorm_nonce=$(nonce)" -d "set_version=$(field set_version)&category=goals&section=$SEC" --data-urlencode "text=Jakie KPI mierzycie?")
Q2=$(frag "$r2"); [[ "$r" == 303*pytanie-dodane* ]] && [[ "$Q1" =~ ^[0-9a-f-]{36}$ ]] && [[ "$Q2" =~ ^[0-9a-f-]{36}$ ]] && ok=1 || ok=0; result "H9 dwa pytania ręczne → 303 z kotwicą #q-UUID" $ok "${r%% *}"
get "$ST" "$S/pytania/nowe" >/dev/null; r=$(post "$ST" "$S/pytania/nowe" --data-urlencode "_bstorm_nonce=$(nonce)" -d "set_version=1&category=goals" --data-urlencode "text=Spóźnione?")
[[ "$r" == 409* ]] && has "zmieni" && ok=1 || ok=0; result "H10 dodanie na nieaktualnej wersji zestawu → 409" $ok "${r%% *}"

get "$ST" "$S/pytania/$Q1" >/dev/null; LOCK=$(field lock_version); N=$(nonce)
r=$(post "$ST" "$S/pytania/$Q1" --data-urlencode "_bstorm_nonce=$N" -d "lock_version=$LOCK&category=goals&section=$SEC" --data-urlencode "text=Jakie trzy cele ma strona?" --data-urlencode "change_note=doprecyzowanie")
get "$ST" "$S/pytania/$Q1" >/dev/null; [[ "$r" == 303*pytanie-zapisane* ]] && has "v2" && has "doprecyzowanie" && has "Jakie są cele strony?" && ok=1 || ok=0; result "H11 edycja → wersja 2, historia zawiera v1" $ok "${r%% *}"
r=$(post "$ST" "$S/pytania/$Q1" --data-urlencode "_bstorm_nonce=$N" -d "lock_version=$LOCK&category=goals" --data-urlencode "text=Stara karta")
[[ "$r" == 409* ]] && has "Konflikt zapisu" && has "Jakie trzy cele ma strona?" && has "Stara karta" && ok=1 || ok=0; result "H12 edycja na starej lock_version → 409, obie wersje widoczne" $ok "${r%% *}"

get "$ST" "$S" >/dev/null; before="$(pos "$Q1")/$(pos "$Q2")"
r=$(act "$ST" -d "do=down&question=$Q1"); get "$ST" "$S" >/dev/null; after="$(pos "$Q1")/$(pos "$Q2")"
[[ "$r" == 303*przesunieto* ]] && [ "$before" = "1/2" ] && [ "$after" = "2/1" ] && ok=1 || ok=0; result "H13 zmiana kolejności (w dół) → zapisana po przeładowaniu" $ok "${before}→${after}"
get "$ST" "$S" >/dev/null; r=$(post "$ST" "$S" --data-urlencode "_bstorm_nonce=$(nonce)" -d "set_version=1&do=up&question=$Q1"); [[ "$r" == 409* ]] && ok=1 || ok=0; result "H14 zmiana kolejności na starej wersji zestawu → 409" $ok "${r%% *}"

r=$(act "$ST" -d "do=approve"); get "$ST" "$S" >/dev/null; [[ "$r" == 303*zestaw-zatwierdzony* ]] && has "Zatwierdzono wersję" && ok=1 || ok=0; result "H15 zatwierdzenie zestawu" $ok "${r%% *}"

W="$S/warsztat"
get "$ST" "$W" >/dev/null; r=$(post "$ST" "$W" --data-urlencode "_bstorm_nonce=$(nonce)" -d "question=$Q1&base_version=&state=answered&source=workshop" --data-urlencode "text=")
[[ "$r" == 422* ]] && ok=1 || ok=0; result "H16 „Odpowiedź” bez treści → 422" $ok "${r%% *}"
get "$ST" "$W" >/dev/null; N=$(nonce); r=$(post "$ST" "$W" --data-urlencode "_bstorm_nonce=$N" -d "question=$Q1&base_version=&state=answered&source=client" --data-urlencode "text=Więcej leadów (synt.)" --data-urlencode "source_note=Zarząd")
[[ "$r" == 303*odpowiedz-zapisana*#q-$Q1 ]] && ok=1 || ok=0; result "H17 zapis odpowiedzi → 303 z kotwicą pytania" $ok "${r%% *}"
r=$(post "$ST" "$W" --data-urlencode "_bstorm_nonce=$N" -d "question=$Q1&base_version=&state=unknown&source=workshop" --data-urlencode "text=z innej karty")
[[ "$r" == 409* ]] && has "Konflikt: aktualna odpowiedź v1" && has "z innej karty" && has 'name="base_version" value="1"' && ok=1 || ok=0; result "H18 konflikt odpowiedzi (stara wersja bazowa) → 409, moja treść zachowana" $ok "${r%% *}"
get "$ST" "$W" >/dev/null; r=$(post "$ST" "$W" --data-urlencode "_bstorm_nonce=$(nonce)" -d "question=$Q2&base_version=&state=not_applicable&source=internal")
get "$ST" "$W" >/dev/null; [[ "$r" == 303* ]] && has "Więcej leadów (synt.)" && grep -q 'value="not_applicable" class="size-5" checked' "$WORK/page.html" && ok=1 || ok=0; result "H19 „Nie dotyczy” bez treści; po przeładowaniu stany i treść zachowane" $ok "${r%% *}"
get "$ST" "$S/pytania/$Q1" >/dev/null; has "Wersja 1" && has "Od klienta" && has "Zarząd" && ok=1 || ok=0; result "H20 historia odpowiedzi: autor, źródło, notatka" $ok ""

get "$ST" "$S" >/dev/null; KEY=$(grep -o 'name="key" value="[^"]*"' "$WORK/page.html" | head -1 | sed 's/.*value="//;s/"$//')
r=$(act "$ST" -d "do=suggest" --data-urlencode "key=$KEY"); get "$ST" "$S" >/dev/null; [ -n "$KEY" ] && [[ "$r" == 303*sugestia-dodana* ]] && has "Zatwierdź zestaw" && ok=1 || ok=0; result "H21 sugestia braku → pytanie dodane, zestaw wraca do szkicu" $ok "${r%% *} $KEY"
r=$(act "$ST" -d "do=suggest&key=area:nope:9"); [[ "$r" == 409* ]] && ok=1 || ok=0; result "H22 nieaktualny/podmieniony klucz sugestii → 409" $ok "${r%% *}"

E="$S/eksport"
get "$ST" "$E" >/dev/null; has "Zestaw niezatwierdzony" && ! has 'name="sections\[\]"' && ok=1 || ok=0; result "H23 eksport niedostępny dla niezatwierdzonego zestawu" $ok ""
act "$ST" -d "do=approve" >/dev/null
get "$ST" "$E" >/dev/null; r=$(post "$ST" "$E" --data-urlencode "_bstorm_nonce=$(nonce)" -d "set_version=$(field set_version)&sections[]=$(uuid)"); [[ "$r" == 422* ]] && ok=1 || ok=0; result "H24 zakres spoza sesji → 422" $ok "${r%% *}"
get "$ST" "$E" >/dev/null; r=$(post "$ST" "$E" --data-urlencode "_bstorm_nonce=$(nonce)" -d "set_version=$(field set_version)&sections[]=$SEC&include_answers=1")
EX=$(loc "$r"); get "$ST" "$EX" >/dev/null; [[ "$r" == 303*eksport-gotowy* ]] && has "brainstormer.discovery.v1" && has "zgodna" && has "$Q1" && ! has "Kto lub jakie\|Jakie źródła" && ok=1 || ok=0; result "H25 eksport sekcji: podgląd z wersją, stałymi ID i tylko wybranym zakresem" $ok "${r%% *}"
curl -s -D "$WORK/dl.h" -o "$WORK/export.json" -b "$ST" "$EX/pobierz"; SHA=$(grep -i '^x-bstorm-sha256:' "$WORK/dl.h" | tr -d '\r' | cut -d' ' -f2)
python3 -I - "$WORK/export.json" "$SHA" "$Q1" "$Q2" <<'PY' && ok=1 || ok=0
import hashlib, json, sys
raw = open(sys.argv[1], 'rb').read(); d = json.loads(raw)
qs = [q for s in d['sections'] for q in s['questions']]
assert hashlib.sha256(raw).hexdigest() == sys.argv[2]
assert d['format'] == 'brainstormer.discovery.v1' and d['export']['version'] == 1
assert [q['uuid'] for q in qs] == [sys.argv[4], sys.argv[3]] and qs[1]['version'] == 2 and qs[1]['answer']['state'] == 'answered'
PY
grep -qi '^content-disposition: attachment' "$WORK/dl.h" && grep -qi 'cache-control: private, no-store' "$WORK/dl.h" && [ "$ok" = 1 ] || ok=0; result "H26 pobranie JSON: attachment, no-store, SHA-256 = nagłówek, kolejność i wersje" $ok ""
c=$(get "$OP" "$B/discovery/${S##*/}/eksport/${EX##*/}/pobierz"); [ "$c" = 404 ] && ok=1 || ok=0; result "H27 IDOR: pobranie eksportu A przez projekt B → 404" $ok "$c"

get "$ST" "$S/duplikuj" >/dev/null; ! grep -q 'name="copy_answers" value="1"[^>]*checked' "$WORK/page.html" && ok=1 || ok=0; result "H28 duplikacja: kopiowanie odpowiedzi domyślnie wyłączone" $ok ""
r=$(post "$ST" "$S/duplikuj" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "title=Kopia bez odpowiedzi"); S2=$(loc "$r")
n=$(sql "SELECT COUNT(*) FROM wp_bstorm_discovery_answers a JOIN wp_bstorm_discovery_sessions s ON s.id = a.session_id WHERE s.uuid = '${S2##*/}'")
[[ "$r" == 303*sesja-zduplikowana* ]] && [ "${S2##*/}" != "${S##*/}" ] && [ "$n" = 0 ] && ok=1 || ok=0; result "H29 duplikacja bez odpowiedzi: nowa sesja, 0 odpowiedzi" $ok "${r%% *} n=$n"
get "$ST" "$S/duplikuj" >/dev/null; r=$(post "$ST" "$S/duplikuj" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "title=Kopia z odpowiedziami" -d "copy_answers=1"); S3=$(loc "$r")
n=$(sql "SELECT COUNT(*) FROM wp_bstorm_discovery_answers a JOIN wp_bstorm_discovery_sessions s ON s.id = a.session_id WHERE s.uuid = '${S3##*/}' AND a.source = 'copy'")
get "$ST" "$S3" >/dev/null; [ "$n" = 2 ] && ! has "id=\"q-$Q1\"" && ok=1 || ok=0; result "H30 duplikacja z odpowiedziami (świadomy wybór): kopie z źródłem „kopia”, nowe ID pytań" $ok "n=$n"

# AI fixture → propozycja przypięta do sesji → akceptacja
get "$ST" "$S" >/dev/null; r=$(post "$ST" "$S/ai" --data-urlencode "_bstorm_nonce=$(nonce)" -d "snapshot=&request_token=$(field request_token)")
drain; get "$ST" "$S" >/dev/null; P=$(grep -o '/ai/propozycje/[0-9a-f-]\{36\}' "$WORK/page.html" | head -1)
get "$ST" "$A$P" >/dev/null; [[ "$r" == 303*/ai/* ]] && has "Sesja: <strong" && has "Warsztat HTTP" && ok=1 || ok=0
r2=$(post "$ST" "$A$P" --data-urlencode "_bstorm_nonce=$(nonce)" -d "do=accept&category=goals" --data-urlencode "text=Pytanie z AI po poprawce?")
get "$ST" "$S" >/dev/null; has "Pytanie z AI po poprawce?" && has "Propozycja AI (FIXTURE)" && [ "$ok" = 1 ] && [[ "$r2" == 303* ]] || ok=0
result "H31 AI fixture z sesji: propozycja przypięta, akceptacja z poprawką dodaje pytanie" $ok "${r%% *}/${r2%% *}"

# Role i IDOR
c=$(get "$VI" "$S"); [ "$c" = 404 ] && ok=1 || ok=0; result "H32 viewer bez członkostwa → 404" $ok "$c"
get "$ST" "$A/czlonkowie" >/dev/null; post "$ST" "$A/czlonkowie" --data-urlencode "_bstorm_nonce=$(nonce)" -d "user_id=$VIEWER_ID&role=viewer" >/dev/null
c=$(get "$VI" "$S"); [ "$c" = 200 ] && ! has 'name="do"' && ! has 'name="set_version"' && ok=1 || ok=0; result "H33 viewer-członek: sesja tylko do odczytu" $ok "$c"
get "$VI" "$W" >/dev/null; ! has 'name="base_version"' && has "Więcej leadów (synt.)" && ok=1 || ok=0; result "H34 viewer-członek: warsztat bez formularzy, odpowiedzi widoczne" $ok ""
get "$VI" "$D" >/dev/null; r=$(post "$VI" "$W" --data-urlencode "_bstorm_nonce=$(nonce)" -d "question=$Q1&base_version=1&state=unknown&source=workshop"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "H35 viewer-członek: POST odpowiedzi → 403" $ok "${r%% *}"
c=$(get "$OP" "$B/discovery/${S##*/}"); c2=$(get "$OP" "$B/discovery/${S##*/}/pytania/$Q1"); [ "$c" = 404 ] && [ "$c2" = 404 ] && ok=1 || ok=0; result "H36 IDOR: sesja/pytanie A przez URL projektu B → 404" $ok "$c/$c2"
c=$(get "$ST" "$D/$(uuid)"); c2=$(get "$ST" "$S/pytania/$(uuid)"); [ "$c" = 404 ] && [ "$c2" = 404 ] && ok=1 || ok=0; result "H37 nieistniejąca sesja / pytanie → 404" $ok "$c/$c2"

r=$(act "$ST" -d "do=delete_session"); [[ "$r" == 422* ]] && ok=1 || ok=0; result "H38 usunięcie sesji bez potwierdzenia → 422" $ok "${r%% *}"
get "$ST" "$S2" >/dev/null; r=$(post "$ST" "$S2" --data-urlencode "_bstorm_nonce=$(nonce)" -d "do=delete_session&confirm=1"); c=$(get "$ST" "$S2")
[[ "$r" == 303*sesja-usunieta* ]] && [ "$c" = 404 ] && ok=1 || ok=0; result "H39 usunięcie sesji z potwierdzeniem → znika (404)" $ok "${r%% *}/$c"

"$WPC" eval-file "$TESTS/cleanup_test_projects.php" TEST-S06H >/dev/null 2>&1
echo "SUMMARY pass=$PASS fail=$FAIL"
[ "$FAIL" = 0 ]
