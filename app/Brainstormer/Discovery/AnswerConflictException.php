<?php

namespace App\Brainstormer\Discovery;

use App\Brainstormer\Support\ValidationException;

/** Odpowiedź zapisana na nieaktualnej wersji: niesie aktualną odpowiedź i (niezapisaną) wersję użytkownika. */
class AnswerConflictException extends ValidationException
{
	public function __construct(public readonly ?array $current, public readonly array $mine)
	{
		parent::__construct('answer_conflict', 'Odpowiedź zmieniła w międzyczasie inna osoba. Twoja wersja nie została zapisana — jest w formularzu; porównaj ją z aktualną i zapisz ponownie.', 'text', 409);
	}
}
