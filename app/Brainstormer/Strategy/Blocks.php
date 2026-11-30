<?php

namespace App\Brainstormer\Strategy;

/**
 * Bloki dokumentu (schemat bstorm.page_block.v1): kontrolowane typy z wymaganymi polami — bez dowolnego HTML/SVG.
 * Podstawa (`basis`) i pewność (`confidence`) są liczone po stronie serwera z typów wpisów wiedzy, do których blok
 * się odwołuje — nie z deklaracji modelu:
 *  - brak odwołań → none / none (założenie bez źródła),
 *  - same fakty → evidence; pewność high przy ≥ 2 faktach, medium przy jednym,
 *  - fakty + hipotezy/braki → mixed / medium,
 *  - bez faktów → hypothesis / low.
 * Persona może mieć `basis = research` wyłącznie przy podstawie `evidence`; inaczej jest proto-personą (hipoteza).
 *
 * Bloki marketingowe (etap 10): `kpi` (jednostka, okres, cel, założenie; baseline tylko z odwołaniem do faktu —
 * brak baseline = null, nigdy 0; wartość rzeczywista wyłącznie ręcznie, z opisem źródła), `budget` (waluta, okres,
 * scenariusze z założeniami — prognoza, nie gwarancja), `funnel` (TOFU/MOFU/BOFU), `campaign` i `channel` (z założeniami).
 * Typy z PROPOSAL to zawsze propozycje modułu strategii, nie fakty z bazy wiedzy.
 */
class Blocks
{
	public const TYPES = [
		'text' => 'Tekst',
		'list' => 'Lista',
		'card' => 'Karta',
		'table' => 'Tabela',
		'persona' => 'Persona',
		'swot' => 'SWOT',
		'journey' => 'Customer journey',
		'ia' => 'Architektura informacji',
		'flow' => 'User flow',
		'recommendation' => 'Rekomendacja',
		'kpi' => 'KPI',
		'budget' => 'Scenariusze budżetu',
		'funnel' => 'Lejek TOFU/MOFU/BOFU',
		'campaign' => 'Kampania',
		'channel' => 'Kanał',
		'image' => 'Obraz',
	];

	public const REQUIRED = [
		'text' => ['text'],
		'list' => ['items'],
		'card' => ['title', 'text'],
		'table' => ['columns', 'rows'],
		'persona' => ['persona'],
		'swot' => ['quadrants'],
		'journey' => ['stages'],
		'ia' => ['tree'],
		'flow' => ['steps'],
		'recommendation' => ['title', 'rationale', 'priority', 'metric'],
		'kpi' => ['kpis'],
		'budget' => ['currency', 'period', 'scenarios'],
		'funnel' => ['funnel'],
		'campaign' => ['title', 'objective', 'channels', 'timing', 'assumptions'],
		'channel' => ['title', 'role', 'assumptions'],
		'image' => ['asset_id'],
	];

	/** Bloki zajmujące całą planszę. */
	public const LARGE = ['journey', 'ia', 'swot', 'table', 'persona', 'image', 'kpi', 'budget', 'funnel'];

	/** Propozycje modułu strategii (nie fakty z bazy), niezależnie od odwołań. */
	public const PROPOSAL = ['recommendation', 'kpi', 'budget', 'funnel', 'campaign', 'channel'];

	public const CURRENCIES = ['PLN' => 'PLN', 'EUR' => 'EUR', 'USD' => 'USD'];

	public const PERIODS = ['month' => 'miesięcznie', 'quarter' => 'kwartalnie', 'year' => 'rocznie', 'campaign' => 'na czas kampanii'];

	public const FUNNEL = ['tofu' => 'TOFU — świadomość', 'mofu' => 'MOFU — rozważanie', 'bofu' => 'BOFU — decyzja'];

	public const CONFIDENCE = ['high' => 'Wysoka', 'medium' => 'Średnia', 'low' => 'Niska', 'none' => 'Brak podstaw'];

	public const BASIS = [
		'evidence' => 'Oparte na faktach',
		'mixed' => 'Fakty i hipotezy',
		'hypothesis' => 'Hipoteza',
		'none' => 'Założenie bez źródła',
	];

	public const PRIORITIES = ['high' => 'Wysoki', 'medium' => 'Średni', 'low' => 'Niski'];

	public const EMOTIONS = ['positive' => 'Pozytywna', 'neutral' => 'Neutralna', 'negative' => 'Negatywna'];

	private const RANK = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3];

	/** Puste wymagane pola bloku (po sanitizacji). */
	public static function missing(array $block): array
	{
		$type = $block['type'] ?? '';

		if (! isset(self::REQUIRED[$type])) {
			return ['type'];
		}

		$missing = array_values(array_filter(self::REQUIRED[$type], fn ($field) => self::isEmpty($block[$field] ?? null)));

		if ($type === 'persona' && ! $missing && (trim((string) ($block['persona']['name'] ?? '')) === '' || ! in_array($block['persona']['basis'] ?? '', ['research', 'hypothesis'], true))) {
			$missing[] = 'persona';
		}

		if ($type === 'recommendation' && ! $missing && ! isset(self::PRIORITIES[$block['priority']])) {
			$missing[] = 'priority';
		}

		if (! $missing) {
			$missing = match ($type) {
				'kpi' => self::kpiMissing($block['kpis']),
				'budget' => self::budgetMissing($block),
				'funnel' => array_values(array_filter(array_keys(self::FUNNEL), fn ($k) => trim((string) ($block['funnel'][$k]['goal'] ?? '')) === '')),
				default => [],
			};
		}

		return $missing;
	}

	/** Treść bazowa (fakty z wiedzy) vs propozycja modułu (hipoteza, rekomendacja, plan, prognoza). */
	public static function isProposal(array $block): bool
	{
		return in_array($block['type'], self::PROPOSAL, true) || ($block['basis'] ?? 'none') !== 'evidence';
	}

	/**
	 * KPI: metryka, jednostka, okres (słownik), cel liczbowy i założenie; baseline liczbowy tylko z odwołaniem do faktu
	 * (`baseline_ref` z listy odwołań bloku), wartość rzeczywista tylko z opisem źródła (`actual_source`).
	 */
	private static function kpiMissing(array $rows): array
	{
		$missing = [];

		foreach ($rows as $i => $row) {
			foreach (['metric', 'unit', 'assumption'] as $field) {
				if (trim((string) ($row[$field] ?? '')) === '') {
					$missing[] = "kpis[{$i}].{$field}";
				}
			}

			if (! isset(self::PERIODS[$row['period'] ?? ''])) {
				$missing[] = "kpis[{$i}].period";
			}

			if (! is_int($row['target'] ?? null) && ! is_float($row['target'] ?? null)) {
				$missing[] = "kpis[{$i}].target";
			}

			if (($row['baseline'] ?? null) !== null && trim((string) ($row['baseline_ref'] ?? '')) === '') {
				$missing[] = "kpis[{$i}].baseline_ref";
			}

			if (($row['actual'] ?? null) !== null && trim((string) ($row['actual_source'] ?? '')) === '') {
				$missing[] = "kpis[{$i}].actual_source";
			}
		}

		return $missing;
	}

	private static function budgetMissing(array $block): array
	{
		$missing = [];

		if (! isset(self::CURRENCIES[$block['currency']])) {
			$missing[] = 'currency';
		}

		if (! isset(self::PERIODS[$block['period']])) {
			$missing[] = 'period';
		}

		foreach ($block['scenarios'] as $i => $scenario) {
			if (trim((string) ($scenario['name'] ?? '')) === '') {
				$missing[] = "scenarios[{$i}].name";
			}

			if (! (is_int($scenario['amount'] ?? null) || is_float($scenario['amount'] ?? null)) || $scenario['amount'] <= 0) {
				$missing[] = "scenarios[{$i}].amount";
			}

			if (empty($scenario['assumptions'])) {
				$missing[] = "scenarios[{$i}].assumptions";
			}
		}

		return $missing;
	}

	/** Kwota w zapisie polskim: całkowita bez groszy, inaczej dokładnie 2 miejsca („12 500,50”). */
	public static function money(int|float|null $value): string
	{
		if ($value === null) {
			return '';
		}

		return number_format((float) $value, floor((float) $value) == $value ? 0 : 2, ',', ' ');
	}

	/** Liczba w zapisie polskim (spacja tysięcy, przecinek dziesiętny). */
	public static function number(int|float|null $value): string
	{
		if ($value === null) {
			return '';
		}

		$out = number_format((float) $value, 2, ',', ' ');

		return str_contains($out, ',') ? rtrim(rtrim($out, '0'), ',') : $out;
	}

	/**
	 * @param string[] $types typy wpisów wiedzy, do których blok się odwołuje
	 * @return array{basis: string, confidence: string}
	 */
	public static function assess(array $types): array
	{
		if ($types === []) {
			return ['basis' => 'none', 'confidence' => 'none'];
		}

		$facts = count(array_filter($types, fn ($t) => $t === 'fact'));

		return match (true) {
			$facts === count($types) => ['basis' => 'evidence', 'confidence' => $facts >= 2 ? 'high' : 'medium'],
			$facts > 0 => ['basis' => 'mixed', 'confidence' => 'medium'],
			default => ['basis' => 'hypothesis', 'confidence' => 'low'],
		};
	}

	/** Ocena + reguła persony. Zwraca blok i flagi (np. persona_downgraded). */
	public static function applyAssessment(array $block, array $types): array
	{
		$flags = [];
		$block = array_merge($block, self::assess($types));

		if ($block['type'] === 'persona' && ($block['persona']['basis'] ?? '') === 'research' && $block['basis'] !== 'evidence') {
			$block['persona']['basis'] = 'hypothesis';
			$flags[] = 'persona_downgraded';
		}

		return [$block, $flags];
	}

	/** Pewność sekcji = najniższa pewność bloku (zachowawczo); sekcja bez bloków → none. */
	public static function sectionConfidence(array $blocks): string
	{
		if ($blocks === []) {
			return 'none';
		}

		$min = 'high';

		foreach ($blocks as $block) {
			if (self::RANK[$block['confidence'] ?? 'none'] < self::RANK[$min]) {
				$min = $block['confidence'] ?? 'none';
			}
		}

		return $min;
	}

	/** Plansze sekcji: otwarcie sekcji + plansze treści (duże bloki osobno, pozostałe po dwa w dwóch kolumnach). */
	/** `$pageIds` — id stron bieżącej wersji sekcji (wg pozycji), żeby zapis bez zmian treści dawał ten sam hash. */
	public static function paginate(string $title, array $blocks, array $pageIds = []): array
	{
		$id = fn (int $i) => $pageIds[$i] ?? wp_generate_uuid4();
		$pages = [['id' => $id(0), 'type' => 'section', 'title' => $title, 'layout' => 'single', 'blocks' => []]];
		$buffer = [];
		$flush = function () use (&$buffer, &$pages, $title, $id) {
			if ($buffer !== []) {
				$pages[] = ['id' => $id(count($pages)), 'type' => 'content', 'title' => $title, 'layout' => count($buffer) > 1 ? 'two_col' : 'single', 'blocks' => $buffer];
				$buffer = [];
			}
		};

		foreach ($blocks as $block) {
			$block['id'] ??= wp_generate_uuid4();

			if (in_array($block['type'], self::LARGE, true)) {
				$flush();
				$pages[] = ['id' => $id(count($pages)), 'type' => 'content', 'title' => $title, 'layout' => 'single', 'blocks' => [$block]];
				continue;
			}

			$buffer[] = $block;

			if (count($buffer) === 2) {
				$flush();
			}
		}

		$flush();

		return array_slice($pages, 0, 12);
	}

	public static function flatten(array $section): array
	{
		return array_merge(...array_map(fn ($page) => $page['blocks'], $section['pages'] ?: [['blocks' => []]]));
	}

	/** Odwołania sekcji (bloki + braki) — podstawa zależności wiedza → sekcja. */
	public static function sectionRefs(array $section): array
	{
		$refs = [];

		foreach (self::flatten($section) as $block) {
			array_push($refs, ...$block['refs']);
		}

		foreach ($section['gaps'] as $gap) {
			array_push($refs, ...$gap['refs']);
		}

		return array_values(array_unique($refs));
	}

	/** Hash sekcji niezależny od kolejności kluczy obiektów (AI i formularz mogą podać pola w innej kolejności). */
	public static function hash(?array $section): string
	{
		return $section === null ? '' : hash('sha256', (string) wp_json_encode(self::canonical($section), JSON_UNESCAPED_UNICODE));
	}

	private static function canonical(array $value): array
	{
		if (! array_is_list($value)) {
			ksort($value);
		}

		return array_map(fn ($v) => is_array($v) ? self::canonical($v) : $v, $value);
	}

	/** Tekst jednego bloku (te same linie co w diffie sekcji). */
	public static function blockText(array $block): string
	{
		return implode("\n", self::lines($block));
	}

	/** Tekstowa reprezentacja sekcji do porównania wersji (diff liniowy, bez HTML). */
	public static function toText(?array $section): string
	{
		if ($section === null) {
			return '';
		}

		$lines = ['# ' . $section['title']];

		foreach (self::flatten($section) as $block) {
			$lines[] = '';
			$lines[] = '[' . (self::TYPES[$block['type']] ?? $block['type']) . ']' . (! empty($block['title']) ? ' ' . $block['title'] : '');

			foreach (self::lines($block) as $line) {
				$lines[] = $line;
			}
		}

		foreach ($section['gaps'] as $gap) {
			$lines[] = 'Brak danych: ' . $gap['text'];
		}

		foreach ($section['assumptions'] as $assumption) {
			$lines[] = 'Założenie: ' . $assumption;
		}

		return implode("\n", $lines);
	}

	private static function lines(array $block): array
	{
		$lines = [];

		if (! empty($block['text'])) {
			array_push($lines, ...explode("\n", $block['text']));
		}

		foreach ($block['items'] ?? [] as $item) {
			$lines[] = '• ' . $item;
		}

		if (! empty($block['columns'])) {
			$lines[] = implode(' | ', $block['columns']);

			foreach ($block['rows'] ?? [] as $row) {
				$lines[] = implode(' | ', $row);
			}
		}

		if (! empty($block['persona'])) {
			$p = $block['persona'];
			$lines[] = $p['name'] . (! empty($p['role']) ? ' — ' . $p['role'] : '') . ' (' . ($p['basis'] === 'research' ? 'na podstawie faktów' : 'proto-persona, hipoteza') . ')';

			foreach (['goals' => 'Cel', 'needs' => 'Potrzeba', 'pains' => 'Problem'] as $field => $label) {
				foreach ($p[$field] ?? [] as $value) {
					$lines[] = $label . ': ' . $value;
				}
			}
		}

		foreach ($block['quadrants'] ?? [] as $quadrant => $values) {
			foreach ($values as $value) {
				$lines[] = $quadrant . ': ' . $value;
			}
		}

		foreach ($block['stages'] ?? [] as $stage) {
			$lines[] = 'Etap: ' . $stage['name'] . (isset($stage['emotion']) ? ' (' . (self::EMOTIONS[$stage['emotion']] ?? '') . ')' : '');

			foreach (['actions' => 'działanie', 'barriers' => 'bariera', 'opportunities' => 'szansa'] as $field => $label) {
				foreach ($stage[$field] ?? [] as $value) {
					$lines[] = '  ' . $label . ': ' . $value;
				}
			}
		}

		$walk = function (array $nodes, int $depth) use (&$walk, &$lines) {
			foreach ($nodes as $node) {
				$lines[] = str_repeat('  ', $depth) . '- ' . $node['label'];
				$walk($node['children'] ?? [], $depth + 1);
			}
		};
		$walk($block['tree'] ?? [], 0);

		foreach ($block['steps'] ?? [] as $i => $step) {
			$lines[] = ($i + 1) . '. ' . $step;
		}

		foreach ($block['kpis'] ?? [] as $row) {
			$lines[] = sprintf('KPI: %s [%s, %s] baseline: %s → cel: %s%s; założenie: %s',
				$row['metric'], $row['unit'], self::PERIODS[$row['period']] ?? $row['period'],
				$row['baseline'] === null ? 'brak danych' : self::number($row['baseline']), self::number($row['target']),
				($row['actual'] ?? null) !== null ? '; rzeczywiste (ręcznie, ' . $row['actual_source'] . '): ' . self::number($row['actual']) : '', $row['assumption']);
		}

		if ($block['type'] === 'budget') {
			$lines[] = 'Waluta: ' . $block['currency'] . ', okres: ' . (self::PERIODS[$block['period']] ?? $block['period']);

			foreach ($block['scenarios'] as $scenario) {
				$lines[] = 'Scenariusz: ' . $scenario['name'] . ' — ' . self::money($scenario['amount']) . ' ' . $block['currency'];

				foreach ($scenario['items'] ?? [] as $item) {
					$lines[] = '  pozycja: ' . $item['label'] . ' — ' . self::money($item['amount']) . ' ' . $block['currency'];
				}

				foreach ($scenario['assumptions'] as $assumption) {
					$lines[] = '  założenie: ' . $assumption;
				}
			}
		}

		foreach ($block['funnel'] ?? [] as $stage => $row) {
			$lines[] = (self::FUNNEL[$stage] ?? $stage) . ': ' . $row['goal'];

			foreach (['channels' => 'kanał', 'content' => 'treść', 'kpis' => 'miernik'] as $field => $label) {
				foreach ($row[$field] ?? [] as $value) {
					$lines[] = '  ' . $label . ': ' . $value;
				}
			}
		}

		if (in_array($block['type'], ['campaign', 'channel'], true)) {
			foreach (['objective' => 'Cel', 'audience' => 'Odbiorcy', 'role' => 'Rola', 'timing' => 'Okres', 'message' => 'Komunikat', 'cadence' => 'Częstotliwość'] as $field => $label) {
				if (! empty($block[$field])) {
					$lines[] = $label . ': ' . $block[$field];
				}
			}

			foreach (['channels' => 'Kanał', 'content' => 'Treść', 'assumptions' => 'Założenie'] as $field => $label) {
				foreach ($block[$field] ?? [] as $value) {
					$lines[] = $label . ': ' . $value;
				}
			}
		}

		if ($block['type'] === 'recommendation') {
			$lines[] = 'Uzasadnienie: ' . $block['rationale'];
			$lines[] = 'Priorytet: ' . (self::PRIORITIES[$block['priority']] ?? $block['priority']);
			$lines[] = 'Pomiar: ' . $block['metric'];
		}

		return $lines;
	}

	private static function isEmpty(mixed $value): bool
	{
		return is_string($value) ? trim($value) === '' : empty($value);
	}
}
