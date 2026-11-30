<?php

namespace App\Brainstormer\Ai;

use App\Brainstormer\Support\ValidationException;

/**
 * Konfiguracja AI zapisywana przez administratora w Ustawieniach (opcja `bstorm_ai_settings`, bez autoload).
 * Pierwszeństwo: stała wp-config.php → zmienna środowiskowa → ta opcja → domyślne (AiConfig::value()).
 *
 * Klucz API:
 * - szyfrowany libsodium (secretbox) kluczem wyprowadzonym z soli WordPressa z wp-config.php (AUTH_KEY/AUTH_SALT),
 *   więc sama kopia bazy nie ujawnia klucza;
 * - pole tylko do zapisu: wartość nigdy nie wraca do HTML/JSON ani logów (UI widzi wyłącznie „ustawiony · …abcd”);
 * - zmiana soli w wp-config.php unieważnia zapis — klucz trzeba wkleić ponownie.
 */
final class AiSettings
{
	private const OPTION = 'bstorm_ai_settings';

	/** Pola zapisywalne z UI → nazwa stałej, którą mogą nadpisać (blokada pola w UI). */
	public const FIELDS = [
		'mode' => 'BSTORM_AI_MODE',
		'format' => 'BSTORM_AI_FORMAT',
		'endpoint' => 'BSTORM_AI_ENDPOINT',
		'api_key' => 'BSTORM_AI_API_KEY',
		'model' => 'BSTORM_AI_MODEL',
		'price_in' => 'BSTORM_AI_PRICE_IN_PER_MTOK',
		'price_out' => 'BSTORM_AI_PRICE_OUT_PER_MTOK',
		'daily_budget' => 'BSTORM_AI_DAILY_BUDGET_USD',
		'project_daily_budget' => 'BSTORM_AI_PROJECT_DAILY_BUDGET_USD',
		'data_scope_ack' => 'BSTORM_AI_DATA_SCOPE_ACK',
	];

	/** Gotowe ustawienia dostawców — tylko format i endpoint; model i ceny wpisuje administrator. */
	public const PROVIDERS = [
		'anthropic' => ['Anthropic (Claude)', 'anthropic_messages', 'https://api.anthropic.com/v1/messages'],
		'openai' => ['OpenAI', 'openai_chat', 'https://api.openai.com/v1/chat/completions'],
		'custom' => ['Inny (API zgodne z OpenAI)', 'openai_chat', ''],
	];

	/** Wartość zapisana w Ustawieniach dla stałej (null = brak). Klucz API odszyfrowany wyłącznie po stronie serwera. */
	public static function value(string $constant): mixed
	{
		$field = array_search($constant, self::FIELDS, true);

		if ($field === false) {
			return null;
		}

		$stored = self::stored();

		if ($field === 'api_key') {
			return isset($stored['api_key_enc']) ? self::decrypt((string) $stored['api_key_enc']) : null;
		}

		return $stored[$field] ?? null;
	}

	/** Pola nadpisane po stronie serwera (stała/zmienna środowiskowa) — w UI tylko do odczytu. */
	public static function locked(): array
	{
		return array_keys(array_filter(self::FIELDS, fn ($c) => defined($c) || (getenv($c) !== false && getenv($c) !== '')));
	}

	/** Dane do formularza bez sekretów. */
	public static function form(): array
	{
		$s = self::stored();

		return [
			'provider' => $s['provider'] ?? '',
			'mode' => $s['mode'] ?? '',
			'endpoint' => $s['endpoint'] ?? '',
			'model' => $s['model'] ?? '',
			'price_in' => $s['price_in'] ?? '',
			'price_out' => $s['price_out'] ?? '',
			'daily_budget' => $s['daily_budget'] ?? '',
			'project_daily_budget' => $s['project_daily_budget'] ?? '',
			'data_scope_ack' => ! empty($s['data_scope_ack']),
			'key_hint' => isset($s['api_key_enc']) && self::decrypt((string) $s['api_key_enc']) !== null ? ($s['key_hint'] ?? '') : null,
			'key_unreadable' => isset($s['api_key_enc']) && self::decrypt((string) $s['api_key_enc']) === null,
			'updated_at' => $s['updated_at'] ?? null,
		];
	}

	/**
	 * Zapis z formularza. Pusty klucz = bez zmian; `remove_key` usuwa zapisany klucz.
	 * @return string[] nazwy zmienionych pól (do logu aktywności, bez wartości)
	 */
	public static function save(int $userId, array $in): array
	{
		$s = self::stored();
		$before = $s;

		$mode = (string) ($in['mode'] ?? '');

		if (! in_array($mode, ['off', 'fixture', 'live'], true)) {
			throw new ValidationException('ai_settings_invalid', 'Wybierz tryb pracy AI.', 'mode');
		}

		$provider = (string) ($in['provider'] ?? '');

		if (! isset(self::PROVIDERS[$provider])) {
			throw new ValidationException('ai_settings_invalid', 'Wybierz dostawcę.', 'provider');
		}

		[, $format, $presetEndpoint] = self::PROVIDERS[$provider];
		$endpoint = $presetEndpoint !== '' ? $presetEndpoint : trim((string) ($in['endpoint'] ?? ''));

		if ($endpoint !== '' && ! self::validEndpoint($endpoint)) {
			throw new ValidationException('ai_settings_invalid', 'Adres API musi zaczynać się od https:// i wskazywać publiczny serwer (bez localhost i adresów prywatnych).', 'endpoint');
		}

		$model = mb_substr(trim(sanitize_text_field((string) ($in['model'] ?? ''))), 0, 120);
		$numbers = [];

		foreach (['price_in', 'price_out', 'daily_budget', 'project_daily_budget'] as $f) {
			$raw = str_replace(',', '.', trim((string) ($in[$f] ?? '')));

			if ($raw !== '' && (! is_numeric($raw) || (float) $raw < 0 || (float) $raw > 100000)) {
				throw new ValidationException('ai_settings_invalid', 'Podaj liczbę nieujemną (np. 3 albo 0,5).', $f);
			}

			$numbers[$f] = $raw === '' ? '' : (float) $raw;
		}

		$s = array_merge($s, $numbers, [
			'mode' => $mode,
			'provider' => $provider,
			'format' => $format,
			'endpoint' => $endpoint,
			'model' => $model,
			'data_scope_ack' => ! empty($in['data_scope_ack']),
		]);

		$key = trim((string) ($in['api_key'] ?? ''));

		if (! empty($in['remove_key'])) {
			unset($s['api_key_enc'], $s['key_hint']);
		} elseif ($key !== '') {
			if (strlen($key) > 400 || preg_match('/\s/', $key)) {
				throw new ValidationException('ai_settings_invalid', 'Klucz API wygląda na niepoprawny (spacje lub zbyt długi).', 'api_key');
			}

			$s['api_key_enc'] = self::encrypt($key);
			$s['key_hint'] = substr($key, -4);
		}

		$s['updated_at'] = gmdate('Y-m-d H:i:s');
		$s['updated_by'] = $userId;

		update_option(self::OPTION, $s, false);

		$changed = [];

		foreach (array_merge(array_keys(self::FIELDS), ['provider']) as $f) {
			$k = $f === 'api_key' ? 'api_key_enc' : $f;

			if (($before[$k] ?? null) !== ($s[$k] ?? null)) {
				$changed[] = $f;
			}
		}

		return $changed;
	}

	private static function stored(): array
	{
		$s = get_option(self::OPTION, []);

		return is_array($s) ? $s : [];
	}

	private static function validEndpoint(string $url): bool
	{
		$parts = wp_parse_url($url);
		$host = strtolower((string) ($parts['host'] ?? ''));

		if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
			return false;
		}

		if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal')) {
			return false;
		}

		if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
			return (bool) filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
		}

		return true;
	}

	private static function secret(): string
	{
		return sodium_crypto_generichash(wp_salt('auth') . '|bstorm_ai_key|v1', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
	}

	private static function encrypt(string $plain): string
	{
		$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

		return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::secret()));
	}

	private static function decrypt(string $stored): ?string
	{
		if (! str_starts_with($stored, 'v1:')) {
			return null;
		}

		$raw = base64_decode(substr($stored, 3), true);

		if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
			return null;
		}

		$plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::secret());

		return $plain === false ? null : $plain;
	}
}
