<?php

namespace App\Brainstormer\Export;

use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Sources\SourceStorage;
use App\Brainstormer\Strategy\AssetService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\ValidationException;

/**
 * Job `pdf_export` — wyłącznie ze snapshotu eksportu (nie z bieżącego dokumentu):
 *  1. preparing: fonty Inter (brak → font_missing), assety z prywatnego storage po kontroli SHA-256 (brak/zmiana →
 *     asset_missing), HTML w prywatnym katalogu tymczasowym joba,
 *  2. rendering: proces Node + przypięty chrome-headless-shell z twardym timeoutem (kill) i kontrolą anulowania,
 *  3. verifying: wynik renderera (przepełnienie > 1 px / font / obraz → jawny błąd, PDF nie powstaje), PdfInspector
 *     (strony = plansze, 960×540 pt, tylko Inter, tytuły w tekście), SHA-256, zapis 0440 w prywatnym storage.
 * Katalog tymczasowy jest zawsze usuwany. Błędy treści (overflow, brak assetu/fontu) nie są ponawiane automatycznie;
 * przerwanie procesu (restart workera) wraca do kolejki przez wygasły lease i job wykonuje się od nowa z tego samego snapshotu.
 */
class ExportJobHandler
{
	public static function handle(array $job, ?float $deadline = null): void
	{
		$payload = json_decode((string) $job['payload'], true) ?: [];
		$export = ExportService::find((int) $job['project_id'], (string) ($payload['export'] ?? ''));

		if (! $export) {
			JobQueue::fail((int) $job['id'], 'export_missing', 'Eksport nie istnieje.', false);

			return;
		}

		$project = ProjectRepository::find((int) $export['project_id']);
		$dir = ExportService::tmpRoot() . '/export-' . $export['uuid'] . '-' . (int) $job['attempts'];

		try {
			ExportService::update((int) $export['id'], ['status' => 'running', 'stage' => 'preparing', 'error_code' => null, 'error_message' => null]);
			$snapshot = json_decode((string) $export['snapshot'], true);

			if (! is_array($snapshot) || ! hash_equals($export['snapshot_hash'], hash('sha256', (string) $export['snapshot']))) {
				throw new ExportError('snapshot_invalid', 'Snapshot eksportu jest uszkodzony.');
			}

			if ($missing = ExportHtml::missingFonts()) {
				throw new ExportError('font_missing', 'Brak plików fontu Inter wymaganych do PDF: ' . implode(', ', array_slice($missing, 0, 4)) . '. PDF nie powstał (bez fontu zastępczego).', ['fonts_missing' => $missing]);
			}

			$data = self::assets((int) $export['project_id'], $snapshot['assets']);
			$html = ExportHtml::build($snapshot, $data);
			self::mkdir($dir);
			file_put_contents($dir . '/input.html', $html);
			$renderer = Renderer::locate();
			file_put_contents($dir . '/job.json', wp_json_encode([
				'chrome' => $renderer['chrome'], 'expected_version' => $renderer['version'], 'timeout_ms' => (int) round(Renderer::timeout() * 1000),
				'width' => 1280, 'height' => 720, 'overflow_limit' => 1,
			]));

			if (! self::stillRunning($job)) {
				return;
			}

			ExportService::update((int) $export['id'], ['stage' => 'rendering']);
			$outcome = Renderer::run($renderer, $dir, (int) ceil(Renderer::timeout()) + 10, function () use ($job) {
				JobQueue::heartbeat((int) $job['id']);

				return self::stillRunning($job);
			});

			if ($outcome === 'cancelled') {
				return;
			}

			$result = json_decode((string) @file_get_contents($dir . '/result.json'), true) ?: ['status' => $outcome];
			$checks = ['blocked_requests' => count($result['blocked'] ?? []), 'slides' => $result['slides'] ?? 0, 'renderer' => $result['version'] ?? null, 'scripts' => $result['scripts'] ?? null];

			match ($result['status']) {
				'ok' => null,
				'overflow' => throw new ExportError('overflow', (count($result['overflow']) === 1 ? 'Treść nie mieści się na 1 planszy' : sprintf('Treść nie mieści się na %d planszach', count($result['overflow']))) . ' (limit 1 px). Podziel planszę albo skróć treść w edytorze — PDF nie został utworzony.', $checks + ['overflow' => array_map(fn ($o) => ['page' => $o['id'], 'no' => $o['i'] + 1, 'title' => mb_substr($o['title'], 0, 120), 'px' => (int) $o['over']], array_slice($result['overflow'], 0, 50))]),
				'font_failed' => throw new ExportError('font_missing', 'Font Inter nie załadował się w rendererze — PDF nie powstał (bez fontu zastępczego).', $checks + ['fonts' => $result['fonts'] ?? []]),
				'image_failed' => throw new ExportError('asset_missing', 'Obraz nie załadował się w rendererze.', $checks),
				'renderer_version' => throw new ExportError('renderer_version', sprintf('Wersja Chromium %s różni się od przypiętej %s (resources/pdf/renderer.json).', $result['version'] ?? '?', $renderer['version'])),
				'timeout' => throw new ExportError('renderer_timeout', sprintf('Renderer przekroczył limit czasu %s s i został zatrzymany. PDF nie powstał.', rtrim(rtrim(number_format(Renderer::timeout(), 2, ',', ''), '0'), ',')), $checks),
				default => throw new ExportError('renderer_failed', 'Renderer PDF zakończył się błędem' . (isset($result['error']) ? ': ' . mb_substr(preg_replace('/\s+/', ' ', $result['error']), 0, 200) : '.'), $checks),
			};

			ExportService::update((int) $export['id'], ['stage' => 'verifying', 'renderer' => 'chrome-headless-shell ' . ($result['version'] ?? '')]);
			$pdf = $dir . '/output.pdf';
			$info = PdfInspector::inspect($pdf);
			$errors = PdfInspector::verify($info, $snapshot['titles']);

			if ($errors !== []) {
				throw new ExportError('pdf_invalid', implode(' ', $errors), $checks + ['fonts' => $info['fonts'], 'pages' => $info['pages']]);
			}

			$sha = hash_file('sha256', $pdf);
			$key = ExportService::storageKey($project, $export['uuid']);
			$target = SourceStorage::root() . '/' . $key;
			wp_mkdir_p(dirname($target));
			@chmod(dirname($target), 0700);

			if (is_file($target)) {
				@chmod($target, 0600);
				@unlink($target);
			}

			copy($pdf, $target);
			chmod($target, 0440);

			if (! self::stillRunning($job)) {
				@chmod($target, 0600);
				@unlink($target);

				return;
			}

			ExportService::update((int) $export['id'], [
				'status' => 'succeeded', 'stage' => 'done', 'pages' => $info['pages'], 'bytes' => filesize($target), 'sha256' => $sha,
				'storage_key' => $key, 'checks' => wp_json_encode($checks + ['fonts' => $info['fonts'], 'sizes' => array_values(array_unique(array_map(fn ($s) => implode('x', $s), $info['sizes'])))]),
				'finished_at' => gmdate('Y-m-d H:i:s'), 'expires_at' => gmdate('Y-m-d H:i:s', time() + ExportService::retentionDays() * DAY_IN_SECONDS),
			]);
			JobQueue::succeed((int) $job['id'], $export['uuid']);
			Activity::log((int) $export['created_by'], 'export.succeeded', 'export', $export['uuid'], (int) $export['project_id'], ['pages' => $info['pages'], 'bytes' => filesize($target)]);
		} catch (ExportError $e) {
			self::fail($job, $export, $e->errorCode, $e->getMessage(), $e->checks, false);
		} catch (ValidationException $e) {
			self::fail($job, $export, $e->errorCode, $e->getMessage(), [], false);
		} catch (\Throwable $e) {
			self::fail($job, $export, 'export_error', 'Nieoczekiwany błąd eksportu: ' . mb_substr($e->getMessage(), 0, 200), [], true);
		} finally {
			ExportService::removeDir($dir);
		}
	}

	/** Po przerwaniu procesu (timeout/crash workera) — stan eksportu zgodny z jobem. */
	public static function afterFailure(array $job, string $status, string $reason): void
	{
		$payload = json_decode((string) $job['payload'], true) ?: [];
		$export = ExportService::find((int) $job['project_id'], (string) ($payload['export'] ?? ''));

		if ($export && in_array($export['status'], ['queued', 'running'], true)) {
			ExportService::update((int) $export['id'], $status === 'queued'
				? ['status' => 'queued', 'stage' => 'queued', 'error_code' => $reason, 'error_message' => 'Proces eksportu został przerwany — ponowienie z tego samego snapshotu.']
				: ['status' => 'failed', 'error_code' => $reason, 'error_message' => 'Proces eksportu został przerwany (' . $reason . ') — PDF nie powstał.', 'finished_at' => gmdate('Y-m-d H:i:s')]);
		}
	}

	/** @return array<string, string> klucz assetu → data: URI (po kontroli SHA-256 przypiętej w snapshocie) */
	private static function assets(int $projectId, array $assets): array
	{
		$data = [];
		$missing = [];

		foreach ($assets as $key => $ref) {
			$file = $ref['uuid'] ? AssetService::file($projectId, $ref['uuid'], true) : null;

			if (! $file || ($ref['sha256'] && ! hash_equals($ref['sha256'], $file['sha256']))) {
				$missing[] = $key;
				continue;
			}

			$data[$key] = 'data:' . $file['mime'] . ';base64,' . base64_encode(self::fit($file['path'], $file['mime']));
		}

		if ($missing !== []) {
			throw new ExportError('asset_missing', sprintf('Brak %d obrazów przypiętych do rewizji (plik usunięty albo zmieniony). PDF nie powstał — wybierz obraz ponownie w edytorze.', count($missing)), ['assets_missing' => $missing]);
		}

		return $data;
	}

	/** Ograniczenie pamięci renderera: obraz > 2560 px na boku jest zmniejszany (proporcjonalnie) przed osadzeniem. */
	private static function fit(string $path, string $mime): string
	{
		[$w, $h] = @getimagesize($path) ?: [0, 0];

		if (max($w, $h) <= 2560 || ! function_exists('imagecreatetruecolor')) {
			return (string) file_get_contents($path);
		}

		$src = match ($mime) { 'image/png' => imagecreatefrompng($path), 'image/webp' => imagecreatefromwebp($path), default => imagecreatefromjpeg($path) };
		$scale = 2560 / max($w, $h);
		$dst = imagecreatetruecolor((int) round($w * $scale), (int) round($h * $scale));
		imagealphablending($dst, false);
		imagesavealpha($dst, true);
		imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
		ob_start();
		$mime === 'image/png' ? imagepng($dst, null, 6) : ($mime === 'image/webp' ? imagewebp($dst, null, 85) : imagejpeg($dst, null, 85));

		return (string) ob_get_clean();
	}

	private static function stillRunning(array $job): bool
	{
		$fresh = JobQueue::find((int) $job['id']);

		return $fresh && $fresh['status'] === 'running';
	}

	private static function fail(array $job, array $export, string $code, string $message, array $checks, bool $retryable): void
	{
		$status = JobQueue::fail((int) $job['id'], $code, $message, $retryable);

		if ($status === 'cancelled') {
			return;
		}

		ExportService::update((int) $export['id'], [
			'status' => $status === 'queued' ? 'queued' : 'failed', 'stage' => $status === 'queued' ? 'queued' : ExportService::find((int) $export['project_id'], $export['uuid'])['stage'],
			'error_code' => substr($code, 0, 40), 'error_message' => mb_substr($message, 0, 500), 'checks' => wp_json_encode($checks, JSON_UNESCAPED_UNICODE),
			'finished_at' => $status === 'queued' ? null : gmdate('Y-m-d H:i:s'),
		]);
		Activity::log((int) $export['created_by'], 'export.failed', 'export', $export['uuid'], (int) $export['project_id'], ['code' => $code]);
	}

	private static function mkdir(string $dir): void
	{
		if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
			throw new ExportError('tmp_unavailable', 'Nie można utworzyć prywatnego katalogu tymczasowego eksportu.');
		}

		chmod($dir, 0700);
	}
}
