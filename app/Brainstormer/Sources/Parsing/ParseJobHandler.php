<?php

namespace App\Brainstormer\Sources\Parsing;

use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Sources\Limits;
use App\Brainstormer\Sources\SourceRepository;
use App\Brainstormer\Sources\SourceStorage;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;

/**
 * Wykonanie joba parse_source dla jednej wersji materiału.
 * Job dotyczy wyłącznie wersji ze swojego projektu; zapis fragmentów zastępuje poprzednie w transakcji
 * (ponowienie nie tworzy duplikatów — dodatkowo UNIQUE(version, page, fragment)). Oryginał tylko czytany.
 */
class ParseJobHandler
{
	/** Fabryka ekstraktora PDF (podmieniana w testach). */
	public static $extractorFactory = null;

	public static function handle(array $job, ?float $deadline = null): void
	{
		$payload = json_decode((string) $job['payload'], true) ?: [];
		$version = SourceRepository::versionById((int) ($payload['version_id'] ?? 0));

		if (! $version || (int) $version['project_id'] !== (int) $job['project_id']) {
			JobQueue::fail((int) $job['id'], 'invalid_target', 'Wersja materiału nie istnieje lub należy do innego projektu.', false);

			return;
		}

		if ($version['purged_at'] !== null) {
			JobQueue::fail((int) $job['id'], 'source_deleted', 'Materiał został usunięty.', false);

			return;
		}

		self::setStatus($version, 'parsing');

		try {
			$path = SourceStorage::path($version['storage_key']);

			if ($path === null || hash_file('sha256', $path) !== $version['sha256']) {
				throw new ParseFailure('integrity');
			}

			self::testDelay();

			$result = match ($version['extension']) {
				'txt', 'md' => TextParser::parse($path),
				'png', 'jpg', 'jpeg', 'webp' => ImageParser::parse($path),
				'pdf' => (new PdfParser(self::extractor(), $deadline))->parse($path),
				default => throw new ParseFailure('corrupt'),
			};

			self::store($version, $result);
			JobQueue::succeed((int) $job['id'], 'source_version:' . $version['uuid']);
		} catch (ParseFailure $e) {
			$result = new ParseResult();
			$result->reason($e->reason);
			self::store($version, $result, $e->reason === 'pdf_parser_unavailable' ? 'failed' : 'unreadable');
			JobQueue::fail((int) $job['id'], $e->reason, ParseResult::reasonLabel($e->reason), false);
		} catch (\Throwable $e) {
			$status = JobQueue::fail((int) $job['id'], 'exception', 'Błąd parsera: ' . get_class($e), true);
			self::afterFailure($version, $status, 'crashed');
		}
	}

	/** Po błędzie procesu (timeout/crash/osierocenie): status wersji zgodny ze statusem joba. */
	public static function afterFailure(array $version, string $jobStatus, string $reason): void
	{
		$detail = json_decode((string) ($version['parse_detail'] ?? ''), true) ?: [];
		$detail['last_error'] = $reason;
		$detail['reasons'] = [$reason];

		global $wpdb;

		$wpdb->update(Tables::name('source_versions'), [
			'parse_status' => $jobStatus === 'failed' ? 'failed' : 'pending',
			'parse_detail' => wp_json_encode($detail),
		], ['id' => (int) $version['id']]);
	}

	public static function versionForJob(array $job): ?array
	{
		$payload = json_decode((string) $job['payload'], true) ?: [];

		return SourceRepository::versionById((int) ($payload['version_id'] ?? 0));
	}

	private static function extractor(): PdfTextExtractor
	{
		if (is_callable(self::$extractorFactory)) {
			return (self::$extractorFactory)();
		}

		return new SmalotPdfExtractor();
	}

	private static function store(array $version, ParseResult $result, ?string $forcedStatus = null): void
	{
		global $wpdb;

		$status = $forcedStatus ?? $result->status();
		$detail = $result->detail + ['reasons' => $result->reasons, 'fragments' => count($result->chunks), 'ocr' => 'unavailable'];

		$wpdb->query('START TRANSACTION');
		$wpdb->delete(Tables::name('source_chunks'), ['source_version_id' => (int) $version['id']]);

		foreach ($result->chunks as $chunk) {
			$ok = $wpdb->insert(Tables::name('source_chunks'), [
				'project_id' => (int) $version['project_id'],
				'source_version_id' => (int) $version['id'],
				'page' => $chunk['page'],
				'fragment_index' => $chunk['fragment_index'],
				'locator' => wp_json_encode($chunk['locator']),
				'text' => $chunk['text'],
				'char_count' => mb_strlen($chunk['text']),
			]);

			if (! $ok) {
				$wpdb->query('ROLLBACK');
				throw new \RuntimeException('Zapis fragmentów nie powiódł się.');
			}
		}

		$wpdb->update(Tables::name('source_versions'), [
			'parse_status' => $status,
			'parse_detail' => wp_json_encode($detail),
			'page_count' => $result->pageCount,
			'parsed_at' => current_time('mysql', true),
		], ['id' => (int) $version['id']]);

		$wpdb->query('COMMIT');

		Activity::log(0, 'source.parsed', 'source_version', $version['uuid'], (int) $version['project_id'], ['status' => $status, 'fragments' => count($result->chunks)]);
	}

	private static function setStatus(array $version, string $status): void
	{
		global $wpdb;

		$wpdb->update(Tables::name('source_versions'), ['parse_status' => $status], ['id' => (int) $version['id']]);
	}

	/**
	 * Symulacja wolnego parsera do testu timeoutu — działa wyłącznie w środowisku local/development
	 * i tylko przy jawnie ustawionej zmiennej środowiskowej procesu workera.
	 */
	private static function testDelay(): void
	{
		$seconds = (int) getenv('BSTORM_TEST_PARSER_SLEEP');

		if ($seconds > 0 && in_array(wp_get_environment_type(), ['local', 'development'], true)) {
			sleep(min($seconds, Limits::PARSER_TIMEOUT * 2));
		}
	}
}
