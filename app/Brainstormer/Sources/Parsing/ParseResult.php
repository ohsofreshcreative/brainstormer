<?php

namespace App\Brainstormer\Sources\Parsing;

/**
 * Wynik parsowania: status parsed/partial/unreadable, fragmenty z lokalizacją i jawne powody.
 */
class ParseResult
{
	/** @var array<int, array{page: int, fragment_index: int, locator: array, text: string}> */
	public array $chunks = [];

	/** @var string[] kody powodów (page_limit, time_budget, text_limit, pages_without_text, no_text_layer, ocr_unavailable, …) */
	public array $reasons = [];

	public array $detail = [];

	public ?int $pageCount = null;

	private int $chars = 0;

	public function addFragments(int $page, array $locator, string $text, int &$index): bool
	{
		foreach (TextSplitter::split($text) as $part => $fragment) {
			if ($this->chars + mb_strlen($fragment) > \App\Brainstormer\Sources\Limits::MAX_TEXT_CHARS) {
				$this->reason('text_limit');

				return false;
			}

			$this->chunks[] = [
				'page' => $page,
				'fragment_index' => $index++,
				'locator' => $part > 0 ? $locator + ['part' => $part + 1] : $locator,
				'text' => $fragment,
			];
			$this->chars += mb_strlen($fragment);
		}

		return true;
	}

	public function reason(string $code): void
	{
		if (! in_array($code, $this->reasons, true)) {
			$this->reasons[] = $code;
		}
	}

	public function status(): string
	{
		if (! $this->chunks) {
			return 'unreadable';
		}

		return $this->reasons ? 'partial' : 'parsed';
	}

	public static function reasonLabel(string $code): string
	{
		return [
			'page_limit' => 'Przekroczono limit stron — odczytano tylko początkowe strony.',
			'time_budget' => 'Przekroczono budżet czasu parsera — odczytano część stron.',
			'text_limit' => 'Przekroczono limit długości tekstu — dalsza część pominięta.',
			'pages_without_text' => 'Część stron nie ma warstwy tekstowej (np. skan lub grafika).',
			'no_text_layer' => 'Brak warstwy tekstowej — prawdopodobnie skan lub sama grafika.',
			'ocr_unavailable' => 'OCR jest niedostępny — tekstu z obrazów nie odczytano. Uzupełnij wiedzę ręczną notatką.',
			'image_no_ocr' => 'Obraz zapisano bez odczytu tekstu (OCR niedostępny).',
			'canvas_tiled' => 'Bardzo duża strona (canvas) — tekst podzielono na ograniczone kadry; pełna bitmapa nie jest generowana.',
			'raster_unavailable' => 'Podgląd rastrowy kadrów niedostępny (brak renderera PDF — decyzja ADR).',
			'empty_text' => 'Plik nie zawiera tekstu.',
			'corrupt' => 'Plik PDF jest uszkodzony lub w nieobsługiwanym formacie.',
			'encrypted' => 'PDF jest zaszyfrowany — odczyt niemożliwy.',
			'pdf_parser_unavailable' => 'Parser PDF nie jest zainstalowany (oczekuje na decyzję o zależności).',
			'timeout' => 'Parser przekroczył limit czasu.',
			'crashed' => 'Proces parsera zakończył się błędem.',
			'integrity' => 'Suma kontrolna oryginału nie zgadza się — plik nie został odczytany.',
		][$code] ?? $code;
	}
}
