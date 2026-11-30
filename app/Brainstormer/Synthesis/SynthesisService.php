<?php

namespace App\Brainstormer\Synthesis;

use App\Brainstormer\Discovery\Catalog as DiscoveryCatalog;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Knowledge\Catalog;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Synteza Discovery: odpowiedzi (ręczne, z warsztatu i z importu FigJam) → propozycje wiedzy do przeglądu.
 * Synteza jest lokalna i ekstrakcyjna — treść propozycji to dosłowna odpowiedź albo jawny szablon braku/sprzeczności;
 * nic nie jest dopowiadane, a odpowiedzi nie są modyfikowane (tylko odczyt).
 *  - odpowiedź od klienta / z warsztatu / z FigJam → fakt (evidence: wersja odpowiedzi),
 *  - ustalenie zespołu, kopia z innej sesji, nieznane źródło → hipoteza,
 *  - brak odpowiedzi / „nie wiadomo” → brak + pytanie uzupełniające (nigdy fakt),
 *  - różne odpowiedzi na to samo pytanie w kilku sesjach → sprzeczność (obie wersje jawnie) + pytanie uzupełniające.
 * Ponowna synteza: wpis już zaakceptowany z tą samą wersją odpowiedzi jest pomijany; zmieniona odpowiedź daje propozycję
 * aktualizacji tego wpisu z `base_revision_id` (kontrola wersji przy akceptacji).
 */
class SynthesisService
{
	public const KINDS = [
		'insight' => 'Wniosek z odpowiedzi',
		'gap' => 'Brak',
		'contradiction' => 'Sprzeczność',
		'followup' => 'Pytanie uzupełniające',
	];

	public const STATUSES = [
		'pending' => 'Do przeglądu',
		'accepting' => 'W trakcie akceptacji',
		'accepted' => 'Zaakceptowana',
		'rejected' => 'Odrzucona',
		'conflict' => 'Konflikt wersji',
		'superseded' => 'Zastąpiona nowszą syntezą',
	];

	public const FACT_SOURCES = ['workshop', 'client', 'figjam'];

	public const FLAGS = [
		'team_assumption' => 'Ustalenie zespołu — hipoteza do potwierdzenia z klientem.',
		'copied' => 'Odpowiedź skopiowana z innej sesji — hipoteza do potwierdzenia.',
		'source_unknown' => 'Nieznane źródło odpowiedzi — zapisano jako hipotezę.',
		'contradicted' => 'Inna sesja podaje inną odpowiedź — zobacz sprzeczność; zapisano jako hipotezę.',
		'figjam' => 'Odpowiedź z importu FigJam.',
	];

	public static function build(int $userId, array $project, array $sessionUuids, string $requestToken): array
	{
		global $wpdb;

		KnowledgeService::authorize($userId, $project);
		$projectId = (int) $project['id'];

		if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $requestToken)) {
			throw new ValidationException('request_token_invalid', 'Formularz wygasł — odśwież stronę i spróbuj ponownie.', null, 400);
		}

		$requestKey = hash('sha256', $projectId . '|synthesis|' . $requestToken);

		if ($existing = self::findByKey($projectId, $requestKey)) {
			return $existing; // podwójne kliknięcie / odświeżenie → ten sam przebieg
		}

		$sessions = self::sessions($projectId, $sessionUuids);
		$candidates = self::candidates($projectId, $sessions);
		$plan = self::plan($projectId, $candidates['proposals']);
		$summary = self::summary($sessions, $candidates, $plan);
		$uuid = wp_generate_uuid4();
		$now = current_time('mysql', true);
		$inputs = array_column($candidates['proposals'], 'input_ref');
		sort($inputs);

		$wpdb->query('START TRANSACTION');

		try {
			$suppress = $wpdb->suppress_errors(true);
			$ok = $wpdb->insert(Tables::name('synthesis_runs'), [
				'uuid' => $uuid,
				'project_id' => $projectId,
				'request_key' => $requestKey,
				'scope' => wp_json_encode(array_column($sessions, 'uuid')),
				'input_hash' => hash('sha256', implode("\n", $inputs)),
				'summary' => wp_json_encode($summary, JSON_UNESCAPED_UNICODE),
				'proposal_count' => count($plan['create']),
				'created_by' => $userId,
				'created_at' => $now,
			]);
			$wpdb->suppress_errors($suppress);

			if (! $ok) {
				$wpdb->query('ROLLBACK');

				return self::findByKey($projectId, $requestKey) ?? throw new \RuntimeException('synthesis_run_insert');
			}

			$runId = (int) $wpdb->insert_id;

			foreach ($plan['supersede'] as $id) {
				$wpdb->query($wpdb->prepare('UPDATE ' . Tables::name('synthesis_proposals') . " SET status = 'superseded', updated_at = %s WHERE id = %d AND status IN ('pending', 'conflict')", $now, $id));
			}

			foreach ($plan['create'] as $i => $p) {
				$row = [
					'uuid' => wp_generate_uuid4(),
					'project_id' => $projectId,
					'run_id' => $runId,
					'position' => $i + 1,
					'kind' => $p['kind'],
					'source_key' => $p['source_key'],
					'input_ref' => $p['input_ref'],
					'type' => $p['type'],
					'category' => $p['category'],
					'title' => $p['title'],
					'body' => $p['body'],
					'refs' => wp_json_encode($p['refs']),
					'flags' => wp_json_encode($p['flags']),
					'original' => wp_json_encode(array_intersect_key($p, array_flip(['type', 'category', 'title', 'body', 'refs'])), JSON_UNESCAPED_UNICODE),
					'target_item_id' => $p['target_item_id'],
					'base_revision_id' => $p['base_revision_id'],
					'status' => 'pending',
					'created_at' => $now,
					'updated_at' => $now,
				];

				if (! $wpdb->insert(Tables::name('synthesis_proposals'), $row)) {
					throw new \RuntimeException('synthesis_proposal_insert');
				}
			}

			$wpdb->query('COMMIT');
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		Activity::log($userId, 'synthesis.build', 'synthesis_run', $uuid, $projectId, ['sessions' => count($sessions), 'proposals' => count($plan['create']), 'unchanged' => $plan['unchanged']]);

		return self::find($projectId, $uuid);
	}

	/*--- Odczyt ---*/

	public static function find(int $projectId, string $uuid): ?array
	{
		return wp_is_uuid($uuid) ? (self::runs($projectId, 'r.uuid = %s', [$uuid])[0] ?? null) : null;
	}

	public static function findByKey(int $projectId, string $requestKey): ?array
	{
		return self::runs($projectId, 'r.request_key = %s', [$requestKey])[0] ?? null;
	}

	public static function forProject(int $projectId, int $limit = 20): array
	{
		return self::runs($projectId, '1 = 1', [], $limit);
	}

	public static function latest(int $projectId): ?array
	{
		return self::runs($projectId, '1 = 1', [], 1)[0] ?? null;
	}

	/** Propozycje przebiegu z opcjonalnym filtrem rodzaju i statusu. */
	public static function proposals(int $projectId, int $runId, string $kind = '', string $status = ''): array
	{
		global $wpdb;

		$sql = 'SELECT p.*, u.display_name AS decider, i.uuid AS target_uuid, ri.uuid AS result_uuid
			FROM ' . Tables::name('synthesis_proposals') . " p
			LEFT JOIN {$wpdb->users} u ON u.ID = p.decided_by
			LEFT JOIN " . Tables::name('knowledge_items') . ' i ON i.id = p.target_item_id AND i.project_id = p.project_id
			LEFT JOIN ' . Tables::name('knowledge_items') . ' ri ON ri.id = p.result_item_id AND ri.project_id = p.project_id
			WHERE p.project_id = %d AND p.run_id = %d';
		$args = [$projectId, $runId];

		if ($kind !== '') {
			$sql .= ' AND p.kind = %s';
			$args[] = $kind;
		}

		if ($status !== '') {
			$sql .= ' AND p.status = %s';
			$args[] = $status;
		}

		$rows = $wpdb->get_results($wpdb->prepare($sql . ' ORDER BY p.position', ...$args), ARRAY_A) ?: [];

		return array_map([self::class, 'hydrate'], $rows);
	}

	public static function proposal(int $projectId, string $uuid): ?array
	{
		global $wpdb;

		if (! wp_is_uuid($uuid)) {
			return null;
		}

		$row = $wpdb->get_row($wpdb->prepare(
			'SELECT p.*, u.display_name AS decider, i.uuid AS target_uuid, ri.uuid AS result_uuid, r.uuid AS run_uuid
			FROM ' . Tables::name('synthesis_proposals') . " p
			JOIN " . Tables::name('synthesis_runs') . " r ON r.id = p.run_id AND r.project_id = p.project_id
			LEFT JOIN {$wpdb->users} u ON u.ID = p.decided_by
			LEFT JOIN " . Tables::name('knowledge_items') . ' i ON i.id = p.target_item_id AND i.project_id = p.project_id
			LEFT JOIN ' . Tables::name('knowledge_items') . ' ri ON ri.id = p.result_item_id AND ri.project_id = p.project_id
			WHERE p.project_id = %d AND p.uuid = %s',
			$projectId, $uuid
		), ARRAY_A);

		return $row ? self::hydrate($row) : null;
	}

	public static function statusCounts(int $projectId, int $runId): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT kind, status, COUNT(*) AS n FROM ' . Tables::name('synthesis_proposals') . ' WHERE project_id = %d AND run_id = %d GROUP BY kind, status',
			$projectId, $runId
		), ARRAY_A) ?: [];
		$out = ['status' => [], 'kind' => []];

		foreach ($rows as $row) {
			$out['status'][$row['status']] = ($out['status'][$row['status']] ?? 0) + (int) $row['n'];
			$out['kind'][$row['kind']] = ($out['kind'][$row['kind']] ?? 0) + (int) $row['n'];
		}

		return $out;
	}

	/** Pochodzenie propozycji do wyświetlenia (etykiety referencji rozwiązywane z bazy w chwili odczytu). */
	public static function provenance(int $projectId, array $proposal): array
	{
		$out = [];

		foreach ($proposal['refs_data'] as $token) {
			try {
				$ref = \App\Brainstormer\Knowledge\SourceRefs::resolve($projectId, [$token])[0];
			} catch (ValidationException) {
				$out[] = ['token' => $token, 'label' => 'Źródło niedostępne (usunięte lub spoza projektu)', 'excerpt' => '', 'kind' => 'missing', 'session' => null];
				continue;
			}

			$loc = json_decode((string) $ref['locator'], true) ?: [];
			$out[] = [
				'token' => $token,
				'kind' => $ref['ref_kind'],
				'label' => in_array($ref['ref_kind'], ['answer', 'question'], true) ? self::discoveryLabel($projectId, $ref) : ($ref['ref_kind'] === 'note' ? 'Notatka projektu' : 'Fragment materiału'),
				'excerpt' => $ref['excerpt'],
				'session' => $loc['session'] ?? null,
				'node' => $loc['node'] ?? null,
			];
		}

		return $out;
	}

	public static function hydrate(array $row): array
	{
		$row['refs_data'] = json_decode((string) $row['refs'], true) ?: [];
		$row['flags_data'] = json_decode((string) $row['flags'], true) ?: [];
		$row['original_data'] = json_decode((string) $row['original'], true) ?: [];
		$row['version'] = (int) $row['version'];

		return $row;
	}

	/*--- Budowa ---*/

	private static function sessions(int $projectId, array $uuids): array
	{
		$all = DiscoveryService::forProject($projectId);
		$uuids = array_values(array_unique(array_filter(array_map('strval', $uuids))));

		if ($uuids === []) {
			$sessions = $all;
		} else {
			$byUuid = array_column($all, null, 'uuid');
			$sessions = [];

			foreach ($uuids as $uuid) {
				if (! isset($byUuid[$uuid])) {
					throw new ValidationException('session_invalid', 'Wybrana sesja Discovery nie istnieje w tym projekcie.', 'sessions', 422);
				}

				$sessions[] = $byUuid[$uuid];
			}
		}

		if ($sessions === []) {
			throw new ValidationException('no_sessions', 'Projekt nie ma sesji Discovery — utwórz sesję i zbierz odpowiedzi (w aplikacji lub przez FigJam).', 'sessions', 422);
		}

		usort($sessions, fn ($a, $b) => (int) $a['id'] <=> (int) $b['id']);

		return $sessions;
	}

	/** Kandydaci na propozycje z bieżących wersji odpowiedzi (bez zapisu). */
	private static function candidates(int $projectId, array $sessions): array
	{
		global $wpdb;

		$parents = [];

		foreach ($wpdb->get_results($wpdb->prepare('SELECT id, source_question_id FROM ' . Tables::name('discovery_questions') . ' WHERE project_id = %d', $projectId), ARRAY_A) ?: [] as $row) {
			$parents[(int) $row['id']] = $row['source_question_id'] !== null ? (int) $row['source_question_id'] : null;
		}

		$rootOf = function (int $id) use ($parents): int {
			$seen = [];

			while (($parents[$id] ?? null) !== null && ! isset($seen[$id])) {
				$seen[$id] = true;
				$id = $parents[$id];
			}

			return $id;
		};

		$groups = [];
		$textRoot = [];
		$notApplicable = [];
		$stats = ['questions' => 0, 'answered' => 0, 'not_applicable' => 0, 'unselected' => 0, 'figjam_answers' => 0, 'sessions' => []];

		// 1. Zebranie pytań: grupa = to samo pytanie w różnych sesjach (linia kopii albo identyczna treść)
		foreach ($sessions as $session) {
			$sessionStats = ['uuid' => $session['uuid'], 'title' => $session['title'], 'questions' => 0, 'answered' => 0, 'gaps' => 0, 'figjam' => 0];

			foreach (DiscoveryService::questions((int) $session['id']) as $q) {
				if (! (int) $q['selected']) {
					$stats['unselected']++;
					continue;
				}

				$stats['questions']++;
				$sessionStats['questions']++;

				$root = $rootOf((int) $q['id']);
				$key = $textRoot[self::norm($q['text'])] ??= $root;

				if ($q['answer_state'] === 'not_applicable') {
					// „Nie dotyczy” w dowolnej sesji wyklucza brak dla tego pytania
					$stats['not_applicable']++;
					$notApplicable[$key] = true;
					continue;
				}

				$answered = $q['answer_state'] === 'answered' && trim((string) $q['answer_text']) !== '';

				if ($answered) {
					$stats['answered']++;
					$sessionStats['answered']++;

					if ($q['answer_source'] === 'figjam') {
						$stats['figjam_answers']++;
						$sessionStats['figjam']++;
					}
				} else {
					$sessionStats['gaps']++;
				}

				$groups[$key][] = ['question' => $q, 'session' => $session, 'answered' => $answered];
			}

			$stats['sessions'][] = $sessionStats;
		}

		$proposals = [];

		// 2. Propozycje per grupa
		foreach ($groups as $groupKey => $members) {
			$first = $members[0]['question'];
			$category = isset(Catalog::CATEGORIES[$first['category']]) ? $first['category'] : 'company';
			$answered = array_values(array_filter($members, fn ($m) => $m['answered']));

			if ($answered === [] && isset($notApplicable[$groupKey])) {
				continue;
			}

			if ($answered === []) {
				// Brak odpowiedzi w każdej sesji → brak + pytanie uzupełniające (nigdy fakt)
				$refs = array_map(fn ($m) => 'question:' . $m['question']['uuid'], $members);
				$where = implode(', ', array_map(fn ($m) => '„' . $m['session']['title'] . '”', $members));
				$unknown = array_filter($members, fn ($m) => $m['question']['answer_state'] === 'unknown') !== [];
				$inputRef = 'gap:' . substr(hash('sha256', implode('|', array_map(fn ($m) => $m['question']['uuid'] . ':' . $m['question']['answer_state'] . ':' . $m['question']['answer_version'], $members))), 0, 40);
				$proposals[] = [
					'kind' => 'gap', 'source_key' => 'q:' . $first['uuid'], 'input_ref' => $inputRef, 'type' => 'gap', 'category' => $category,
					'title' => self::title('Brak: ' . $first['text']),
					'body' => ($unknown ? sprintf('Pytanie omówiono (sesje: %s), ale nikt nie znał odpowiedzi.', $where) : sprintf('Pytanie bez odpowiedzi (sesje: %s).', $where)) . ' Brak danych — nie przyjmujemy żadnej wartości.',
					'refs' => $refs, 'flags' => [],
				];
				$proposals[] = [
					'kind' => 'followup', 'source_key' => 'f:' . $first['uuid'], 'input_ref' => $inputRef, 'type' => 'gap', 'category' => $category,
					'title' => self::title($first['text']),
					'body' => 'Pytanie uzupełniające do kolejnej rozmowy z klientem lub warsztatu (brak odpowiedzi).',
					'refs' => $refs, 'flags' => [],
				];
				continue;
			}

			// Odpowiedzi zgodne (ta sama treść) łączą się w jeden wniosek z kilkoma źródłami
			$clusters = [];

			foreach ($answered as $m) {
				$clusters[self::norm($m['question']['answer_text'])][] = $m;
			}

			$contradicted = count($clusters) > 1;

			foreach ($clusters as $cluster) {
				$lead = $cluster[0]['question'];
				$uuids = array_map(fn ($m) => $m['question']['answer_uuid'], $cluster);
				$sources = array_map(fn ($m) => (string) $m['question']['answer_source'], $cluster);
				$flags = [];

				foreach ($sources as $source) {
					$flags[] = match (true) {
						$source === 'internal' => 'team_assumption',
						$source === 'copy' => 'copied',
						! isset(DiscoveryCatalog::ANSWER_SOURCES[$source]) => 'source_unknown',
						$source === 'figjam' => 'figjam',
						default => null,
					};
				}

				if ($contradicted) {
					$flags[] = 'contradicted';
				}

				sort($uuids);
				$proposals[] = [
					'kind' => 'insight',
					'source_key' => 'q:' . $lead['uuid'],
					'input_ref' => count($uuids) === 1 ? 'answer:' . $uuids[0] : 'answers:' . substr(hash('sha256', implode('|', $uuids)), 0, 40),
					'type' => ! $contradicted && array_intersect($sources, self::FACT_SOURCES) !== [] ? 'fact' : 'hypothesis',
					'category' => $category,
					'title' => self::title($lead['text']),
					'body' => (string) $lead['answer_text'],
					'refs' => array_map(fn ($m) => 'answer:' . $m['question']['answer_uuid'], $cluster),
					'flags' => array_values(array_unique(array_filter($flags))),
				];
			}

			if (! $contradicted) {
				continue;
			}

			// Sprzeczność: obie (wszystkie) wersje jawnie, żadna nie jest przyjęta + pytanie rozstrzygające
			$lines = [];
			$refs = [];
			$short = [];

			foreach ($answered as $m) {
				$q = $m['question'];
				$lines[] = sprintf('• Sesja „%s” — %s, odpowiedź v%d: „%s”', $m['session']['title'], DiscoveryCatalog::ANSWER_SOURCES[$q['answer_source']] ?? 'nieznane źródło', (int) $q['answer_version'], $q['answer_text']);
				$refs[] = 'answer:' . $q['answer_uuid'];
				$short[] = mb_substr(preg_replace('/\s+/u', ' ', $q['answer_text']), 0, 40);
			}

			$sortedRefs = $refs;
			sort($sortedRefs);
			$inputRef = 'c:' . substr(hash('sha256', implode('|', $sortedRefs)), 0, 40);
			$proposals[] = [
				'kind' => 'contradiction', 'source_key' => 'c:' . $first['uuid'], 'input_ref' => $inputRef, 'type' => 'gap', 'category' => $category,
				'title' => self::title('Sprzeczność: ' . $first['text']),
				'body' => "Sesje podają różne odpowiedzi — żadna nie została przyjęta jako obowiązująca:\n" . implode("\n", $lines),
				'refs' => $refs, 'flags' => [],
			];
			$proposals[] = [
				'kind' => 'followup', 'source_key' => 'fc:' . $first['uuid'], 'input_ref' => $inputRef, 'type' => 'gap', 'category' => $category,
				'title' => self::title('Która odpowiedź jest aktualna: „' . implode('” czy „', array_unique($short)) . '”? (' . $first['text'] . ')'),
				'body' => 'Pytanie uzupełniające rozstrzygające sprzeczność między sesjami.',
				'refs' => $refs, 'flags' => [],
			];
		}

		return ['proposals' => $proposals, 'stats' => $stats];
	}

	/**
	 * Porównanie z wcześniejszymi decyzjami: pomiń to, co zaakceptowano z tym samym wejściem albo już czeka na przegląd;
	 * zmienione wejście aktualizuje wcześniej zaakceptowany wpis (z rewizją bazową), a starsze oczekujące są zastępowane.
	 */
	private static function plan(int $projectId, array $proposals): array
	{
		global $wpdb;

		$create = [];
		$supersede = [];
		$unchanged = 0;
		$pendingElsewhere = 0;
		$table = Tables::name('synthesis_proposals');

		foreach ($proposals as $p) {
			$previous = $wpdb->get_results($wpdb->prepare(
				"SELECT id, input_ref, status, result_item_id FROM {$table} WHERE project_id = %d AND source_key = %s AND status IN ('accepted', 'pending', 'conflict', 'accepting') ORDER BY id DESC",
				$projectId, $p['source_key']
			), ARRAY_A) ?: [];

			$accepted = null;
			$skip = false;

			foreach ($previous as $prev) {
				if ($prev['status'] === 'accepted') {
					$accepted ??= $prev;
					continue;
				}

				if ($prev['input_ref'] === $p['input_ref']) {
					$skip = true;
					$pendingElsewhere++;
				} elseif ($prev['status'] !== 'accepting') {
					$supersede[] = (int) $prev['id'];
				}
			}

			if ($skip) {
				continue;
			}

			if ($accepted && $accepted['input_ref'] === $p['input_ref']) {
				$unchanged++;
				continue;
			}

			$p['target_item_id'] = null;
			$p['base_revision_id'] = null;

			if ($accepted && $accepted['result_item_id'] && $p['kind'] !== 'followup') {
				$item = KnowledgeRepository::findById($projectId, (int) $accepted['result_item_id']);

				if ($item) {
					$p['target_item_id'] = (int) $item['id'];
					$p['base_revision_id'] = (int) $item['current_revision_id'];
				}
			}

			$create[] = $p;
		}

		return ['create' => $create, 'supersede' => array_values(array_unique($supersede)), 'unchanged' => $unchanged, 'pending_elsewhere' => $pendingElsewhere];
	}

	private static function summary(array $sessions, array $candidates, array $plan): array
	{
		$byCategory = [];
		$counts = ['insight' => 0, 'gap' => 0, 'contradiction' => 0, 'followup' => 0, 'fact' => 0, 'hypothesis' => 0];

		foreach ($candidates['proposals'] as $p) {
			$counts[$p['kind']]++;

			if ($p['kind'] === 'insight') {
				$counts[$p['type']]++;
			}

			if ($p['kind'] !== 'followup') {
				$bucket = $p['kind'] === 'insight' ? $p['type'] : $p['kind'];
				$byCategory[$p['category']][$bucket] = ($byCategory[$p['category']][$bucket] ?? 0) + 1;
			}
		}

		return [
			'counts' => $counts,
			'categories' => $byCategory,
			'stats' => $candidates['stats'],
			'created' => count($plan['create']),
			'unchanged' => $plan['unchanged'],
			'pending_elsewhere' => $plan['pending_elsewhere'],
			'superseded' => count($plan['supersede']),
			'figjam' => ['answers' => $candidates['stats']['figjam_answers'], 'mode' => 'file', 'live' => 'not_verified'],
		];
	}

	private static function discoveryLabel(int $projectId, array $ref): string
	{
		global $wpdb;

		$row = $wpdb->get_row($wpdb->prepare(
			'SELECT q.text AS question_text, s.title AS session_title FROM ' . Tables::name('discovery_questions') . ' q
			JOIN ' . Tables::name('discovery_sessions') . ' s ON s.id = q.session_id AND s.project_id = q.project_id WHERE q.id = %d AND q.project_id = %d',
			(int) $ref['question_id'], $projectId
		), ARRAY_A) ?: [];

		return \App\Brainstormer\Knowledge\SourceRefs::discoveryLabel($ref + $row);
	}

	private static function runs(int $projectId, string $where, array $args, int $limit = 1): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT r.*, u.display_name AS author FROM ' . Tables::name('synthesis_runs') . " r LEFT JOIN {$wpdb->users} u ON u.ID = r.created_by
			WHERE r.project_id = %d AND {$where} ORDER BY r.id DESC LIMIT %d",
			$projectId, ...array_merge($args, [$limit])
		), ARRAY_A) ?: [];

		foreach ($rows as &$row) {
			$row['summary_data'] = json_decode((string) $row['summary'], true) ?: [];
			$row['scope_data'] = json_decode((string) $row['scope'], true) ?: [];
		}

		return $rows;
	}

	private static function title(string $text): string
	{
		$text = trim(preg_replace('/\s+/u', ' ', $text));

		return mb_strlen($text) > KnowledgeService::TITLE_MAX ? mb_substr($text, 0, KnowledgeService::TITLE_MAX - 1) . '…' : $text;
	}

	private static function norm(?string $text): string
	{
		return mb_strtolower(trim(preg_replace('/[\s[:punct:]]+/u', ' ', (string) $text)));
	}
}
