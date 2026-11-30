<?php

namespace App\Brainstormer\Sources\Parsing;

/**
 * Ekstraktor tekstu PDF (adapter biblioteki). Nie rasteryzuje stron.
 */
interface PdfTextExtractor
{
	/** Otwiera plik i zwraca liczbę stron. Rzuca ParseFailure (corrupt/encrypted). */
	public function open(string $path): int;

	/**
	 * Strona o indeksie 0..n-1.
	 *
	 * @return array{width: float, height: float, text: string, items: array<int, array{x: float, y: float, text: string}>}
	 */
	public function page(int $index): array;
}
