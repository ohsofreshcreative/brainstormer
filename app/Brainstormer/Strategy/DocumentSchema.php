<?php

namespace App\Brainstormer\Strategy;

use App\Brainstormer\Ai\SchemaValidator;

/**
 * Walidacja treści dokumentu (bstorm.page_block.v1) przed każdym zapisem rewizji — ten sam JSON obsłuży
 * edytor (etap 11) i renderer PDF (etap 12). Schemat strukturalny + wymagane pola per typ bloku
 * + komplet sekcji szablonu (każda dokładnie raz; dodatkowo sekcje własne `custom_xxxxxxxx` z edytora — etap 11)
 * + unikalne ID stron i bloków. Tryb `draft` (zapis z edytora): niekompletne bloki są stanem pośrednim pracy —
 * zwraca je `warnings()`, a nie błędy; reguła persony obowiązuje zawsze.
 */
class DocumentSchema
{
	public const VERSION = 'bstorm.page_block.v1';

	private static ?array $schema = null;

	/** @return string[] lista błędów (pusta = zgodny) */
	public const CUSTOM_KEY = '/^custom_[a-z0-9]{8}$/';

	public static function validate(array $content, bool $draft = false): array
	{
		self::$schema ??= json_decode((string) file_get_contents(get_theme_file_path('resources/strategy/schemas/page_block.v1.json')), true, 64, JSON_THROW_ON_ERROR);
		$errors = SchemaValidator::validate($content, self::$schema);

		if ($errors !== []) {
			return $errors;
		}

		try {
			$template = Template::get($content['template']['id'], (int) $content['template']['version']);
		} catch (\InvalidArgumentException) {
			return ['$.template: nieznany szablon'];
		}

		$keys = array_column($content['sections'], 'key');

		$extra = array_diff($keys, Template::keys($template));

		if (count($keys) !== count(array_unique($keys)) || array_diff(Template::keys($template), $keys) !== [] || array_filter($extra, fn ($k) => ! preg_match(self::CUSTOM_KEY, $k)) !== []) {
			$errors[] = '$.sections: sekcje niezgodne z szablonem ' . $template['id'] . '@' . $template['version'];
		}

		$ids = [];

		foreach (array_merge([$content['cover']], ...array_map(fn ($s) => $s['pages'], $content['sections'])) as $p => $page) {
			$ids[] = $page['id'];

			foreach ($page['blocks'] as $b => $block) {
				$ids[] = $block['id'];

				if (! $draft && ($missing = Blocks::missing($block))) {
					$errors[] = sprintf('$.pages[%d].blocks[%d]: brak pól %s', $p, $b, implode(', ', $missing));
				}

				if ($block['type'] === 'persona' && $block['persona']['basis'] === 'research' && $block['basis'] !== 'evidence') {
					$errors[] = sprintf('$.pages[%d].blocks[%d]: persona bez faktów nie może być oznaczona jako wynik badań', $p, $b);
				}
			}
		}

		if (count($ids) !== count(array_unique($ids))) {
			$errors[] = '$: identyfikatory stron i bloków muszą być unikalne';
		}

		return array_slice($errors, 0, 20);
	}

	/** Niekompletne bloki (ostrzeżenia edytora): id bloku → brakujące pola. */
	public static function warnings(array $content): array
	{
		$out = [];

		foreach (array_merge([$content['cover']], ...array_map(fn ($s) => $s['pages'], $content['sections'])) as $page) {
			foreach ($page['blocks'] as $block) {
				if ($missing = Blocks::missing($block)) {
					$out[$block['id']] = $missing;
				}
			}
		}

		return $out;
	}
}
