<?php

namespace App\Brainstormer\Ai;

/** Odpowiedź odrzucona przez walidację (invalid_json, schema_invalid, output_too_large, no_valid_items). Bez retry. */
class OutputError extends \RuntimeException
{
	public function __construct(public readonly string $errorCode, string $message)
	{
		parent::__construct($message);
	}
}
