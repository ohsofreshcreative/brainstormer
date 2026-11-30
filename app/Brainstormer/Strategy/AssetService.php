<?php

namespace App\Brainstormer\Strategy;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Sources\SourceStorage;
use App\Brainstormer\Sources\UploadValidator;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Prywatne assety plansz (etap 12): tła (upload PNG/JPEG/WebP albo kopia obrazu z materiałów) i obrazy bloków
 * przypięte przy zapisie. Pliki w prywatnym storage (poza webrootem, 0440), adresowane SHA-256 w obrębie projektu;
 * „usunięcie” z biblioteki tylko archiwizuje (rewizje i eksporty wciąż mogą wskazywać asset), plik nie znika.
 * Dostęp wyłącznie przez ID w obrębie projektu (brak URL/ścieżek od klienta).
 */
class AssetService
{
	public const MAX_BYTES = 10 * 1024 * 1024;

	public const MAX_SIDE = 8000;

	public const MIME = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'];

	public static function upload(int $userId, array $project, string $path, string $clientName, string $label = ''): array
	{
		self::authorize($userId, $project);
		$info = UploadValidator::validate($path, $clientName);

		if ($info['kind'] !== 'image' || ! isset(self::MIME[$info['extension']])) {
			throw new ValidationException('type_not_allowed', 'Tło może być obrazem PNG, JPEG albo WebP.', 'file', 422);
		}

		if ($info['size'] > self::MAX_BYTES || $info['width'] > self::MAX_SIDE || $info['height'] > self::MAX_SIDE) {
			throw new ValidationException('image_too_large', sprintf('Obraz tła może mieć najwyżej %d MB i %d px na bok.', self::MAX_BYTES >> 20, self::MAX_SIDE), 'file', 413);
		}

		$label = mb_substr(trim(wp_strip_all_tags($label !== '' ? $label : pathinfo($info['name'], PATHINFO_FILENAME))), 0, 190);

		return self::store($userId, $project, $path, self::MIME[$info['extension']], (int) $info['width'], (int) $info['height'], 'background', $label, null, is_uploaded_file($path));
	}

	/** Kopia obrazu z materiałów projektu do biblioteki teł (przypięcie: późniejsze usunięcie materiału jej nie psuje). */
	public static function fromSource(int $userId, array $project, string $versionUuid, string $kind = 'background'): array
	{
		self::authorize($userId, $project);
		$pid = (int) $project['id'];
		$existing = self::bySource($pid, $versionUuid);

		if ($existing) {
			if ($kind === 'background' && $existing['kind'] !== 'background') {
				self::update($pid, $existing['uuid'], ['kind' => 'background', 'archived_at' => null]);
			}

			return self::find($pid, $existing['uuid']);
		}

		$file = EditorService::imageFile($pid, $versionUuid) ?? throw new ValidationException('asset_missing', 'Obraz materiału nie istnieje albo został usunięty.', 'asset', 404);
		$size = @getimagesize($file['path']) ?: [0, 0];
		$label = (string) ($GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare(
			'SELECT s.title FROM ' . Tables::name('sources') . ' s JOIN ' . Tables::name('source_versions') . ' v ON v.source_id = s.id WHERE v.project_id = %d AND v.uuid = %s',
			$pid, $versionUuid
		)) ?? '');

		return self::store($userId, $project, $file['path'], $file['mime'], (int) $size[0], (int) $size[1], $kind, $label, $versionUuid, false);
	}

	/**
	 * Przypięcie obrazów bloków `image` przy zapisie dokumentu: każdy `asset_id` (UUID wersji materiału) dostaje
	 * kopię w assetach, więc rewizja i PDF nie zależą od dalszego życia materiału. Zwraca liczbę nowych przypięć.
	 */
	public static function pinBlocks(int $userId, array $project, array $content): int
	{
		$pinned = 0;

		foreach (self::imageRefs($content) as $versionUuid) {
			if (! self::bySource((int) $project['id'], $versionUuid) && EditorService::imageFile((int) $project['id'], $versionUuid)) {
				self::fromSource($userId, $project, $versionUuid, 'pinned');
				$pinned++;
			}
		}

		return $pinned;
	}

	/** @return string[] UUID wersji materiałów użytych w blokach image */
	public static function imageRefs(array $content): array
	{
		$out = [];

		foreach (array_merge([$content['cover']], ...array_map(fn ($s) => $s['pages'], $content['sections'] ?? [])) as $page) {
			foreach ($page['blocks'] ?? [] as $block) {
				if (($block['type'] ?? '') === 'image' && wp_is_uuid((string) ($block['asset_id'] ?? ''))) {
					$out[$block['asset_id']] = true;
				}
			}
		}

		return array_keys($out);
	}

	/** @return string[] UUID assetów teł użytych w treści (motyw dokumentu i plansze) */
	public static function backgroundRefs(array $content): array
	{
		$out = [];
		$bgs = array_values(array_intersect_key($content['theme'] ?? [], Theme::SLOTS));

		foreach (array_merge([$content['cover']], ...array_map(fn ($s) => $s['pages'], $content['sections'] ?? [])) as $page) {
			if (isset($page['background'])) {
				$bgs[] = $page['background'];
			}
		}

		foreach ($bgs as $bg) {
			if (($bg['kind'] ?? '') === 'image') {
				$out[$bg['image']['asset']] = true;
			}
		}

		return array_keys($out);
	}

	/** Biblioteka teł projektu (aktywne). */
	public static function library(int $projectId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT uuid, label, mime, bytes, width, height, luma, created_at FROM ' . Tables::name('assets') . " WHERE project_id = %d AND kind = 'background' AND archived_at IS NULL ORDER BY id DESC LIMIT 200",
			$projectId
		), ARRAY_A) ?: [];
	}

	/** UUID assetów, które wolno wybrać jako tło (aktywne) + już użyte w bieżącej treści (mogą być zarchiwizowane). */
	public static function allowed(int $projectId, array $alsoUsed = []): array
	{
		global $wpdb;

		$active = $wpdb->get_col($wpdb->prepare('SELECT uuid FROM ' . Tables::name('assets') . " WHERE project_id = %d AND kind = 'background' AND archived_at IS NULL", $projectId)) ?: [];
		$used = [];

		if ($alsoUsed !== []) {
			$in = implode(',', array_map(fn ($u) => $wpdb->prepare('%s', $u), array_filter($alsoUsed, 'wp_is_uuid')));
			$used = $in !== '' ? ($wpdb->get_col($wpdb->prepare('SELECT uuid FROM ' . Tables::name('assets') . " WHERE project_id = %d AND uuid IN ({$in})", $projectId)) ?: []) : [];
		}

		return array_values(array_unique(array_merge($active, $used)));
	}

	/** @return array<string, float[]> [uuid => [min, avg, max]] luminancji */
	public static function luma(int $projectId, array $uuids): array
	{
		global $wpdb;

		$uuids = array_values(array_filter($uuids, 'wp_is_uuid'));

		if ($uuids === []) {
			return [];
		}

		$in = implode(',', array_map(fn ($u) => $wpdb->prepare('%s', $u), $uuids));
		$rows = $wpdb->get_results($wpdb->prepare('SELECT uuid, luma FROM ' . Tables::name('assets') . " WHERE project_id = %d AND uuid IN ({$in})", $projectId), ARRAY_A) ?: [];
		$out = [];

		foreach ($rows as $row) {
			$parts = array_map('floatval', explode(',', $row['luma']));
			$out[$row['uuid']] = count($parts) === 3 ? $parts : [0.0, 0.5, 1.0];
		}

		return $out;
	}

	public static function find(int $projectId, string $uuid): ?array
	{
		global $wpdb;

		return wp_is_uuid($uuid) ? ($wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('assets') . ' WHERE project_id = %d AND uuid = %s', $projectId, $uuid), ARRAY_A) ?: null) : null;
	}

	public static function bySource(int $projectId, string $versionUuid): ?array
	{
		global $wpdb;

		return wp_is_uuid($versionUuid) ? ($wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('assets') . ' WHERE project_id = %d AND source_version_uuid = %s ORDER BY id LIMIT 1', $projectId, $versionUuid), ARRAY_A) ?: null) : null;
	}

	/**
	 * Plik assetu tego projektu z kontrolą sumy (opcjonalnie). @return array{path: string, mime: string, sha256: string}|null
	 */
	public static function file(int $projectId, string $uuid, bool $verify = false): ?array
	{
		$asset = self::find($projectId, $uuid);
		$path = $asset ? SourceStorage::path($asset['storage_key']) : null;

		if (! $path || ($verify && hash_file('sha256', $path) !== $asset['sha256'])) {
			return null;
		}

		return ['path' => $path, 'mime' => $asset['mime'], 'sha256' => $asset['sha256']];
	}

	/** Obraz bloku: przypięta kopia (pierwszeństwo) albo bieżący plik materiału. */
	public static function blockImage(int $projectId, string $versionUuid, bool $verify = false): ?array
	{
		$pinned = self::bySource($projectId, $versionUuid);

		if ($pinned) {
			return self::file($projectId, $pinned['uuid'], $verify);
		}

		$file = EditorService::imageFile($projectId, $versionUuid);

		return $file ? $file + ['sha256' => hash_file('sha256', $file['path'])] : null;
	}

	public static function archive(int $userId, array $project, string $uuid): void
	{
		self::authorize($userId, $project);
		$asset = self::find((int) $project['id'], $uuid) ?? throw new ValidationException('not_found', 'Obraz nie istnieje.', null, 404);
		self::update((int) $project['id'], $asset['uuid'], ['archived_at' => gmdate('Y-m-d H:i:s')]);
		Activity::log($userId, 'asset.archive', 'asset', $asset['uuid'], (int) $project['id'], []);
	}

	/** Luminancja względna obrazu (min/avg/max) z miniatury 24×24 — do oceny kontrastu tekstu na tle. */
	public static function measureLuma(string $path, string $mime): string
	{
		$image = match ($mime) {
			'image/png' => @imagecreatefrompng($path),
			'image/jpeg' => @imagecreatefromjpeg($path),
			'image/webp' => @imagecreatefromwebp($path),
			default => false,
		};

		if (! $image) {
			return '0,0.5,1';
		}

		$thumb = imagecreatetruecolor(24, 24);
		imagecopyresampled($thumb, $image, 0, 0, 0, 0, 24, 24, imagesx($image), imagesy($image));
		$values = [];

		for ($y = 0; $y < 24; $y++) {
			for ($x = 0; $x < 24; $x++) {
				$c = imagecolorat($thumb, $x, $y);
				$values[] = Theme::luminance(sprintf('#%02x%02x%02x', ($c >> 16) & 255, ($c >> 8) & 255, $c & 255));
			}
		}

		return sprintf('%.4f,%.4f,%.4f', min($values), array_sum($values) / count($values), max($values));
	}

	private static function store(int $userId, array $project, string $path, string $mime, int $width, int $height, string $kind, string $label, ?string $sourceVersion, bool $uploaded): array
	{
		global $wpdb;

		$pid = (int) $project['id'];
		$sha = hash_file('sha256', $path);
		$existing = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('assets') . ' WHERE project_id = %d AND sha256 = %s', $pid, $sha), ARRAY_A);

		if ($existing) {
			$changes = ['archived_at' => null];

			if ($kind === 'background') {
				$changes['kind'] = 'background';
			}

			if ($sourceVersion && ! $existing['source_version_uuid']) {
				$changes['source_version_uuid'] = $sourceVersion;
			}

			self::update($pid, $existing['uuid'], $changes);

			return self::find($pid, $existing['uuid']);
		}

		$uuid = wp_generate_uuid4();
		$key = SourceStorage::key($project['uuid'], $uuid);
		SourceStorage::put($key, $path, $uploaded);
		$wpdb->insert(Tables::name('assets'), [
			'uuid' => $uuid, 'project_id' => $pid, 'kind' => $kind, 'label' => $label, 'mime' => $mime,
			'bytes' => (int) filesize(SourceStorage::path($key)), 'width' => $width, 'height' => $height,
			'luma' => self::measureLuma(SourceStorage::path($key), $mime), 'sha256' => $sha, 'storage_key' => $key,
			'source_version_uuid' => $sourceVersion, 'created_by' => $userId, 'created_at' => gmdate('Y-m-d H:i:s'),
		]);
		Activity::log($userId, 'asset.create', 'asset', $uuid, $pid, ['kind' => $kind, 'bytes' => (int) filesize($path)]);

		return self::find($pid, $uuid);
	}

	private static function update(int $projectId, string $uuid, array $changes): void
	{
		global $wpdb;

		$wpdb->update(Tables::name('assets'), $changes, ['project_id' => $projectId, 'uuid' => $uuid]);
	}

	private static function authorize(int $userId, array $project): void
	{
		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Nie masz uprawnień do zmiany assetów tego projektu.', null, 403);
		}
	}
}
