<?php

namespace App\Brainstormer\Ai;

/**
 * Konfiguracja AI po stronie serwera: stałe w wp-config.php, zmienne środowiskowe albo zapis administratora
 * w Ustawieniach (AiSettings, klucz szyfrowany). Stała/zmienna ma pierwszeństwo przed zapisem z UI.
 * Bez wybranego dostawcy — format API, endpoint i model to decyzja właściciela (AI_CONTRACT.md §Konfiguracja).
 *
 * Tryby:
 *  - off      — generowanie wyłączone,
 *  - fixture  — deterministyczne odpowiedzi testowe, zawsze oznaczone FIXTURE (domyślnie tylko lokalnie/dev),
 *  - live     — wywołanie dostawcy; wymaga kompletu: endpoint https, klucz, model, ceny, budżety, akceptacja zakresu danych.
 * Live bez kompletu = `unconfigured` (generowanie zablokowane), nigdy przykładowy wynik.
 */
class AiConfig
{
	public const FORMATS = ['anthropic_messages', 'openai_chat'];

	private const DEFAULTS = [
		'max_context_tokens' => 12_000,
		'max_output_tokens' => 16_000, // modele z myśleniem liczą je do limitu wyjścia
		'timeout' => 180,
		'max_attempts' => 3,
		'max_active_runs_per_project' => 3,
	];

	/**
	 * @return array{mode: string, format: string, endpoint: string, api_key: string, model: string, price_in: float, price_out: float,
	 *   daily_budget: float, project_daily_budget: float, data_scope_ack: bool, max_context_tokens: int, max_output_tokens: int,
	 *   timeout: int, max_attempts: int, max_active_runs_per_project: int}
	 */
	public static function get(): array
	{
		$env = in_array(wp_get_environment_type(), ['local', 'development'], true);
		$mode = (string) self::value('BSTORM_AI_MODE', $env ? 'fixture' : 'off');
		$override = $env ? (string) get_option('bstorm_ai_mode_override', '') : ''; // tylko lokalnie, ustawiane z CLI (testy UI stanów)

		if (in_array($override, ['off', 'fixture', 'live'], true)) {
			$mode = $override;
		}

		$config = [
			'mode' => in_array($mode, ['off', 'fixture', 'live'], true) ? $mode : 'off',
			'format' => (string) self::value('BSTORM_AI_FORMAT', ''),
			'endpoint' => (string) self::value('BSTORM_AI_ENDPOINT', ''),
			'api_key' => (string) self::value('BSTORM_AI_API_KEY', ''),
			'model' => (string) self::value('BSTORM_AI_MODEL', ''),
			'price_in' => (float) self::value('BSTORM_AI_PRICE_IN_PER_MTOK', 0),
			'price_out' => (float) self::value('BSTORM_AI_PRICE_OUT_PER_MTOK', 0),
			'daily_budget' => (float) self::value('BSTORM_AI_DAILY_BUDGET_USD', 0),
			'project_daily_budget' => (float) self::value('BSTORM_AI_PROJECT_DAILY_BUDGET_USD', 0),
			'data_scope_ack' => (bool) self::value('BSTORM_AI_DATA_SCOPE_ACK', false),
		];

		foreach (self::DEFAULTS as $key => $default) {
			$config[$key] = max(1, (int) self::value('BSTORM_AI_' . strtoupper($key), $default));
		}

		/** Testy i operator mogą nadpisać konfigurację filtrem po stronie serwera (nigdy z żądania HTTP). */
		return apply_filters('bstorm_ai_config', $config);
	}

	/** Braki konfiguracji live — wyłącznie nazwy, bez wartości. */
	public static function liveMissing(?array $config = null): array
	{
		$c = $config ?? self::get();
		$missing = [];

		if (! in_array($c['format'], self::FORMATS, true)) {
			$missing[] = 'BSTORM_AI_FORMAT';
		}

		if (! str_starts_with($c['endpoint'], 'https://') || ! parse_url($c['endpoint'], PHP_URL_HOST)) { // endpoint z konfiguracji serwera (nie z żądania)
			$missing[] = 'BSTORM_AI_ENDPOINT (https)';
		}

		if ($c['api_key'] === '') {
			$missing[] = 'BSTORM_AI_API_KEY';
		}

		if ($c['model'] === '') {
			$missing[] = 'BSTORM_AI_MODEL';
		}

		if ($c['price_in'] <= 0 || $c['price_out'] <= 0) {
			$missing[] = 'BSTORM_AI_PRICE_IN/OUT_PER_MTOK';
		}

		// Budżety są opcjonalne: 0 / puste = bez limitu (decyzja właściciela, 2026-11-10).

		if (! $c['data_scope_ack']) {
			$missing[] = 'BSTORM_AI_DATA_SCOPE_ACK (zakres danych i polityka dostawcy zaakceptowane przez właściciela)';
		}

		return $missing;
	}

	/**
	 * Stan do UI/CLI (bez sekretów).
	 * @return array{mode: string, state: string, missing: string[], format: string, model: string, key_present: bool, budget: array}
	 */
	public static function status(?int $projectId = null): array
	{
		$c = self::get();
		$missing = $c['mode'] === 'live' ? self::liveMissing($c) : [];
		$state = match (true) {
			$c['mode'] === 'off' => 'off',
			$c['mode'] === 'fixture' => 'fixture',
			$missing !== [] => 'unconfigured',
			default => 'live',
		};

		return [
			'mode' => $c['mode'],
			'state' => $state,
			'missing' => $missing,
			'live_missing' => self::liveMissing($c),
			'format' => $c['format'],
			'model' => $c['model'],
			'key_present' => $c['api_key'] !== '',
			'budget' => Budget::summary($c, $projectId),
			'limits' => ['context' => $c['max_context_tokens'], 'output' => $c['max_output_tokens'], 'timeout' => $c['timeout']],
		];
	}

	/** Dostawca dla trybu: fixture | live. Brak kompletu live → ProviderError unconfigured. */
	public static function provider(string $mode, ?array $config = null): Provider
	{
		$c = $config ?? self::get();

		if ($mode === 'fixture') {
			return new FixtureProvider();
		}

		if ($mode === 'live' && self::liveMissing($c) === []) {
			return new HttpProvider($c);
		}

		throw new ProviderError('unconfigured', 'AI live nie jest skonfigurowane — brak wyniku (nie podstawiono przykładu).', false);
	}

	private static function value(string $name, mixed $default): mixed
	{
		if (defined($name)) {
			return constant($name);
		}

		$env = getenv($name);

		if ($env !== false && $env !== '') {
			return $env;
		}

		// Zapis administratora w Ustawieniach (klucz odszyfrowywany tylko tutaj, po stronie serwera).
		$stored = AiSettings::value($name);

		return $stored !== null && $stored !== '' ? $stored : $default;
	}
}
