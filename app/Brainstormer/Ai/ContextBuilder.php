<?php

namespace App\Brainstormer\Ai;

use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Knowledge\SourceRefs;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Kontekst generowania ograniczony do projektu:
 *  - wiedza: wyłącznie rewizje przypięte w wybranym snapshocie (zatwierdzone),
 *  - materiały: wyłącznie materiały z jawną zgodą `ai_allowed` (aktywne, odczytane fragmenty bieżącej wersji),
 *  - brief projektu i zadana sekcja.
 * Modelowi pokazujemy lokalne identyfikatory (K1, S1…); mapowanie na tokeny zostaje po stronie serwera, więc
 * odpowiedź nie może wskazać źródła spoza kontekstu. Dane są ujęte w znaczniki i neutralizowane (‹ ›).
 */
class ContextBuilder
{
	private const BRIEF_CHARS = 4_000;

	/**
	 * @return array{brief: string, section_key: ?string, items: array<int, array>, omitted: int, tokens_est: int, snapshot_id: ?int, session: ?string}
	 */
	public static function build(array $project, string $kind, array $params, array $prompt, array $config): array
	{
		$projectId = (int) $project['id'];
		$snapshot = null;

		if (($params['snapshot'] ?? '') !== '') {
			$snapshot = SnapshotService::find($projectId, (string) $params['snapshot']);

			if (! $snapshot) {
				throw new ValidationException('snapshot_invalid', 'Wybrany snapshot nie istnieje w tym projekcie.', 'snapshot');
			}
		}

		$session = null;

		if (in_array($kind, ['discovery_questions', 'discovery_plan', 'concept_plan'], true) && (($params['session'] ?? '') !== '' || in_array($kind, ['discovery_plan', 'concept_plan'], true))) {
			$session = \App\Brainstormer\Discovery\DiscoveryService::find($projectId, (string) ($params['session'] ?? ''));

			if (! $session) {
				throw new ValidationException('session_invalid', 'Wybrana sesja Discovery nie istnieje w tym projekcie.', 'session');
			}
		}

		$discoverySections = in_array($kind, ['discovery_plan', 'concept_plan'], true) ? self::discoverySections($session, (string) ($params['section'] ?? '')) : null;

		$isSection = Prompts::isReport($kind);

		$sectionKey = null;
		$document = null;

		if ($isSection) {
			$sectionKey = (string) ($params['section'] ?? '');

			if (! isset(Prompts::sections($kind)[$sectionKey])) {
				throw new ValidationException('section_invalid', 'Wybierz sekcję raportu.', 'section');
			}

			if (! $snapshot) {
				throw new ValidationException('snapshot_required', 'Sekcja raportu powstaje wyłącznie z zatwierdzonej wiedzy — wybierz snapshot.', 'snapshot');
			}
		}

		if (isset(Prompts::KINDS[$kind]['document'])) {
			// Propozycja pamięta rewizję dokumentu i hash każdej sekcji — akceptacja sprawdzi, czy sekcja się nie zmieniła.
			$doc = \App\Brainstormer\Strategy\DocumentService::find($projectId, (string) ($params['document'] ?? ''));

			if (! $doc || $doc['type'] !== Prompts::KINDS[$kind]['document']) {
				throw new ValidationException('document_invalid', 'Dokument raportu nie istnieje w tym projekcie.', null, 404);
			}

			$document = [
				'uuid' => $doc['uuid'],
				'revision_id' => (int) $doc['current_revision_id'],
				'revision_no' => (int) $doc['revision_no'],
				'hashes' => array_combine(array_column($doc['content']['sections'], 'key'), array_map([\App\Brainstormer\Strategy\Blocks::class, 'hash'], $doc['content']['sections'])),
			];
		}

		$isPage = isset(Prompts::KINDS[$kind]['page']);

		if ($isPage) {
			$document = self::page($projectId, $params);

			if (! $snapshot) {
				throw new ValidationException('snapshot_required', 'Dokument nie ma snapshotu wiedzy — plansza powstaje wyłącznie z zatwierdzonej wiedzy.', 'snapshot');
			}
		}

		$budget = $config['max_context_tokens'] - self::tokens($prompt['system'] . $prompt['task'] . $prompt['schema_raw']);
		$brief = self::brief($project);
		$used = self::tokens($brief);
		$items = [];

		foreach ($snapshot ? SnapshotService::items($projectId, (int) $snapshot['id']) : [] as $i => $row) {
			$item = [
				'id' => 'K' . ($i + 1),
				'kind' => 'knowledge',
				'item_id' => (int) $row['item_id'],
				'item_uuid' => $row['item_uuid'],
				'revision_id' => (int) $row['id'],
				'revision_no' => (int) $row['revision_no'],
				'current_revision_id' => (int) $row['current_revision_id'],
				'evidence_tokens' => array_column(SourceRefs::forRevision($projectId, (int) $row['id']), 'token'),
				'type' => $row['type'],
				'category' => $row['category'],
				'title' => $row['title'],
				'text' => $row['body'],
			];
			$used += self::tokens($item['title'] . $item['text']) + 12;
			$items[] = $item;
		}

		if ($used > $budget) {
			throw new ValidationException('context_too_large', sprintf('Kontekst przekracza limit (%d tokenów): zatwierdzona wiedza i brief są większe niż dopuszcza konfiguracja. Zawęź snapshot lub zwiększ limit po stronie serwera.', $config['max_context_tokens']), 'snapshot', 422);
		}

		$omitted = 0;

		if ($isPage && $document['action'] === 'discovery') {
			$n = 0;

			foreach (self::discoveryAnswers($projectId) as $answer) {
				$cost = self::tokens($answer['question'] . $answer['text']) + 12;

				if ($used + $cost > $budget) {
					$omitted++;
					continue;
				}

				$used += $cost;
				$items[] = ['id' => 'D' . (++$n), 'kind' => 'discovery_answer', 'token' => 'answer:' . $answer['uuid'], 'label' => $answer['question'], 'text' => $answer['text']];
			}

			if ($n === 0) {
				throw new ValidationException('discovery_empty', 'Brak odpowiedzi Discovery w projekcie — uzupełnij odpowiedzi w zakładce Discovery albo wybierz inną akcję.', null, 422);
			}
		}

		if (in_array($kind, ['discovery_questions', 'discovery_plan', 'concept_plan'], true)) {
			// Notatki projektu (np. z warsztatów koncepcyjnych) — wpisuje je zespół w zakładce Materiały.
			$n = 0;

			foreach (\App\Brainstormer\Projects\NoteService::forProject($projectId) as $note) {
				$text = mb_substr(trim((string) $note['body']), 0, 6_000);
				$cost = self::tokens($note['title'] . $text) + 12;

				if ($text === '' || $used + $cost > $budget) {
					$omitted += $text === '' ? 0 : 1;
					continue;
				}

				$used += $cost;
				$items[] = ['id' => 'N' . (++$n), 'kind' => 'source_fragment', 'token' => 'note:' . $note['uuid'], 'label' => 'Notatka: ' . $note['title'], 'text' => $text];
			}
		}

		if ($kind === 'discovery_summary') {
			// Wklejone notatki z warsztatu dzielone na fragmenty (W1…); materiały projektu pomijamy — podsumowanie dotyczy warsztatu.
			$n = 0;

			foreach (preg_split('/\n{2,}/u', trim((string) ($params['notes'] ?? ''))) ?: [] as $part) {
				$part = trim($part);
				$cost = self::tokens($part) + 12;

				if ($part === '' || $used + $cost > $budget) {
					$omitted += $part === '' ? 0 : 1;
					continue;
				}

				$used += $cost;
				$items[] = ['id' => 'W' . (++$n), 'kind' => 'source_fragment', 'token' => 'paste:' . $n, 'label' => 'Notatki z warsztatu', 'text' => $part];
			}
		}

		if (! $isSection && ! $isPage && $kind !== 'discovery_summary') {
			$n = 0;

			foreach (self::allowedChunks($projectId) as $chunk) {
				$cost = self::tokens($chunk['text']) + 12;

				if ($used + $cost > $budget) {
					$omitted++;
					continue;
				}

				$used += $cost;
				$items[] = [
					'id' => 'S' . (++$n),
					'kind' => 'source_fragment',
					'token' => sprintf('chunk:%s:%d:%d', $chunk['version_uuid'], $chunk['page'], $chunk['fragment_index']),
					'label' => $chunk['title'],
					'text' => $chunk['text'],
				];
			}
		}

		if ($items === [] && $kind === 'discovery_summary') {
			throw new ValidationException('context_empty', 'Wklej notatki z warsztatu.', 'notes');
		}

		if ($items === [] && (! in_array($kind, ['discovery_questions', 'discovery_plan', 'concept_plan'], true) || $brief === '')) {
			throw new ValidationException('context_empty', $isSection
				? 'Snapshot nie zawiera zatwierdzonej wiedzy.'
				: 'Brak danych dla AI: dopuść materiał do AI (Materiały → materiał → „Zezwól na użycie w AI”) lub wybierz snapshot wiedzy.', 'snapshot');
		}

		return [
			'brief' => $brief,
			'section_key' => $sectionKey,
			'items' => $items,
			'omitted' => $omitted,
			'tokens_est' => $used + ($config['max_context_tokens'] - $budget),
			'snapshot_id' => $snapshot ? (int) $snapshot['id'] : null,
			'session' => $session ? $session['uuid'] : null,
			'document' => $document,
			'discovery_sections' => $discoverySections,
		];
	}

	/** Wiadomość użytkownika: zadanie, schemat i dane (neutralizowane). */
	public static function userMessage(array $context, array $prompt, string $kind): string
	{
		$lines = ['<task>', $prompt['task'], '</task>', '<schema>', trim($prompt['schema_raw']), '</schema>'];

		if (isset($context['document']['action'])) {
			$doc = $context['document'];
			$lines[] = '<action>' . $doc['action'] . '</action>';
			$lines[] = '<allowed_blocks>' . implode(', ', $doc['allowed']) . '</allowed_blocks>';
			$lines[] = '<page>';
			$lines[] = self::data((string) wp_json_encode(self::pageForModel($doc['page'], $context['items']), JSON_UNESCAPED_UNICODE));
			$lines[] = '</page>';
		}

		if ($context['section_key']) {
			$lines[] = sprintf('<section key="%s">%s</section>', $context['section_key'], self::data(Prompts::sections($kind)[$context['section_key']]));
		}

		if (! empty($context['discovery_sections'])) {
			$lines[] = '<discovery_sections>';

			foreach ($context['discovery_sections'] as $sec) {
				$lines[] = sprintf('<section id="%s" title="%s">', $sec['id'], self::attr($sec['title']));

				foreach ($sec['existing'] as $existing) {
					$lines[] = '<existing>' . self::data($existing) . '</existing>';
				}

				$lines[] = '</section>';
			}

			$lines[] = '</discovery_sections>';
		}

		$lines[] = '<project_brief>';
		$lines[] = self::data($context['brief']);
		$lines[] = '</project_brief>';
		$lines[] = '<context>';

		foreach ($context['items'] as $item) {
			$attrs = $item['kind'] === 'knowledge'
				? sprintf('kind="knowledge" type="%s" category="%s" title="%s"', $item['type'], $item['category'], self::attr($item['title']))
				: sprintf('kind="%s" label="%s"', $item['kind'] === 'discovery_answer' ? 'discovery_answer' : 'source_fragment', self::attr($item['label']));
			$lines[] = sprintf('<item id="%s" %s>%s</item>', $item['id'], $attrs, self::data($item['text']));
		}

		$lines[] = '</context>';

		return implode("\n", $lines);
	}

	/**
	 * Plansza dokumentu dla edycji AI: dokument tego projektu, plansza istniejąca w bieżącej rewizji, hash planszy
	 * (akceptacja sprawdzi, że od zlecenia nikt jej nie zmienił) i bloki dozwolone w sekcji szablonu.
	 */
	private static function page(int $projectId, array $params): array
	{
		$doc = \App\Brainstormer\Strategy\DocumentService::find($projectId, (string) ($params['document'] ?? ''));
		$action = (string) ($params['action'] ?? '');

		if (! $doc) {
			throw new ValidationException('document_invalid', 'Dokument raportu nie istnieje w tym projekcie.', null, 404);
		}

		if (! isset(Prompts::PAGE_ACTIONS[$action])) {
			throw new ValidationException('action_invalid', 'Wybierz akcję AI dla planszy.', 'action');
		}

		$found = \App\Brainstormer\Strategy\PageAiService::locate($doc['content'], (string) ($params['page'] ?? ''));

		if (! $found) {
			throw new ValidationException('page_invalid', 'Plansza nie istnieje w bieżącej wersji dokumentu — zapisz zmiany i spróbuj ponownie.', null, 404);
		}

		[$section, $page] = $found;

		if ($action !== 'discovery' && $page['blocks'] === []) {
			throw new ValidationException('page_empty', 'Plansza jest pusta — użyj „Generuj z Discovery” albo dodaj treść ręcznie.', null, 422);
		}

		return [
			'uuid' => $doc['uuid'],
			'type' => $doc['type'],
			'revision_id' => (int) $doc['current_revision_id'],
			'revision_no' => (int) $doc['revision_no'],
			'section_key' => $section['key'],
			'page_id' => $page['id'],
			'page_hash' => \App\Brainstormer\Strategy\PageAiService::pageHash($page),
			'page' => $page,
			'action' => $action,
			'allowed' => \App\Brainstormer\Strategy\PageAiService::allowedBlocks($doc, $section['key']),
		];
	}

	/** Plansza bez identyfikatorów i ocen; odwołania przetłumaczone na lokalne K…/D… (tokeny spoza kontekstu pominięte). */
	private static function pageForModel(array $page, array $items): array
	{
		$local = array_column(array_map(fn ($i) => ['token' => $i['kind'] === 'knowledge' ? 'knowledge:' . $i['item_uuid'] : ($i['token'] ?? ''), 'id' => $i['id']], $items), 'id', 'token');
		$blocks = [];

		foreach ($page['blocks'] as $block) {
			$refs = array_values(array_filter(array_map(fn ($t) => $local[$t] ?? null, $block['refs'] ?? [])));
			$clean = array_diff_key($block, ['id' => 1, 'basis' => 1, 'confidence' => 1, 'layout' => 1, 'copied_from' => 1, 'refs' => 1, 'asset_id' => 1, 'alt' => 1]) + ['refs' => $refs];

			if (isset($clean['kpis'])) {
				// wyniki rzeczywiste wpisuje wyłącznie człowiek; baseline_ref jako lokalny K… (albo pusty)
				$clean['kpis'] = array_map(fn ($row) => ['actual' => null, 'baseline_ref' => $local[$row['baseline_ref'] ?? ''] ?? ''] + array_diff_key($row, ['actual_source' => 1]), $clean['kpis']);
			}

			$blocks[] = $clean;
		}

		return ['title' => $page['title'], 'blocks' => $blocks];
	}

	/** Bieżące odpowiedzi Discovery projektu (aktywne sesje i pytania, odpowiedź z treścią). */
	private static function discoveryAnswers(int $projectId): array
	{
		global $wpdb;

		$a = Tables::name('discovery_answers');

		return $wpdb->get_results($wpdb->prepare(
			"SELECT x.uuid, x.text, q.text AS question FROM {$a} x
			JOIN " . Tables::name('discovery_questions') . ' q ON q.id = x.question_id AND q.project_id = x.project_id AND q.status = %s
			JOIN ' . Tables::name('discovery_sessions') . " ds ON ds.id = q.session_id AND ds.project_id = x.project_id AND ds.deleted_at IS NULL
			WHERE x.project_id = %d AND x.state = 'answered' AND x.text IS NOT NULL AND x.text <> ''
				AND x.version_no = (SELECT MAX(y.version_no) FROM {$a} y WHERE y.question_id = x.question_id)
			ORDER BY ds.id, q.position, q.id LIMIT 60",
			'active', $projectId
		), ARRAY_A) ?: [];
	}

	public static function tokens(string $text): int
	{
		return (int) ceil(mb_strlen($text) / 4);
	}

	/** Dane nie mogą zamknąć ani otworzyć znaczników promptu. */
	private static function data(string $text): string
	{
		return strtr($text, ['<' => '‹', '>' => '›']);
	}

	private static function attr(string $text): string
	{
		return strtr(self::data($text), ['"' => '”', "\n" => ' ']);
	}

	private static function brief(array $project): string
	{
		$parts = array_filter([
			'Projekt: ' . $project['name'],
			($project['company'] ?? '') !== '' ? 'Firma: ' . $project['company'] : '',
			($project['industry'] ?? '') !== '' ? 'Branża: ' . $project['industry'] : '',
			trim(wp_strip_all_tags((string) ($project['brief'] ?? ''))),
		]);

		return mb_substr(implode("\n", $parts), 0, self::BRIEF_CHARS);
	}

	/** Sekcje sesji Discovery dla generatora pytań (wszystkie albo jedna) z istniejącymi pytaniami, by AI ich nie powtarzało. */
	private static function discoverySections(array $session, string $only): array
	{
		$questions = \App\Brainstormer\Discovery\DiscoveryService::questions((int) $session['id']);
		$out = [];

		foreach (\App\Brainstormer\Discovery\DiscoveryService::sections((int) $session['id']) as $i => $sec) {
			if ($only !== '' && $sec['uuid'] !== $only) {
				continue;
			}

			$out[] = [
				'id' => 'D' . ($i + 1),
				'uuid' => $sec['uuid'],
				'title' => $sec['title'],
				'existing' => array_values(array_map(fn ($q) => $q['text'], array_filter($questions, fn ($q) => $q['section_uuid'] === $sec['uuid']))),
			];
		}

		if ($out === []) {
			throw new ValidationException('section_invalid', 'Dodaj przynajmniej jedną sekcję Discovery.', 'section', 422);
		}

		return $out;
	}

	/** Fragmenty bieżących wersji materiałów z jawną zgodą na AI (kolejność: materiał, strona, fragment). */
	private static function allowedChunks(int $projectId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT c.page, c.fragment_index, c.text, v.uuid AS version_uuid, s.title
			FROM ' . Tables::name('sources') . ' s
			JOIN ' . Tables::name('source_versions') . ' v ON v.id = s.current_version_id AND v.project_id = s.project_id AND v.purged_at IS NULL AND v.parse_status IN (\'parsed\', \'partial\')
			JOIN ' . Tables::name('source_chunks') . " c ON c.source_version_id = v.id AND c.project_id = s.project_id
			WHERE s.project_id = %d AND s.status = 'active' AND s.ai_allowed = 1
			ORDER BY s.id, c.page, c.fragment_index LIMIT 2000",
			$projectId
		), ARRAY_A) ?: [];
	}
}
