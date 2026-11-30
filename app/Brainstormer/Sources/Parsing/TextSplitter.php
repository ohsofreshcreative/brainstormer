<?php

namespace App\Brainstormer\Sources\Parsing;

use App\Brainstormer\Sources\Limits;

/**
 * Dzieli tekst na fragmenty ≤ FRAGMENT_CHARS, preferując granice akapitów i wierszy.
 */
class TextSplitter
{
	/** @return string[] */
	public static function split(string $text, int $max = Limits::FRAGMENT_CHARS): array
	{
		$text = self::clean($text);

		if ($text === '') {
			return [];
		}

		$parts = [];
		$current = '';

		foreach (preg_split("/\n/", $text) as $line) {
			while (mb_strlen($line) > $max) {
				if ($current !== '') {
					$parts[] = $current;
					$current = '';
				}

				$parts[] = mb_substr($line, 0, $max);
				$line = mb_substr($line, $max);
			}

			$candidate = $current === '' ? $line : $current . "\n" . $line;

			if (mb_strlen($candidate) > $max) {
				$parts[] = $current;
				$current = $line;
			} else {
				$current = $candidate;
			}
		}

		if (trim($current) !== '') {
			$parts[] = $current;
		}

		return array_values(array_filter(array_map('trim', $parts), fn ($p) => $p !== ''));
	}

	/** Usuwa znaki sterujące (poza \n i \t), normalizuje końce wierszy i nadmiarowe puste linie. */
	public static function clean(string $text): string
	{
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		$text = preg_replace('/[^\P{C}\n\t]+/u', '', $text) ?? '';
		$text = preg_replace("/\n{3,}/", "\n\n", $text) ?? '';

		return trim($text);
	}
}
