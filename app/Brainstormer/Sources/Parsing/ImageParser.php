<?php

namespace App\Brainstormer\Sources\Parsing;

/**
 * Obrazy: bez OCR w MVP — wymiary z nagłówka, status unreadable z jawnym powodem.
 * Bitmapa nie jest dekodowana ani przetwarzana.
 */
class ImageParser
{
	public static function parse(string $path): ParseResult
	{
		$result = new ParseResult();
		$info = @getimagesize($path);

		$result->reason('image_no_ocr');
		$result->reason('ocr_unavailable');
		$result->detail = ['width' => (int) ($info[0] ?? 0), 'height' => (int) ($info[1] ?? 0)];

		return $result;
	}
}
