<?php

namespace App\Brainstormer\Synthesis;

use App\Brainstormer\Knowledge\ConflictService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;

/**
 * Snapshot gotowy do strategii = snapshot wiedzy (wyłącznie zatwierdzone rewizje, przypięte) + przypięta lista
 * braków i sprzeczności: zatwierdzone wpisy typu „brak” (osobno te pochodzące ze sprzeczności), zaakceptowane pytania
 * uzupełniające, nierozstrzygnięte propozycje sprzeczności z syntezy oraz otwarte konflikty źródeł.
 * Odrzucone propozycje i rewizje do niego nie trafiają. Lista ma własną sumę SHA-256 (`extras_hash`).
 */
class StrategySnapshot
{
	public static function create(int $userId, array $project, ?array $run, string $label): array
	{
		global $wpdb;

		$projectId = (int) $project['id'];
		$label = trim($label) !== '' ? $label : 'Do strategii ' . wp_date('Y-m-d H:i');
		$snapshot = SnapshotService::create($userId, $project, $label);
		$items = SnapshotService::items($projectId, (int) $snapshot['id']);
		$proposals = Tables::name('synthesis_proposals');

		$contradictionItems = array_map('intval', $wpdb->get_col($wpdb->prepare(
			"SELECT DISTINCT result_item_id FROM {$proposals} WHERE project_id = %d AND kind = 'contradiction' AND status = 'accepted' AND result_item_id IS NOT NULL",
			$projectId
		)) ?: []);

		$followups = $wpdb->get_results($wpdb->prepare(
			"SELECT p.uuid, p.title, p.category, p.refs FROM {$proposals} p
			WHERE p.project_id = %d AND p.kind = 'followup' AND p.status = 'accepted'
			AND p.id = (SELECT MAX(x.id) FROM {$proposals} x WHERE x.project_id = p.project_id AND x.source_key = p.source_key AND x.status = 'accepted')
			ORDER BY p.category, p.id",
			$projectId
		), ARRAY_A) ?: [];

		$open = $run ? array_filter(SynthesisService::proposals($projectId, (int) $run['id'], 'contradiction'), fn ($p) => in_array($p['status'], ['pending', 'conflict', 'accepting'], true)) : [];

		$extras = [
			'schema' => 'brainstormer.strategy_snapshot.v1',
			'synthesis_run' => $run['uuid'] ?? null,
			'gap_items' => array_values(array_map(fn ($r) => $r['item_uuid'], array_filter($items, fn ($r) => $r['type'] === 'gap' && ! in_array((int) $r['item_id'], $contradictionItems, true)))),
			'contradiction_items' => array_values(array_map(fn ($r) => $r['item_uuid'], array_filter($items, fn ($r) => in_array((int) $r['item_id'], $contradictionItems, true)))),
			'followups' => array_map(fn ($f) => ['uuid' => $f['uuid'], 'title' => $f['title'], 'category' => $f['category'], 'refs' => json_decode((string) $f['refs'], true) ?: []], $followups),
			'unresolved_contradictions' => array_values(array_map(fn ($p) => ['uuid' => $p['uuid'], 'title' => $p['title'], 'body' => $p['body'], 'refs' => $p['refs_data']], $open)),
			'open_conflicts' => array_map(fn ($c) => ['uuid' => $c['uuid'], 'description' => $c['description']], ConflictService::forProject($projectId, 'open')),
			'pending_review' => $run ? (SynthesisService::statusCounts($projectId, (int) $run['id'])['status']['pending'] ?? 0) : 0,
			'figjam' => ['mode' => 'file', 'live' => 'not_verified'],
		];
		$json = wp_json_encode($extras, JSON_UNESCAPED_UNICODE);

		$wpdb->update(Tables::name('knowledge_snapshots'), [
			'purpose' => 'strategy',
			'synthesis_run_id' => $run ? (int) $run['id'] : null,
			'extras' => $json,
			'extras_hash' => hash('sha256', $json),
		], ['id' => (int) $snapshot['id'], 'project_id' => $projectId]);

		Activity::log($userId, 'synthesis.strategy_snapshot', 'knowledge_snapshot', $snapshot['uuid'], $projectId, [
			'items' => (int) $snapshot['item_count'],
			'gaps' => count($extras['gap_items']) + count($extras['followups']),
			'contradictions' => count($extras['contradiction_items']) + count($extras['unresolved_contradictions']),
		]);

		return SnapshotService::find($projectId, $snapshot['uuid']);
	}

	/** Lista braków/sprzeczności snapshotu z weryfikacją sumy; null dla zwykłego snapshotu. */
	public static function extras(array $snapshot): ?array
	{
		if (($snapshot['purpose'] ?? 'general') !== 'strategy' || ! $snapshot['extras']) {
			return null;
		}

		$data = json_decode((string) $snapshot['extras'], true) ?: [];
		$data['intact'] = hash_equals((string) $snapshot['extras_hash'], hash('sha256', (string) $snapshot['extras']));

		return $data;
	}
}
