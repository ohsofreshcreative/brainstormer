<?php

namespace App\Brainstormer\Cases;

use App\Brainstormer\Auth\Roles;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Biblioteka realizacji agencji (wspólna dla wszystkich projektów) — „dowody wartości” pokazywane klientowi
 * na warsztacie koncepcyjnym. Dopasowanie do projektu: branża klienta (ustawiana na ekranie warsztatu) + obszar potrzeby.
 * Zrzut ekranu to załącznik WordPressa (materiał marketingowy agencji, nie dane klienta).
 */
final class CaseService
{
	public const NEEDS = [
		'image' => ['Wizerunek / wizytówka', 'Pokazuj, gdy klient chce profesjonalnie przedstawić firmę, uporządkować kilka obszarów działalności i zbudować wiarygodność przed kontaktem.'],
		'leads' => ['Pozyskiwanie zapytań', 'Pokazuj, gdy celem strony są wartościowe zapytania ofertowe i kontakt handlowy.'],
		'catalog' => ['Katalog B2B', 'Pokazuj, gdy firma ma szeroki asortyment i odbiorcy muszą szybko znaleźć produkt i zapytać o niego.'],
		'shop' => ['Sklep online', 'Pokazuj, gdy klient rozważa sprzedaż internetową.'],
		'other' => ['Inne', ''],
	];

	private const INDUSTRY_OPTION = 'bstorm_project_industry';

	public static function canManage(int $userId): bool
	{
		return user_can($userId, Roles::EDIT_PROJECT) || user_can($userId, Roles::MANAGE_PROJECTS);
	}

	public static function all(): array
	{
		global $wpdb;

		return array_map([self::class, 'hydrate'], $wpdb->get_results('SELECT * FROM ' . Tables::name('cases') . " WHERE status = 'active' ORDER BY title", ARRAY_A) ?: []);
	}

	public static function find(string $uuid): ?array
	{
		global $wpdb;

		$row = wp_is_uuid($uuid) ? $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('cases') . " WHERE uuid = %s AND status = 'active'", $uuid), ARRAY_A) : null;

		return $row ? self::hydrate($row) : null;
	}

	public static function industry(int $projectId): string
	{
		$map = get_option(self::INDUSTRY_OPTION, []);

		return is_array($map) ? (string) ($map[$projectId] ?? '') : '';
	}

	public static function setIndustry(int $projectId, string $industry): void
	{
		$map = get_option(self::INDUSTRY_OPTION, []);
		$map = is_array($map) ? $map : [];
		$map[$projectId] = mb_substr(trim(sanitize_text_field($industry)), 0, 190);
		update_option(self::INDUSTRY_OPTION, $map, false);
	}

	/**
	 * Realizacje pogrupowane wg obszaru potrzeby; w każdej grupie najpierw te z branży klienta.
	 * @return array{industry: string, groups: array<string, array{label: string, hint: string, cases: array}>}
	 */
	public static function forProject(array $project): array
	{
		$industry = self::industry((int) $project['id']);
		$groups = [];

		foreach (self::all() as $case) {
			$case['match'] = self::matches($industry, $case['industry']);
			$groups[$case['need']][] = $case;
		}

		$out = [];

		foreach (self::NEEDS as $key => [$label, $hint]) {
			if (! empty($groups[$key])) {
				usort($groups[$key], fn ($a, $b) => [$b['match'], $a['title']] <=> [$a['match'], $b['title']]);
				$out[$key] = ['label' => $label, 'hint' => $hint, 'cases' => $groups[$key]];
			}
		}

		return ['industry' => $industry, 'groups' => $out];
	}

	public static function save(int $userId, ?array $case, array $in, array $file = []): array
	{
		global $wpdb;

		if (! self::canManage($userId)) {
			throw new ValidationException('forbidden', 'Nie masz uprawnień do edycji realizacji.', null, 403);
		}

		$t = fn ($k, $max) => mb_substr(trim(sanitize_textarea_field((string) ($in[$k] ?? ''))), 0, $max);
		$data = [
			'title' => $t('title', 190),
			'industry' => $t('industry', 190),
			'need' => isset(self::NEEDS[$in['need'] ?? '']) ? (string) $in['need'] : 'other',
			'summary' => $t('summary', 1000),
			'metric_value' => $t('metric_value', 40),
			'metric_label' => $t('metric_label', 190),
			'company_gain' => $t('company_gain', 1500),
			'client_gain' => $t('client_gain', 1500),
			'show_on_screen' => $t('show_on_screen', 1000),
			'challenge' => $t('challenge', 1500),
			'scope' => $t('scope', 500),
			'year' => $t('year', 10),
			'argument' => $t('argument', 1500),
			'url' => esc_url_raw(trim((string) ($in['url'] ?? '')), ['http', 'https']),
			'updated_at' => current_time('mysql', true),
		];

		if ($data['title'] === '') {
			throw new ValidationException('title_required', 'Wpisz nazwę realizacji.', 'title');
		}

		if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
			$data['image_id'] = self::upload($file);
		} elseif (! empty($in['remove_image'])) {
			$data['image_id'] = null;
		}

		if ($case) {
			$wpdb->update(Tables::name('cases'), $data, ['id' => (int) $case['id']]);
			$uuid = $case['uuid'];
		} else {
			$uuid = wp_generate_uuid4();
			$wpdb->insert(Tables::name('cases'), $data + ['uuid' => $uuid, 'created_by' => $userId, 'created_at' => $data['updated_at']]);
		}

		Activity::log($userId, $case ? 'case.updated' : 'case.created', 'case', $uuid, null, []);
		$saved = self::find($uuid);

		// Zrzut strony robimy, gdy link jest nowy/zmieniony albo zlecono odświeżenie. Błąd zrzutu nie blokuje zapisu.
		if ($data['url'] !== '' && (! empty($in['refresh_snapshot']) || $data['url'] !== (string) ($saved['snapshot_url'] ?? '') || ! $saved['snapshot_id'])) {
			self::$snapshotError = self::snapshot($saved) ? null : (self::$snapshotError ?? 'Nie udało się zrobić zrzutu strony.');
			$saved = self::find($uuid);
		}

		return $saved;
	}

	public static function delete(int $userId, array $case): void
	{
		global $wpdb;

		if (! self::canManage($userId)) {
			throw new ValidationException('forbidden', 'Nie masz uprawnień do edycji realizacji.', null, 403);
		}

		$wpdb->update(Tables::name('cases'), ['status' => 'deleted', 'updated_at' => current_time('mysql', true)], ['id' => (int) $case['id']]);
		Activity::log($userId, 'case.deleted', 'case', $case['uuid'], null, []);
	}

	public static ?string $snapshotError = null;

	/** Zrzut 16:9 (1440×810) publicznej strony realizacji, z kliknięciem „Akceptuj” w banerze cookies. */
	public static function snapshot(array $case): bool
	{
		global $wpdb;

		try {
			$renderer = \App\Brainstormer\Export\Renderer::locate();
		} catch (\Throwable $e) {
			self::$snapshotError = 'Zrzut niedostępny: brak przeglądarki do renderowania na serwerze.';

			return false;
		}

		$dir = \App\Brainstormer\Export\ExportService::tmpRoot() . '/snapshot-' . wp_generate_uuid4();
		wp_mkdir_p($dir);
		chmod($dir, 0700);
		$renderer['script'] = get_theme_file_path('resources/pdf/snapshot.mjs');
		file_put_contents($dir . '/job.json', wp_json_encode(['chrome' => $renderer['chrome'], 'url' => $case['url'], 'width' => 1440, 'height' => 810, 'timeout_ms' => 25000]));

		try {
			\App\Brainstormer\Export\Renderer::run($renderer, $dir, 50, fn () => true);
			$result = json_decode((string) @file_get_contents($dir . '/result.json'), true) ?: [];

			if (($result['status'] ?? '') !== 'ok' || ! is_file($dir . '/output.jpg')) {
				self::$snapshotError = match (true) {
					($result['status'] ?? '') === 'blocked' => 'Zrzut możliwy tylko dla publicznych adresów.',
					str_starts_with((string) ($result['status'] ?? ''), 'http_') => 'Strona zwróciła błąd (' . substr($result['status'], 5) . ') — zrzut nie powstał.',
					($result['status'] ?? '') === 'timeout' => 'Strona ładowała się zbyt długo — zrzut nie powstał.',
					default => 'Nie udało się zrobić zrzutu strony.',
				};

				return false;
			}

			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$tmp = (string) wp_tempnam('snapshot.jpg');
			copy($dir . '/output.jpg', $tmp);
			$id = media_handle_sideload(['name' => 'realizacja-' . sanitize_title($case['title']) . '.jpg', 'tmp_name' => $tmp], 0);

			if (is_wp_error($id)) {
				@unlink($tmp);
				self::$snapshotError = 'Nie udało się zapisać zrzutu.';

				return false;
			}

			$old = (int) ($case['snapshot_id'] ?? 0);
			$wpdb->update(Tables::name('cases'), ['snapshot_id' => (int) $id, 'snapshot_url' => $case['url']], ['id' => (int) $case['id']]);

			if ($old) {
				wp_delete_attachment($old, true);
			}

			return true;
		} finally {
			foreach (['job.json', 'result.json', 'output.jpg', 'stdout.log', 'stderr.log'] as $f) {
				@unlink($dir . '/' . $f);
			}

			if (is_dir($dir . '/tmp')) {
				exec('/bin/rm -rf ' . escapeshellarg($dir . '/tmp'));
			}

			@rmdir($dir);
		}
	}

	private static function upload(array $file): int
	{
		$type = wp_check_filetype_and_ext((string) $file['tmp_name'], (string) ($file['name'] ?? ''), ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp']);

		if (! $type['type'] || ! @getimagesize((string) $file['tmp_name'])) {
			throw new ValidationException('type_not_allowed', 'Zrzut ekranu może być obrazem PNG, JPEG albo WebP.', 'image');
		}

		if ((int) ($file['size'] ?? 0) > 8 * 1024 * 1024) {
			throw new ValidationException('image_too_large', 'Zrzut ekranu może mieć najwyżej 8 MB.', 'image', 413);
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$_FILES['bstorm_case_image'] = $file;
		$id = media_handle_upload('bstorm_case_image', 0, [], ['test_form' => false, 'mimes' => ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp']]);

		if (is_wp_error($id)) {
			throw new ValidationException('upload_failed', 'Nie udało się zapisać obrazu: ' . $id->get_error_message(), 'image');
		}

		return (int) $id;
	}

	/** Branża pasuje, gdy jedna nazwa zawiera drugą albo mają wspólne słowo (min. 4 litery). */
	private static function matches(string $a, string $b): bool
	{
		$a = mb_strtolower(trim($a));
		$b = mb_strtolower(trim($b));

		if ($a === '' || $b === '') {
			return false;
		}

		if (str_contains($a, $b) || str_contains($b, $a)) {
			return true;
		}

		$words = fn ($s) => array_filter(preg_split('/[^\p{L}\p{N}]+/u', $s) ?: [], fn ($w) => mb_strlen($w) >= 4);

		return (bool) array_intersect(array_map(fn ($w) => mb_substr($w, 0, 5), $words($a)), array_map(fn ($w) => mb_substr($w, 0, 5), $words($b)));
	}

	private static function hydrate(array $row): array
	{
		$row['image'] = $row['image_id'] ? (wp_get_attachment_image_url((int) $row['image_id'], 'large') ?: '') : '';
		$row['snapshot'] = ! empty($row['snapshot_id']) ? (wp_get_attachment_image_url((int) $row['snapshot_id'], 'large') ?: '') : '';
		$row['own_image'] = $row['image'] !== '';
		$row['image'] = $row['image'] ?: $row['snapshot'];
		$row['need_label'] = self::NEEDS[$row['need']][0] ?? $row['need'];

		return $row;
	}
}
