<?php

namespace App\Brainstormer\Strategy;

use App\Brainstormer\Support\ValidationException;

/**
 * Motyw plansz (etap 12, ThemePreset). Dziedziczenie: preset szablonu → projekt (per typ raportu) → dokument
 * (`content.theme`, wersjonowane z rewizją) → plansza (`page.background`). Dwa niezależne sloty tła: `cover`
 * (okładka i otwarcia sekcji) oraz `content` (plansze treści). Brak klucza = dziedziczenie; reset usuwa klucz.
 *
 * Tło: {kind color|gradient|image, color #rrggbb (baza / wypełnienie przy contain), gradient {angle, stops 2–4},
 * image {asset uuid, fit cover|contain, x, y — focal point w %}, overlay {color, opacity 0–90}?, text auto|light|dark}.
 * Wszystko walidowane do enumów, liczb, hex i UUID — do CSS nie trafia żaden tekst od klienta (brak URL/JS).
 * Lustrzana implementacja w resources/js/bstorm-theme.js (test zgodności: theme_integration).
 */
class Theme
{
	public const SLOTS = ['cover' => 'Okładka i otwarcia sekcji', 'content' => 'Plansze treści'];

	public const KINDS = ['color' => 'Kolor', 'gradient' => 'Gradient', 'image' => 'Obraz własny'];

	public const FITS = ['cover' => 'Wypełnij (kadruj)', 'contain' => 'Dopasuj (cały obraz)'];

	public const TEXTS = ['auto' => 'Automatycznie (lepszy kontrast)', 'light' => 'Jasny tekst', 'dark' => 'Ciemny tekst'];

	public const DEFAULT_PRESET = ['ux' => 'ux-studio', 'marketing' => 'marketing-studio'];

	public const LIGHT = '#ffffff';

	public const DARK = '#211d32';

	/** Progi kontrastu (WCAG 2.x): ≥ 4.5 tekst zwykły; 3–4.5 tylko duży tekst; < 3 niewystarczający. */
	public const AA = 4.5;

	public const MIN = 3.0;

	private static array $presets = [];

	/** @return array<string, array> presety danego typu raportu */
	public static function presets(string $type): array
	{
		if (! isset(self::$presets[$type])) {
			self::$presets[$type] = [];

			foreach (glob(get_theme_file_path('resources/strategy/themes/*.json')) ?: [] as $file) {
				$preset = json_decode((string) file_get_contents($file), true);

				if (is_array($preset) && ($preset['type'] ?? '') === $type) {
					self::$presets[$type][$preset['id']] = $preset;
				}
			}

			ksort(self::$presets[$type]);
		}

		return self::$presets[$type];
	}

	public static function preset(string $type, ?string $id): array
	{
		$all = self::presets($type);

		return $all[$id ?? ''] ?? $all[self::DEFAULT_PRESET[$type]];
	}

	/**
	 * Normalizacja nadpisań motywu (projekt albo dokument). `$assets` = UUID assetów dozwolonych dla tego projektu
	 * (aktywne + już użyte w poprzedniej wersji). Pusta tablica = pełne dziedziczenie.
	 */
	public static function overrides(mixed $raw, string $type, array $assets): array
	{
		if (! is_array($raw)) {
			return [];
		}

		$out = [];

		if (isset($raw['preset']) && $raw['preset'] !== '' && $raw['preset'] !== null) {
			if (! isset(self::presets($type)[$raw['preset']])) {
				throw new ValidationException('theme_invalid', 'Nieznany szablon wizualny dla tego typu raportu.', 'preset', 422);
			}

			$out['preset'] = (string) $raw['preset'];
		}

		foreach (array_keys(self::SLOTS) as $slot) {
			if (isset($raw[$slot]) && $raw[$slot] !== null) {
				$out[$slot] = self::background($raw[$slot], $assets);
			}
		}

		if (is_array($raw['brand'] ?? null)) {
			$brand = [];

			foreach (['name' => 60, 'footer' => 120] as $key => $max) {
				if (array_key_exists($key, $raw['brand']) && $raw['brand'][$key] !== null) {
					$brand[$key] = mb_substr(trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) $raw['brand'][$key]))), 0, $max);
				}
			}

			if (array_key_exists('numbering', $raw['brand']) && $raw['brand']['numbering'] !== null) {
				$brand['numbering'] = (bool) $raw['brand']['numbering'];
			}

			if ($brand !== []) {
				$out['brand'] = $brand;
			}
		}

		return $out;
	}

	/** Walidacja pojedynczego tła. */
	public static function background(mixed $raw, array $assets): array
	{
		if (! is_array($raw) || ! isset(self::KINDS[$raw['kind'] ?? ''])) {
			throw new ValidationException('background_invalid', 'Niepoprawny rodzaj tła (kolor, gradient albo obraz).', 'background', 422);
		}

		$bg = ['kind' => $raw['kind'], 'color' => self::hex($raw['color'] ?? '#ffffff')];

		if ($bg['kind'] === 'gradient') {
			$stops = is_array($raw['gradient']['stops'] ?? null) ? array_values($raw['gradient']['stops']) : [];

			if (count($stops) < 2 || count($stops) > 4) {
				throw new ValidationException('background_invalid', 'Gradient wymaga od 2 do 4 punktów koloru.', 'background', 422);
			}

			$stops = array_map(fn ($s) => ['color' => self::hex($s['color'] ?? ''), 'at' => self::int($s['at'] ?? null, 0, 100)], $stops);
			usort($stops, fn ($a, $b) => $a['at'] <=> $b['at']);
			$bg['gradient'] = ['angle' => self::int($raw['gradient']['angle'] ?? 180, 0, 360), 'stops' => $stops];
			$bg['color'] = $stops[0]['color'];
		}

		if ($bg['kind'] === 'image') {
			$asset = (string) ($raw['image']['asset'] ?? '');

			if (! wp_is_uuid($asset) || ! in_array($asset, $assets, true)) {
				throw new ValidationException('background_invalid', 'Wybierz obraz z biblioteki teł tego projektu.', 'background', 422);
			}

			$bg['image'] = [
				'asset' => $asset,
				'fit' => isset(self::FITS[$raw['image']['fit'] ?? '']) ? $raw['image']['fit'] : 'cover',
				'x' => self::int($raw['image']['x'] ?? 50, 0, 100),
				'y' => self::int($raw['image']['y'] ?? 50, 0, 100),
			];
		}

		if (is_array($raw['overlay'] ?? null) && (int) ($raw['overlay']['opacity'] ?? 0) > 0) {
			$bg['overlay'] = ['color' => self::hex($raw['overlay']['color'] ?? '#000000'), 'opacity' => self::int($raw['overlay']['opacity'], 0, 90)];
		}

		$bg['text'] = isset(self::TEXTS[$raw['text'] ?? '']) ? $raw['text'] : 'auto';

		return $bg;
	}

	/**
	 * Efektywny motyw: preset ← projekt ← dokument, ze źródłem każdej wartości (preset|project|document).
	 * @return array{preset: array, cover: array, content: array, brand: array, source: array}
	 */
	public static function resolve(string $type, ?array $project, ?array $doc): array
	{
		$project ??= [];
		$doc ??= [];
		$preset = self::preset($type, $doc['preset'] ?? $project['preset'] ?? null);
		$source = ['preset' => isset($doc['preset']) ? 'document' : (isset($project['preset']) ? 'project' : 'preset')];
		$out = ['preset' => $preset];

		foreach (array_keys(self::SLOTS) as $slot) {
			$out[$slot] = $doc[$slot] ?? $project[$slot] ?? $preset[$slot];
			$source[$slot] = isset($doc[$slot]) ? 'document' : (isset($project[$slot]) ? 'project' : 'preset');
		}

		$out['brand'] = [];

		foreach (['name', 'footer', 'numbering'] as $key) {
			$out['brand'][$key] = $doc['brand'][$key] ?? $project['brand'][$key] ?? $preset['brand'][$key];
			$source['brand.' . $key] = isset($doc['brand'][$key]) ? 'document' : (isset($project['brand'][$key]) ? 'project' : 'preset');
		}

		$out['source'] = $source;

		return $out;
	}

	public static function slotFor(array $page): string
	{
		return in_array($page['type'] ?? 'content', ['cover', 'section'], true) ? 'cover' : 'content';
	}

	/** Tło planszy: własne (`page`) albo dziedziczone ze slotu. @return array{0: array, 1: string} */
	public static function pageBackground(array $effective, array $page): array
	{
		$slot = self::slotFor($page);

		return isset($page['background']) ? [$page['background'], 'page'] : [$effective[$slot], $effective['source'][$slot]];
	}

	/**
	 * Malowanie tła: zmienne CSS planszy + kolor tekstu + kontrast (najgorszy przypadek po próbkach tła).
	 * `$luma` = [uuid => [min, avg, max]] luminancji obrazów; `$url` = fn(uuid) → adres (edytor) albo data: (PDF).
	 */
	public static function paint(array $bg, array $preset, array $luma, callable $url): array
	{
		$samples = self::samples($bg, $luma);
		$light = self::worst(self::LIGHT, $samples);
		$dark = self::worst(self::DARK, $samples);
		$text = $bg['text'] === 'auto' ? ($light > $dark ? 'light' : 'dark') : $bg['text'];
		$ratio = $text === 'light' ? $light : $dark;
		$onDark = $text === 'light';
		$layers = [];

		if (isset($bg['overlay'])) {
			$rgba = self::rgba($bg['overlay']['color'], $bg['overlay']['opacity'] / 100);
			$layers[] = "linear-gradient({$rgba}, {$rgba})";
		}

		if ($bg['kind'] === 'gradient') {
			$layers[] = sprintf('linear-gradient(%ddeg, %s)', $bg['gradient']['angle'], implode(', ', array_map(fn ($s) => $s['color'] . ' ' . $s['at'] . '%', $bg['gradient']['stops'])));
		}

		if ($bg['kind'] === 'image') {
			$src = $url($bg['image']['asset']);
			$layers[] = sprintf('url("%s") %d%% %d%% / %s no-repeat', $src, $bg['image']['x'], $bg['image']['y'], $bg['image']['fit']);
		}

		$layers[] = $bg['color'];
		$vars = [
			'--s-bg' => implode(', ', $layers),
			'--s-fg' => $onDark ? self::LIGHT : self::DARK,
			'--s-muted' => $onDark ? '#ddd8ea' : '#5d5870',
			'--s-accent' => $onDark ? $preset['accent_on_dark'] : $preset['accent'],
			'--s-line' => $onDark ? 'rgba(255, 255, 255, 0.35)' : '#e5e1ed',
			'--s-ok' => $onDark ? '#9be3bb' : '#1d7044',
			'--s-warn' => $onDark ? '#ffd28a' : '#8a5300',
		];

		return [
			'style' => implode('; ', array_map(fn ($k, $v) => $k . ': ' . $v, array_keys($vars), $vars)),
			'text' => $text,
			'contrast' => round($ratio, 2),
			'level' => $ratio >= self::AA ? 'ok' : ($ratio >= self::MIN ? 'low' : 'fail'),
		];
	}

	/** Próbki luminancji tła (kolor / punkty gradientu / min-max obrazu + wypełnienie przy contain), po nałożeniu overlay. */
	public static function samples(array $bg, array $luma): array
	{
		$samples = match ($bg['kind']) {
			'gradient' => array_map(fn ($s) => self::luminance($s['color']), $bg['gradient']['stops']),
			'image' => array_merge(
				isset($luma[$bg['image']['asset']]) ? [$luma[$bg['image']['asset']][0], $luma[$bg['image']['asset']][2]] : [0.0, 1.0],
				$bg['image']['fit'] === 'contain' ? [self::luminance($bg['color'])] : []
			),
			default => [self::luminance($bg['color'])],
		};

		if (isset($bg['overlay'])) {
			$a = $bg['overlay']['opacity'] / 100;
			$o = self::luminance($bg['overlay']['color']);
			$samples = array_map(fn ($l) => $l * (1 - $a) + $o * $a, $samples);
		}

		return $samples;
	}

	public static function worst(string $fg, array $samples): float
	{
		$l = self::luminance($fg);

		return min(array_map(fn ($b) => (max($l, $b) + 0.05) / (min($l, $b) + 0.05), $samples));
	}

	public static function luminance(string $hex): float
	{
		$c = array_map(function ($v) {
			$v /= 255;

			return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
		}, sscanf($hex, '#%02x%02x%02x'));

		return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
	}

	public static function contrast(string $a, string $b): float
	{
		return self::worst($a, [self::luminance($b)]);
	}

	private static function rgba(string $hex, float $alpha): string
	{
		[$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');

		return sprintf('rgba(%d, %d, %d, %s)', $r, $g, $b, rtrim(rtrim(number_format($alpha, 2, '.', ''), '0'), '.') ?: '0');
	}

	private static function hex(mixed $value): string
	{
		$value = strtolower(trim((string) $value));

		if (! preg_match('/^#[0-9a-f]{6}$/', $value)) {
			throw new ValidationException('background_invalid', 'Kolor musi mieć postać #RRGGBB.', 'background', 422);
		}

		return $value;
	}

	private static function int(mixed $value, int $min, int $max): int
	{
		if (! is_numeric($value)) {
			throw new ValidationException('background_invalid', 'Niepoprawna wartość liczbowa tła.', 'background', 422);
		}

		return max($min, min($max, (int) round((float) $value)));
	}

	/** Etykieta źródła ustawienia dla UI. */
	public static function sourceLabel(string $source): string
	{
		return ['preset' => 'szablon', 'project' => 'ustawienia projektu', 'document' => 'ten dokument', 'page' => 'ta plansza'][$source] ?? $source;
	}
}
