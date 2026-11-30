<?php

namespace App\Brainstormer\Sources\Parsing;

use App\Brainstormer\Sources\Limits;

/**
 * PDF → fragmenty tekstu z lokalizacją. Limity: liczba stron, budżet czasu, długość tekstu.
 *
 * Ogromna strona (canvas, np. eksport Figma jak Vakpol): liczba pikseli przy RASTER_DPI przekracza
 * MAX_TILE_PIXELS → strona dzielona na siatkę kadrów, a pozycjonowany tekst przypisywany do kadrów
 * (locator: strona, kadr, obszar w pt). Pełna bitmapa strony nigdy nie powstaje; plan kadrów
 * (DPI, rozmiar, liczba) jest zapisywany dla przyszłego renderera z limitem pikseli na kadr.
 */
class PdfParser
{
	public function __construct(private PdfTextExtractor $extractor, private ?float $deadline = null)
	{
	}

	public function parse(string $path): ParseResult
	{
		$result = new ParseResult();
		$pages = $this->extractor->open($path);
		$result->pageCount = $pages;

		$limit = min($pages, Limits::MAX_PDF_PAGES);

		if ($pages > Limits::MAX_PDF_PAGES) {
			$result->reason('page_limit');
		}

		$index = 0;
		$parsed = 0;
		$withoutText = [];
		$canvas = [];

		for ($i = 0; $i < $limit; $i++) {
			if ($this->deadline !== null && microtime(true) > $this->deadline) {
				$result->reason('time_budget');
				break;
			}

			$page = $this->extractor->page($i);
			$pageNo = $i + 1;
			$plan = self::tilePlan((float) $page['width'], (float) $page['height']);
			$hadText = false;

			if ($plan !== null) {
				$canvas[$pageNo] = $plan;
				$result->reason('canvas_tiled');
				$result->reason('raster_unavailable');

				foreach (self::groupByTile($page['items'], $plan) as $tile) {
					$hadText = true;

					if (! $result->addFragments($pageNo, ['p' => $pageNo, 'tile' => $tile['tile'], 'bbox' => $tile['bbox']], $tile['text'], $index)) {
						break 2;
					}
				}
			} elseif (trim($page['text']) !== '') {
				$hadText = true;

				if (! $result->addFragments($pageNo, ['p' => $pageNo], $page['text'], $index)) {
					break;
				}
			}

			if (! $hadText) {
				$withoutText[] = $pageNo;
			}

			$parsed++;
		}

		if (! $result->chunks) {
			$result->reason('no_text_layer');
			$result->reason('ocr_unavailable');
		} elseif ($withoutText) {
			$result->reason('pages_without_text');
			$result->reason('ocr_unavailable');
		}

		$result->detail = array_filter([
			'pages_total' => $pages,
			'pages_parsed' => $parsed,
			'pages_without_text' => array_slice($withoutText, 0, 50),
			'canvas' => $canvas,
		], fn ($v) => $v !== [] && $v !== null);

		return $result;
	}

	/**
	 * Plan kadrów dla strony większej niż limit pikseli; null = zwykła strona.
	 *
	 * @return array{dpi: int, tile_pt: int, cols: int, rows: int, tiles: int, tile_px_max: int, page_px_at_dpi: int, raster: string}|null
	 */
	public static function tilePlan(float $widthPt, float $heightPt): ?array
	{
		$dpi = Limits::RASTER_DPI;
		$pagePixels = (int) round(($widthPt / 72 * $dpi) * ($heightPt / 72 * $dpi));

		if ($pagePixels <= Limits::MAX_TILE_PIXELS) {
			return null;
		}

		$tilePt = (int) floor(sqrt(Limits::MAX_TILE_PIXELS) * 72 / $dpi);
		$cols = (int) ceil($widthPt / $tilePt);
		$rows = (int) ceil($heightPt / $tilePt);

		// Zbyt wiele kadrów → obniż DPI (większy kadr w pt przy tym samym limicie pikseli).
		if ($cols * $rows > Limits::MAX_TILES_PER_PAGE) {
			$minSide = sqrt($widthPt * $heightPt / Limits::MAX_TILES_PER_PAGE);
			$dpi = max(Limits::MIN_RASTER_DPI, (int) floor(sqrt(Limits::MAX_TILE_PIXELS) * 72 / $minSide));
			$tilePt = (int) floor(sqrt(Limits::MAX_TILE_PIXELS) * 72 / $dpi);
			$cols = (int) ceil($widthPt / $tilePt);
			$rows = (int) ceil($heightPt / $tilePt);
		}

		$tilePx = (int) ceil($tilePt / 72 * $dpi);

		return [
			'dpi' => $dpi,
			'tile_pt' => $tilePt,
			'cols' => $cols,
			'rows' => $rows,
			'tiles' => $cols * $rows,
			'tile_px_max' => $tilePx * $tilePx,
			'page_px_at_dpi' => $pagePixels,
			'raster' => 'not_rendered',
		];
	}

	/**
	 * Tekst pozycjonowany → kadry siatki. Kolejność w kadrze: od góry (większe y) i od lewej.
	 *
	 * @return array<int, array{tile: int[], bbox: int[], text: string}>
	 */
	public static function groupByTile(array $items, array $plan): array
	{
		$tiles = [];
		$size = $plan['tile_pt'];

		foreach ($items as $item) {
			$text = trim((string) ($item['text'] ?? ''));

			if ($text === '') {
				continue;
			}

			$col = min($plan['cols'] - 1, max(0, (int) floor((float) $item['x'] / $size)));
			$row = min($plan['rows'] - 1, max(0, (int) floor((float) $item['y'] / $size)));
			$tiles[$row * $plan['cols'] + $col][] = ['x' => (float) $item['x'], 'y' => (float) $item['y'], 'text' => $text, 'col' => $col, 'row' => $row];
		}

		ksort($tiles);
		$out = [];

		foreach ($tiles as $entries) {
			usort($entries, fn ($a, $b) => [-round($a['y']), $a['x']] <=> [-round($b['y']), $b['x']]);
			[$col, $row] = [$entries[0]['col'], $entries[0]['row']];

			$out[] = [
				'tile' => [$col, $row],
				'bbox' => [$col * $size, $row * $size, ($col + 1) * $size, ($row + 1) * $size],
				'text' => implode("\n", array_column($entries, 'text')),
			];
		}

		return $out;
	}
}
