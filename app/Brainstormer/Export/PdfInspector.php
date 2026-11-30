<?php

namespace App\Brainstormer\Export;

/**
 * Kontrola wyniku renderu przed udostępnieniem PDF: liczba stron = liczba plansz, każda strona 960×540 pt,
 * wyłącznie fonty Inter (brak fallbacku do Arial/Helvetica), tytuły plansz obecne w tekście. smalot/pdfparser.
 */
class PdfInspector
{
	public static function inspect(string $path): array
	{
		$parser = new \Smalot\PdfParser\Parser();
		$pdf = $parser->parseFile($path);
		$pages = $pdf->getPages();
		$sizes = [];
		$text = [];

		foreach ($pages as $page) {
			$box = $page->getDetails()['MediaBox'] ?? [0, 0, 0, 0];
			$sizes[] = [(int) round((float) $box[2] - (float) $box[0]), (int) round((float) $box[3] - (float) $box[1])];
			$text[] = $page->getText();
		}

		$fonts = [];

		foreach ($pdf->getFonts() as $font) {
			$name = (string) ($font->getDetails()['BaseFont'] ?? $font->getName());
			$fonts[preg_replace('/^[A-Z]{6}\+/', '', $name)] = true;
		}

		return ['pages' => count($pages), 'sizes' => $sizes, 'fonts' => array_keys($fonts), 'text' => $text];
	}

	/** @return string[] błędy kontroli (pusta lista = PDF poprawny) */
	public static function verify(array $info, array $expectedTitles): array
	{
		$errors = [];

		if ($info['pages'] !== count($expectedTitles)) {
			$errors[] = sprintf('Liczba stron PDF (%d) różni się od liczby plansz (%d).', $info['pages'], count($expectedTitles));
		}

		foreach ($info['sizes'] as $i => [$w, $h]) {
			if ($w !== 960 || $h !== 540) {
				$errors[] = sprintf('Strona %d ma format %d×%d pt zamiast 960×540 pt (16:9).', $i + 1, $w, $h);
				break;
			}
		}

		$foreign = array_values(array_filter($info['fonts'], fn ($f) => ! str_starts_with($f, 'Inter')));

		if ($foreign !== []) {
			$errors[] = 'PDF zawiera font zastępczy: ' . implode(', ', array_slice($foreign, 0, 5)) . ' (oczekiwano wyłącznie Inter).';
		}

		$norm = fn (string $s) => preg_replace('/\s+/u', '', $s);

		foreach ($expectedTitles as $i => $title) {
			if ($title !== '' && isset($info['text'][$i]) && ! str_contains($norm($info['text'][$i]), $norm(mb_substr($title, 0, 40)))) {
				$errors[] = sprintf('Na stronie %d brak tytułu planszy „%s” w tekście PDF.', $i + 1, mb_substr($title, 0, 60));
				break;
			}
		}

		return $errors;
	}
}
