<?php

namespace App\Brainstormer\Figjam;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Plik app_to_figjam: zatwierdzony zestaw pytań sesji z miejscami na odpowiedzi i znanymi node ID z mapy
 * (gdy podano file_key), aby plugin aktualizował własne node zamiast tworzyć duplikaty. Nic nie jest wysyłane —
 * operator pobiera plik i wczytuje go w pluginie.
 */
class BoardExport
{
	public static function create(int $userId, array $project, array $session, string $fileKey = ''): array
	{
		global $wpdb;

		DiscoveryService::authorize($userId, $project);
		$fileKey = trim($fileKey);

		if (! $session['set_approved']) {
			throw new ValidationException('set_not_approved', 'Eksport do FigJam wymaga zatwierdzonego zestawu pytań (aktualna wersja zestawu).', null, 409);
		}

		if ($fileKey !== '' && ! Exchange::isFileKey($fileKey)) {
			throw new ValidationException('file_key_invalid', 'Klucz pliku FigJam to 10–64 znaki A–Z, a–z, 0–9 (fragment adresu boardu po /board/).', 'file_key');
		}

		$binding = $fileKey !== '' ? NodeMap::binding((int) $session['id'], $fileKey) : null;
		$map = $binding ? NodeMap::nodes((int) $binding['id']) : [];
		$node = fn (string $kind, ?string $uuid) => $uuid !== null && ($map[$kind . ':' . $uuid]['status'] ?? '') === 'active' ? $map[$kind . ':' . $uuid]['node_id'] : null;

		$questions = array_values(array_filter(DiscoveryService::questions((int) $session['id']), fn ($q) => (int) $q['selected'] === 1));

		if (! $questions) {
			throw new ValidationException('set_empty', 'Zestaw nie zawiera pytań.', null, 422);
		}

		$sections = [];
		$order = 0;
		$items = [];

		foreach ($questions as $q) {
			$key = $q['section_uuid'] ?? '';

			if (! isset($sections[$key])) {
				$sections[$key] = [
					'section_id' => $q['section_uuid'],
					'title' => $q['section_title'] ?? 'Bez sekcji',
					'order' => count($sections) + 1,
					'node_id' => $node('section', $q['section_uuid'] ?? $session['uuid']),
				];
			}

			$items[] = [
				'question_id' => $q['uuid'],
				'section_id' => $q['section_uuid'],
				'order' => ++$order,
				'category' => (string) $q['category'],
				'text' => (string) $q['text'],
				'version' => (int) $q['version'],
				'node_id' => $node('question', $q['uuid']),
				'answer' => [
					'node_id' => $node('answer', $q['uuid']),
					'text' => (string) ($q['answer_state'] === 'answered' ? $q['answer_text'] : ''),
					'base_version' => $q['answer_version'] > 0 ? (int) $q['answer_version'] : null,
					'state' => $q['answer_state'],
				],
			];
		}

		$batch = wp_generate_uuid4();
		$now = current_time('mysql', true);
		$doc = [
			'schema' => Exchange::SCHEMA,
			'schema_version' => Exchange::VERSION,
			'direction' => 'app_to_figjam',
			'batch_id' => $batch,
			'created_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime($now . ' UTC')),
			'project_id' => $project['uuid'],
			'session_id' => $session['uuid'],
			'session_title' => $session['title'],
			'set_version' => (int) $session['set_version'],
			'board' => ['file_key' => $fileKey !== '' ? $fileKey : null, 'page_id' => $binding['page_id'] ?? null],
			'sections' => array_values($sections),
			'questions' => $items,
		];
		$json = wp_json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

		$wpdb->insert(Tables::name('figjam_batches'), [
			'uuid' => $batch,
			'project_id' => (int) $project['id'],
			'session_id' => (int) $session['id'],
			'binding_id' => $binding['id'] ?? null,
			'direction' => 'export',
			'status' => 'exported',
			'set_version' => (int) $session['set_version'],
			'sha256' => hash('sha256', $json),
			'payload' => $json,
			'summary' => wp_json_encode(['questions' => count($items), 'sections' => count($sections), 'known_nodes' => count(array_filter(array_merge(array_column($items, 'node_id'), array_column(array_column($items, 'answer'), 'node_id'))))]),
			'created_by' => $userId,
			'created_at' => $now,
		]);
		Activity::log($userId, 'figjam.export', 'figjam_batch', $batch, (int) $project['id'], ['session' => $session['uuid'], 'questions' => count($items), 'file_key' => $fileKey !== '' ? $fileKey : null]);

		return self::find((int) $project['id'], (int) $session['id'], $batch, 'export');
	}

	public static function find(int $projectId, int $sessionId, string $uuid, ?string $direction = null): ?array
	{
		global $wpdb;

		if (! wp_is_uuid($uuid)) {
			return null;
		}

		$row = $wpdb->get_row($wpdb->prepare(
			'SELECT b.*, u.display_name AS author, au.display_name AS applier, fb.file_key FROM ' . Tables::name('figjam_batches') . " b
			LEFT JOIN {$wpdb->users} u ON u.ID = b.created_by
			LEFT JOIN {$wpdb->users} au ON au.ID = b.applied_by
			LEFT JOIN " . Tables::name('figjam_bindings') . ' fb ON fb.id = b.binding_id
			WHERE b.project_id = %d AND b.session_id = %d AND b.uuid = %s' . ($direction ? ' AND b.direction = %s' : '') . ' ORDER BY b.id DESC LIMIT 1',
			...array_filter([$projectId, $sessionId, $uuid, $direction], fn ($v) => $v !== null)
		), ARRAY_A);

		if (! $row) {
			return null;
		}

		$row['plan_data'] = $row['plan'] ? json_decode($row['plan'], true) : null;
		$row['summary_data'] = $row['summary'] ? json_decode($row['summary'], true) : [];

		return $row;
	}

	/** @return array<int, array> */
	public static function forSession(int $projectId, int $sessionId, int $limit = 30): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT b.id, b.uuid, b.direction, b.status, b.set_version, b.summary, b.created_at, b.applied_at, u.display_name AS author, fb.file_key FROM ' . Tables::name('figjam_batches') . " b
			LEFT JOIN {$wpdb->users} u ON u.ID = b.created_by
			LEFT JOIN " . Tables::name('figjam_bindings') . ' fb ON fb.id = b.binding_id
			WHERE b.project_id = %d AND b.session_id = %d ORDER BY b.id DESC LIMIT %d',
			$projectId,
			$sessionId,
			$limit
		), ARRAY_A) ?: [];

		foreach ($rows as &$row) {
			$row['summary_data'] = $row['summary'] ? json_decode($row['summary'], true) : [];
		}

		return $rows;
	}

	public static function download(int $userId, array $project, array $batch): never
	{
		if (! ProjectPolicy::canView($userId, (int) $project['id']) || $batch['direction'] !== 'export') {
			wp_die('', '', ['response' => 404]);
		}

		Activity::log($userId, 'figjam.export_download', 'figjam_batch', $batch['uuid'], (int) $project['id']);
		$filename = sprintf('brainstormer-figjam-%s.json', substr($batch['uuid'], 0, 8));

		nocache_headers();
		status_header(200); // trasa aplikacji nie jest zapytaniem WP — bez tego zostaje status 404
		header('Content-Type: application/json; charset=utf-8');
		header('Content-Disposition: attachment; filename="' . $filename . '"');
		header("Content-Security-Policy: sandbox; default-src 'none'");
		header('Cache-Control: private, no-store');
		header('X-Content-Type-Options: nosniff');
		header('X-Bstorm-Sha256: ' . $batch['sha256']);

		echo $batch['payload']; // JSON zakodowany przy tworzeniu, pobierany jako załącznik
		exit;
	}
}
