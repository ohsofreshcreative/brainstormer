<?php

namespace App\Brainstormer\Export;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Strategy\AssetService;
use App\Brainstormer\Strategy\DocumentSchema;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Strategy\ProjectThemeService;
use App\Brainstormer\Strategy\SlideRenderer;
use App\Brainstormer\Strategy\Theme;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Config;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Eksport PDF wskazanej zapisanej rewizji (etap 12). Przy zleceniu powstaje NIEMUTOWALNY snapshot eksportu:
 * treść rewizji + rozstrzygnięty motyw (szablon/projekt/dokument) + luminancje + lista assetów z SHA-256 —
 * edycja dokumentu lub zmiana szablonu w trakcie eksportu nie zmienia wyniku. Job `pdf_export` ma trwałe statusy
 * (queued/running/succeeded/failed/cancelled) i etap z bazy (preparing → rendering → verifying); bez procentów.
 * Pobranie tylko dla członków projektu, z prywatnego storage, po kontroli sumy; pliki wygasają po retencji.
 */
class ExportService
{
	public const JOB_TYPE = 'pdf_export';

	public const MAX_PAGES = 300;

	public const STAGES = [
		'queued' => ['W kolejce', 0], 'preparing' => ['Przygotowanie snapshotu, fontów i obrazów', 1], 'rendering' => ['Renderowanie plansz', 2],
		'verifying' => ['Kontrola PDF (strony, format, fonty)', 3], 'done' => ['Gotowe', 4],
	];

	public const STATUS = ['queued' => 'W kolejce', 'running' => 'W trakcie', 'succeeded' => 'Gotowy', 'failed' => 'Błąd', 'cancelled' => 'Anulowany', 'expired' => 'Wygasł (usunięty po okresie retencji)'];

	public static function retentionDays(): int
	{
		return defined('BSTORM_EXPORT_RETENTION_DAYS') ? max(1, (int) BSTORM_EXPORT_RETENTION_DAYS) : 14;
	}

	public static function request(int $userId, array $project, array $doc, int $revisionNo, string $token): array
	{
		global $wpdb;

		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Masz dostęp tylko do odczytu — eksport może zlecić osoba z uprawnieniem edycji.', null, 403);
		}

		$pid = (int) $project['id'];
		$token = wp_is_uuid($token) ? $token : throw new ValidationException('token_invalid', 'Formularz wygasł — odśwież stronę.', null, 422);
		$requestKey = hash('sha256', $doc['uuid'] . '|' . $token);
		$existing = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('exports') . ' WHERE project_id = %d AND request_key = %s', $pid, $requestKey), ARRAY_A);

		if ($existing) {
			return $existing;
		}

		$revision = DocumentService::revision($pid, (int) $doc['id'], $revisionNo) ?? throw new ValidationException('not_found', 'Rewizja nie istnieje.', 'revision', 404);

		if (! $revision['intact'] || ! is_array($revision['content_data'])) {
			throw new ValidationException('revision_corrupt', 'Suma kontrolna rewizji jest niezgodna — eksport niemożliwy.', 'revision', 422);
		}

		$content = $revision['content_data'];
		$warnings = DocumentSchema::warnings($content);

		if ($warnings !== []) {
			throw new ValidationException('incomplete_blocks', sprintf('Rewizja r%d ma %d niekompletnych bloków — uzupełnij je w edytorze przed eksportem (PDF nie pokazuje pustych pól).', $revisionNo, count($warnings)), 'revision', 422);
		}

		$sequence = SlideRenderer::sequence($content);

		if (count($sequence) > self::MAX_PAGES) {
			throw new ValidationException('too_many_pages', sprintf('Dokument ma %d widocznych plansz; limit eksportu to %d.', count($sequence), self::MAX_PAGES), 'revision', 422);
		}

		AssetService::pinBlocks($userId, $project, $content);
		$projectTheme = ProjectThemeService::get($pid, $doc['type']);
		$theme = Theme::resolve($doc['type'], $projectTheme['settings'], $content['theme'] ?? []);
		$assets = [];

		foreach (self::backgrounds($theme, $content) as $uuid) {
			$a = AssetService::find($pid, $uuid);
			$assets['bg:' . $uuid] = ['uuid' => $uuid, 'sha256' => $a['sha256'] ?? null];
		}

		foreach (AssetService::imageRefs($content) as $versionUuid) {
			$pinned = AssetService::bySource($pid, $versionUuid);
			$assets['img:' . $versionUuid] = ['uuid' => $pinned['uuid'] ?? null, 'sha256' => $pinned['sha256'] ?? null];
		}

		$snapshot = [
			'type' => $doc['type'], 'document' => $doc['uuid'], 'revision_no' => $revisionNo, 'revision_hash' => $revision['content_hash'],
			'project_theme_lock' => $projectTheme['lock'], 'content' => $content, 'theme' => $theme,
			'luma' => AssetService::luma($pid, array_values(array_filter(array_column($assets, 'uuid')))),
			'assets' => $assets, 'titles' => array_map(fn ($i) => $i['page']['title'] !== '' ? $i['page']['title'] : ($i['section']['title'] ?? $content['title']), $sequence),
		];
		$json = wp_json_encode($snapshot, JSON_UNESCAPED_UNICODE);
		$uuid = wp_generate_uuid4();
		$now = gmdate('Y-m-d H:i:s');
		$wpdb->query($wpdb->prepare(
			'INSERT IGNORE INTO ' . Tables::name('exports') . " (uuid, project_id, document_id, revision_id, revision_no, status, stage, job_key, request_key, snapshot, snapshot_hash, created_by, created_at, updated_at)
			VALUES (%s, %d, %d, %d, %d, 'queued', 'queued', %s, %s, %s, %s, %d, %s, %s)",
			$uuid, $pid, (int) $doc['id'], (int) $revision['id'], $revisionNo, 'export:' . $uuid, $requestKey, $json, hash('sha256', $json), $userId, $now, $now
		));
		$row = self::find($pid, $uuid) ?? $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('exports') . ' WHERE project_id = %d AND request_key = %s', $pid, $requestKey), ARRAY_A);

		if ($row['uuid'] === $uuid) {
			JobQueue::enqueue($pid, self::JOB_TYPE, 'export:' . $uuid, ['export' => $uuid], $userId, 2);
			Activity::log($userId, 'export.request', 'export', $uuid, $pid, ['document' => $doc['uuid'], 'revision' => $revisionNo, 'pages' => count($sequence)]);
		}

		return $row;
	}

	/** @return string[] UUID assetów teł użytych przez widoczne plansze */
	public static function backgrounds(array $theme, array $content): array
	{
		$out = [];

		foreach (SlideRenderer::sequence($content) as $item) {
			[$bg] = Theme::pageBackground($theme, $item['page']);

			if ($bg['kind'] === 'image') {
				$out[$bg['image']['asset']] = true;
			}
		}

		return array_keys($out);
	}

	public static function find(int $projectId, string $uuid): ?array
	{
		global $wpdb;

		return wp_is_uuid($uuid) ? ($wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('exports') . ' WHERE project_id = %d AND uuid = %s', $projectId, $uuid), ARRAY_A) ?: null) : null;
	}

	public static function forDocument(int $projectId, int $documentId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT id, uuid, revision_no, status, stage, pages, bytes, sha256, renderer, checks, error_code, error_message, created_by, created_at, finished_at, expires_at FROM ' . Tables::name('exports') . ' WHERE project_id = %d AND document_id = %d ORDER BY id DESC LIMIT 30',
			$projectId, $documentId
		), ARRAY_A) ?: [];
	}

	/** Stan do UI/JSON — wyłącznie z bazy (job + eksport). */
	public static function state(array $export): array
	{
		$job = JobQueue::findByKey((int) $export['project_id'], 'export:' . $export['uuid']);
		$stage = self::STAGES[$export['stage']] ?? self::STAGES['queued'];
		$checks = json_decode((string) ($export['checks'] ?? ''), true) ?: [];

		return [
			'uuid' => $export['uuid'], 'status' => $export['status'], 'status_label' => self::STATUS[$export['status']] ?? $export['status'],
			'stage' => $export['stage'], 'stage_label' => $stage[0], 'step' => $stage[1], 'steps' => 4,
			'attempts' => (int) ($job['attempts'] ?? 0), 'max_attempts' => (int) ($job['max_attempts'] ?? 0), 'job_status' => $job['status'] ?? null,
			'revision' => (int) $export['revision_no'], 'pages' => $export['pages'] !== null ? (int) $export['pages'] : null,
			'bytes' => $export['bytes'] !== null ? (int) $export['bytes'] : null, 'sha256' => $export['sha256'], 'renderer' => $export['renderer'],
			'error' => $export['error_code'] ? ['code' => $export['error_code'], 'message' => $export['error_message']] : null,
			'checks' => $checks, 'expires_at' => $export['expires_at'],
		];
	}

	public static function cancel(int $userId, array $project, array $export): void
	{
		self::authorize($userId, $project);

		if (! in_array($export['status'], ['queued', 'running'], true)) {
			throw new ValidationException('export_finished', 'Ten eksport już się zakończył.', null, 409);
		}

		JobQueue::cancelForKey((int) $project['id'], 'export:' . $export['uuid']);
		self::update((int) $export['id'], ['status' => 'cancelled', 'error_code' => 'cancelled', 'error_message' => 'Anulowano na prośbę użytkownika.', 'finished_at' => gmdate('Y-m-d H:i:s')]);
		Activity::log($userId, 'export.cancel', 'export', $export['uuid'], (int) $project['id'], []);
	}

	public static function retry(int $userId, array $project, array $export): void
	{
		self::authorize($userId, $project);

		if (! in_array($export['status'], ['failed', 'cancelled'], true)) {
			throw new ValidationException('export_active', 'Ponowić można tylko eksport zakończony błędem albo anulowany.', null, 409);
		}

		self::update((int) $export['id'], ['status' => 'queued', 'stage' => 'queued', 'error_code' => null, 'error_message' => null, 'checks' => null, 'finished_at' => null]);
		JobQueue::retry((int) $project['id'], 'export:' . $export['uuid']);
		Activity::log($userId, 'export.retry', 'export', $export['uuid'], (int) $project['id'], []);
	}

	/** Plik PDF gotowego, niewygasłego eksportu po kontroli SHA-256 (albo null). */
	public static function file(array $export): ?string
	{
		if ($export['status'] !== 'succeeded' || ! $export['storage_key'] || ($export['expires_at'] && $export['expires_at'] < gmdate('Y-m-d H:i:s'))) {
			return null;
		}

		$path = self::path($export['storage_key']);

		return $path && hash_file('sha256', $path) === $export['sha256'] ? $path : null;
	}

	public static function storageKey(array $project, string $exportUuid): string
	{
		return 'exports/' . $project['uuid'] . '/' . $exportUuid . '.pdf';
	}

	public static function path(string $key): ?string
	{
		if (! preg_match('#^exports/[0-9a-f-]{36}/[0-9a-f-]{36}\.pdf$#', $key)) {
			return null;
		}

		$root = \App\Brainstormer\Sources\SourceStorage::root();
		$real = realpath($root . '/' . $key);

		return $real !== false && str_starts_with($real, $root . '/') && is_file($real) ? $real : null;
	}

	public static function tmpRoot(): string
	{
		$dir = Config::privateDir() . '/tmp';

		if (! is_dir($dir)) {
			wp_mkdir_p($dir);
			chmod($dir, 0700);
		}

		return $dir;
	}

	/**
	 * Retencja: PDF starsze niż okres retencji → plik usunięty, status `expired`; katalogi tymczasowe renderera
	 * starsze niż godzina (po przerwanym procesie) → usunięte. @return array{expired: int, tmp: int}
	 */
	public static function cleanup(): array
	{
		global $wpdb;

		$table = Tables::name('exports');
		self::syncOrphans();
		$rows = $wpdb->get_results($wpdb->prepare("SELECT id, storage_key FROM {$table} WHERE status = 'succeeded' AND expires_at IS NOT NULL AND expires_at < %s LIMIT 200", gmdate('Y-m-d H:i:s')), ARRAY_A) ?: [];

		foreach ($rows as $row) {
			$path = $row['storage_key'] ? self::path($row['storage_key']) : null;

			if ($path) {
				@chmod($path, 0600);
				@unlink($path);
			}

			self::update((int) $row['id'], ['status' => 'expired', 'storage_key' => null]);
		}

		$tmp = 0;

		foreach (glob(self::tmpRoot() . '/export-*', GLOB_ONLYDIR) ?: [] as $dir) {
			if (filemtime($dir) < time() - 3600) {
				self::removeDir($dir);
				$tmp++;
			}
		}

		return ['expired' => count($rows), 'tmp' => $tmp];
	}

	/**
	 * Eksport „w toku”, którego job zakończył się poza handlerem (np. JobQueue::recoverOrphans po wyczerpaniu prób,
	 * anulowanie z innej ścieżki) → stan eksportu zgodny z jobem; nigdy wiecznie „w trakcie”. @return int liczba poprawionych
	 */
	public static function syncOrphans(): int
	{
		global $wpdb;

		$rows = $wpdb->get_results(
			'SELECT e.id, j.status AS job_status, j.error_code, j.error_message FROM ' . Tables::name('exports') . ' e JOIN ' . Tables::name('jobs') . " j ON j.project_id = e.project_id AND j.idempotency_key = e.job_key
			WHERE e.status IN ('queued', 'running') AND j.status IN ('failed', 'cancelled') LIMIT 200",
			ARRAY_A
		) ?: [];

		foreach ($rows as $row) {
			self::update((int) $row['id'], [
				'status' => $row['job_status'], 'error_code' => $row['error_code'] ?: $row['job_status'],
				'error_message' => $row['job_status'] === 'failed' ? 'Proces eksportu został przerwany (' . ($row['error_code'] ?: 'błąd') . ') — PDF nie powstał. Możesz ponowić eksport.' : 'Anulowano.',
				'finished_at' => gmdate('Y-m-d H:i:s'),
			]);
		}

		return count($rows);
	}

	public static function removeDir(string $dir): void
	{
		if (! is_dir($dir) || ! str_starts_with(realpath($dir) ?: '', realpath(self::tmpRoot()) . '/export-')) {
			return;
		}

		$items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($items as $item) {
			$item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}

		@rmdir($dir);
	}

	public static function update(int $id, array $changes): void
	{
		global $wpdb;

		$wpdb->update(Tables::name('exports'), $changes + ['updated_at' => gmdate('Y-m-d H:i:s')], ['id' => $id]);
	}

	private static function authorize(int $userId, array $project): void
	{
		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Masz dostęp tylko do odczytu.', null, 403);
		}
	}
}
