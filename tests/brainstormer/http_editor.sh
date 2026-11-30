#!/usr/bin/env bash
# Testy HTTP etapu 11: edytor plansz — strona edytora (UX i marketing), JSON stanu i zapisu z optimistic lock (409),
# CSRF (nonce w nagłówku), read-only (viewer), XSS w treści, IDOR/typ w adresie, przywracanie rewizji (formularz),
# AI planszy (propozycja → odrzucenie / akceptacja), obraz spoza projektu. Dane syntetyczne (TEST-S11H…).
# Użycie: bash tests/brainstormer/http_editor.sh <plik_kont> <katalog_roboczy> <wrapper_wp_cli>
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
# postjson <jar> <url> <nonce> <plik body>
postjson() { curl -s -o "$WORK/page.html" -D "$WORK/headers.txt" -w '%{http_code}' -b "$1" -H 'Content-Type: application/json' -H "X-Bstorm-Nonce: $3" --data-binary "@$4" "$2"; }
postform() { local jar="$1" url="$2"; shift 2; curl -s -o "$WORK/page.html" -D "$WORK/headers.txt" -w '%{http_code}' -b "$jar" "$@" "$url"; }
has() { grep -q -- "$1" "$WORK/page.html"; }
js() { python3 -I -c "import json,sys;d=json.load(open(sys.argv[1]));print(eval(sys.argv[2],{'d':d}))" "$WORK/page.html" "$1"; }
st() { python3 -I -c "import json,sys;print(json.load(open(sys.argv[1]))[sys.argv[2]])" "$WORK/state.json" "$1"; }
docj() { "$WPC" eval-file "$TESTS/editor_fixture.php" doc "$WORK/state.json" "$1" 2>/dev/null | tail -1 > "$WORK/doc.json"; python3 -I -c "import json,sys;d=json.load(open(sys.argv[1]));print(eval(sys.argv[2],{'d':d}))" "$WORK/doc.json" "$2"; }
editnonce() { grep -o 'data-nonce="[^"]*"' "$WORK/page.html" | head -1 | sed 's/data-nonce="//;s/"$//'; }
formnonce() { grep -o 'name="_bstorm_nonce" value="[^"]*"' "$WORK/page.html" | head -1 | sed 's/.*value="//;s/"$//'; }
# body <wyrażenie python modyfikujące c (treść z pliku stan.json)> <lock>
body() { python3 -I -c "
import json,sys
s=json.load(open(sys.argv[1])); c=s['content']
exec(sys.argv[2])
json.dump({'content': c, 'lock': int(sys.argv[3])}, open(sys.argv[4],'w'), ensure_ascii=False)" "$WORK/stan.json" "$1" "$2" "$WORK/body.json"; }

"$WPC" eval-file "$TESTS/editor_fixture.php" cleanup >/dev/null 2>&1
"$WPC" eval-file "$TESTS/editor_fixture.php" setup "$WORK/state.json" >/dev/null 2>&1
P=$(st project); PB=$(st project_b); UX=$(st ux); MK=$(st marketing)
E="$APP/projekty/$P/ux/$UX"
EM="$APP/projekty/$P/marketing/$MK"
ST="$WORK/st.jar"; VI="$WORK/vi.jar"
login bstorm_test_strategist "$ST"
login bstorm_test_viewer "$VI"

code=$(get "$ST" "$E/edytor"); N=$(editnonce)
python3 -I - "$WORK/page.html" > "$WORK/boot.txt" <<'PY'
import json,re,sys,html
t=open(sys.argv[1]).read()
m=re.search(r'<script type="application/json" id="bs-editor-data">(.*?)</script>', t, re.S)
d=json.loads(m.group(1)) if m else {}
print(len(d.get('template',[])), d.get('readonly'), d.get('type'))
PY
read -r TPL RO TY < "$WORK/boot.txt"
result H1 $([ "$code" = 200 ] && has 'data-bs-editor' && [ -n "$N" ] && [ "$TPL" = 9 ] && [ "$RO" = False ] && [ "$TY" = ux ] && echo 1 || echo 0) "edytor UX: 200, dane startowe (9 sekcji szablonu), nonce edycji ($code)"
code=$(get "$ST" "$EM/edytor")
python3 -I - "$WORK/page.html" > "$WORK/boot.txt" <<'PY'
import json,re,sys
t=open(sys.argv[1]).read()
m=re.search(r'<script type="application/json" id="bs-editor-data">(.*?)</script>', t, re.S)
d=json.loads(m.group(1)) if m else {}
print(len(d.get('template',[])), d.get('type'))
PY
read -r TPL TY < "$WORK/boot.txt"
result H2 $([ "$code" = 200 ] && [ "$TPL" = 12 ] && [ "$TY" = marketing ] && echo 1 || echo 0) "ten sam edytor dla raportu marketingowego (12 sekcji własnego szablonu)"
code=$(get "$VI" "$E/edytor")
result H3 $([ "$code" = 200 ] && has '"readonly":true' && has 'data-nonce=""' && has 'Tylko odczyt' && echo 1 || echo 0) "viewer: edytor tylko do odczytu, bez nonce zapisu"

code=$(get "$ST" "$E/edytor/stan"); cp "$WORK/page.html" "$WORK/stan.json"; LOCK=$(js "d['lock']")
result H4 $([ "$code" = 200 ] && grep -qi 'content-type: application/json' "$WORK/headers.txt" && grep -qi 'cache-control: no-store' "$WORK/headers.txt" && [ -n "$LOCK" ] && echo 1 || echo 0) "GET stan: JSON, no-store, lock=$LOCK"

REV0=$(docj ux "d['revisions']")
body "c['title']='Tytuł z edytora HTTP'" "$LOCK"
code=$(postjson "$ST" "$E/edytor/zapis" "" "$WORK/body.json")
result H5 $([ "$code" = 403 ] && has '"code":"nonce"' && [ "$(docj ux "d['revisions']")" = "$REV0" ] && echo 1 || echo 0) "CSRF: zapis bez nonce → 403, brak rewizji ($code)"
code=$(curl -s -o "$WORK/page.html" -w '%{http_code}' -b "$ST" -H "X-Bstorm-Nonce: $N" "$E/edytor/zapis")
result H6 $([ "$code" = 405 ] && echo 1 || echo 0) "GET na zapis → 405"
printf '{"content":' > "$WORK/bad.json"
code=$(postjson "$ST" "$E/edytor/zapis" "$N" "$WORK/bad.json")
result H7 $([ "$code" = 400 ] && has 'invalid_json' && echo 1 || echo 0) "niepoprawny JSON → 400 ($code)"

code=$(postjson "$ST" "$E/edytor/zapis" "$N" "$WORK/body.json"); NEWLOCK=$(js "d.get('lock')")
result H8 $([ "$code" = 200 ] && has '"status":"saved"' && [ "$(docj ux "d['title']")" = 'Tytuł z edytora HTTP' ] && [ "$(docj ux "d['revisions']")" = $((REV0 + 1)) ] && [ "$(docj ux "d['origin']")" = editor ] && echo 1 || echo 0) "zapis z nonce i lock → 200 saved, nowa rewizja (origin editor), ponowny odczyt DB ($code)"
body "c['title']='Zapis z nieaktualnej sesji'" "$LOCK"
code=$(postjson "$ST" "$E/edytor/zapis" "$N" "$WORK/body.json")
result H9 $([ "$code" = 409 ] && has '"code":"document_changed"' && has '"server":' && [ "$(docj ux "d['title']")" = 'Tytuł z edytora HTTP' ] && echo 1 || echo 0) "druga sesja z nieaktualnym lock → 409 + wersja serwera, nic nie nadpisano ($code)"

get "$ST" "$E/edytor/stan" >/dev/null; cp "$WORK/page.html" "$WORK/stan.json"; LOCK=$(js "d['lock']")
body "
for s in c['sections']:
    for p in s['pages']:
        for b in p['blocks']:
            b['title']='<script>alert(1)</script>Bezpieczny'; b['onclick']='x'
" "$LOCK"
code=$(postjson "$ST" "$E/edytor/zapis" "$N" "$WORK/body.json")
result H10 $([ "$code" = 200 ] && [ "$(docj ux "'<script' in str(d['content']) or 'onclick' in str(d['content'])")" = False ] && echo 1 || echo 0) "XSS w treści bloków: znaczniki i obce pola usunięte przed zapisem ($code)"

code=$(postjson "$VI" "$E/edytor/zapis" "$N" "$WORK/body.json")
result H11 $([ "$code" = 403 ] && echo 1 || echo 0) "viewer: zapis edytora → 403 (mutacja read-only odrzucona) ($code)"
code=$(get "$ST" "$APP/projekty/$PB/ux/$UX/edytor"); c2=$(get "$ST" "$APP/projekty/$P/marketing/$UX/edytor"); c3=$(get "$ST" "$APP/projekty/$PB/ux/$UX/edytor/stan")
result H12 $([ "$code" = 404 ] && [ "$c2" = 404 ] && [ "$c3" = 404 ] && echo 1 || echo 0) "IDOR / typ w adresie: dokument A w projekcie B i UX pod /marketing → 404 ($code/$c2/$c3)"
code=$(get "$ST" "$E/obraz/$(python3 -I -c 'import uuid;print(uuid.uuid4())')")
result H13 $([ "$code" = 404 ] && echo 1 || echo 0) "obraz spoza materiałów projektu → 404"

# Przywracanie rewizji (formularz w podglądzie rewizji)
code=$(get "$ST" "$E/historia/2"); FN=$(formnonce); RL=$(grep -o 'name="lock_version" value="[^"]*"' "$WORK/page.html" | head -1 | sed 's/.*value="//;s/"$//')
COUNT=$(docj ux "d['revisions']")
code=$(postform "$ST" "$E/historia/2/przywroc" -d "_bstorm_nonce=$FN" -d "lock_version=$((RL - 1))")
result H14 $([ "$code" = 409 ] && [ "$(docj ux "d['revisions']")" = "$COUNT" ] && echo 1 || echo 0) "przywrócenie z nieaktualnym lock → 409, brak rewizji ($code)"
code=$(postform "$VI" "$E/historia/2/przywroc" -d "_bstorm_nonce=$FN" -d "lock_version=$RL")
result H15 $([ "$code" = 403 ] && echo 1 || echo 0) "viewer: przywracanie → 403 ($code)"
code=$(postform "$ST" "$E/historia/2/przywroc" -d "lock_version=$RL")
result H16 $([ "$code" = 403 ] && echo 1 || echo 0) "przywracanie bez nonce → 403 ($code)"
code=$(postform "$ST" "$E/historia/2/przywroc" -d "_bstorm_nonce=$FN" -d "lock_version=$RL")
result H17 $([ "$code" = 303 ] && grep -qi 'location:.*ux-przywrocono' "$WORK/headers.txt" && [ "$(docj ux "d['revisions']")" = $((COUNT + 1)) ] && [ "$(docj ux "d['origin']")" = restore ] && echo 1 || echo 0) "przywrócenie r2 → 303, NOWA rewizja (origin restore), historia zachowana ($code)"

# AI planszy
get "$ST" "$E/edytor/stan" >/dev/null; cp "$WORK/page.html" "$WORK/stan.json"; LOCK=$(js "d['lock']")
PAGE=$(js "[p['id'] for s in d['content']['sections'] for p in s['pages'] if p['blocks']][0]")
python3 -I -c "import json,sys,uuid;json.dump({'page':sys.argv[1],'action':'shorten','token':str(uuid.uuid4())},open(sys.argv[2],'w'))" "$PAGE" "$WORK/ai.json"
code=$(postjson "$VI" "$E/edytor/ai" "$N" "$WORK/ai.json")
result H18 $([ "$code" = 403 ] && echo 1 || echo 0) "viewer: AI planszy → 403 ($code)"
code=$(postjson "$ST" "$E/edytor/ai" "$N" "$WORK/ai.json"); RUN=$(js "d.get('run','')")
"$WPC" bstorm jobs work --drain --timeout=60 >/dev/null 2>&1
code2=$(get "$ST" "$E/edytor/ai/$RUN"); PROP=$(js "d['proposals'][0]['uuid'] if d.get('proposals') else ''")
result H19 $([ "$code" = 202 ] && [ "$code2" = 200 ] && has '"status":"succeeded"' && [ -n "$PROP" ] && has '"diff":' && echo 1 || echo 0) "AI „Skróć”: 202 → kolejka → propozycja z diffem ($code/$code2)"
HASH=$(docj ux "d['revisions']")
python3 -I -c "import json,sys;json.dump({'proposal':sys.argv[1],'decision':'reject'},open(sys.argv[2],'w'))" "$PROP" "$WORK/dec.json"
code=$(postjson "$ST" "$E/edytor/decyzja" "$N" "$WORK/dec.json")
result H20 $([ "$code" = 200 ] && has '"outcome":"rejected"' && [ "$(docj ux "d['revisions']")" = "$HASH" ] && echo 1 || echo 0) "odrzucenie diffu → rejected, dokument bez nowej rewizji ($code)"
python3 -I -c "import json,sys,uuid;json.dump({'page':sys.argv[1],'action':'expand','token':str(uuid.uuid4())},open(sys.argv[2],'w'))" "$PAGE" "$WORK/ai.json"
postjson "$ST" "$E/edytor/ai" "$N" "$WORK/ai.json" >/dev/null; RUN=$(js "d.get('run','')")
"$WPC" bstorm jobs work --drain --timeout=60 >/dev/null 2>&1
get "$ST" "$E/edytor/ai/$RUN" >/dev/null; PROP=$(js "d['proposals'][0]['uuid']")
code=$(get "$ST" "$APP/projekty/$P/marketing/$MK/edytor/ai/$RUN")
result H21 $([ "$code" = 404 ] && echo 1 || echo 0) "przebieg AI innego dokumentu (raport marketingowy) → 404"
python3 -I -c "import json,sys;json.dump({'proposal':sys.argv[1],'decision':'accept','lock':int(sys.argv[2])},open(sys.argv[3],'w'))" "$PROP" "$((LOCK - 1))" "$WORK/dec.json"
code=$(postjson "$ST" "$E/edytor/decyzja" "$N" "$WORK/dec.json")
result H22 $([ "$code" = 409 ] && has '"code":"document_changed"' && echo 1 || echo 0) "akceptacja z nieaktualnym lock → 409 (najpierw rozstrzygnięcie wersji) ($code)"
python3 -I -c "import json,sys;json.dump({'proposal':sys.argv[1],'decision':'accept','lock':int(sys.argv[2])},open(sys.argv[3],'w'))" "$PROP" "$LOCK" "$WORK/dec.json"
code=$(postjson "$ST" "$E/edytor/decyzja" "$N" "$WORK/dec.json")
result H23 $([ "$code" = 200 ] && has '"outcome":"accepted"' && [ "$(docj ux "d['origin']")" = ai_fixture ] && echo 1 || echo 0) "akceptacja → accepted, nowa rewizja ai_fixture ($code)"
code=$(get "$ST" "$E/historia")
result H24 $([ "$code" = 200 ] && has 'Przywrócenie rewizji' && has 'Edytor plansz' && echo 1 || echo 0) "historia: pochodzenie rewizji (edytor / przywrócenie) widoczne"

"$WPC" eval-file "$TESTS/editor_fixture.php" cleanup >/dev/null 2>&1
echo "WYNIK: $PASS PASS, $FAIL FAIL"
[ "$FAIL" = 0 ]
