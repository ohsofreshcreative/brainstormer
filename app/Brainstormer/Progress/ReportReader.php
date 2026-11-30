<?php

namespace App\Brainstormer\Progress;

/**
 * Odczyt i walidacja raportów etapów (REPORT_SCHEMA). Bez zapisu do bazy.
 * Brak raportu = pending; raport uszkodzony lub niespójny = invalid (nigdy done).
 */
class ReportReader
{
	public const MAX_BYTES = 524288;

	public const REPORT_STATUSES = ['pending', 'running', 'done', 'blocked', 'failed', 'interrupted'];
	public const CHECK_STATUSES = ['PASS', 'FAIL', 'NOT_RUN'];
	public const TEST_MODES = ['fixture', 'local', 'contract', 'live'];
	public const LIVE_STATUSES = ['not_configured', 'not_verified', 'verified', 'blocked'];

	/** @return array<string, array<string, mixed>> */
	public static function evaluate(string $dir): array
	{
		$states = [];

		foreach (array_keys(Stages::all()) as $id) {
			$states[$id] = self::evaluateStage($dir, $id);
		}

		return $states;
	}

	/** @return array<string, mixed> */
	public static function evaluateStage(string $dir, string $id): array
	{
		$file = "STAGE-{$id}.json";
		$state = [
			'status' => 'pending',
			'report_status' => null,
			'live_status' => null,
			'report_file' => null,
			'report_sha256' => null,
			'summary' => null,
			'criteria' => [],
			'tests' => [],
			'blockers' => [],
			'validation_errors' => [],
		];

		$path = self::resolve($dir, $file);

		if ($path === null) {
			return $state;
		}

		$state['report_file'] = $file;
		$errors = [];
		$size = filesize($path);

		if ($size === false || $size > self::MAX_BYTES) {
			return self::invalid($state, ['Raport przekracza limit 512 KiB lub nie da się go odczytać.']);
		}

		$raw = file_get_contents($path);
		$state['report_sha256'] = hash('sha256', (string) $raw);

		try {
			$data = json_decode((string) $raw, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			return self::invalid($state, ['Niepoprawny JSON: ' . $e->getMessage()]);
		}

		if (! is_array($data) || array_is_list($data)) {
			return self::invalid($state, ['Raport musi być obiektem JSON.']);
		}

		if (($data['stage_id'] ?? null) !== $id) {
			$errors[] = 'stage_id nie zgadza się z nazwą pliku.';
		}

		$status = $data['status'] ?? null;

		if (! in_array($status, self::REPORT_STATUSES, true)) {
			$errors[] = 'Nieznany status raportu.';
			$status = null;
		}

		$live = $data['live_status'] ?? null;

		if (! in_array($live, self::LIVE_STATUSES, true)) {
			$errors[] = 'Brak lub nieznany live_status.';
			$live = null;
		}

		if (! is_string($data['summary'] ?? null) || trim($data['summary']) === '') {
			$errors[] = 'Brak podsumowania.';
		}

		if (($data['deployed'] ?? null) !== false) {
			$errors[] = 'Pole deployed musi mieć wartość false.';
		}

		[$criteria, $criteriaErrors] = self::criteria($data['criteria'] ?? null);
		[$tests, $testErrors] = self::tests($data['tests'] ?? null);
		[$blockers, $blockerErrors] = self::blockers($data['blockers'] ?? null);
		$errors = array_merge($errors, $criteriaErrors, $testErrors, $blockerErrors);

		if ($status === 'done') {
			$notPassed = array_values(array_filter($criteria, fn ($c) => $c['status'] !== 'PASS'));

			if ($notPassed) {
				$errors[] = 'Status done przy kryteriach bez PASS: ' . implode(', ', array_column($notPassed, 'id')) . '.';
			}

			if (self::resolve($dir, "STAGE-{$id}.md") === null) {
				$errors[] = 'Brak raportu STAGE-' . $id . '.md wymaganego razem z JSON.';
			}
		}

		$state['report_status'] = $status;
		$state['live_status'] = $live;
		$state['summary'] = is_string($data['summary'] ?? null) ? self::text($data['summary'], 4000) : null;
		$state['criteria'] = $criteria;
		$state['tests'] = $tests;
		$state['blockers'] = $blockers;

		if ($errors) {
			return self::invalid($state, $errors);
		}

		$state['status'] = $status;

		return $state;
	}

	public static function fileHash(string $dir, string $id): ?string
	{
		$path = self::resolve($dir, "STAGE-{$id}.json");

		return $path === null ? null : hash_file('sha256', $path);
	}

	/** Zwraca ścieżkę tylko dla zwykłego pliku leżącego wewnątrz katalogu raportów. */
	private static function resolve(string $dir, string $file): ?string
	{
		$base = realpath($dir);
		$path = realpath($dir . '/' . $file);

		if ($base === false || $path === false || ! is_file($path) || dirname($path) !== $base) {
			return null;
		}

		return $path;
	}

	private static function invalid(array $state, array $errors): array
	{
		$state['status'] = 'invalid';
		$state['validation_errors'] = array_map(fn ($e) => self::text($e, 300), $errors);

		return $state;
	}

	private static function criteria(mixed $items): array
	{
		if (! is_array($items) || ! array_is_list($items)) {
			return [[], ['Brak listy criteria.']];
		}

		$out = [];
		$errors = [];

		foreach (array_slice($items, 0, 60) as $item) {
			$id = is_array($item) ? ($item['id'] ?? null) : null;
			$status = is_array($item) ? ($item['status'] ?? null) : null;

			if (! is_string($id) || ! preg_match('/^(C[0-9]{1,2}|G[1-9])$/', $id) || ! in_array($status, self::CHECK_STATUSES, true)) {
				$errors[] = 'Niepoprawny wpis criteria.';
				continue;
			}

			$out[] = [
				'id' => $id,
				'status' => $status,
				'reason' => is_string($item['reason'] ?? null) ? self::text($item['reason'], 500) : null,
				'evidence' => self::strings($item['evidence'] ?? [], 10, 300),
			];
		}

		$ids = array_column($out, 'id');
		$missing = array_diff(['G1', 'G2', 'G3', 'G4', 'G5', 'G6', 'G7', 'G8', 'G9'], $ids);

		if ($missing) {
			$errors[] = 'Brak bramek: ' . implode(', ', $missing) . '.';
		}

		if (! preg_grep('/^C/', $ids)) {
			$errors[] = 'Brak kryteriów C.';
		}

		return [$out, $errors];
	}

	private static function tests(mixed $items): array
	{
		if (! is_array($items) || ! array_is_list($items)) {
			return [[], ['Brak listy tests.']];
		}

		$out = [];
		$errors = [];

		foreach (array_slice($items, 0, 100) as $item) {
			if (! is_array($item) || ! is_string($item['name'] ?? null)
				|| ! in_array($item['status'] ?? null, self::CHECK_STATUSES, true)
				|| ! in_array($item['mode'] ?? null, self::TEST_MODES, true)) {
				$errors[] = 'Niepoprawny wpis tests.';
				continue;
			}

			$out[] = [
				'name' => self::text($item['name'], 200),
				'status' => $item['status'],
				'mode' => $item['mode'],
				'exit_code' => is_int($item['exit_code'] ?? null) ? $item['exit_code'] : null,
			];
		}

		return [$out, $errors];
	}

	private static function blockers(mixed $items): array
	{
		if ($items === null) {
			return [[], []];
		}

		if (! is_array($items) || ! array_is_list($items)) {
			return [[], ['Pole blockers musi być listą.']];
		}

		$out = [];

		foreach (array_slice($items, 0, 30) as $item) {
			if (! is_array($item)) {
				continue;
			}

			$out[] = [
				'scope' => self::text((string) ($item['scope'] ?? ''), 40),
				'reason' => self::text((string) ($item['reason'] ?? ''), 500),
				'required_action' => self::text((string) ($item['required_action'] ?? ''), 500),
			];
		}

		return [$out, []];
	}

	private static function strings(mixed $items, int $max, int $length): array
	{
		if (! is_array($items)) {
			return [];
		}

		return array_values(array_map(
			fn ($s) => self::text($s, $length),
			array_slice(array_filter($items, 'is_string'), 0, $max)
		));
	}

	private static function text(string $value, int $length): string
	{
		return mb_substr(sanitize_textarea_field($value), 0, $length);
	}
}
