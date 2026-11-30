<?php

namespace App\Brainstormer\Sources\Parsing;

/**
 * Trwały błąd odczytu pliku (uszkodzony, zaszyfrowany, brak parsera) — bez ponawiania joba.
 * `reason` to kod z ParseResult::reasonLabel().
 */
class ParseFailure extends \RuntimeException
{
	public function __construct(public readonly string $reason, string $message = '')
	{
		parent::__construct($message !== '' ? $message : $reason);
	}
}
