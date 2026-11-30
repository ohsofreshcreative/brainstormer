<?php

namespace App\Brainstormer\Export;

use App\Brainstormer\Strategy\SlideRenderer;
use App\Brainstormer\Support\ValidationException;

/**
 * HTML eksportu PDF budowany wyłącznie po stronie serwera ze snapshotu eksportu (ADR-003):
 *  - fonty Inter (OFL) z repo jako data: woff2 z unicode-range (latin + latin-ext, w tym U+2000–206F),
 *  - obrazy (tła i bloki) jako data: z prywatnego storage, po kontroli SHA-256 przypiętej w snapshocie,
 *  - CSP bez sieci i bez skryptów (`default-src 'none'`), wspólny arkusz plansz resources/css/bstorm-slide.css,
 *  - @page 1280×720 px = 960×540 pt, jedna plansza = jedna strona.
 */
class ExportHtml
{
	/** Pliki fontów wymagane do eksportu (brak = jawny błąd font_missing). */
	public const FONTS = [
		['file' => 'inter-latin-ext-%d-normal.woff2', 'range' => 'U+0100-02BA, U+02BD-02C5, U+02C7-02CC, U+02CE-02D7, U+02DD-02FF, U+0304, U+0308, U+0329, U+1D00-1DBF, U+1E00-1E9F, U+1EF2-1EFF, U+2020, U+20A0-20AB, U+20AD-20C0, U+2113, U+2C60-2C7F, U+A720-A7FF'],
		['file' => 'inter-latin-%d-normal.woff2', 'range' => 'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD'],
	];

	public const WEIGHTS = [400, 500, 600, 700];

	public static function fontsDir(): string
	{
		$dir = defined('BSTORM_EXPORT_FONTS_DIR') ? (string) BSTORM_EXPORT_FONTS_DIR : (string) getenv('BSTORM_EXPORT_FONTS_DIR');

		return $dir !== '' ? rtrim($dir, '/') : get_theme_file_path('resources/fonts/inter');
	}

	/** @return string[] brakujące pliki fontów */
	public static function missingFonts(): array
	{
		$missing = [];

		foreach (self::WEIGHTS as $w) {
			foreach (self::FONTS as $font) {
				$file = self::fontsDir() . '/' . sprintf($font['file'], $w);

				if (! is_file($file) || ! is_readable($file) || filesize($file) < 1000 || file_get_contents($file, false, null, 0, 4) !== 'wOF2') {
					$missing[] = basename($file);
				}
			}
		}

		return $missing;
	}

	public static function fontFaces(): string
	{
		$css = '';

		foreach (self::WEIGHTS as $w) {
			foreach (self::FONTS as $font) {
				$data = base64_encode((string) file_get_contents(self::fontsDir() . '/' . sprintf($font['file'], $w)));
				$css .= "@font-face{font-family:'Inter';font-style:normal;font-weight:{$w};font-display:block;src:url(data:font/woff2;base64,{$data}) format('woff2');unicode-range:{$font['range']}}\n";
			}
		}

		return $css;
	}

	/**
	 * @param array $snapshot snapshot eksportu (content, theme, type, title, luma)
	 * @param array $data [asset uuid / source version uuid => data: URI]
	 */
	public static function build(array $snapshot, array $data): string
	{
		$sequence = SlideRenderer::sequence($snapshot['content']);
		$total = count($sequence);
		$missing = fn (string $id) => throw new ValidationException('asset_missing', 'Brak przypiętego obrazu ' . $id, null, 422);
		$ctx = [
			'type' => $snapshot['type'],
			'title' => $snapshot['content']['title'],
			'theme' => $snapshot['theme'],
			'luma' => $snapshot['luma'],
			'bgUrl' => fn (string $id) => $data['bg:' . $id] ?? $missing($id),
			'imgUrl' => fn (string $id) => $data['img:' . $id] ?? $missing($id),
		];
		$slides = implode("\n", array_map(fn ($item) => SlideRenderer::slide($item, $total, $ctx), $sequence));
		$css = (string) file_get_contents(get_theme_file_path('resources/css/bstorm-slide.css'));

		return '<!doctype html><html lang="pl"><head><meta charset="utf-8">'
			. "<meta http-equiv=\"Content-Security-Policy\" content=\"default-src 'none'; img-src data:; font-src data:; style-src 'unsafe-inline'; script-src 'none'; base-uri 'none'; form-action 'none'\">"
			. '<title>' . esc_html($snapshot['content']['title']) . '</title><style>'
			. self::fontFaces()
			. "@page{size:1280px 720px;margin:0}html,body{margin:0;padding:0;background:#fff}body{-webkit-font-smoothing:antialiased}\n"
			. $css
			. "\n.bs-slide{width:1280px;height:720px;aspect-ratio:auto;break-after:page;page-break-after:always}.bs-slide:last-child{break-after:auto;page-break-after:auto}"
			. '</style></head><body>' . $slides . '</body></html>';
	}
}
