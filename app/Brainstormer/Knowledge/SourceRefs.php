<?php

namespace App\Brainstormer\Knowledge;

use App\Brainstormer\Projects\NoteService;
use App\Brainstormer\Sources\SourceRepository;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Referencje wiedzy do źródeł: fragment tekstu wersji materiału (`chunk:{wersja}:{strona}:{fragment}`)
 * albo notatka projektu (`note:{uuid}`), a od etapu 08 także wersja odpowiedzi Discovery (`answer:{uuid wersji}`) i pytanie
 * Discovery (`question:{uuid}` — wskazanie braku, nie evidence). Fragment wskazujemy kluczem stabilnym (wersja + strona + indeks),
 * bo ponowny odczyt wymienia wiersze fragmentów. Każde źródło musi należeć do tego samego projektu.
 * Cytat (excerpt) jest kopiowany do referencji — rewizja pokazuje, na czym się opierała.
 */
class SourceRefs
{
	public const MAX_REFS = 20;
	private const EXCERPT_CHARS = 400;
	private const OPTIONS_LIMIT = 300;

	/**
	 * @param string[] $tokens
	 * @return array<int, array<string, mixed>> wiersze do zapisu (bez revision_id)
	 */
	public static function resolve(int $projectId, array $tokens): array
	{
		global $wpdb;

		$tokens = array_values(array_unique(array_filter(array_map(fn ($t) => trim((string) $t), $tokens), 'strlen')));

		if (count($tokens) > self::MAX_REFS) {
			throw new ValidationException('too_many_refs', sprintf('Wpis może mieć najwyżej %d źródeł.', self::MAX_REFS), 'refs');
		}

		$rows = [];

		foreach ($tokens as $token) {
			if (preg_match('/^chunk:([0-9a-f-]{36}):(\d{1,6}):(\d{1,6})$/', $token, $m)) {
				$version = $wpdb->get_row($wpdb->prepare(
					'SELECT v.id, v.source_id FROM ' . Tables::name('source_versions') . ' v
					JOIN ' . Tables::name('sources') . " s ON s.id = v.source_id AND s.project_id = v.project_id AND s.status = 'active'
					WHERE v.uuid = %s AND v.project_id = %d AND v.purged_at IS NULL",
					$m[1], $projectId
				), ARRAY_A);
				$chunk = $version ? $wpdb->get_row($wpdb->prepare(
					'SELECT locator, text FROM ' . Tables::name('source_chunks') . ' WHERE project_id = %d AND source_version_id = %d AND page = %d AND fragment_index = %d',
					$projectId, $version['id'], (int) $m[2], (int) $m[3]
				), ARRAY_A) : null;

				if (! $chunk) {
					throw self::outside();
				}

				$rows[] = [
					'ref_kind' => 'chunk',
					'source_id' => (int) $version['source_id'],
					'source_version_id' => (int) $version['id'],
					'page' => (int) $m[2],
					'fragment_index' => (int) $m[3],
					'note_id' => null,
					'answer_id' => null,
					'question_id' => null,
					'locator' => $chunk['locator'],
					'excerpt' => mb_substr($chunk['text'], 0, self::EXCERPT_CHARS),
				];
			} elseif (preg_match('/^note:([0-9a-f-]{36})$/', $token, $m)) {
				$note = NoteService::find($projectId, $m[1]);

				if (! $note) {
					throw self::outside();
				}

				$rows[] = [
					'ref_kind' => 'note',
					'source_id' => null,
					'source_version_id' => null,
					'page' => null,
					'fragment_index' => null,
					'note_id' => (int) $note['id'],
					'answer_id' => null,
					'question_id' => null,
					'locator' => '',
					'excerpt' => mb_substr($note['title'] . ': ' . $note['body'], 0, self::EXCERPT_CHARS),
				];
			} elseif (preg_match('/^(answer|question):([0-9a-f-]{36})$/', $token, $m)) {
				$rows[] = self::discoveryRef($projectId, $m[1], $m[2]);
			} else {
				throw self::outside();
			}
		}

		return $rows;
	}

	/** Referencje będące evidence (pytanie bez odpowiedzi wskazuje brak, nie dowód). */
	public static function isEvidence(array $ref): bool
	{
		return in_array($ref['ref_kind'], ['chunk', 'note', 'answer'], true);
	}

	/** Wersja odpowiedzi albo pytanie z niesuniętej sesji Discovery tego projektu; lokalizacja: sesja, pytanie, node FigJam. */
	private static function discoveryRef(int $projectId, string $kind, string $uuid): array
	{
		global $wpdb;

		$q = Tables::name('discovery_questions');
		$s = Tables::name('discovery_sessions');

		if ($kind === 'answer') {
			$row = $wpdb->get_row($wpdb->prepare(
				'SELECT a.id, a.uuid, a.version_no, a.state, a.text, a.source, a.source_note, q.id AS question_id, q.uuid AS question_uuid, q.text AS question_text, s.uuid AS session_uuid, s.title AS session_title
				FROM ' . Tables::name('discovery_answers') . " a
				JOIN {$q} q ON q.id = a.question_id AND q.project_id = a.project_id
				JOIN {$s} s ON s.id = a.session_id AND s.project_id = a.project_id AND s.deleted_at IS NULL
				WHERE a.uuid = %s AND a.project_id = %d",
				$uuid, $projectId
			), ARRAY_A);

			if (! $row || $row['state'] !== 'answered') {
				throw self::outside();
			}

			return [
				'ref_kind' => 'answer',
				'source_id' => null,
				'source_version_id' => null,
				'page' => null,
				'fragment_index' => null,
				'note_id' => null,
				'answer_id' => (int) $row['id'],
				'question_id' => (int) $row['question_id'],
				'locator' => wp_json_encode(array_filter([
					'session' => $row['session_uuid'],
					'question' => $row['question_uuid'],
					'version' => (int) $row['version_no'],
					'source' => $row['source'],
					'node' => self::figjamNode($row),
				])),
				'excerpt' => mb_substr((string) $row['text'], 0, self::EXCERPT_CHARS),
			];
		}

		$row = $wpdb->get_row($wpdb->prepare(
			"SELECT q.id, q.uuid, q.text, q.version, s.uuid AS session_uuid FROM {$q} q
			JOIN {$s} s ON s.id = q.session_id AND s.project_id = q.project_id AND s.deleted_at IS NULL
			WHERE q.uuid = %s AND q.project_id = %d",
			$uuid, $projectId
		), ARRAY_A);

		if (! $row) {
			throw self::outside();
		}

		return [
			'ref_kind' => 'question',
			'source_id' => null,
			'source_version_id' => null,
			'page' => null,
			'fragment_index' => null,
			'note_id' => null,
			'answer_id' => null,
			'question_id' => (int) $row['id'],
			'locator' => wp_json_encode(['session' => $row['session_uuid'], 'question' => $row['uuid'], 'version' => (int) $row['version']]),
			'excerpt' => mb_substr((string) $row['text'], 0, self::EXCERPT_CHARS),
		];
	}

	/** Node ID karteczki odpowiedzi z importu FigJam (z mapy node'ów; awaryjnie z opisu źródła importu). */
	private static function figjamNode(array $answer): ?string
	{
		global $wpdb;

		if ($answer['source'] !== 'figjam') {
			return null;
		}

		$node = $wpdb->get_var($wpdb->prepare(
			'SELECT m.node_id FROM ' . Tables::name('figjam_node_map') . " m WHERE m.kind = 'answer' AND m.object_uuid = %s ORDER BY m.id DESC LIMIT 1",
			$answer['question_uuid']
		));

		if (! $node && preg_match('/node\s+(I?[0-9]+:[0-9]+(?:;[0-9]+:[0-9]+)*)/', (string) $answer['source_note'], $m)) {
			$node = $m[1];
		}

		return $node ?: null;
	}

	/** Referencje rewizji z danymi do wyświetlenia i tokenem (do ponownego wyboru w formularzu). */
	public static function forRevision(int $projectId, int $revisionId): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT r.*, s.uuid AS source_uuid, s.title AS source_title, s.status AS source_status, v.uuid AS version_uuid, v.version_no,
				n.uuid AS note_uuid, n.title AS note_title, n.deleted_at AS note_deleted_at,
				da.uuid AS answer_uuid, da.version_no AS answer_version, da.source AS answer_source, dq.uuid AS question_uuid, dq.text AS question_text,
				ds.uuid AS session_uuid, ds.title AS session_title, ds.deleted_at AS session_deleted_at
			FROM ' . Tables::name('knowledge_source_refs') . ' r
			LEFT JOIN ' . Tables::name('sources') . ' s ON s.id = r.source_id AND s.project_id = r.project_id
			LEFT JOIN ' . Tables::name('source_versions') . ' v ON v.id = r.source_version_id AND v.project_id = r.project_id
			LEFT JOIN ' . Tables::name('project_notes') . ' n ON n.id = r.note_id AND n.project_id = r.project_id
			LEFT JOIN ' . Tables::name('discovery_answers') . ' da ON da.id = r.answer_id AND da.project_id = r.project_id
			LEFT JOIN ' . Tables::name('discovery_questions') . ' dq ON dq.id = r.question_id AND dq.project_id = r.project_id
			LEFT JOIN ' . Tables::name('discovery_sessions') . ' ds ON ds.id = dq.session_id AND ds.project_id = r.project_id
			WHERE r.project_id = %d AND r.revision_id = %d ORDER BY r.id',
			$projectId,
			$revisionId
		), ARRAY_A) ?: [];

		foreach ($rows as &$row) {
			$row['token'] = match ($row['ref_kind']) {
				'chunk' => sprintf('chunk:%s:%d:%d', $row['version_uuid'], $row['page'], $row['fragment_index']),
				'note' => 'note:' . $row['note_uuid'],
				'answer' => 'answer:' . $row['answer_uuid'],
				default => 'question:' . $row['question_uuid'],
			};
			$row['label'] = match ($row['ref_kind']) {
				'chunk' => sprintf('%s · wersja %d · %s', $row['source_title'], $row['version_no'], SourceRepository::locatorLabel($row['locator'])),
				'note' => 'Notatka: ' . $row['note_title'],
				default => self::discoveryLabel($row),
			};
		}

		unset($row);

		return $rows;
	}

	/**
	 * Fragmenty bieżących wersji materiałów i notatki projektu do wyboru w formularzu.
	 * @return array<string, array<string, string>> grupa → [token → etykieta]
	 */
	public static function options(int $projectId): array
	{
		global $wpdb;

		$chunks = $wpdb->get_results($wpdb->prepare(
			'SELECT s.title, v.uuid AS version_uuid, v.version_no, c.page, c.fragment_index, c.locator, LEFT(c.text, 90) AS preview
			FROM ' . Tables::name('sources') . ' s
			JOIN ' . Tables::name('source_versions') . ' v ON v.id = s.current_version_id AND v.project_id = s.project_id
			JOIN ' . Tables::name('source_chunks') . " c ON c.source_version_id = v.id AND c.project_id = s.project_id
			WHERE s.project_id = %d AND s.status = 'active' AND v.purged_at IS NULL
			ORDER BY s.title, c.page, c.fragment_index LIMIT %d",
			$projectId,
			self::OPTIONS_LIMIT
		), ARRAY_A) ?: [];

		$groups = [];

		foreach ($chunks as $chunk) {
			$group = sprintf('%s (wersja %d)', $chunk['title'], $chunk['version_no']);
			$token = sprintf('chunk:%s:%d:%d', $chunk['version_uuid'], $chunk['page'], $chunk['fragment_index']);
			$preview = trim(preg_replace('/\s+/u', ' ', $chunk['preview']));
			$groups[$group][$token] = SourceRepository::locatorLabel($chunk['locator']) . ' — ' . $preview . (mb_strlen($preview) >= 88 ? '…' : '');
		}

		foreach (NoteService::forProject($projectId) as $note) {
			$groups['Notatki projektu']['note:' . $note['uuid']] = $note['title'];
		}

		return $groups;
	}

	/** Etykieta referencji Discovery: sesja · pytanie · wersja odpowiedzi · źródło · node FigJam. */
	public static function discoveryLabel(array $row): string
	{
		$loc = json_decode((string) $row['locator'], true) ?: [];
		$question = mb_substr(preg_replace('/\s+/u', ' ', (string) ($row['question_text'] ?? '')), 0, 80);
		$parts = ['Discovery: ' . ($row['session_title'] ?? 'sesja usunięta'), '„' . $question . (mb_strlen($question) >= 80 ? '…' : '') . '”'];

		if ($row['ref_kind'] === 'answer') {
			$parts[] = 'odpowiedź v' . (int) ($loc['version'] ?? $row['answer_version'] ?? 0);
			$parts[] = \App\Brainstormer\Discovery\Catalog::ANSWER_SOURCES[$loc['source'] ?? ''] ?? 'nieznane źródło';

			if (! empty($loc['node'])) {
				$parts[] = 'FigJam node ' . $loc['node'];
			}
		} else {
			$parts[] = 'pytanie bez odpowiedzi';
		}

		return implode(' · ', $parts);
	}

	/** Liczba referencji wiedzy do notatki — notatka używana nie może zostać usunięta. */
	public static function noteUsage(int $projectId, int $noteId): int
	{
		global $wpdb;

		return (int) $wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM ' . Tables::name('knowledge_source_refs') . ' WHERE project_id = %d AND note_id = %d',
			$projectId,
			$noteId
		));
	}

	private static function outside(): ValidationException
	{
		return new ValidationException('ref_outside_project', 'Wskazane źródło nie istnieje w tym projekcie (albo zostało usunięte). Wybierz fragment lub notatkę z listy.', 'refs');
	}
}
