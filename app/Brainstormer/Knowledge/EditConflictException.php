<?php

namespace App\Brainstormer\Knowledge;

use App\Brainstormer\Support\ValidationException;

/**
 * 409 przy zapisie na nieaktualnej wersji. Przegrana wersja jest już trwale zapisana jako
 * zapis odłożony (`pendingUuid`) — nic nie ginie, użytkownik decyduje o zastosowaniu.
 */
class EditConflictException extends ValidationException
{
	public function __construct(public readonly string $pendingUuid)
	{
		parent::__construct(
			'conflict',
			'Wpis został zmieniony przez inną osobę. Twoja wersja nie nadpisała zmian — zapisano ją jako odłożoną do porównania.',
			null,
			409
		);
	}
}
