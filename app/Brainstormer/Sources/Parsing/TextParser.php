<?php

namespace App\Brainstormer\Sources\Parsing;

use App\Brainstormer\Sources\Limits;

/**
 * TXT/MD (UTF-8, zwalidowane przy uploadzie): akapity → fragmenty z zakresem wierszy.
 * Markdown traktowany jako tekst — nic nie jest renderowane ani wykonywane.
 */
class TextParser
{
	public static function parse(string $path): ParseResult
	{
		$result = new ParseResult();
		$content = (string) file_get_contents($path);
		$content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? '';
		$lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $content));

		$index = 0;
		$block = [];
		$blockStart = 1;
		$chars = 0;

		$flush = function (int $endLine) use (&$block, &$blockStart, &$index, $result): bool {
			$text = implode("\n", $block);
			$block = [];

			if (trim($text) === '') {
				return true;
			}

			return $result->addFragments(0, ['lines' => [$blockStart, $endLine]], $text, $index);
		};

		foreach ($lines as $i => $line) {
			$lineNo = $i + 1;

			if ($block === []) {
				$blockStart = $lineNo;
			}

			$block[] = $line;
			$chars += mb_strlen($line) + 1;

			$paragraphEnd = trim($line) === '';
			$blockFull = $chars >= Limits::FRAGMENT_CHARS;

			if ($paragraphEnd || $blockFull) {
				if (! $flush($lineNo)) {
					break;
				}

				$chars = 0;
			}
		}

		if ($block !== []) {
			$flush(count($lines));
		}

		if (! $result->chunks) {
			$result->reason('empty_text');
		}

		$result->detail = ['lines' => count($lines)];

		return $result;
	}
}
