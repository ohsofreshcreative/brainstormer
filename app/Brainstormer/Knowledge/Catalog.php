<?php

namespace App\Brainstormer\Knowledge;

/**
 * Słowniki wiedzy. Typ mówi, czym jest wpis (fakt wymaga źródła), status — czy został przejrzany.
 * Ocena pewności jest subiektywna i nie zastępuje ani źródła, ani zatwierdzenia.
 */
class Catalog
{
	public const TYPES = [
		'fact' => 'Fakt',
		'hypothesis' => 'Hipoteza',
		'recommendation' => 'Rekomendacja',
		'gap' => 'Brak wiedzy',
	];

	public const TYPE_HINTS = [
		'fact' => 'Wymaga co najmniej jednego źródła (fragment materiału lub notatka).',
		'hypothesis' => 'Przypuszczenie do sprawdzenia — może nie mieć źródła.',
		'recommendation' => 'Zalecenie wynikające z wiedzy.',
		'gap' => 'Czego jeszcze nie wiemy — do uzupełnienia w Discovery.',
	];

	public const CATEGORIES = [
		'company' => 'Firma i oferta',
		'goals' => 'Cele i KPI biznesowe',
		'audience' => 'Odbiorcy',
		'competition' => 'Konkurencja i rynek',
		'swot' => 'SWOT',
		'positioning' => 'Pozycjonowanie',
		'value' => 'Propozycja wartości',
	];

	public const STATUSES = [
		'review' => 'Do przeglądu',
		'approved' => 'Zatwierdzony',
		'rejected' => 'Odrzucony',
	];

	public const CONFIDENCE = [
		'' => 'Nie oceniono',
		'low' => 'Niska',
		'medium' => 'Średnia',
		'high' => 'Wysoka',
	];

	public const DOCUMENT_TYPES = [
		'ux' => 'UX Strategy',
		'marketing' => 'Marketing Strategy',
	];

	public const CONFLICT_RESOLUTIONS = [
		'keep_a' => 'Obowiązuje wpis A — wpis B zostaje odrzucony',
		'keep_b' => 'Obowiązuje wpis B — wpis A zostaje odrzucony',
		'keep_both' => 'Oba wpisy pozostają (różny kontekst) — opisz w notatce',
	];

	public static function label(array $map, ?string $key): string
	{
		return $map[$key ?? ''] ?? (string) $key;
	}
}
