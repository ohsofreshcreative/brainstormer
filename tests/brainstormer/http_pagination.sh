#!/usr/bin/env bash
# Stronicowanie list (etap 13): projekty (24/stronę) i wiedza (100/stronę) — licznik „X–Y z N”, brak cichego ucięcia,
# filtry zachowane w linkach, strona spoza zakresu → ostatnia, viewer widzi tylko swoje projekty. Dane TEST-S13G (sprzątane).
# Użycie: bash tests/brainstormer/http_pagination.sh <plik kont> <katalog roboczy> <wrapper WP-CLI>
set -uo pipefail
ACCOUNTS="$1"; WORK="$2"; WP="$3"
BASE="${BSTORM_BASE_URL:-http://brainstormer.local}"
APP="$BASE/brainstormer"
mkdir -p "$WORK"
PASS=0; FAIL=0
acc() { python3 -I -c "import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]][sys.argv[3]])" "$ACCOUNTS" "$1" "$2"; }
login() { curl -s -o /dev/null -c "$2" -b "wordpress_test_cookie=WP%20Cookie%20check" --data-urlencode "log=$1" --data-urlencode "pwd=$(acc "$1" password)" -d "testcookie=1" "$BASE/wp-login.php"; }
get() { curl -s -o "$WORK/page.html" -w '%{http_code}' -b "$1" "$2"; }
has() { grep -qF -- "$1" "$WORK/page.html"; }
cnt() { grep -o -- "$1" "$WORK/page.html" | wc -l | tr -d ' '; }
result() { if [ "$2" = 1 ]; then PASS=$((PASS + 1)); echo "PASS $1 $3"; else FAIL=$((FAIL + 1)); echo "FAIL $1 $3"; fi; }

cat > "$WORK/fixture.php" <<'PHP'
<?php
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Projects\ProjectService;
WP_CLI::runcommand('eval-file ' . escapeshellarg($args[0]) . ' TEST-S13G', ['launch' => false, 'return' => true]);
$u = (int) get_user_by('login', 'bstorm_test_strategist')->ID;
$first = null;
for ($i = 1; $i <= 30; $i++) {
	$p = ProjectService::create($u, ['name' => sprintf('TEST-S13G Lista %02d', $i), 'industry' => $i % 2 ? 'TESTBranżaA' : 'TESTBranżaB']);
	$first ??= $p;
}
for ($i = 1; $i <= 105; $i++) {
	KnowledgeService::create($u, $first, ['type' => 'hypothesis', 'category' => $i % 2 ? 'audience' : 'goals', 'title' => sprintf('Hipoteza listy %03d', $i), 'body' => 'Dane syntetyczne.']);
}
echo $first['uuid'];
PHP
CLEAN="$(cd "$(dirname "$0")" && pwd)/cleanup_test_projects.php"
P=$("$WP" eval-file "$WORK/fixture.php" "$CLEAN" 2>/dev/null | tail -1)
ST="$WORK/st.jar"; VI="$WORK/vi.jar"
login bstorm_test_strategist "$ST"; login bstorm_test_viewer "$VI"

code=$(get "$ST" "$APP/projekty?q=TEST-S13G")
result P1 $([ "$code" = 200 ] && has 'Pokazano 1–24 z 30' && [ "$(cnt 'TEST-S13G Lista')" = 24 ] && has 'rel="next"' && ! has 'rel="prev"' && echo 1 || echo 0) "projekty strona 1: 24 z 30, link Następna ($code)"
grep -o 'href="[^"]*rel="next"' "$WORK/page.html" >/dev/null 2>&1
next=$(grep -o 'href="[^"]*" rel="next"' "$WORK/page.html" | head -1 | sed 's/^href="//; s/" rel="next"$//; s/&amp;/\&/g; s/&#038;/\&/g')
result P2 $(echo "$next" | grep -q 'q=TEST-S13G' && echo "$next" | grep -q 'strona=2' && echo 1 || echo 0) "link następnej strony zachowuje filtr q ($next)"
code=$(get "$ST" "$APP/projekty?q=TEST-S13G&strona=2")
result P3 $([ "$code" = 200 ] && has 'Pokazano 25–30 z 30' && [ "$(cnt 'TEST-S13G Lista')" = 6 ] && has 'rel="prev"' && ! has 'rel="next"' && has 'Strona 2 z 2' && echo 1 || echo 0) "projekty strona 2: 6 pozostałych, brak zgubionych ($code)"
code=$(get "$ST" "$APP/projekty?q=TEST-S13G&strona=99")
result P4 $([ "$code" = 200 ] && has 'Pokazano 25–30 z 30' && echo 1 || echo 0) "strona spoza zakresu → ostatnia ($code)"
code=$(get "$ST" "$APP/projekty?q=TEST-S13G&strona=-5%3Cscript%3E")
result P5 $([ "$code" = 200 ] && has 'Pokazano 1–24 z 30' && ! has '<script>' && echo 1 || echo 0) "niepoprawny numer strony (XSS) → strona 1, bez odbicia w HTML ($code)"
code=$(get "$ST" "$APP/projekty?q=TEST-S13G&branza=TESTBran%C5%BCaA")
result P6 $([ "$code" = 200 ] && has 'Pokazano 1–15 z 15' && ! has 'rel="next"' && echo 1 || echo 0) "filtr branży + licznik całości (15) ($code)"
code=$(get "$VI" "$APP/projekty?q=TEST-S13G")
result P7 $([ "$code" = 200 ] && ! has 'TEST-S13G Lista' && echo 1 || echo 0) "viewer bez członkostwa nie widzi projektów ani ich liczby ($code)"

code=$(get "$ST" "$APP/projekty/$P/wiedza")
result K1 $([ "$code" = 200 ] && has 'Pokazano 1–100 z 105' && [ "$(cnt 'Hipoteza listy ')" = 100 ] && echo 1 || echo 0) "wiedza strona 1: 100 z 105 ($code)"
code=$(get "$ST" "$APP/projekty/$P/wiedza?strona=2")
result K2 $([ "$code" = 200 ] && has 'Pokazano 101–105 z 105' && [ "$(cnt 'Hipoteza listy ')" = 5 ] && echo 1 || echo 0) "wiedza strona 2: 5 pozostałych ($code)"
code=$(get "$ST" "$APP/projekty/$P/wiedza?kategoria=goals")
result K3 $([ "$code" = 200 ] && has 'Pokazano 1–52 z 52' && ! has 'rel="next"' && echo 1 || echo 0) "filtr kategorii: licznik po filtrze (52) ($code)"
code=$(get "$VI" "$APP/projekty/$P/wiedza")
result K4 $([ "$code" = 404 ] || [ "$code" = 403 ] && echo 1 || echo 0) "viewer bez członkostwa: wiedza projektu niedostępna ($code)"

"$WP" eval-file "$CLEAN" TEST-S13G >/dev/null 2>&1
echo "SUMMARY pass=$PASS fail=$FAIL"
[ "$FAIL" = 0 ]
