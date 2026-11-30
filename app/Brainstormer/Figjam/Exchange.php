<?php

namespace App\Brainstormer\Figjam;

/**
 * Kontrakt pliku wymiany `brainstormer.discovery-exchange` v1 (resources/figjam/discovery-exchange.v1.schema.json).
 * Walidator odwzorowuje schemat regułami PHP (zgodność z jsonschema sprawdza test kontraktu figjam_contract).
 * Treść z boardu jest daną: czyszczona do zwykłego tekstu i oznaczana, gdy wygląda na instrukcję lub kod.
 */
class Exchange
{
	public const SCHEMA = 'brainstormer.discovery-exchange';
	public const VERSION = 1;
	public const SCHEMA_FILE = 'resources/figjam/discovery-exchange.v1.schema.json';
	public const MAX_BYTES = 2 * 1024 * 1024;
	public const MAX_QUESTIONS = 200;
	public const QUESTION_MAX = 1000;
	public const ANSWER_MAX = 10000;

	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
	private const NODE = '/^I?[0-9]+:[0-9]+(;[0-9]+:[0-9]+)*$/';
	private const FILE_KEY = '/^[A-Za-z0-9]{10,64}$/';
	private const DATE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

	/** Wzorce treści wyglądającej na instrukcję lub kod — tylko flaga ostrzegawcza; treść i tak jest zwykłym tekstem. */
	private const SUSPICIOUS = [
		'/(ignore|disregard|forget)\s+(all\s+|any\s+|the\s+)?(previous|prior|above|earlier)\s+(instructions|prompts?)/i',
		'/zignoruj\s+(wszystkie\s+|poprzednie\s+|powyższe\s+|wcześniejsze\s+)*(instrukcje|polecenia)/iu',
		'/system\s*prompt|prompt\s+systemow/iu',
		'/<\s*\/?\s*(script|iframe|img|svg|object|embed|style|a)\b|javascript\s*:|\bon[a-z]+\s*=/i',
		'/<\?php|\beval\s*\(|\bexec\s*\(|\bsystem\s*\(|`[^`]+`|\$\(|\bDROP\s+TABLE\b|\bSELECT\b.+\bFROM\b/i',
	];

	/**
	 * Parsuje i waliduje plik importu (figjam_to_app). Zwraca dokument albo rzuca ImportRejected z listą błędów.
	 *
	 * @return array<string, mixed>
	 */
	public static function parseImport(string $raw): array
	{
		if ($raw === '' || strlen($raw) > self::MAX_BYTES) {
			throw new ImportRejected('size', [sprintf('Plik musi mieć od 1 B do %d MiB.', self::MAX_BYTES / 1048576)]);
		}

		try {
			$doc = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new ImportRejected('json', ['To nie jest poprawny plik JSON.']);
		}

		if (! is_array($doc) || array_is_list($doc)) {
			throw new ImportRejected('schema', ['$: oczekiwano obiektu.']);
		}

		if (($doc['schema'] ?? null) !== self::SCHEMA) {
			throw new ImportRejected('schema', ['$.schema: to nie jest plik wymiany Brainstormer Discovery.']);
		}

		if (($doc['schema_version'] ?? null) !== self::VERSION) {
			throw new ImportRejected('schema_version', [sprintf('$.schema_version: nieobsługiwana wersja %s (obsługiwana: %d).', json_encode($doc['schema_version'] ?? null), self::VERSION)]);
		}

		if (($doc['direction'] ?? null) !== 'figjam_to_app') {
			throw new ImportRejected('direction', ['$.direction: do aplikacji importuje się wyłącznie plik zebrany pluginem (figjam_to_app).']);
		}

		$errors = self::validateImport($doc);

		// Tablica asocjacyjna nie odróżnia {} od [] — kształt listy pytań sprawdzamy na dekodowaniu obiektowym.
		if (! $errors && ! is_array(json_decode($raw, false, 32)->questions ?? null)) {
			$errors[] = '$.questions: oczekiwano listy.';
		}

		if ($errors) {
			throw new ImportRejected('schema', $errors);
		}

		return $doc;
	}

	/** @return string[] błędy (ścieżka: opis), maks. 20; pusta lista = zgodność z gałęzią figjam_to_app schematu. */
	public static function validateImport(array $doc): array
	{
		$e = [];
		self::keys($doc, ['schema', 'schema_version', 'direction', 'batch_id', 'source_batch_id', 'created_at', 'plugin_version', 'project_id', 'session_id', 'set_version', 'board', 'questions'], [], '$', $e);
		self::uuid($doc['batch_id'] ?? null, '$.batch_id', $e);
		self::uuid($doc['source_batch_id'] ?? null, '$.source_batch_id', $e, true);
		self::uuid($doc['project_id'] ?? null, '$.project_id', $e);
		self::uuid($doc['session_id'] ?? null, '$.session_id', $e);
		self::date($doc['created_at'] ?? null, '$.created_at', $e);
		self::str($doc['plugin_version'] ?? null, '$.plugin_version', 0, 20, $e);
		self::version($doc['set_version'] ?? null, '$.set_version', $e);

		$board = $doc['board'] ?? null;

		if (self::object($board, '$.board', $e)) {
			self::keys($board, ['file_key', 'page_id'], [], '$.board', $e);

			if (! is_string($board['file_key'] ?? null) || ! preg_match(self::FILE_KEY, $board['file_key'])) {
				$e[] = '$.board.file_key: wymagany klucz pliku FigJam (10–64 znaki A–Z, a–z, 0–9).';
			}

			self::node($board['page_id'] ?? null, '$.board.page_id', $e, true);
		}

		$questions = $doc['questions'] ?? null;

		if (! is_array($questions) || ! array_is_list($questions)) {
			$e[] = '$.questions: oczekiwano listy.';
		} elseif (count($questions) > self::MAX_QUESTIONS) {
			$e[] = sprintf('$.questions: za dużo elementów (maks. %d).', self::MAX_QUESTIONS);
		} else {
			foreach ($questions as $i => $q) {
				$p = "\$.questions[{$i}]";

				if (! self::object($q, $p, $e)) {
					continue;
				}

				self::keys($q, ['question_id', 'node_id', 'text', 'version', 'answer'], [], $p, $e);
				self::uuid($q['question_id'] ?? null, "{$p}.question_id", $e);
				self::node($q['node_id'] ?? null, "{$p}.node_id", $e);
				self::str($q['text'] ?? null, "{$p}.text", 0, self::QUESTION_MAX, $e);
				self::version($q['version'] ?? null, "{$p}.version", $e);

				$a = $q['answer'] ?? null;

				if ($a !== null && self::object($a, "{$p}.answer", $e)) {
					self::keys($a, ['node_id', 'text', 'base_version'], [], "{$p}.answer", $e);
					self::node($a['node_id'] ?? null, "{$p}.answer.node_id", $e);
					self::str($a['text'] ?? null, "{$p}.answer.text", 0, self::ANSWER_MAX, $e);

					if (($a['base_version'] ?? null) !== null) {
						self::version($a['base_version'], "{$p}.answer.base_version", $e);
					}
				}

				if (count($e) >= 20) {
					break;
				}
			}
		}

		return array_slice($e, 0, 20);
	}

	/** Zwykły tekst z karteczki: bez znaczników, znaków sterujących i nadmiarowych odstępów. */
	public static function clean(string $text): string
	{
		$text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $text);
		$text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
		$text = sanitize_textarea_field(wp_strip_all_tags($text));

		return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? '');
	}

	/** Porównanie treści niezależne od białych znaków (FigJam potrafi zmienić zawinięcia). */
	public static function same(?string $a, ?string $b): bool
	{
		$norm = fn (?string $s) => preg_replace('/\s+/u', ' ', trim((string) $s));

		return $norm($a) === $norm($b);
	}

	public static function suspicious(string $raw): bool
	{
		foreach (self::SUSPICIOUS as $pattern) {
			if (preg_match($pattern, $raw)) {
				return true;
			}
		}

		return false;
	}

	public static function isUuid(mixed $v): bool
	{
		return is_string($v) && (bool) preg_match(self::UUID, $v);
	}

	public static function isFileKey(mixed $v): bool
	{
		return is_string($v) && (bool) preg_match(self::FILE_KEY, $v);
	}

	private static function keys(array $value, array $required, array $optional, string $path, array &$e): void
	{
		foreach ($required as $key) {
			if (! array_key_exists($key, $value)) {
				$e[] = "{$path}.{$key}: brak wymaganego pola.";
			}
		}

		foreach (array_keys($value) as $key) {
			if (! in_array($key, $required, true) && ! in_array($key, $optional, true)) {
				$e[] = "{$path}.{$key}: pole niedozwolone przez schemat.";
			}
		}
	}

	private static function object(mixed $v, string $path, array &$e): bool
	{
		if (! is_array($v) || ($v !== [] && array_is_list($v))) {
			$e[] = "{$path}: oczekiwano obiektu.";

			return false;
		}

		return true;
	}

	private static function uuid(mixed $v, string $path, array &$e, bool $nullable = false): void
	{
		if (! ($nullable && $v === null) && ! self::isUuid($v)) {
			$e[] = "{$path}: oczekiwano UUID.";
		}
	}

	private static function node(mixed $v, string $path, array &$e, bool $nullable = false): void
	{
		if ($nullable && $v === null) {
			return;
		}

		if (! is_string($v) || strlen($v) > 64 || ! preg_match(self::NODE, $v)) {
			$e[] = "{$path}: oczekiwano ID node FigJam.";
		}
	}

	private static function str(mixed $v, string $path, int $min, int $max, array &$e): void
	{
		if (! is_string($v)) {
			$e[] = "{$path}: oczekiwano tekstu.";
		} elseif (mb_strlen($v) < $min || mb_strlen($v) > $max) {
			$e[] = "{$path}: długość poza zakresem {$min}–{$max}.";
		}
	}

	private static function version(mixed $v, string $path, array &$e): void
	{
		if (! is_int($v) || $v < 1) {
			$e[] = "{$path}: oczekiwano liczby całkowitej ≥ 1.";
		}
	}

	private static function date(mixed $v, string $path, array &$e): void
	{
		if (! is_string($v) || ! preg_match(self::DATE, $v) || strtotime($v) === false) {
			$e[] = "{$path}: oczekiwano daty ISO 8601.";
		}
	}
}
