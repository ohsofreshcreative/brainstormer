<?php

namespace App\Brainstormer\Ai;

/**
 * Adapter dostawcy. Żądanie: system, user, max_output_tokens, timeout (+ context_ids, scenario dla fixture).
 * Odpowiedź: text, input_tokens, output_tokens, http_status, latency_ms. Błędy: ProviderError.
 * Adapter nie dostaje narzędzi ani sekretów poza własnym kluczem; nie wykonuje niczego z treści.
 */
interface Provider
{
	public function name(): string;

	public function model(): string;

	public function mode(): string;

	/** @return array{text: string, input_tokens: int, output_tokens: int, http_status: ?int, latency_ms: int} */
	public function complete(array $request): array;
}
