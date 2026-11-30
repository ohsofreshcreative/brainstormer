<?php

namespace App\Brainstormer\Strategy;

/**
 * Wersjonowane szablony raportów (resources/strategy/templates/{id}.v{N}.json). Szablon określa kolejność sekcji,
 * dozwolone typy bloków per sekcja i kategorie wiedzy, od których sekcja zależy (braki danych per sekcja).
 * Dokument zapisuje id i wersję szablonu — zmiana szablonu wymaga nowej wersji pliku.
 */
class Template
{
	public const CURRENT = ['ux' => 1, 'marketing' => 1];

	private static array $cache = [];

	/** @return array{id: string, version: int, label: string, schema: string, sections: array<int, array>} */
	public static function get(string $id, ?int $version = null): array
	{
		$version ??= self::CURRENT[$id] ?? 0;
		$key = $id . '@' . $version;

		if (! isset(self::$cache[$key])) {
			if (! preg_match('/^[a-z]{2,20}$/', $id) || $version < 1) {
				throw new \InvalidArgumentException('Nieznany szablon.');
			}

			$path = get_theme_file_path(sprintf('resources/strategy/templates/%s.v%d.json', $id, $version));

			if (! is_readable($path)) {
				throw new \InvalidArgumentException('Nieznany szablon.');
			}

			self::$cache[$key] = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
		}

		return self::$cache[$key];
	}

	public static function keys(array $template): array
	{
		return array_column($template['sections'], 'key');
	}

	public static function section(array $template, string $key): ?array
	{
		foreach ($template['sections'] as $section) {
			if ($section['key'] === $key) {
				return $section;
			}
		}

		return null;
	}

	/** @return array<string, string> klucz → tytuł */
	public static function titles(array $template): array
	{
		return array_column($template['sections'], 'title', 'key');
	}
}
