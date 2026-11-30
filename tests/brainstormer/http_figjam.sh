#!/usr/bin/env bash
# Testy HTTP etapu 07: wymiana Discovery ↔ FigJam przez plik — zakładka FigJam, eksport (wymaga zatwierdzonego zestawu,
# nagłówki pobrania, klucz boardu), import (upload multipart i wklejenie, podgląd bez zapisu, zastosowanie z plan_hash,
# konflikt wymaga decyzji, ten sam plik = no-op, odrzucenia z listą błędów), CSRF, role, IDOR.
# Plik figjam_to_app budowany jak w collect() pluginu. Dane syntetyczne (TEST-S07H…), usuwane na końcu.
# Użycie: bash tests/brainstormer/http_figjam.sh <plik_kont> <katalog_roboczy> <wrapper_wp_cli>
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
frag() { echo "$1" | sed -n 's/.*#q-//p'; }
has() { grep -q -- "$1" "$WORK/page.html"; }
hdr() { grep -i "^$1:" "$WORK/headers.txt" | tr -d '\r' | cut -d' ' -f2-; }
act() { local jar="$1"; shift; get "$jar" "$S" >/dev/null; post "$jar" "$S" --data-urlencode "_bstorm_nonce=$(nonce)" -d "set_version=$(field set_version)" "$@"; }
uuid() { python3 -I -c 'import uuid;print(uuid.uuid4())'; }
# Plik figjam_to_app z pliku eksportu: $1 eksport, $2 wyjście, $3 JSON {question_uuid: tekst odpowiedzi}, $4 opcjonalne nadpisania korzenia.
collect() {
  local over="${4:-}"
  [ -n "$over" ] || over='{}'
  python3 -I - "$1" "$2" "$3" "$over" <<'PY'
import json, sys, uuid
src, out, answers, over = sys.argv[1], sys.argv[2], json.loads(sys.argv[3]), json.loads(sys.argv[4])
d = json.load(open(src, encoding="utf-8"))
qs = [{"question_id": q["question_id"], "node_id": f"10:{i+1}", "text": q["text"], "version": q["version"],
       "answer": {"node_id": f"11:{i+1}", "text": answers.get(q["question_id"], q["answer"]["text"]), "base_version": q["answer"]["base_version"]}}
      for i, q in enumerate(d["questions"])]
doc = {"schema": d["schema"], "schema_version": 1, "direction": "figjam_to_app", "batch_id": str(uuid.uuid4()), "source_batch_id": d["batch_id"],
       "created_at": "2026-11-10T10:00:00Z", "plugin_version": "1.0.0", "project_id": d["project_id"], "session_id": d["session_id"],
       "set_version": d["set_version"], "board": {"file_key": "TESTs07HttpBoard1", "page_id": "0:1"}, "questions": qs}
doc.update(over)
json.dump(doc, open(out, "w", encoding="utf-8"), ensure_ascii=False)
PY
}

ST="$WORK/st.jar"; OP="$WORK/op.jar"; VI="$WORK/vi.jar"
login bstorm_test_strategist "$ST"; login bstorm_test_operator "$OP"; login bstorm_test_viewer "$VI"
VIEWER_ID=$(acc bstorm_test_viewer id)

get "$ST" "$APP/projekty/nowy" >/dev/null
A=$(loc "$(post "$ST" "$APP/projekty/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "name=TEST-S07H FigJam A" -d "industry=Test")")
get "$OP" "$APP/projekty/nowy" >/dev/null
B=$(loc "$(post "$OP" "$APP/projekty/nowy" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "name=TEST-S07H FigJam B" -d "industry=Test")")
get "$ST" "$A/discovery" >/dev/null
S=$(loc "$(post "$ST" "$A/discovery" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "title=Warsztat FigJam HTTP")")
for t in "Jakie są cele strony?" "Kto jest decydentem?"; do
  get "$ST" "$S/pytania/nowe" >/dev/null
  r=$(post "$ST" "$S/pytania/nowe" --data-urlencode "_bstorm_nonce=$(nonce)" -d "set_version=$(field set_version)&category=goals" --data-urlencode "text=$t")
  [ -z "${Q1:-}" ] && Q1=$(frag "$r") || Q2=$(frag "$r")
done
F="$S/figjam"

c=$(get "$ST" "$F"); [ "$c" = 200 ] && has 'aria-current="page"[^>]*>FigJam' && has "Zestaw niezatwierdzony" && has "Integracja live z FigJam niezweryfikowana" && ! has 'name="file_key"' && ok=1 || ok=0
result "F1 zakładka FigJam: stan niezatwierdzonego zestawu, brak formularza eksportu, ostrzeżenie live" $ok "$c"
get "$ST" "$F" >/dev/null; r=$(post "$ST" "$F" --data-urlencode "_bstorm_nonce=$(nonce)"); [[ "$r" == 409* ]] && has "zatwierdzonego zestawu" && ok=1 || ok=0
result "F2 eksport bez zatwierdzenia → 409" $ok "${r%% *}"
act "$ST" -d "do=approve" >/dev/null
c=$(get "$ST" "$F"); [ "$c" = 200 ] && has 'name="file_key"' && has 'enctype="multipart/form-data"' && ok=1 || ok=0; result "F3 po zatwierdzeniu: formularze eksportu i importu" $ok "$c"
r=$(post "$ST" "$F" -d "file_key="); [[ "$r" == 403* ]] && ok=1 || ok=0; result "F4 CSRF: eksport bez nonce → 403" $ok "${r%% *}"
get "$ST" "$F" >/dev/null; r=$(post "$ST" "$F" --data-urlencode "_bstorm_nonce=$(nonce)" -d "file_key=zly/klucz"); [[ "$r" == 422* ]] && has 'aria-invalid="true"' && ok=1 || ok=0
result "F5 zły klucz boardu → 422 z błędem pola" $ok "${r%% *}"
get "$ST" "$F" >/dev/null; r=$(post "$ST" "$F" --data-urlencode "_bstorm_nonce=$(nonce)" -d "file_key="); DL=$(loc "$r")
[[ "$r" == 303* ]] && [[ "$DL" =~ /figjam/eksport/[0-9a-f-]{36}/pobierz$ ]] && ok=1 || ok=0; result "F6 eksport → 303 na pobranie pliku" $ok "${r%% *}"
c=$(curl -s -o "$WORK/export.json" -D "$WORK/headers.txt" -w '%{http_code}' -b "$ST" "$DL")
SHA=$(shasum -a 256 "$WORK/export.json" | cut -d' ' -f1)
[ "$c" = 200 ] && hdr content-disposition | grep -q 'attachment; filename="brainstormer-figjam-' && hdr cache-control | grep -q 'no-store' && hdr x-content-type-options | grep -q nosniff \
  && [ "$(hdr x-bstorm-sha256)" = "$SHA" ] && python3 -I -c "import json,sys; d=json.load(open(sys.argv[1])); assert d['direction']=='app_to_figjam' and len(d['questions'])==2" "$WORK/export.json" && ok=1 || ok=0
result "F7 pobranie: załącznik JSON, no-store, nosniff, SHA-256 zgodny z treścią" $ok "$c"

collect "$WORK/export.json" "$WORK/import1.json" "{\"$Q1\": \"Więcej zapytań <b>ofertowych</b>.\"}"
r=$(post "$ST" "$F/import" -F "file=@$WORK/import1.json;type=application/json"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "F8 CSRF: import bez nonce → 403" $ok "${r%% *}"
get "$ST" "$F" >/dev/null; r=$(post "$ST" "$F/import" -F "_bstorm_nonce=$(nonce)" -F "file=@$WORK/import1.json;type=application/json"); IMP=$(loc "$r")
[[ "$r" == 303*figjam-podglad* ]] && [[ "$IMP" =~ /figjam/import/[0-9a-f-]{36}$ ]] && ok=1 || ok=0; result "F9 upload pliku → 303 na podgląd" $ok "${r%% *}"
get "$ST" "$IMP" >/dev/null; has "Nowa odpowiedź" && has "Więcej zapytań ofertowych." && has "Podgląd — nic nie zapisano" && has 'name="plan_hash"' && ok=1 || ok=0
result "F10 podgląd: nowa odpowiedź (znaczniki usunięte), status podglądu, plan_hash" $ok ""
get "$ST" "$S/warsztat" >/dev/null; ! has "Więcej zapytań ofertowych" && ok=1 || ok=0; result "F11 przed zastosowaniem nic nie zapisano w warsztacie" $ok ""
get "$ST" "$IMP" >/dev/null; r=$(post "$ST" "$IMP" --data-urlencode "_bstorm_nonce=$(nonce)" -d "plan_hash=zly"); [[ "$r" == 409* ]] && has "Podgląd został przeliczony" && ok=1 || ok=0
result "F12 zastosowanie z nieaktualnym plan_hash → 409" $ok "${r%% *}"
get "$ST" "$IMP" >/dev/null; r=$(post "$ST" "$IMP" --data-urlencode "_bstorm_nonce=$(nonce)" -d "plan_hash=$(field plan_hash)"); [[ "$r" == 303*figjam-zapisano* ]] && ok=1 || ok=0
result "F13 zastosowanie → 303" $ok "${r%% *}"
get "$ST" "$IMP" >/dev/null; has "Import zastosowany" && ! has 'name="plan_hash"' && ok=1 || ok=0; result "F14 po zastosowaniu: podsumowanie, brak formularza" $ok ""
get "$ST" "$S/warsztat" >/dev/null; has "Więcej zapytań ofertowych." && has "Import z FigJam" && ok=1 || ok=0; result "F15 warsztat: odpowiedź ze źródłem „Import z FigJam”" $ok ""
get "$ST" "$F" >/dev/null; r=$(post "$ST" "$F/import" -F "_bstorm_nonce=$(nonce)" -F "file=@$WORK/import1.json;type=application/json"); [[ "$r" == 303*figjam-bez-zmian* ]] && ok=1 || ok=0
result "F16 ten sam plik ponownie → 303 „bez zmian”" $ok "${r%% *}"
get "$ST" "$F" >/dev/null; has "TESTs07HttpBoard1" && has "zmapowane node: 4" && has "Import ← FigJam" && has "Eksport → FigJam" && ok=1 || ok=0
result "F17 powiązany board (4 node w mapie) i historia wymiany" $ok ""

# Konflikt: zmiana w aplikacji po eksporcie + inna treść na boardzie.
get "$ST" "$S/warsztat" >/dev/null; post "$ST" "$S/warsztat" --data-urlencode "_bstorm_nonce=$(nonce)" -d "question=$Q1&base_version=1&state=answered&source=internal" --data-urlencode "text=Cel z aplikacji." >/dev/null
collect "$WORK/export.json" "$WORK/import2.json" "{\"$Q1\": \"Cel z boardu.\"}"
get "$ST" "$F" >/dev/null; JSON=$(cat "$WORK/import2.json"); r=$(post "$ST" "$F/import" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "json=$JSON"); IMP2=$(loc "$r")
get "$ST" "$IMP2" >/dev/null; [[ "$r" == 303* ]] && has "Konflikt odpowiedzi" && has "Cel z aplikacji." && has "Cel z boardu." && has "name=\"decisions\[a:$Q1\]\"" && ok=1 || ok=0
result "F18 wklejony JSON: konflikt z obiema treściami i wyborem wersji" $ok "${r%% *}"
r=$(post "$ST" "$IMP2" --data-urlencode "_bstorm_nonce=$(nonce)" -d "plan_hash=$(field plan_hash)"); [[ "$r" == 422* ]] && has "nic nie zostało zapisane" && ok=1 || ok=0
result "F19 zastosowanie bez decyzji → 422" $ok "${r%% *}"
get "$ST" "$IMP2" >/dev/null; r=$(post "$ST" "$IMP2" --data-urlencode "_bstorm_nonce=$(nonce)" -d "plan_hash=$(field plan_hash)" --data-urlencode "decisions[a:$Q1]=board")
get "$ST" "$S/warsztat" >/dev/null; [[ "$r" == 303*figjam-zapisano* ]] && has "Cel z boardu." && ok=1 || ok=0; result "F20 decyzja „board” → nowa wersja odpowiedzi" $ok "${r%% *}"

# Odrzucenia całego pliku.
collect "$WORK/export.json" "$WORK/bad.json" "{}" '{"schema_version": 2}'
get "$ST" "$F" >/dev/null; r=$(post "$ST" "$F/import" -F "_bstorm_nonce=$(nonce)" -F "file=@$WORK/bad.json;type=application/json")
[[ "$r" == 422* ]] && has "Nieobsługiwana wersja schematu" && has "Nic nie zostało zapisane" && ok=1 || ok=0; result "F21 nieznana wersja schematu → 422 z opisem" $ok "${r%% *}"
collect "$WORK/export.json" "$WORK/bad.json" "{}" "{\"session_id\": \"$(uuid)\"}"
get "$ST" "$F" >/dev/null; r=$(post "$ST" "$F/import" -F "_bstorm_nonce=$(nonce)" -F "file=@$WORK/bad.json;type=application/json"); [[ "$r" == 422* ]] && has "innego projektu lub innej sesji" && ok=1 || ok=0
result "F22 plik innej sesji → 422" $ok "${r%% *}"
get "$ST" "$F" >/dev/null; r=$(post "$ST" "$F/import" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode 'json=<script>alert(1)</script>')
[[ "$r" == 422* ]] && has "nie jest poprawnym JSON" && ! has "<script>alert(1)" && ok=1 || ok=0; result "F23 wklejony nie-JSON (z HTML) → 422, treść nie jest odbijana" $ok "${r%% *}"
get "$ST" "$F" >/dev/null; r=$(post "$ST" "$F/import" -F "_bstorm_nonce=$(nonce)" -F "file=@$WORK/export.json;type=application/json"); [[ "$r" == 422* ]] && has "zebrany pluginem" && ok=1 || ok=0
result "F24 plik eksportu wczytany jako import → 422" $ok "${r%% *}"

# Role i IDOR.
VIEWER_OUT=$(get "$VI" "$F"); VIEWER_OUT_DL=$(get "$VI" "$DL")
get "$ST" "$A/czlonkowie" >/dev/null; post "$ST" "$A/czlonkowie" --data-urlencode "_bstorm_nonce=$(nonce)" -d "user_id=$VIEWER_ID&role=viewer" >/dev/null
c=$(get "$VI" "$F"); [ "$c" = 200 ] && ! has 'name="file_key"' && ! has 'name="file"' && has "Historia wymiany" && ok=1 || ok=0; result "F25 viewer-członek: historia bez formularzy" $ok "$c"
c=$(get "$VI" "$IMP2"); [ "$c" = 200 ] && ! has 'name="plan_hash"' && ok=1 || ok=0; result "F26 viewer-członek: podgląd importu tylko do odczytu" $ok "$c"
get "$VI" "$F" >/dev/null; r=$(post "$VI" "$F/import" --data-urlencode "_bstorm_nonce=$(nonce)" --data-urlencode "json=$JSON"); [[ "$r" == 403* ]] && ok=1 || ok=0; result "F27 viewer-członek: POST importu → 403" $ok "${r%% *}"
c=$(get "$VI" "$DL"); [ "$c" = 200 ] && ok=1 || ok=0; result "F28 viewer-członek może pobrać plik eksportu (odczyt)" $ok "$c"
SB="$B/discovery/${S##*/}/figjam"; c=$(get "$OP" "$SB"); c2=$(get "$OP" "$B/discovery/${S##*/}/figjam/import/${IMP##*/}"); [ "$c" = 404 ] && [ "$c2" = 404 ] && ok=1 || ok=0
result "F29 IDOR: zakładka/import sesji A przez URL projektu B → 404" $ok "$c/$c2"
c2=$(get "$ST" "$F/import/$(uuid)"); c3=$(get "$ST" "$F/eksport/${IMP##*/}/pobierz"); [ "$VIEWER_OUT" = 404 ] && [ "$VIEWER_OUT_DL" = 404 ] && [ "$c2" = 404 ] && [ "$c3" = 404 ] && ok=1 || ok=0
result "F30 użytkownik spoza projektu (zakładka, pobranie) / nieznany batch / import jako eksport → 404" $ok "$VIEWER_OUT/$VIEWER_OUT_DL/$c2/$c3"
c=$(get "$ST" "$F/import"); [ "$c" = 405 ] && ok=1 || ok=0; result "F31 GET na endpoint uploadu → 405" $ok "$c"

"$WPC" eval-file "$TESTS/cleanup_test_projects.php" TEST-S07H >/dev/null 2>&1
echo "SUMMARY pass=$PASS fail=$FAIL"
[ "$FAIL" = 0 ]
