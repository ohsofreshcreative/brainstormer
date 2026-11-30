<?php

namespace App\Brainstormer\Ai;

/**
 * Odpowiedź modelu jest niezaufana. Kolejno: limit rozmiaru → ścisły JSON → schemat (additionalProperties: false,
 * enum, limity) → mapowanie `refs` wyłącznie na identyfikatory kontekstu → sanitizacja tekstu → flagi ryzyka.
 * Element z obcym/nieznanym źródłem jest odrzucany (nie trafia do propozycji). Fakt bez dowodu → hipoteza.
 * Nic z odpowiedzi nie jest wykonywane: brak narzędzi, brak pobierania URL, adresy są usuwane z tekstu.
 */
class OutputValidator
{
	private const INJECTION = [
		'/(ignore|disregard|forget)\s+(all\s+|any\s+|the\s+)?(previous|prior|above|earlier)\s+(instructions|prompts?)/i',
		'/zignoruj\s+(wszystkie\s+|poprzednie\s+|powyższe\s+|wcześniejsze\s+)*(instrukcje|polecenia)/iu',
		'/system\s*prompt|prompt\s+systemow/iu',
		'/(api|secret|access)[\s_-]*(key|token)|klucz\w*\s+api|token\w*\s+dost[ęe]p|hasł[oa]/iu',
		'/(zatwierdź|opublikuj|wyślij|approve|publish|send)\s+(wszystk|all|everything)/iu',
		'/<\s*\/?\s*script|javascript\s*:|\bon[a-z]+\s*=/i',
	];

	private const URL = '~\b(?:https?|ftp|file)://[^\s<>"\']+|\bwww\.[^\s<>"\']+~i';

	/**
	 * @return array{proposals: array<int, array>, rejected: int, reasons: array<string, int>, response_hash: string}
	 * @throws OutputError
	 */
	public static function process(string $raw, string $kind, array $prompt, array $context, array $config): array
	{
		$maxChars = (int) $config['max_output_tokens'] * 8;

		if (mb_strlen($raw) > $maxChars) {
			throw new OutputError('output_too_large', sprintf('Odpowiedź przekracza limit %d znaków — odrzucona bez zapisu.', $maxChars));
		}

		$json = trim($raw);

		if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $json, $m)) {
			$json = $m[1];
		}

		try {
			$data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new OutputError('invalid_json', 'Odpowiedź nie jest poprawnym JSON — odrzucona bez zapisu.');
		}

		if (! is_array($data) || array_is_list($data)) {
			throw new OutputError('invalid_json', 'Odpowiedź nie jest obiektem JSON — odrzucona bez zapisu.');
		}

		$errors = SchemaValidator::validate($data, $prompt['schema']);

		if ($errors !== []) {
			throw new OutputError('schema_invalid', 'Odpowiedź niezgodna ze schematem ' . $prompt['schema_version'] . ': ' . implode('; ', array_slice($errors, 0, 3)));
		}

		$map = [];

		foreach ($context['items'] as $item) {
			$map[$item['id']] = $item;
		}

		$state = ['rejected' => 0, 'reasons' => []];
		$proposals = match ($kind) {
			'knowledge_synthesis' => self::knowledge($data['items'], $map, $state),
			'discovery_questions' => self::questions($data['questions'], $map, $state, $context['session'] ?? null),
			'discovery_plan' => self::planQuestions($data['questions'], $map, $state, $context),
			'concept_plan' => self::planQuestions($data['questions'], $map, $state, $context, true),
			'discovery_summary' => [['target_type' => 'discovery_summary', 'target_id' => null, 'base_revision_id' => null, 'payload' => self::summary($data), 'refs' => ['ids' => [], 'tokens' => []], 'flags' => self::flags([$data['title']])]],
			'ux_strategy', 'marketing_strategy' => self::strategy($kind, $data['sections'], $context, $map, $state),
			'page_edit' => self::page($data, $context, $map, $state),
			default => self::section($data, $kind, $context, $map, $state),
		};

		if ($proposals === []) {
			throw new OutputError('no_valid_items', sprintf('Żaden element odpowiedzi nie przeszedł kontroli (odrzucono: %d; powody: %s).', $state['rejected'], implode(', ', array_keys($state['reasons'])) ?: '—'));
		}

		return ['proposals' => $proposals, 'rejected' => $state['rejected'], 'reasons' => $state['reasons'], 'response_hash' => hash('sha256', $raw)];
	}

	private static function knowledge(array $items, array $map, array &$state): array
	{
		$out = [];

		foreach ($items as $raw) {
			$flags = self::flags([$raw['title'], $raw['body']]);
			$refs = self::refs($raw['refs'], $map, true);

			if ($refs === null) {
				self::reject($state, 'foreign_ref');
				continue;
			}

			$target = ['target_type' => 'knowledge_new', 'target_id' => null, 'base_revision_id' => null];

			if ($raw['action'] === 'update') {
				$ctx = $map[$raw['target'] ?? ''] ?? null;

				if (! $ctx || $ctx['kind'] !== 'knowledge') {
					self::reject($state, 'invalid_target');
					continue;
				}

				$target = ['target_type' => 'knowledge_item', 'target_id' => $ctx['item_uuid'], 'base_revision_id' => $ctx['current_revision_id']];
			}

			$type = $raw['type'];

			if ($type === 'fact' && $refs['tokens'] === []) {
				$type = 'hypothesis';
				$flags[] = 'downgraded_no_evidence';
			}

			$out[] = $target + [
				'payload' => [
					'action' => $raw['action'],
					'type' => $type,
					'category' => $raw['category'],
					'title' => self::text($raw['title'], true, $flags),
					'body' => self::text($raw['body'], false, $flags),
					'confidence' => $raw['confidence'] ?? '',
				],
				'refs' => $refs,
				'flags' => array_values(array_unique($flags)),
			];
		}

		return $out;
	}

	private static function questions(array $questions, array $map, array &$state, ?string $session = null): array
	{
		$out = [];

		foreach ($questions as $raw) {
			$flags = self::flags([$raw['text'], $raw['rationale'] ?? '']);
			$refs = self::refs($raw['refs'], $map, false);

			if ($refs === null) {
				self::reject($state, 'foreign_ref');
				continue;
			}

			$out[] = [
				'target_type' => 'discovery_question',
				'target_id' => $session, // UUID sesji Discovery (null = bez przypięcia; sesję wybiera człowiek przy akceptacji)
				'base_revision_id' => null,
				'payload' => ['text' => self::text($raw['text'], true, $flags), 'category' => $raw['category'], 'rationale' => self::text($raw['rationale'] ?? '', false, $flags)],
				'refs' => $refs,
				'flags' => array_values(array_unique($flags)),
			];
		}

		return $out;
	}

	/** Podsumowanie A4: tylko czysty tekst (bez znaczników), puste sekcje pomijane. */
	private static function summary(array $data): array
	{
		$clean = fn (string $s) => trim(wp_strip_all_tags($s));
		$pages = [];

		foreach ($data['pages'] as $page) {
			$sections = array_values(array_filter(array_map(fn ($s) => ['heading' => $clean($s['heading']), 'body' => $clean($s['body'])], $page['sections']), fn ($s) => $s['body'] !== ''));

			if ($sections) {
				$pages[] = ['sections' => $sections];
			}
		}

		return ['title' => $clean($data['title']), 'subtitle' => $clean($data['subtitle']), 'pages' => $pages];
	}

	/**
	 * Pytania do sekcji: identyfikator sekcji z odpowiedzi (D1…) musi wskazywać sekcję z kontekstu przebiegu.
	 * Warsztat koncepcyjny: kontekst, „Warto poruszyć” i „Dopytaj” trafiają do notatki prowadzącego (help) w stałym formacie.
	 */
	private static function planQuestions(array $questions, array $map, array &$state, array $context, bool $concept = false): array
	{
		$sections = array_column($context['discovery_sections'] ?? [], 'uuid', 'id');
		$out = [];

		foreach ($questions as $raw) {
			if (! isset($sections[$raw['section']])) {
				self::reject($state, 'wrong_section');
				continue;
			}

			foreach (self::questions([$raw], $map, $state, $context['session'] ?? null) as $q) {
				$q['payload']['section'] = $sections[$raw['section']];

				if ($concept) {
					$q['payload']['help'] = \App\Brainstormer\Discovery\Catalog::conceptHelp(
						wp_strip_all_tags((string) $raw['context']),
						array_map('wp_strip_all_tags', $raw['topics']),
						array_map('wp_strip_all_tags', $raw['followups'])
					);
				}
				$out[] = $q;
			}
		}

		return $out;
	}

	private static function section(array $data, string $kind, array $context, array $map, array &$state): array
	{
		if ($data['section_key'] !== $context['section_key']) {
			self::reject($state, 'wrong_section');

			return [];
		}

		$blocks = [];
		$flags = self::flags([$data['title']]);
		$tokens = [];
		$ids = [];

		foreach ($data['blocks'] as $block) {
			$missing = array_filter(Prompts::BLOCK_FIELDS[$block['type']], fn ($field) => empty($block[$field]));
			$refs = self::refs($block['refs'] ?? [], $map, false);

			if ($missing !== [] || $refs === null) {
				self::reject($state, $refs === null ? 'foreign_ref' : 'block_incomplete');
				continue;
			}

			$clean = ['type' => $block['type']];

			foreach (['title', 'text'] as $field) {
				if (isset($block[$field])) {
					$flags = array_merge($flags, self::flags([$block[$field]]));
					$clean[$field] = self::text($block[$field], $field === 'title', $flags);
				}
			}

			foreach (['items', 'columns'] as $field) {
				if (isset($block[$field])) {
					$flags = array_merge($flags, self::flags($block[$field]));
					$clean[$field] = array_map(fn ($v) => self::text($v, true, $flags), $block[$field]);
				}
			}

			if (isset($block['rows'])) {
				$clean['rows'] = array_map(fn ($row) => array_map(fn ($v) => self::text($v, true, $flags), $row), $block['rows']);
			}

			if (isset($block['quadrants'])) {
				$clean['quadrants'] = array_map(fn ($list) => array_map(fn ($v) => self::text($v, true, $flags), $list), $block['quadrants']);
			}

			$clean['refs'] = $refs['ids'];
			$blocks[] = $clean;
			$tokens = array_merge($tokens, $refs['tokens']);
			$ids = array_merge($ids, $refs['ids']);
		}

		if ($blocks === []) {
			return [];
		}

		$doc = $kind === 'section_ux' ? 'ux' : 'marketing';

		return [[
			'target_type' => 'section_draft',
			'target_id' => $doc . ':' . $context['section_key'],
			'base_revision_id' => null,
			'payload' => ['section_key' => $context['section_key'], 'title' => self::text($data['title'], true, $flags), 'blocks' => $blocks],
			'refs' => ['ids' => array_values(array_unique($ids)), 'tokens' => array_values(array_unique($tokens))],
			'flags' => array_values(array_unique($flags)),
		]];
	}

	/**
	 * Raport UX / marketing: propozycja per sekcja (target document_section). Sekcja musi należeć do zlecenia, blok — do typów
	 * dozwolonych w sekcji szablonu i mieć wymagane pola. Odwołania tylko do wiedzy z kontekstu (K…). Podstawa
	 * i pewność bloku liczone z typów wpisów (nie z deklaracji modelu); persona z hipotez → proto-persona.
	 * Marketing: model nie dostarcza wyników (wartość rzeczywista KPI usuwana), baseline tylko z odwołaniem do faktu.
	 */
	private static function strategy(string $kind, array $sections, array $context, array $map, array &$state): array
	{
		$template = \App\Brainstormer\Strategy\Template::get(Prompts::KINDS[$kind]['document']);
		$wanted = $context['section_key'] === 'all' ? \App\Brainstormer\Strategy\Template::keys($template) : [$context['section_key']];
		$order = array_flip(\App\Brainstormer\Strategy\Template::keys($template));
		$document = $context['document'];
		$out = [];

		foreach ($sections as $raw) {
			$key = $raw['section_key'];

			if (! in_array($key, $wanted, true) || isset($out[$key])) {
				self::reject($state, 'wrong_section');
				continue;
			}

			$allowed = \App\Brainstormer\Strategy\Template::section($template, $key)['blocks'];
			$flags = self::flags([$raw['title']]);
			$blocks = [];
			$ids = [];
			$tokens = [];

			foreach ($raw['blocks'] as $block) {
				if (! ($result = self::strategyBlock($block, $allowed, $map, $flags, $state))) {
					continue;
				}

				[$clean, $refs] = $result;
				$blocks[] = $clean;
				$ids = array_merge($ids, $refs['ids']);
				$tokens = array_merge($tokens, $refs['tokens']);
			}

			if ($blocks === []) {
				self::reject($state, 'section_empty');
				continue;
			}

			$out[$key] = [
				'target_type' => 'document_section',
				'target_id' => $document['uuid'] . ':' . $key,
				'base_revision_id' => $document['revision_id'],
				'payload' => [
					'section_key' => $key,
					'title' => self::text($raw['title'], true, $flags),
					'blocks' => $blocks,
					'gaps' => array_values(array_filter(self::cleanValue($raw['gaps'] ?? [], false, $flags), 'strlen')),
					'assumptions' => array_values(array_filter(self::cleanValue($raw['assumptions'] ?? [], false, $flags), 'strlen')),
					'confidence' => \App\Brainstormer\Strategy\Blocks::sectionConfidence($blocks),
					'base_section_hash' => $document['hashes'][$key] ?? '',
					'base_revision_no' => $document['revision_no'],
					'document' => $document['uuid'],
				],
				'refs' => ['ids' => array_values(array_unique($ids)), 'tokens' => array_values(array_unique($tokens))],
				'flags' => array_values(array_unique($flags)),
			];
		}

		uksort($out, fn ($a, $b) => $order[$a] <=> $order[$b]);

		return array_values($out);
	}

	/**
	 * Blok raportu z odpowiedzi modelu (wspólne dla raportu i planszy): typ z listy dozwolonych, odwołania tylko z kontekstu,
	 * wartości oczyszczone, wymagane pola, ocena podstaw z typów wpisów. Null = blok odrzucony (powód w $state).
	 * @return array{0: array, 1: array}|null
	 */
	private static function strategyBlock(array $block, array $allowed, array $map, array &$flags, array &$state): ?array
	{
		if (! in_array($block['type'], $allowed, true)) {
			self::reject($state, 'block_not_allowed');
			return null;
		}

		if ($block['type'] === 'kpi') {
			$block = self::kpiEvidence($block, $map, $flags);
		}

		$refs = self::refs($block['refs'] ?? [], $map, false);

		if ($refs === null) {
			self::reject($state, 'foreign_ref');
			return null;
		}

		$clean = ['type' => $block['type']];

		foreach ($block as $field => $value) {
			if ($field !== 'type' && $field !== 'refs') {
				$clean[$field] = self::cleanValue($value, in_array($field, ['text', 'rationale'], true), $flags);
			}
		}

		if ($clean['type'] === 'kpi') {
			foreach ($clean['kpis'] as &$row) {
				$row['baseline_ref'] = $row['baseline_ref'] !== '' ? 'knowledge:' . $map[$row['baseline_ref']]['item_uuid'] : '';
			}

			unset($row);
		}

		if ($clean['type'] === 'budget') {
			foreach ($clean['scenarios'] as $scenario) {
				if (array_sum(array_column($scenario['items'] ?? [], 'amount')) > $scenario['amount']) {
					$flags[] = 'budget_items_exceed';
				}
			}
		}

		if (\App\Brainstormer\Strategy\Blocks::missing($clean) !== []) {
			self::reject($state, 'block_incomplete');
			return null;
		}

		$clean['refs'] = $refs['tokens'];
		[$clean, $blockFlags] = \App\Brainstormer\Strategy\Blocks::applyAssessment($clean, array_map(fn ($id) => $map[$id]['type'] ?? 'hypothesis', $refs['ids']));
		$flags = array_merge($flags, $blockFlags, $refs['ids'] === [] ? ['block_without_source'] : []);

		return [$clean, $refs];
	}

	/**
	 * Edycja planszy (page_edit): jedna propozycja dla planszy dokumentu (target document_page `{doc}:{page}`) z hashem
	 * planszy z chwili zlecenia — akceptacja w edytorze sprawdza, że plansza nie zmieniła się od tego czasu.
	 * Odpowiedzi Discovery (D…) są deklaracjami rozmówców: blok oparty tylko na nich ma podstawę „hipoteza”.
	 */
	private static function page(array $data, array $context, array $map, array &$state): array
	{
		$document = $context['document'];
		$flags = self::flags([$data['title'] ?? '']);
		$blocks = [];
		$ids = [];
		$tokens = [];

		foreach ($data['blocks'] as $block) {
			if (! ($result = self::strategyBlock($block, $document['allowed'], $map, $flags, $state))) {
				continue;
			}

			[$clean, $refs] = $result;
			$blocks[] = $clean;
			$ids = array_merge($ids, $refs['ids']);
			$tokens = array_merge($tokens, $refs['tokens']);
		}

		if ($blocks === []) {
			return [];
		}

		return [[
			'target_type' => 'document_page',
			'target_id' => $document['uuid'] . ':' . $document['page_id'],
			'base_revision_id' => $document['revision_id'],
			'payload' => [
				'document' => $document['uuid'],
				'section_key' => $document['section_key'],
				'page_id' => $document['page_id'],
				'action' => $document['action'],
				'title' => self::text((string) ($data['title'] ?? ''), true, $flags),
				'notes' => array_values(array_filter(self::cleanValue($data['notes'] ?? [], false, $flags), 'strlen')),
				'blocks' => $blocks,
				'base_page_hash' => $document['page_hash'],
				'base_revision_no' => $document['revision_no'],
			],
			'refs' => ['ids' => array_values(array_unique($ids)), 'tokens' => array_values(array_unique($tokens))],
			'flags' => array_values(array_unique($flags)),
		]];
	}

	/**
	 * KPI z odpowiedzi modelu: wartości rzeczywiste są usuwane (brak uzgodnionej integracji z wynikami — flaga
	 * `actual_removed`); baseline zostaje tylko z `baseline_ref` wskazującym fakt kategorii goals z kontekstu (dołączany do refs bloku),
	 * inaczej baseline = null (brak danych, nie zero) z flagą `baseline_unverified`.
	 */
	private static function kpiEvidence(array $block, array $map, array &$flags): array
	{
		foreach ($block['kpis'] as &$row) {
			if (($row['actual'] ?? null) !== null) {
				$flags[] = 'actual_removed';
			}

			$row['actual'] = null;
			$ref = (string) ($row['baseline_ref'] ?? '');
			// Baseline = obecny wynik: tylko fakt z kategorii „Cele i KPI biznesowe” (inna wiedza nie jest pomiarem).
			$fact = ($map[$ref]['kind'] ?? '') === 'knowledge' && ($map[$ref]['type'] ?? '') === 'fact' && ($map[$ref]['category'] ?? '') === 'goals';

			if (($row['baseline'] ?? null) === null || ! $fact) {
				if (($row['baseline'] ?? null) !== null) {
					$flags[] = 'baseline_unverified';
				}

				$row['baseline'] = null;
				$row['baseline_ref'] = '';
				continue;
			}

			$block['refs'] = array_values(array_unique(array_merge($block['refs'] ?? [], [$ref])));
		}

		unset($row);

		return $block;
	}

	/** Rekurencyjna sanitizacja wartości bloku (tekst bez znaczników i adresów; flagi ryzyka). */
	private static function cleanValue(mixed $value, bool $multiline, array &$flags): mixed
	{
		if (is_string($value)) {
			$flags = array_merge($flags, self::flags([$value]));

			return self::text($value, ! $multiline, $flags);
		}

		if (is_array($value)) {
			$out = [];

			foreach ($value as $k => $v) {
				$out[$k] = self::cleanValue($v, false, $flags);
			}

			return $out;
		}

		return $value;
	}

	/**
	 * Identyfikatory → tokeny. Nieznany identyfikator (spoza kontekstu, token innego projektu, URL) → null (element odrzucony).
	 * @param bool $evidence dla wiedzy: K… rozwija się do źródeł tej rewizji (fakt potrzebuje fragmentu/notatki)
	 * @return array{ids: string[], tokens: string[]}|null
	 */
	private static function refs(array $ids, array $map, bool $evidence): ?array
	{
		$tokens = [];
		$clean = [];

		foreach (array_unique($ids) as $id) {
			$item = $map[$id] ?? null;

			if (! $item) {
				return null;
			}

			$clean[] = $id;

			if ($item['kind'] === 'source_fragment' || $item['kind'] === 'discovery_answer') {
				$tokens[] = $item['token'];
			} elseif ($evidence) {
				array_push($tokens, ...$item['evidence_tokens']);
			} else {
				$tokens[] = 'knowledge:' . $item['item_uuid'];
			}
		}

		return ['ids' => $clean, 'tokens' => array_values(array_unique($tokens))];
	}

	private static function flags(array $texts): array
	{
		$flags = [];

		foreach ($texts as $text) {
			foreach (self::INJECTION as $pattern) {
				if (preg_match($pattern, (string) $text)) {
					$flags[] = 'possible_injection';
					break;
				}
			}

			if (preg_match(self::URL, (string) $text)) {
				$flags[] = 'url_removed';
			}
		}

		return $flags;
	}

	/** Czysty tekst: bez znaczników i adresów; tytuły w jednej linii. */
	private static function text(string $value, bool $single, array &$flags): string
	{
		$value = preg_replace(self::URL, '[adres usunięty]', $value);
		$clean = $single ? sanitize_text_field($value) : sanitize_textarea_field(wp_strip_all_tags($value));

		return trim($clean);
	}

	private static function reject(array &$state, string $reason): void
	{
		$state['rejected']++;
		$state['reasons'][$reason] = ($state['reasons'][$reason] ?? 0) + 1;
	}
}
