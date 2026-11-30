<?php

namespace App\Brainstormer\Export;

/** Jawny błąd eksportu z kodem i wynikami kontroli (zapisywane w eksporcie; PDF nie powstaje). */
class ExportError extends \RuntimeException
{
	public function __construct(public readonly string $errorCode, string $message, public readonly array $checks = [])
	{
		parent::__construct($message);
	}
}
