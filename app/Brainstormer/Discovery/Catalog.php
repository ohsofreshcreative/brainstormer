<?php

namespace App\Brainstormer\Discovery;

/**
 * Słowniki Discovery. Kategoria pytania = kategoria wspólnej wiedzy (Knowledge\Catalog::CATEGORIES), dzięki temu
 * odpowiedzi trafią w etapie 08 do właściwego obszaru wiedzy.
 */
class Catalog
{
	/** Sekcje nowego warsztatu (edytowalne w aplikacji); do każdej AI przygotowuje pytania. */
	public const DEFAULT_SECTIONS = [
		'Firma i model biznesowy',
		'Klienci i grupy docelowe',
		'Konkurencja i rynek',
		'Oferta i wyróżniki',
		'Cele projektu i mierniki sukcesu',
		'Struktura i funkcjonalności strony',
		'Treści, marka i komunikacja',
	];

	/** Warsztat koncepcyjny (przed umową): zakres projektu i pytania do wyceny. */
	public const CONCEPT_SECTIONS = [
		'Cel nowej strony internetowej',
		'Grupy docelowe',
		'Najważniejsze produkty i usługi',
		'Przewagi i możliwości firmy',
		'Pozyskiwanie zapytań i funkcjonalności',
		'Wygląd i materiały prezentujące firmę',
		'Kwestie techniczne i organizacyjne',
		'Mapa strony',
	];

	public const KINDS = [
		'discovery' => ['label' => 'Discovery', 'title' => 'Warsztat Discovery', 'path' => 'discovery', 'generator' => 'discovery_plan'],
		'concept' => ['label' => 'Warsztat koncepcyjny', 'title' => 'Warsztat koncepcyjny', 'path' => 'koncepcja', 'generator' => 'concept_plan'],
	];

	public static function conceptHelp(string $context, array $topics, array $followups): string
	{
		$parts = [];

		if (trim($context) !== '') {
			$parts[] = "[Kontekst]\n" . trim($context);
		}

		if ($topics = array_values(array_filter(array_map('trim', $topics)))) {
			$parts[] = "[Warto poruszyć]\n- " . implode("\n- ", $topics);
		}

		if ($followups = array_values(array_filter(array_map('trim', $followups)))) {
			$parts[] = "[Dopytaj]\n- " . implode("\n- ", $followups);
		}

		return mb_substr(implode("\n\n", $parts), 0, self::HELP_MAX);
	}

	/** @return array<string, string> [nagłówek => treść] z notatki w formacie conceptHelp() */
	public static function parseHelp(string $help): array
	{
		$out = [];

		foreach (preg_split('/\n{2,}(?=\[)/u', trim($help)) ?: [] as $part) {
			if (preg_match('/^\[([^\]]+)\]\n(.*)$/su', $part, $m)) {
				$out[$m[1]] = trim($m[2]);
			}
		}

		return $out;
	}

	public const SESSION_STATUSES = [
		'draft' => 'Szkic — zestaw pytań niezatwierdzony',
		'approved' => 'Zestaw pytań zatwierdzony',
		'completed' => 'Warsztat zakończony',
	];

	/** Stan odpowiedzi: brak odpowiedzi (empty) ≠ „nie wiadomo” (unknown) ≠ „nie dotyczy” (not_applicable). */
	public const ANSWER_STATES = [
		'empty' => 'Brak odpowiedzi',
		'answered' => 'Odpowiedź',
		'unknown' => 'Nie wiadomo',
		'not_applicable' => 'Nie dotyczy',
	];

	public const ANSWER_STATE_HINTS = [
		'empty' => 'Pytanie nie zostało jeszcze omówione (lub odpowiedź wyczyszczono).',
		'answered' => 'Wymaga treści odpowiedzi.',
		'unknown' => 'Omówione, ale nikt nie zna odpowiedzi — trafi do braków.',
		'not_applicable' => 'Pytanie nie dotyczy tego klienta.',
	];

	public const ANSWER_SOURCES = [
		'workshop' => 'Warsztat (w aplikacji)',
		'client' => 'Od klienta (rozmowa, e-mail)',
		'internal' => 'Ustalenie zespołu',
		'copy' => 'Skopiowano z innej sesji',
		'figjam' => 'Import z FigJam',
	];

	/** Źródła, które użytkownik może wybrać ręcznie (kopia powstaje przy duplikacji, figjam — przy imporcie z boardu). */
	public const MANUAL_SOURCES = ['workshop', 'client', 'internal'];

	public const ORIGINS = [
		'manual' => 'Dodane ręcznie',
		'suggested' => 'Z sugestii braków',
		'ai' => 'Propozycja AI (live)',
		'ai_fixture' => 'Propozycja AI (FIXTURE)',
		'copy' => 'Kopia z innej sesji',
	];

	public const TITLE_MAX = 190;
	public const TEXT_MAX = 1_000;

	/** Notatka prowadzącego (help): w warsztacie koncepcyjnym mieści kontekst, „Warto poruszyć” i „Dopytaj”. */
	public const HELP_MAX = 5_000;
	public const LONG_MAX = 10_000;
	public const MAX_QUESTIONS = 200;
	public const MAX_SECTIONS = 30;

	/** Pytania uzupełniające dla obszarów bez wiedzy i bez pytań (deterministyczne, bez AI). */
	public const SUGGESTIONS = [
		'company' => ['Jak klient opisuje swoją ofertę jednym zdaniem?', 'Które produkty lub usługi przynoszą największą część przychodu?'],
		'goals' => ['Jakie mierzalne cele ma osiągnąć projekt w ciągu 12 miesięcy?', 'Po czym klient pozna, że projekt się udał?'],
		'audience' => ['Kto podejmuje decyzję zakupową, a kto ma na nią wpływ?', 'Jakie problemy klienci rozwiązują dzięki ofercie?'],
		'competition' => ['Z kim klienci najczęściej porównują ofertę?', 'Co konkurencja robi lepiej, a co gorzej?'],
		'swot' => ['Jakie są największe mocne strony firmy według zespołu?', 'Jakie zagrożenia rynkowe mogą wpłynąć na wyniki w najbliższym roku?'],
		'positioning' => ['Jak klient chce być postrzegany na tle konkurencji?', 'Jakie skojarzenia z marką są niepożądane?'],
		'value' => ['Dlaczego klienci wybierają tę firmę zamiast konkurencji?', 'Jakie dowody (liczby, case studies) potwierdzają wartość oferty?'],
	];

	public static function label(array $map, ?string $key): string
	{
		return $map[$key ?? ''] ?? (string) $key;
	}
}
