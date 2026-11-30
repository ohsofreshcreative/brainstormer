<?php

namespace App\Brainstormer\Sources;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Zapisy materiałów: upload, nowa wersja, ponowienie parsowania, usunięcie.
 * Każda metoda sama sprawdza uprawnienia. Parsowanie zawsze w jobie; materiały nie trafiają do AI
 * automatycznie (ai_allowed = 0 do jawnej decyzji w kolejnych etapach).
 */
class SourceService
{
	public const JOB_TYPE = 'parse_source';

	/**
	 * @param array{tmp_name?: string, name?: string, error?: int} $file
	 */
	public static function upload(int $userId, array $project, array $file, string $title = '', bool $uploaded = true): array
	{
		global $wpdb;

		self::authorize($userId, $project);
		$projectId = (int) $project['id'];
		$meta = self::validateFile($file);

		if (SourceRepository::activeCount($projectId) >= Limits::MAX_SOURCES_PER_PROJECT) {
			throw new ValidationException('too_many_sources', sprintf('Projekt ma już %d materiałów (limit).', Limits::MAX_SOURCES_PER_PROJECT), 'file');
		}

		self::checkQuota($projectId, $meta['size']);

		$title = trim(sanitize_text_field($title));
		$title = $title !== '' ? mb_substr($title, 0, 190) : mb_substr(pathinfo($meta['name'], PATHINFO_FILENAME), 0, 190);
		$now = current_time('mysql', true);
		$sourceUuid = wp_generate_uuid4();

		$wpdb->query('START TRANSACTION');

		$wpdb->insert(Tables::name('sources'), [
			'uuid' => $sourceUuid,
			'project_id' => $projectId,
			'title' => $title,
			'kind' => $meta['kind'],
			'status' => 'active',
			'ai_allowed' => 0,
			'created_by' => $userId,
			'created_at' => $now,
			'updated_at' => $now,
		]);
		$sourceId = (int) $wpdb->insert_id;

		try {
			$version = self::storeVersion($userId, $project, $sourceId, 1, $file, $meta, $uploaded);
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		$wpdb->query('COMMIT');

		self::afterVersion($userId, $project, $sourceUuid, $version);

		return SourceRepository::find($projectId, $sourceUuid);
	}

	public static function addVersion(int $userId, array $project, array $source, array $file, bool $uploaded = true): array
	{
		global $wpdb;

		self::authorize($userId, $project);
		$projectId = (int) $project['id'];
		$meta = self::validateFile($file);

		if ($meta['kind'] !== $source['kind']) {
			throw new ValidationException('kind_mismatch', 'Nowa wersja musi być tego samego rodzaju co materiał (' . $source['kind'] . ').', 'file');
		}

		self::checkQuota($projectId, $meta['size']);

		$wpdb->query('START TRANSACTION');

		// Blokada wiersza materiału: równoległe uploady dostają kolejne numery wersji, bez kolizji.
		$locked = $wpdb->get_var($wpdb->prepare(
			'SELECT id FROM ' . Tables::name('sources') . " WHERE id = %d AND project_id = %d AND status = 'active' FOR UPDATE",
			(int) $source['id'],
			$projectId
		));

		if (! $locked) {
			$wpdb->query('ROLLBACK');
			throw new ValidationException('not_found', 'Materiał nie istnieje.', null, 404);
		}

		$next = (int) $wpdb->get_var($wpdb->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM ' . Tables::name('source_versions') . ' WHERE source_id = %d', (int) $source['id']));

		if ($next > Limits::MAX_VERSIONS_PER_SOURCE) {
			$wpdb->query('ROLLBACK');
			throw new ValidationException('too_many_versions', sprintf('Materiał ma już %d wersji (limit).', Limits::MAX_VERSIONS_PER_SOURCE), 'file');
		}

		try {
			$version = self::storeVersion($userId, $project, (int) $source['id'], $next, $file, $meta, $uploaded);
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		$wpdb->query('COMMIT');

		self::afterVersion($userId, $project, $source['uuid'], $version);

		return $version;
	}

	/** Ponowne parsowanie wersji: ten sam job (idempotency key), fragmenty zastępowane w transakcji. */
	public static function retryParse(int $userId, array $project, array $version): array
	{
		global $wpdb;

		self::authorize($userId, $project);

		$key = self::jobKey($version);
		$job = JobQueue::findByKey((int) $project['id'], $key);

		if ($job && in_array($job['status'], ['queued', 'running'], true)) {
			return $job;
		}

		$job = $job ? JobQueue::retry((int) $project['id'], $key) : self::enqueue($userId, $project, $version);

		$wpdb->update(Tables::name('source_versions'), ['parse_status' => 'pending'], ['id' => (int) $version['id']]);
		Activity::log($userId, 'source.reparse', 'source_version', $version['uuid'], (int) $project['id']);

		return $job;
	}

	/**
	 * Usunięcie materiału (wymaga potwierdzenia w UI). Zablokowane, gdy źródło jest używane
	 * (source_references) — nie osieracamy wiedzy ani raportów. Pliki wszystkich wersji są kasowane.
	 */
	public static function delete(int $userId, array $project, array $source): void
	{
		global $wpdb;

		self::authorize($userId, $project);
		$projectId = (int) $project['id'];
		$sourceId = (int) $source['id'];

		$references = SourceRepository::referenceCount($projectId, $sourceId);

		if ($references > 0) {
			throw new ValidationException('source_in_use', sprintf('Materiał jest używany (%d powiązań w wiedzy lub raportach) i nie może zostać usunięty.', $references), null, 409);
		}

		$versions = SourceRepository::versions($projectId, $sourceId);
		$now = current_time('mysql', true);

		$wpdb->query('START TRANSACTION');
		$wpdb->update(Tables::name('sources'), ['status' => 'deleted', 'deleted_at' => $now, 'deleted_by' => $userId, 'updated_at' => $now], ['id' => $sourceId, 'project_id' => $projectId]);

		foreach ($versions as $version) {
			$wpdb->delete(Tables::name('source_chunks'), ['source_version_id' => (int) $version['id']]);
			$wpdb->update(Tables::name('source_versions'), ['purged_at' => $now], ['id' => (int) $version['id']]);
			JobQueue::cancelForKey($projectId, self::jobKey($version));
		}

		$wpdb->query('COMMIT');

		foreach ($versions as $version) {
			SourceStorage::delete($version['storage_key']);
		}

		ProjectService::touch($projectId, $userId);
		Activity::log($userId, 'source.delete', 'source', $source['uuid'], $projectId, ['versions' => count($versions)]);
	}

	/**
	 * Jawna decyzja operatora: czy fragmenty materiału mogą trafić do kontekstu AI (domyślnie nie).
	 * Wycofanie zgody działa od następnego zlecenia; przebiegi już zlecone mają kontekst przypięty w chwili zlecenia.
	 */
	public static function setAiAllowed(int $userId, array $project, array $source, bool $allowed): void
	{
		global $wpdb;

		self::authorize($userId, $project);
		$wpdb->update(Tables::name('sources'), ['ai_allowed' => $allowed ? 1 : 0, 'updated_at' => current_time('mysql', true)], ['id' => (int) $source['id'], 'project_id' => (int) $project['id']]);
		Activity::log($userId, $allowed ? 'source.ai_allow' : 'source.ai_deny', 'source', $source['uuid'], (int) $project['id']);
	}

	public static function jobKey(array $version): string
	{
		return 'parse:' . $version['uuid'];
	}

	private static function authorize(int $userId, array $project): void
	{
		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Nie masz uprawnień do zmiany materiałów tego projektu.', null, 403);
		}

		if (($project['status'] ?? 'active') !== 'active') {
			throw new ValidationException('project_archived', 'Projekt jest zarchiwizowany — materiały są tylko do odczytu.', null, 409);
		}
	}

	private static function validateFile(array $file): array
	{
		$error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

		if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
			throw new ValidationException('file_too_large', 'Plik jest za duży (limit ' . Limits::human(Limits::MAX_FILE_BYTES) . ').', 'file', 413);
		}

		if ($error !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
			throw new ValidationException('upload_missing', 'Wybierz plik do przesłania.', 'file');
		}

		return UploadValidator::validate((string) $file['tmp_name'], (string) ($file['name'] ?? ''));
	}

	private static function checkQuota(int $projectId, int $size): void
	{
		if (SourceRepository::projectBytes($projectId) + $size > Limits::MAX_PROJECT_BYTES) {
			throw new ValidationException('project_quota', 'Przekroczono limit materiałów projektu (' . Limits::human(Limits::MAX_PROJECT_BYTES) . ').', 'file', 413);
		}
	}

	private static function storeVersion(int $userId, array $project, int $sourceId, int $versionNo, array $file, array $meta, bool $uploaded): array
	{
		global $wpdb;

		$versionUuid = wp_generate_uuid4();
		$key = SourceStorage::key($project['uuid'], $versionUuid);
		$sha256 = hash_file('sha256', (string) $file['tmp_name']);

		SourceStorage::put($key, (string) $file['tmp_name'], $uploaded);

		$ok = $wpdb->insert(Tables::name('source_versions'), [
			'uuid' => $versionUuid,
			'project_id' => (int) $project['id'],
			'source_id' => $sourceId,
			'version_no' => $versionNo,
			'original_name' => $meta['name'],
			'extension' => $meta['extension'],
			'mime' => $meta['mime'],
			'size_bytes' => $meta['size'],
			'sha256' => $sha256,
			'storage_key' => $key,
			'parse_status' => 'pending',
			'width' => $meta['width'],
			'height' => $meta['height'],
			'created_by' => $userId,
			'created_at' => current_time('mysql', true),
		]);

		if (! $ok) {
			SourceStorage::delete($key);
			throw new \RuntimeException('Nie udało się zapisać wersji materiału.');
		}

		$versionId = (int) $wpdb->insert_id;
		$wpdb->update(Tables::name('sources'), ['current_version_id' => $versionId, 'updated_at' => current_time('mysql', true)], ['id' => $sourceId]);

		return SourceRepository::versionById($versionId);
	}

	private static function afterVersion(int $userId, array $project, string $sourceUuid, array $version): void
	{
		self::enqueue($userId, $project, $version);
		ProjectService::touch((int) $project['id'], $userId);
		Activity::log($userId, 'source.upload', 'source_version', $version['uuid'], (int) $project['id'], [
			'source' => $sourceUuid,
			'version' => (int) $version['version_no'],
			'size' => (int) $version['size_bytes'],
		]);
	}

	private static function enqueue(int $userId, array $project, array $version): array
	{
		return JobQueue::enqueue((int) $project['id'], self::JOB_TYPE, self::jobKey($version), ['version_id' => (int) $version['id']], $userId);
	}
}
