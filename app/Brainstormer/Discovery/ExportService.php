<?php

namespace App\Brainstormer\Discovery;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Snapshot eksportu Discovery: niemutowalny JSON (format `brainstormer.discovery.v1`) przygotowany z ZATWIERDZONEGO
 * zestawu pytań, ograniczony do wybranego zakresu (sekcje, opcjonalnie odpowiedzi). Kolejne eksporty sesji mają
 * rosnący numer wersji; SHA-256 pozwala wykryć zmianę pliku. Nic nie jest wysyłane automatycznie — plik pobiera
 * członek projektu (etap 07 użyje go do wymiany z FigJam).
 */
class ExportService
{
	public const FORMAT = 'brainstormer.discovery.v1';
	public const NO_SECTION = 'bez-sekcji';

	/**
	 * @param array{sections?: array<int, string>, include_answers?: bool, include_help?: bool} $scope
	 */
	public static function create(int $userId, array $project, array $session, array $scope, int $expectedSet): array
	{
		global $wpdb;

		DiscoveryService::authorize($userId, $project);
		$projectId = (int) $project['id'];
		$exports = Tables::name('discovery_exports');
		$wpdb->query('START TRANSACTION');

		try {
			$locked = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('discovery_sessions') . ' WHERE id = %d AND project_id = %d AND deleted_at IS NULL FOR UPDATE', (int) $session['id'], $projectId), ARRAY_A);

			if (! $locked || (int) $locked['set_version'] !== $expectedSet) {
				throw new ValidationException('set_conflict', 'Zestaw pytań zmienił się od otwarcia formularza — sprawdź aktualny stan i przygotuj eksport ponownie.', null, 409);
			}

			if (! in_array($locked['status'], ['approved', 'completed'], true) || (int) $locked['approved_set_version'] !== (int) $locked['set_version']) {
				throw new ValidationException('set_not_approved', 'Eksport przygotowuje się wyłącznie z zatwierdzonego zestawu pytań. Zatwierdź bieżący zestaw (zmiany po zatwierdzeniu wymagają ponownego zatwierdzenia).', null, 409);
			}

			$sections = DiscoveryService::sections((int) $locked['id']);
			$allowed = array_merge(array_column($sections, 'uuid'), [self::NO_SECTION]);
			$chosen = array_values(array_unique(array_map('strval', $scope['sections'] ?? [])));

			if ($chosen === [] || array_diff($chosen, $allowed) !== []) {
				throw new ValidationException('scope_invalid', 'Wybierz co najmniej jedną sekcję z tej sesji.', 'sections', 422);
			}

			$includeAnswers = (bool) ($scope['include_answers'] ?? false);
			$includeHelp = (bool) ($scope['include_help'] ?? false);
			$version = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(version_no), 0) + 1 FROM {$exports} WHERE session_id = %d", (int) $locked['id']));
			$uuid = wp_generate_uuid4();
			$now = current_time('mysql', true);
			$payload = self::payload($project, $locked, $sections, $chosen, $includeAnswers, $includeHelp, $uuid, $version, $now);
			$count = array_sum(array_map(fn ($s) => count($s['questions']), $payload['sections']));

			if ($count === 0) {
				throw new ValidationException('scope_empty', 'Wybrany zakres nie zawiera żadnego pytania z zatwierdzonego zestawu.', 'sections', 422);
			}

			$json = self::encode($payload);
			$wpdb->insert($exports, [
				'uuid' => $uuid,
				'project_id' => $projectId,
				'session_id' => (int) $locked['id'],
				'version_no' => $version,
				'set_version' => (int) $locked['set_version'],
				'scope' => wp_json_encode(['sections' => $chosen, 'include_answers' => $includeAnswers, 'include_help' => $includeHelp]),
				'payload' => $json,
				'sha256' => hash('sha256', $json),
				'question_count' => $count,
				'created_by' => $userId,
				'created_at' => $now,
			]);

			$wpdb->query('COMMIT');
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		Activity::log($userId, 'discovery.export_create', 'discovery_export', $uuid, $projectId, ['session' => $session['uuid'], 'version' => $version, 'questions' => $count]);

		return self::find($projectId, (int) $session['id'], $uuid);
	}

	public static function forSession(int $projectId, int $sessionId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT e.id, e.uuid, e.version_no, e.set_version, e.scope, e.sha256, e.question_count, e.created_at, u.display_name AS author
			FROM ' . Tables::name('discovery_exports') . " e LEFT JOIN {$wpdb->users} u ON u.ID = e.created_by
			WHERE e.project_id = %d AND e.session_id = %d ORDER BY e.version_no DESC",
			$projectId,
			$sessionId
		), ARRAY_A) ?: [];
	}

	public static function find(int $projectId, int $sessionId, string $uuid): ?array
	{
		global $wpdb;

		if (! wp_is_uuid($uuid)) {
			return null;
		}

		$row = $wpdb->get_row($wpdb->prepare(
			'SELECT e.*, u.display_name AS author FROM ' . Tables::name('discovery_exports') . " e LEFT JOIN {$wpdb->users} u ON u.ID = e.created_by
			WHERE e.project_id = %d AND e.session_id = %d AND e.uuid = %s",
			$projectId,
			$sessionId,
			$uuid
		), ARRAY_A);

		if (! $row) {
			return null;
		}

		$row['payload_data'] = json_decode((string) $row['payload'], true) ?: [];
		$row['scope_data'] = json_decode((string) $row['scope'], true) ?: [];
		$row['intact'] = hash_equals((string) $row['sha256'], hash('sha256', (string) $row['payload']));

		return $row;
	}

	/** Pobranie pliku: tylko członek projektu (odczyt), prywatne nagłówki, audyt. */
	public static function download(int $userId, array $project, array $export): never
	{
		if (! ProjectPolicy::canView($userId, (int) $project['id'])) {
			wp_die('', '', ['response' => 404]);
		}

		Activity::log($userId, 'discovery.export_download', 'discovery_export', $export['uuid'], (int) $project['id'], ['version' => (int) $export['version_no']]);
		$filename = sprintf('discovery-%s-v%d.json', substr($export['uuid'], 0, 8), (int) $export['version_no']);

		nocache_headers();
		status_header(200); // trasa aplikacji nie jest zapytaniem WP — bez tego zostaje status 404
		header('Content-Type: application/json; charset=utf-8');
		header('Content-Disposition: attachment; filename="' . $filename . '"');
		header("Content-Security-Policy: sandbox; default-src 'none'");
		header('Cache-Control: private, no-store');
		header('X-Content-Type-Options: nosniff');
		header('X-Bstorm-Sha256: ' . $export['sha256']);

		echo $export['payload']; // JSON zakodowany przy tworzeniu (wp_json_encode), pobierany jako załącznik
		exit;
	}

	private static function payload(array $project, array $session, array $sections, array $chosen, bool $answers, bool $help, string $uuid, int $version, string $now): array
	{
		$questions = array_filter(DiscoveryService::questions((int) $session['id']), fn ($q) => (int) $q['selected'] === 1);
		$groups = [];

		foreach ($sections as $section) {
			if (in_array($section['uuid'], $chosen, true)) {
				$groups[(int) $section['id']] = ['uuid' => $section['uuid'], 'title' => $section['title'], 'position' => (int) $section['position'], 'questions' => []];
			}
		}

		if (in_array(self::NO_SECTION, $chosen, true)) {
			$groups[0] = ['uuid' => null, 'title' => 'Bez sekcji', 'position' => count($sections) + 1, 'questions' => []];
		}

		foreach ($questions as $q) {
			$key = $q['section_id'] === null ? 0 : (int) $q['section_id'];

			if (! isset($groups[$key])) {
				continue;
			}

			$item = [
				'uuid' => $q['uuid'],
				'version' => (int) $q['version'],
				'position' => count($groups[$key]['questions']) + 1,
				'category' => $q['category'],
				'text' => $q['text'],
			];

			if ($help) {
				$item['help'] = (string) $q['help'];
			}

			if ($answers) {
				$item['answer'] = $q['answer_state'] === 'empty' && ! $q['answer_uuid'] ? ['state' => 'empty'] : [
					'uuid' => $q['answer_uuid'],
					'version' => $q['answer_version'],
					'state' => $q['answer_state'],
					'text' => $q['answer_text'],
					'source' => $q['answer_source'],
					'for_question_version' => (int) $q['answer_question_version'],
				];
			}

			$groups[$key]['questions'][] = $item;
		}

		return [
			'format' => self::FORMAT,
			'export' => ['uuid' => $uuid, 'version' => $version, 'created_at' => gmdate('c', strtotime($now . ' UTC'))],
			'project' => ['uuid' => $project['uuid']],
			'session' => [
				'uuid' => $session['uuid'],
				'title' => $session['title'],
				'goal' => (string) $session['goal'],
				'scope' => (string) $session['scope'],
				'agenda' => (string) $session['agenda'],
				'set_version' => (int) $session['set_version'],
				'approved_at' => $session['approved_at'] ? gmdate('c', strtotime($session['approved_at'] . ' UTC')) : null,
			],
			'scope' => ['sections' => $chosen, 'include_answers' => $answers, 'include_help' => $help],
			'sections' => array_values($groups),
		];
	}

	private static function encode(array $payload): string
	{
		return (string) wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
	}
}
