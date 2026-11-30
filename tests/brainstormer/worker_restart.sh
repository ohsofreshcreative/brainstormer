#!/usr/bin/env bash
# Restart workera na realnym procesie (etap 13): job parsowania przejęty przez `wp bstorm jobs work`, proces zabity
# SIGKILL w trakcie, recover dopiero po wygaśnięciu lease, ponowne wykonanie bez duplikatów. Dane TEST-S13W (sprzątane).
# Użycie: bash tests/brainstormer/worker_restart.sh <wrapper WP-CLI> <katalog fixture z notes.txt> <katalog roboczy>
set -uo pipefail
WP="$1"; FIX="$2"; WORK="$3"; mkdir -p "$WORK"
DIR="$(cd "$(dirname "$0")" && pwd)"
PASS=0; FAIL=0
result() { if [ "$2" = 1 ]; then PASS=$((PASS + 1)); echo "PASS $1 $3"; else FAIL=$((FAIL + 1)); echo "FAIL $1 $3"; fi; }
cat > "$WORK/w.php" <<'PHP'
<?php
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Sources\SourceRepository;
use App\Brainstormer\Sources\SourceService;
global $wpdb;
[$cmd, $a, $b] = array_pad($args, 3, '');
$u = (int) get_user_by('login', 'bstorm_test_strategist')->ID;
$jobs = $wpdb->prefix . 'bstorm_jobs';
switch ($cmd) {
	case 'setup':
		WP_CLI::runcommand('eval-file ' . escapeshellarg($b) . ' TEST-S13W', ['launch' => false, 'return' => true]);
		$p = ProjectService::create($u, ['name' => 'TEST-S13W Restart workera']);
		$tmp = wp_tempnam('n.txt');
		copy($a . '/notes.txt', $tmp);
		$s = SourceService::upload($u, $p, ['tmp_name' => $tmp, 'name' => 'notes.txt', 'error' => UPLOAD_ERR_OK], 'TEST notes', false);
		echo $p['uuid'] . ' ' . $s['uuid'];
		break;
	case 'state':
		$p = ProjectRepository::findByUuid($a);
		$s = SourceRepository::find((int) $p['id'], $b);
		$v = SourceRepository::versionById((int) $s['current_version_id']);
		$j = $wpdb->get_row($wpdb->prepare("SELECT status, attempts, lease_until > UTC_TIMESTAMP() AS lease_valid FROM {$jobs} WHERE project_id = %d ORDER BY id DESC LIMIT 1", (int) $p['id']), ARRAY_A);
		$chunks = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}bstorm_source_chunks WHERE source_version_id = %d", (int) $v['id']));
		$njobs = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$jobs} WHERE project_id = %d", (int) $p['id']));
		echo implode(' ', [$j['status'] ?? '-', $j['attempts'] ?? '-', $j['lease_valid'] ?? '-', $v['parse_status'], $chunks, $njobs]);
		break;
	case 'expire':
		$p = ProjectRepository::findByUuid($a);
		$wpdb->query($wpdb->prepare("UPDATE {$jobs} SET lease_until = UTC_TIMESTAMP() - INTERVAL 5 SECOND WHERE project_id = %d AND status = 'running'", (int) $p['id']));
		echo 'ok';
		break;
	case 'recover':
		echo JobQueue::recoverOrphans();
		break;
	case 'cleanup':
		WP_CLI::runcommand('eval-file ' . escapeshellarg($a) . ' TEST-S13W', ['launch' => false, 'return' => true]);
		echo 'ok';
		break;
}
PHP
read -r P SRC <<<"$("$WP" eval-file "$WORK/w.php" setup "$FIX" "$DIR/cleanup_test_projects.php" 2>/dev/null | tail -1)"
read -r st at lv ps ch nj <<<"$("$WP" eval-file "$WORK/w.php" state "$P" "$SRC" 2>/dev/null)"
result W0 $([ "$st" = queued ] && echo 1 || echo 0) "job parsowania w kolejce ($st)"
# Worker z wolnym parserem (zmienna honorowana tylko w local/development)
BSTORM_TEST_PARSER_SLEEP=30 "$WP" bstorm jobs work --drain --max-jobs=1 --timeout=90 > "$WORK/worker1.log" 2>&1 &
WPID=$!
for i in $(seq 1 40); do
  read -r st at lv ps ch nj <<<"$("$WP" eval-file "$WORK/w.php" state "$P" "$SRC" 2>/dev/null)"
  [ "$st" = running ] && break
  sleep 0.5
done
sleep 2
# SIGKILL całego drzewa (worker + izolowany proces joba)
pkill -9 -P "$WPID" 2>/dev/null; kill -9 "$WPID" 2>/dev/null; pkill -9 -f "bstorm jobs run" 2>/dev/null
wait "$WPID" 2>/dev/null
sleep 1
read -r st at lv ps ch nj <<<"$("$WP" eval-file "$WORK/w.php" state "$P" "$SRC" 2>/dev/null)"
result W1 $([ "$st" = running ] && [ "$lv" = 1 ] && [ "$ch" = 0 ] && echo 1 || echo 0) "po SIGKILL: job running z ważnym lease, brak częściowych fragmentów (status=$st lease=$lv chunks=$ch parse=$ps)"
r=$("$WP" eval-file "$WORK/w.php" recover 2>/dev/null)
read -r st at lv ps ch nj <<<"$("$WP" eval-file "$WORK/w.php" state "$P" "$SRC" 2>/dev/null)"
result W2 $([ "$st" = running ] && echo 1 || echo 0) "recover przed wygaśnięciem lease nie przejmuje joba (brak podwójnego wykonania; odzyskano=$r)"
"$WP" eval-file "$WORK/w.php" expire "$P" >/dev/null 2>&1
r=$("$WP" eval-file "$WORK/w.php" recover 2>/dev/null)
read -r st at lv ps ch nj <<<"$("$WP" eval-file "$WORK/w.php" state "$P" "$SRC" 2>/dev/null)"
result W3 $([ "$r" -ge 1 ] && [ "$st" = queued ] && echo 1 || echo 0) "po wygaśnięciu lease recover → queued (odzyskano=$r, status=$st, próby=$at)"
"$WP" bstorm jobs work --drain --max-jobs=5 > "$WORK/worker2.log" 2>&1
read -r st at lv ps ch nj <<<"$("$WP" eval-file "$WORK/w.php" state "$P" "$SRC" 2>/dev/null)"
result W4 $([ "$st" = succeeded ] && [ "$ps" = parsed ] && [ "$ch" -gt 0 ] && [ "$at" = 2 ] && [ "$nj" = 1 ] && echo 1 || echo 0) "nowy worker kończy job: succeeded w próbie 2, parsed, fragmenty=$ch, jeden job (jobs=$nj)"
"$WP" bstorm jobs work --drain --max-jobs=5 > "$WORK/worker3.log" 2>&1
read -r st2 at2 lv2 ps2 ch2 nj2 <<<"$("$WP" eval-file "$WORK/w.php" state "$P" "$SRC" 2>/dev/null)"
result W5 $([ "$ch2" = "$ch" ] && [ "$at2" = 2 ] && echo 1 || echo 0) "kolejny start workera nie powtarza joba ani nie duplikuje fragmentów ($ch2)"
"$WP" eval-file "$WORK/w.php" cleanup "$DIR/cleanup_test_projects.php" >/dev/null 2>&1
echo "SUMMARY pass=$PASS fail=$FAIL"
[ "$FAIL" = 0 ]
