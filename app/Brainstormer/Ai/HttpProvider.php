<?php

namespace App\Brainstormer\Ai;

/**
 * Ogólny adapter HTTP dla dwóch popularnych formatów API (wybór formatu, endpointu i modelu należy do właściciela).
 * - bez przekierowań (redirection 0), tylko https, weryfikacja TLS, twardy timeout,
 * - klucz wyłącznie w nagłówku żądania; nigdy w logach, komunikatach ani odpowiedzi do przeglądarki,
 * - treść błędu dostawcy nie jest przenoszona (mogłaby zawierać fragmenty żądania) — tylko kod i rodzaj.
 */
class HttpProvider implements Provider
{
	public function __construct(private array $config)
	{
	}

	public function name(): string
	{
		return 'http:' . $this->config['format'];
	}

	public function model(): string
	{
		return $this->config['model'];
	}

	public function mode(): string
	{
		return 'live';
	}

	public function complete(array $request): array
	{
		$format = $this->config['format'];
		$maxTokens = (int) $request['max_output_tokens'];

		[$headers, $body] = match ($format) {
			'anthropic_messages' => [
				['x-api-key' => $this->config['api_key'], 'anthropic-version' => '2023-06-01'],
				['model' => $this->config['model'], 'max_tokens' => $maxTokens, 'system' => $request['system'],
					'messages' => [['role' => 'user', 'content' => $request['user']]]],
			],
			'openai_chat' => [
				['Authorization' => 'Bearer ' . $this->config['api_key']],
				['model' => $this->config['model'], 'max_tokens' => $maxTokens,
					'messages' => [['role' => 'system', 'content' => $request['system']], ['role' => 'user', 'content' => $request['user']]]],
			],
			default => throw new ProviderError('unconfigured', 'Nieobsługiwany format API.', false),
		};

		$start = microtime(true);
		$response = wp_remote_post($this->config['endpoint'], [
			'timeout' => (int) $request['timeout'],
			'redirection' => 0,
			'sslverify' => true,
			'headers' => $headers + ['content-type' => 'application/json', 'accept' => 'application/json'],
			'body' => wp_json_encode($body),
			'user-agent' => 'Brainstormer/1.0',
		]);
		$latency = (int) round((microtime(true) - $start) * 1000);

		if (is_wp_error($response)) {
			$message = $response->get_error_message();
			$timeout = str_contains($message, 'cURL error 28') || stripos($message, 'timed out') !== false;

			throw new ProviderError($timeout ? 'timeout' : 'network', $timeout ? 'Przekroczono limit czasu odpowiedzi dostawcy.' : 'Błąd połączenia z dostawcą.', true);
		}

		$status = (int) wp_remote_retrieve_response_code($response);

		if ($status === 429) {
			$retryAfter = (int) wp_remote_retrieve_header($response, 'retry-after');

			throw new ProviderError('rate_limited', 'Dostawca ograniczył liczbę zapytań (429).', true, $retryAfter > 0 ? min($retryAfter, 3600) : null, 429);
		}

		if ($status === 408 || $status >= 500) {
			throw new ProviderError($status === 408 ? 'timeout' : 'server', sprintf('Przejściowy błąd dostawcy (HTTP %d).', $status), true, null, $status);
		}

		if ($status === 401 || $status === 403) {
			throw new ProviderError('auth', 'Dostawca odrzucił uwierzytelnienie — sprawdź konfigurację serwera.', false, null, $status);
		}

		if ($status < 200 || $status >= 300) {
			throw new ProviderError('bad_request', sprintf('Dostawca odrzucił żądanie (HTTP %d).', $status), false, null, $status);
		}

		$json = json_decode((string) wp_remote_retrieve_body($response), true);

		if (! is_array($json)) {
			throw new ProviderError('bad_response', 'Nieczytelna odpowiedź dostawcy.', true, null, $status);
		}

		if ($format === 'anthropic_messages') {
			$text = implode('', array_map(fn ($part) => ($part['type'] ?? '') === 'text' ? (string) ($part['text'] ?? '') : '', (array) ($json['content'] ?? [])));
			$in = (int) ($json['usage']['input_tokens'] ?? 0);
			$out = (int) ($json['usage']['output_tokens'] ?? 0);
		} else {
			$text = (string) ($json['choices'][0]['message']['content'] ?? '');
			$in = (int) ($json['usage']['prompt_tokens'] ?? 0);
			$out = (int) ($json['usage']['completion_tokens'] ?? 0);
		}

		return ['text' => $text, 'input_tokens' => $in, 'output_tokens' => $out, 'http_status' => $status, 'latency_ms' => $latency];
	}
}
