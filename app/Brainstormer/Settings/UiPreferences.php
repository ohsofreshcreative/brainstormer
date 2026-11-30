<?php

namespace App\Brainstormer\Settings;

/**
 * Wygląd aplikacji per użytkownik (user meta): tryb jasny/ciemny/systemowy, kolor akcentu i skala interfejsu.
 * Tylko powłoka aplikacji — nie wpływa na plansze raportów ani PDF.
 */
final class UiPreferences
{
	public const META = 'bstorm_ui';

	public const THEMES = ['system' => 'Jak w systemie', 'light' => 'Jasny', 'dark' => 'Ciemny'];

	/** Skala przez rozmiar fontu korzenia (rem) — bez transform: scale, układ przelicza się naturalnie. */
	public const SCALES = ['80' => 'Bardzo kompaktowa', '90' => 'Kompaktowa', '100' => 'Standardowa', '110' => 'Większa'];

	/** Kolory dobrane tak, by biały tekst na przycisku miał kontrast ≥ 4,5:1. */
	public const ACCENTS = [
		'violet' => ['Fiolet', '#7028ff'],
		'pink' => ['Róż', '#d6246e'],
		'blue' => ['Niebieski', '#2563eb'],
		'green' => ['Zieleń', '#0b7d56'],
		'orange' => ['Pomarańcz', '#c2410c'],
	];

	/** @return array{theme: string, accent: string, scale: string} */
	public static function get(int $userId): array
	{
		$raw = $userId > 0 ? get_user_meta($userId, self::META, true) : [];
		$raw = is_array($raw) ? $raw : [];

		return [
			'theme' => isset(self::THEMES[$raw['theme'] ?? '']) ? $raw['theme'] : 'light',
			'accent' => isset(self::ACCENTS[$raw['accent'] ?? '']) ? $raw['accent'] : 'violet',
			'scale' => isset(self::SCALES[(string) ($raw['scale'] ?? '')]) ? (string) $raw['scale'] : '100',
		];
	}

	/** Zapis wyłącznie wartości z allowlisty; inne → ValidationException po stronie kontrolera. */
	public static function save(int $userId, string $theme, string $accent, string $scale = '100'): bool
	{
		if (! isset(self::THEMES[$theme]) || ! isset(self::ACCENTS[$accent]) || ! isset(self::SCALES[$scale])) {
			return false;
		}

		update_user_meta($userId, self::META, ['theme' => $theme, 'accent' => $accent, 'scale' => $scale]);

		return true;
	}
}
