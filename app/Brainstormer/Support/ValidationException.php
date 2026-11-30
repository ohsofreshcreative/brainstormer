<?php

namespace App\Brainstormer\Support;

/**
 * Błąd walidacji wejścia: kod maszynowy + komunikat dla użytkownika (bez danych wrażliwych).
 * `field` wskazuje pole formularza, `status` — kod HTTP odpowiedzi.
 */
class ValidationException extends \RuntimeException
{
	public function __construct(
		public readonly string $errorCode,
		string $message,
		public readonly ?string $field = null,
		public readonly int $status = 422,
	) {
		parent::__construct($message);
	}
}
