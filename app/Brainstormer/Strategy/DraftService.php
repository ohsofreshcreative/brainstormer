<?php

namespace App\Brainstormer\Strategy;

use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Ai\ProposalService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Propozycje treści raportu przez silnik generowania (etap 05; generator wg typu dokumentu: `ux_strategy`, `marketing_strategy`):
 * całość albo jedna sekcja.
 * Każda propozycja dotyczy jednej sekcji i pamięta rewizję dokumentu oraz hash sekcji z chwili zlecenia.
 * Akceptacja (pojedyncza lub zbiorcza) tworzy JEDNĄ nową rewizję dokumentu z zastąpionymi sekcjami — wyłącznie gdy
 * sekcja nie zmieniła się od zlecenia; inaczej propozycja przechodzi w `conflict` i nic nie jest nadpisywane.
 * Odrzucenie nie zmienia dokumentu. Podwójne kliknięcie → „już zapisano” (blokada wiersza dokumentu i propozycji).
 */
class DraftService
{
	public const TARGET = 'document_section';

	public static function kind(array $doc): string
	{
		return \App\Brainstormer\Ai\Prompts::forDocument($doc['type']);
	}

	public static function request(int $userId, array $project, array $doc, string $section, string $snapshotUuid, string $requestToken, array $options = []): array
	{
		DocumentService::authorize($userId, $project);

		return GenerationService::request($userId, $project, self::kind($doc), [
			'snapshot' => $snapshotUuid !== '' ? $snapshotUuid : (string) $doc['snapshot_uuid'],
			'section' => $section,
			'document' => $doc['uuid'],
		], $requestToken, $options);
	}

	public static function runs(int $projectId, array $doc, int $limit = 20): array
	{
		global $wpdb;

		$ids = $wpdb->get_col($wpdb->prepare(
			'SELECT uuid FROM ' . Tables::name('generation_runs') . " WHERE project_id = %d AND kind = %s AND JSON_UNQUOTE(JSON_EXTRACT(params, '$.document')) = %s ORDER BY id DESC LIMIT %d",
			$projectId, self::kind($doc), $doc['uuid'], $limit
		)) ?: [];

		return array_values(array_filter(array_map(fn ($uuid) => GenerationService::find($projectId, $uuid), $ids)));
	}

	public static function runBelongs(array $run, array $doc): bool
	{
		return $run['kind'] === self::kind($doc) && ($run['params_data']['document'] ?? '') === $doc['uuid'];
	}

	/** Propozycje dokumentu (opcjonalnie: jednego przebiegu), w kolejności sekcji szablonu. */
	public static function proposals(int $projectId, array $doc, ?int $runId = null, ?string $status = null): array
	{
		$rows = $runId ? ProposalService::forRun($projectId, $runId) : array_merge(...array_map(fn ($s) => ProposalService::forProject($projectId, $s, 200), $status ? [$status] : ['pending', 'conflict']));
		$order = array_flip(Template::keys(Template::get($doc['type'])));

		$rows = array_values(array_filter($rows, fn ($p) => $p['target_type'] === self::TARGET && str_starts_with((string) $p['target_id'], $doc['uuid'] . ':') && (! $status || $p['status'] === $status)));
		usort($rows, fn ($a, $b) => [$b['run_id'], $order[$a['payload_data']['section_key']] ?? 99] <=> [$a['run_id'], $order[$b['payload_data']['section_key']] ?? 99]);

		return $rows;
	}

	/** Liczba oczekujących propozycji per sekcja. */
	public static function pendingBySection(int $projectId, array $doc): array
	{
		$out = [];

		foreach (self::proposals($projectId, $doc, null, 'pending') as $p) {
			$out[$p['payload_data']['section_key']] = ($out[$p['payload_data']['section_key']] ?? 0) + 1;
		}

		return $out;
	}

	/** Podgląd: proponowana sekcja zbudowana tak, jak trafi do dokumentu, bieżąca sekcja i diff. */
	public static function review(int $projectId, array $doc, array $proposal): array
	{
		$key = $proposal['payload_data']['section_key'];
		$current = DocumentService::section($doc['content'], $key);
		$proposed = self::build($projectId, $doc, $proposal, $current);

		return [
			'current' => $current,
			'proposed' => $proposed,
			'diff' => DocumentService::diff($current, $proposed),
			'changed_since' => Blocks::hash($current) !== ($proposal['payload_data']['base_section_hash'] ?? ''),
			'base_revision' => $proposal['base_revision_id'] ? DocumentService::revisionById($projectId, (int) $proposal['base_revision_id']) : null,
		];
	}

	/**
	 * @param array[] $proposals propozycje tego dokumentu
	 * @return array{outcomes: array<string, string>, revision: ?array}
	 */
	public static function accept(int $userId, array $project, array $doc, array $proposals): array
	{
		global $wpdb;

		DocumentService::authorize($userId, $project);
		$projectId = (int) $project['id'];
		$outcomes = [];

		foreach ($proposals as $p) {
			if ($p['target_type'] !== self::TARGET || ! str_starts_with((string) $p['target_id'], $doc['uuid'] . ':')) {
				throw new ValidationException('not_found', 'Propozycja nie dotyczy tego dokumentu.', null, 404);
			}
		}

		$table = Tables::name('generation_proposals');
		$revision = DocumentService::mutate($userId, $project, $doc, null, function (array $content) use ($proposals, $projectId, $userId, $table, &$outcomes, $wpdb, $doc) {
			$changed = [];
			$accepted = [];
			$snapshotId = null;
			$modes = [];

			foreach ($proposals as $p) {
				$status = $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE id = %d AND project_id = %d FOR UPDATE", (int) $p['id'], $projectId));

				if ($status !== 'pending') {
					$outcomes[$p['uuid']] = $status === 'accepted' ? 'already' : ($status === 'conflict' ? 'conflict' : 'decided');
					continue;
				}

				$key = $p['payload_data']['section_key'];

				if (isset($changed[$key])) {
					$outcomes[$p['uuid']] = 'duplicate'; // dwie propozycje tej samej sekcji w jednej decyzji — druga czeka
					continue;
				}

				$current = DocumentService::section($content, $key);

				if (Blocks::hash($current) !== ($p['payload_data']['base_section_hash'] ?? '')) {
					$wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'conflict' WHERE id = %d AND status = 'pending'", (int) $p['id']));
					$outcomes[$p['uuid']] = 'conflict';
					continue;
				}

				$section = self::build($projectId, $doc, $p, $current);
				$content['sections'] = array_map(fn ($s) => $s['key'] === $key ? $section : $s, $content['sections']);
				$changed[$key] = $section;
				$accepted[] = $p;
				$snapshotId = (int) $p['snapshot_id'];
				$modes[$p['mode']] = true;
				$outcomes[$p['uuid']] = 'accepted';
			}

			if ($changed === []) {
				return null;
			}

			return [
				'content' => $content,
				'origin' => isset($modes['live']) ? 'ai' : 'ai_fixture',
				'note' => sprintf('Akceptacja propozycji AI (%s) — sekcje: %s', implode('/', array_map('strtoupper', array_keys($modes))), implode(', ', array_keys($changed))),
				'keys' => array_keys($changed),
				'snapshot_id' => $snapshotId,
				'sections' => array_values($changed),
				'after' => function (array $revision) use ($accepted, $table, $userId, $wpdb) {
					foreach ($accepted as $p) {
						$wpdb->query($wpdb->prepare(
							"UPDATE {$table} SET status = 'accepted', decided_by = %d, decided_at = %s, applied_ref = %s WHERE id = %d AND status = 'pending'",
							$userId, current_time('mysql', true), $revision['uuid'], (int) $p['id']
						));
					}
				},
			];
		});

		Activity::log($userId, 'strategy.accept', 'strategy_document', $doc['uuid'], $projectId, ['outcomes' => array_count_values($outcomes), 'revision' => $revision['revision_no'] ?? null]);

		if (in_array('conflict', $outcomes, true)) {
			Activity::log($userId, 'strategy.conflict', 'strategy_document', $doc['uuid'], $projectId, ['proposals' => array_keys(array_filter($outcomes, fn ($o) => $o === 'conflict'))]);
		}

		return ['outcomes' => $outcomes, 'revision' => $revision];
	}

	public static function reject(int $userId, array $project, array $doc, array $proposal, string $note): string
	{
		DocumentService::authorize($userId, $project);

		if ($proposal['status'] === 'rejected') {
			return 'already';
		}

		ProposalService::reject($userId, $project, $proposal, $note);
		Activity::log($userId, 'strategy.reject', 'strategy_document', $doc['uuid'], (int) $project['id'], ['proposal' => $proposal['uuid'], 'section' => $proposal['payload_data']['section_key']]);

		return 'rejected';
	}

	/**
	 * Sekcja z propozycji: bloki z nowymi ID na planszach, braki ze snapshotu przebiegu (deterministycznie)
	 * + braki i założenia z propozycji, pewność liczona z bloków.
	 */
	private static function build(int $projectId, array $doc, array $proposal, ?array $current): array
	{
		$payload = $proposal['payload_data'];
		$template = Template::section(Template::get($doc['type'], (int) $doc['template_version']), $payload['section_key']);
		$snapshot = SnapshotService::find($projectId, (string) self::snapshotUuid($projectId, (int) $proposal['snapshot_id']));
		$blocks = array_map(fn ($b) => ['id' => wp_generate_uuid4()] + $b, $payload['blocks']);
		$gaps = $snapshot ? DocumentService::snapshotGaps($projectId, (int) $snapshot['id'], $template) : [];

		foreach ($payload['gaps'] ?? [] as $text) {
			$gaps[] = ['text' => $text, 'refs' => [], 'origin' => 'ai'];
		}

		return [
			'key' => $payload['section_key'],
			'title' => $payload['title'],
			'hidden' => (bool) ($current['hidden'] ?? false),
			'origin' => $proposal['mode'] === 'live' ? 'ai' : 'ai_fixture',
			'edited' => false,
			'snapshot' => $snapshot['uuid'] ?? '',
			'run' => $proposal['run_uuid'],
			'confidence' => Blocks::sectionConfidence($blocks),
			'gaps' => array_slice($gaps, 0, 30),
			'assumptions' => array_slice($payload['assumptions'] ?? [], 0, 20),
			'pages' => Blocks::paginate($payload['title'], $blocks, array_column($current['pages'] ?? [], 'id')),
		];
	}

	private static function snapshotUuid(int $projectId, int $snapshotId): ?string
	{
		global $wpdb;

		return $wpdb->get_var($wpdb->prepare('SELECT uuid FROM ' . Tables::name('knowledge_snapshots') . ' WHERE id = %d AND project_id = %d', $snapshotId, $projectId));
	}
}
