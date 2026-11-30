<?php

namespace App\Brainstormer\Ai;

/**
 * Minimalny test kontraktu AI live na treści syntetycznej (≤ 64 tokeny, w budżecie).
 * Wspólny dla `wp bstorm ai contract` i przycisku w Ustawieniach. Nie zwraca treści ani sekretów — tylko metadane.
 */
final class ContractCheck
{
	/** @return array{status: 'PASS'|'FAIL'|'NOT_RUN', message: string, http_status?: int, input_tokens?: int, output_tokens?: int, latency_ms?: int} */
	public static function run(): array
	{
		$status = AiConfig::status();

		if ($status['state'] !== 'live') {
			return ['status' => 'NOT_RUN', 'message' => 'Kontrakt live wymaga pełnej konfiguracji (brak: ' . implode(', ', $status['live_missing']) . ').'];
		}

		$config = AiConfig::get();
		$config['max_output_tokens'] = min(64, $config['max_output_tokens']);

		try {
			Budget::reserve($config, 0, 50);
			$result = AiConfig::provider('live', $config)->complete([
				'system' => 'Odpowiadasz wyłącznie obiektem JSON.',
				'user' => 'Zwróć dokładnie: {"ok": true, "test": "kontrakt"} (treść syntetyczna).',
				'max_output_tokens' => 64,
				'timeout' => $config['timeout'],
			]);
		} catch (ProviderError $e) {
			return ['status' => 'FAIL', 'message' => $e->kind . ' — ' . $e->getMessage()];
		}

		$json = json_decode(trim((string) preg_replace('/^```(?:json)?|```$/m', '', $result['text'])), true);
		$ok = is_array($json) && ($json['ok'] ?? null) === true;
		$meta = [
			'http_status' => (int) $result['http_status'],
			'input_tokens' => (int) $result['input_tokens'],
			'output_tokens' => (int) $result['output_tokens'],
			'latency_ms' => (int) $result['latency_ms'],
		];

		return ['status' => $ok ? 'PASS' : 'FAIL', 'message' => $ok ? 'Odpowiedź JSON zgodna z kontraktem.' : 'Odpowiedź niezgodna z oczekiwanym JSON.'] + $meta;
	}
}
