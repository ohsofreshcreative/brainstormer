<?php

namespace App\Brainstormer\Ai;

/**
 * Błąd dostawcy. `kind`: timeout | rate_limited | server | network | auth | bad_request | unconfigured | cancelled.
 * Przejściowe (retryable) wracają do kolejki z backoffem; `retryAfter` z nagłówka Retry-After ma pierwszeństwo.
 * Komunikat nigdy nie zawiera klucza ani treści żądania.
 */
class ProviderError extends \RuntimeException
{
	public function __construct(
		public readonly string $kind,
		string $message,
		public readonly bool $retryable,
		public readonly ?int $retryAfter = null,
		public readonly ?int $httpStatus = null,
	) {
		parent::__construct($message);
	}
}
