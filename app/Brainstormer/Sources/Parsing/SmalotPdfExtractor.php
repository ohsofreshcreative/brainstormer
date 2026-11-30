<?php

namespace App\Brainstormer\Sources\Parsing;

/**
 * Adapter smalot/pdfparser (czysty PHP, bez binarek systemowych). Używany tylko, gdy biblioteka
 * jest zainstalowana — decyzja o zależności: ADR-004. Tekst pozycjonowany z macierzy Tm.
 */
class SmalotPdfExtractor implements PdfTextExtractor
{
	private array $pages = [];

	public static function available(): bool
	{
		return class_exists(\Smalot\PdfParser\Parser::class);
	}

	public function open(string $path): int
	{
		if (! self::available()) {
			throw new ParseFailure('pdf_parser_unavailable');
		}

		try {
			$config = new \Smalot\PdfParser\Config();
			$config->setRetainImageContent(false);
			$config->setDecodeMemoryLimit(64 * 1024 * 1024);
			$document = (new \Smalot\PdfParser\Parser([], $config))->parseFile($path);
		} catch (\Throwable $e) {
			throw new ParseFailure(stripos($e->getMessage(), 'secured') !== false || stripos($e->getMessage(), 'encrypt') !== false ? 'encrypted' : 'corrupt');
		}

		$this->pages = $document->getPages();

		return count($this->pages);
	}

	public function page(int $index): array
	{
		$page = $this->pages[$index] ?? null;

		if (! $page) {
			return ['width' => 0.0, 'height' => 0.0, 'text' => '', 'items' => []];
		}

		$box = $page->getDetails()['MediaBox'] ?? [0, 0, 612, 792];
		$width = (float) (($box[2] ?? 612) - ($box[0] ?? 0));
		$height = (float) (($box[3] ?? 792) - ($box[1] ?? 0));

		$items = [];

		try {
			foreach ($page->getDataTm() as [$matrix, $text]) {
				$items[] = ['x' => (float) ($matrix[4] ?? 0), 'y' => (float) ($matrix[5] ?? 0), 'text' => (string) $text];
			}

			$text = $page->getText();
		} catch (\Throwable) {
			$text = '';
		}

		return ['width' => $width, 'height' => $height, 'text' => (string) $text, 'items' => $items];
	}
}
