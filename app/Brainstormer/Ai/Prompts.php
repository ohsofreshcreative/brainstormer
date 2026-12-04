<?php

namespace App\Brainstormer\Ai;

/**
 * Rejestr generatorów: wersjonowany prompt (resources/ai/prompts/*.vN.txt) + schemat odpowiedzi
 * (resources/ai/schemas/*.vN.json). Zmiana treści promptu wymaga podbicia wersji; `hash` (SHA-256 plików)
 * zapisany w przebiegu pozwala wykryć edycję bez podbicia.
 */
class Prompts
{
	public const SYSTEM_VERSION = 1;

	/** Wytyczne dopisywane przez administratora w Ustawieniach (kind → tekst); wchodzą do treści zadania i do `hash`. */
	public const EXTRA_OPTION = 'bstorm_prompt_extra';

	public const EXTRA_MAX = 20000;

	public const KINDS = [
		'knowledge_synthesis' => ['label' => 'Synteza wiedzy (propozycje wpisów)', 'version' => 1, 'target' => 'knowledge', 'applies_in' => null],
		'discovery_questions' => ['label' => 'Pytania Discovery', 'version' => 1, 'target' => 'discovery_question', 'applies_in' => null],
		// Ekran Discovery: pytania do sekcji warsztatu (wszystkich albo jednej); trafiają od razu jako robocze pytania sekcji.
		'discovery_plan' => ['label' => 'Pytania Discovery do sekcji', 'version' => 1, 'target' => 'discovery_question', 'applies_in' => null, 'discovery' => true],
		'concept_plan' => ['label' => 'Scenariusz warsztatu koncepcyjnego', 'version' => 1, 'target' => 'discovery_question', 'applies_in' => null, 'discovery' => true],
		'discovery_summary' => ['label' => 'Podsumowanie warsztatu Discovery (A4)', 'version' => 1, 'target' => 'discovery_summary', 'applies_in' => null, 'discovery' => true],
		'section_ux' => ['label' => 'Sekcja raportu UX Strategy (podgląd, bez dokumentu)', 'version' => 1, 'target' => 'section_draft', 'applies_in' => 'etap 09 — treść raportu UX generuj w dokumencie UX Strategy (generator ux_strategy)'],
		'section_marketing' => ['label' => 'Sekcja raportu Marketing Strategy (podgląd, bez dokumentu)', 'version' => 1, 'target' => 'section_draft', 'applies_in' => 'etap 10 — treść raportu marketingowego generuj w dokumencie Marketing Strategy (generator marketing_strategy)'],
		// Zlecane wyłącznie z dokumentu strategii (wymagają parametru document); nie pojawiają się w zakładce Propozycje AI.
		'ux_strategy' => ['label' => 'Raport UX Strategy (całość lub sekcja)', 'version' => 1, 'target' => 'document_section', 'applies_in' => 'podgląd propozycji w dokumencie UX Strategy', 'document' => 'ux'],
		'marketing_strategy' => ['label' => 'Raport Marketing Strategy (całość lub sekcja)', 'version' => 1, 'target' => 'document_section', 'applies_in' => 'podgląd propozycji w dokumencie Marketing Strategy', 'document' => 'marketing'],
		// Edytor plansz (etap 11): propozycja treści jednej planszy (diff + kontrola bazowej wersji planszy); tylko z edytora.
		'page_edit' => ['label' => 'Edycja planszy raportu (rozbuduj / skróć / alternatywa / z Discovery)', 'version' => 1, 'target' => 'document_page', 'applies_in' => 'edytor plansz raportu UX / marketing', 'page' => true],
	];

	public const PAGE_ACTIONS = ['expand' => 'Rozbuduj', 'shorten' => 'Skróć', 'alternative' => 'Alternatywa', 'discovery' => 'Generuj z Discovery'];

	public const SECTIONS = [
		'section_ux' => ['needs' => 'Potrzeby użytkowników', 'personas' => 'Persony', 'journey' => 'Customer journey', 'ia' => 'Architektura informacji', 'user_flows' => 'User flows', 'recommendations' => 'Rekomendacje UX'],
		'section_marketing' => ['segmentation' => 'Segmentacja', 'targeting' => 'Targeting', 'communication' => 'Komunikacja', 'channels' => 'Kanały', 'funnel' => 'Lejek', 'campaigns' => 'Kampanie', 'schedule' => 'Harmonogram', 'kpi' => 'KPI marketingowe'],
	];

	/** Wymagane pola treści per typ bloku (allowlista bloków sekcji). */
	public const BLOCK_FIELDS = [
		'text' => ['text'],
		'list' => ['items'],
		'card' => ['title', 'text'],
		'table' => ['columns', 'rows'],
		'persona' => ['title', 'text'],
		'swot' => ['quadrants'],
		'journey' => ['columns', 'rows'],
		'ia' => ['items'],
	];

	/** Generator dokumentu strategii danego typu (ux → ux_strategy, marketing → marketing_strategy). */
	public static function forDocument(string $type): string
	{
		foreach (self::KINDS as $kind => $meta) {
			if (($meta['document'] ?? null) === $type) {
				return $kind;
			}
		}

		throw new \InvalidArgumentException('Brak generatora dla typu dokumentu.');
	}

	/** Generator raportu (sekcje, snapshot wymagany, bez fragmentów materiałów). */
	public static function isReport(string $kind): bool
	{
		return str_starts_with($kind, 'section_') || isset(self::KINDS[$kind]['document']);
	}

	/** Sekcje generatora: klucz → opis dla modelu (generatory dokumentów — z szablonu: cel i dozwolone bloki, plus „all”). */
	public static function sections(string $kind): array
	{
		if (($doc = self::KINDS[$kind]['document'] ?? null) !== null) {
			$template = \App\Brainstormer\Strategy\Template::get($doc);
			$out = [];

			foreach ($template['sections'] as $section) {
				$out[$section['key']] = sprintf('%s — %s Dozwolone bloki: %s.', $section['title'], $section['purpose'], implode(', ', $section['blocks']));
			}

			return ['all' => 'Wszystkie sekcje szablonu ' . $template['id'] . '@' . $template['version'] . ":\n" . implode("\n", array_map(fn ($k, $v) => $k . ': ' . $v, array_keys($out), $out))] + $out;
		}

		return self::SECTIONS[$kind] ?? [];
	}

	/** @return array{id: string, version: int, system: string, task: string, schema: array, schema_version: string, hash: string} */
	public static function get(string $kind): array
	{
		if (! isset(self::KINDS[$kind])) {
			throw new \InvalidArgumentException('Nieznany generator.');
		}

		$version = self::KINDS[$kind]['version'];
		$base = get_theme_file_path('resources/ai');
		$system = (string) file_get_contents(sprintf('%s/prompts/system.v%d.txt', $base, self::SYSTEM_VERSION));
		$task = (string) file_get_contents(sprintf('%s/prompts/%s.v%d.txt', $base, $kind, $version));

		// Bez wytycznych treść i hash zostają takie jak dla samego pliku promptu.
		if (($extra = self::extra($kind)) !== '') {
			$task = trim($task) . "\n\nDodatkowe wytyczne zespołu (stosuj je, o ile nie łamią zasad powyżej):\n" . $extra;
		}
		$schemaRaw = (string) file_get_contents(sprintf('%s/schemas/%s.v%d.json', $base, $kind, $version));
		$schema = json_decode($schemaRaw, true, 64, JSON_THROW_ON_ERROR);

		return [
			'id' => $kind,
			'version' => $version,
			'system' => trim($system),
			'task' => trim($task),
			'schema' => $schema,
			'schema_raw' => $schemaRaw,
			'schema_version' => (string) $schema['$id'],
			'hash' => hash('sha256', $system . "\0" . $task . "\0" . $schemaRaw),
		];
	}

	public static function extra(string $kind): string
	{
		$all = get_option(self::EXTRA_OPTION, []);

		return is_array($all) ? trim((string) ($all[$kind] ?? '')) : '';
	}

	public static function saveExtra(string $kind, string $text): void
	{
		$all = get_option(self::EXTRA_OPTION, []);
		$all = is_array($all) ? $all : [];
		$all[$kind] = mb_substr(trim(sanitize_textarea_field($text)), 0, self::EXTRA_MAX);
		update_option(self::EXTRA_OPTION, $all, false);
	}
}
