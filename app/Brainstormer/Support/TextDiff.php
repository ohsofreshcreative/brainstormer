<?php

namespace App\Brainstormer\Support;

/**
 * Diff liniowy (LCS) do porównania rewizji i konfliktów zapisu. Wynik to lista operacji
 * ['op' => same|add|del, 'text' => linia] — widok renderuje je jako tekst (bez HTML z treści).
 */
class TextDiff
{
	private const MAX_LINES = 2000;

	/** @return array<int, array{op: string, text: string}> */
	public static function lines(string $old, string $new): array
	{
		$a = self::split($old);
		$b = self::split($new);

		if (count($a) > self::MAX_LINES || count($b) > self::MAX_LINES) {
			return array_merge(
				array_map(fn ($l) => ['op' => 'del', 'text' => $l], $a),
				array_map(fn ($l) => ['op' => 'add', 'text' => $l], $b)
			);
		}

		$n = count($a);
		$m = count($b);
		$lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

		for ($i = $n - 1; $i >= 0; $i--) {
			for ($j = $m - 1; $j >= 0; $j--) {
				$lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
			}
		}

		$ops = [];
		$i = 0;
		$j = 0;

		while ($i < $n && $j < $m) {
			if ($a[$i] === $b[$j]) {
				$ops[] = ['op' => 'same', 'text' => $a[$i]];
				$i++;
				$j++;
			} elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
				$ops[] = ['op' => 'del', 'text' => $a[$i++]];
			} else {
				$ops[] = ['op' => 'add', 'text' => $b[$j++]];
			}
		}

		while ($i < $n) {
			$ops[] = ['op' => 'del', 'text' => $a[$i++]];
		}

		while ($j < $m) {
			$ops[] = ['op' => 'add', 'text' => $b[$j++]];
		}

		return $ops;
	}

	public static function changed(array $ops): bool
	{
		foreach ($ops as $op) {
			if ($op['op'] !== 'same') {
				return true;
			}
		}

		return false;
	}

	private static function split(string $text): array
	{
		$text = str_replace(["\r\n", "\r"], "\n", $text);

		return $text === '' ? [] : explode("\n", $text);
	}
}
