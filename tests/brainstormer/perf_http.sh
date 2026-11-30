#!/usr/bin/env bash
# Czasy stron HTTP (zalogowany strateg) na datasecie z perf_dataset.php (setup). Mediana z 5 żądań, TTFB i całość.
# Użycie: bash tests/brainstormer/perf_http.sh <plik kont> <state.json z perf_dataset> <katalog roboczy>
set -uo pipefail
ACCOUNTS="$1"; STATE="$2"; WORK="$3"
BASE="${BSTORM_BASE_URL:-http://brainstormer.local}"
mkdir -p "$WORK"
acc() { python3 -I -c "import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]][sys.argv[3]])" "$ACCOUNTS" "$1" "$2"; }
st() { python3 -I -c "import json,sys; d=json.load(open(sys.argv[1])); print(eval(sys.argv[2], {}, {'d': d}))" "$STATE" "$1"; }
JAR="$WORK/st.jar"
curl -s -o /dev/null -c "$JAR" -b "wordpress_test_cookie=WP%20Cookie%20check" --data-urlencode "log=bstorm_test_strategist" --data-urlencode "pwd=$(acc bstorm_test_strategist password)" -d "testcookie=1" "$BASE/wp-login.php"
P="$(st "d['main']")"; S="$(st "d['session']")"; UX="$(st "d['docs']['ux']")"; MK="$(st "d['docs']['marketing']")"
APP="$BASE/brainstormer"
echo "{"
first=1
for entry in \
  "projects_list|$APP/projekty?status=all" \
  "project_overview|$APP/projekty/$P" \
  "sources_50|$APP/projekty/$P/materialy" \
  "knowledge|$APP/projekty/$P/wiedza" \
  "discovery_session_100|$APP/projekty/$P/discovery/$S" \
  "synthesis|$APP/projekty/$P/synteza" \
  "ux_document_30|$APP/projekty/$P/ux/$UX" \
  "editor_ux_30|$APP/projekty/$P/ux/$UX/edytor" \
  "editor_marketing_30|$APP/projekty/$P/marketing/$MK/edytor" \
  "export_ux|$APP/projekty/$P/ux/$UX/eksport" \
  "themes|$APP/projekty/$P/szablony"; do
  name="${entry%%|*}"; url="${entry#*|}"
  ttfb=(); total=(); code=""; size=""
  for i in 1 2 3 4 5; do
    out=$(curl -s -o "$WORK/p.html" -b "$JAR" -w '%{http_code} %{time_starttransfer} %{time_total} %{size_download}' "$url")
    read -r code t1 t2 size <<<"$out"
    ttfb+=("$t1"); total+=("$t2")
  done
  med() { printf '%s\n' "$@" | sort -n | sed -n 3p; }
  [ $first -eq 1 ] || echo ","
  first=0
  printf '  "%s": {"http": %s, "ttfb_ms": %.0f, "total_ms": %.0f, "bytes": %s}' "$name" "$code" "$(echo "$(med "${ttfb[@]}")*1000" | bc)" "$(echo "$(med "${total[@]}")*1000" | bc)" "$size"
done
echo
echo "}"
