<?php

namespace App\Brainstormer\Discovery;

use App\Brainstormer\Support\ValidationException;

/**
 * Domyślny wygląd podsumowań warsztatu dla wszystkich projektów (Ustawienia, tylko administrator):
 * tło okładki i stron (załączniki z biblioteki mediów) oraz kolory czcionek. Projekt może je nadpisać.
 */
final class SummaryDefaults
{
	private const OPTION = 'bstorm_summary_defaults';

	public const SLOTS = ['cover' => 'Okładka', 'background' => 'Strony z treścią'];

	/** @return array{cover: int, background: int, colors: array} */
	public static function get(): array
	{
		$value = get_option(self::OPTION, []);

		return (is_array($value) ? $value : []) + ['cover' => 0, 'background' => 0, 'colors' => []];
	}

	public static function save(array $in, array $files): void
	{
		$defaults = self::get();

		foreach (array_keys(self::SLOTS) as $slot) {
			if (! empty($in['remove'][$slot])) {
				$defaults[$slot] = 0;
			}

			$file = [];

			foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $key) {
				$file[$key] = $files[$key][$slot] ?? null;
			}

			if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
				$defaults[$slot] = self::upload($file);
			}

			foreach (['text', 'heading'] as $part) {
				$defaults['colors'][$slot][$part] = sanitize_hex_color((string) ($in['colors'][$slot][$part] ?? '')) ?: '';
			}
		}

		update_option(self::OPTION, $defaults, false);
	}

	/** URL do podglądu albo data: URI do PDF (dokument PDF nie pobiera nic z sieci). */
	public static function image(int $id, bool $inline): string
	{
		if ($id <= 0) {
			return '';
		}

		if (! $inline) {
			return (string) wp_get_attachment_url($id);
		}

		$path = get_attached_file($id);

		return $path && is_file($path) ? 'data:' . (get_post_mime_type($id) ?: 'image/jpeg') . ';base64,' . base64_encode((string) file_get_contents($path)) : '';
	}

	private static function upload(array $file): int
	{
		$mimes = ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
		$type = wp_check_filetype_and_ext((string) $file['tmp_name'], (string) $file['name'], $mimes);

		if (! $type['type'] || ! @getimagesize((string) $file['tmp_name'])) {
			throw new ValidationException('type_not_allowed', 'Tło może być obrazem PNG, JPEG albo WebP.', 'summary');
		}

		if ((int) $file['size'] > 12 * 1024 * 1024) {
			throw new ValidationException('image_too_large', 'Tło może mieć najwyżej 12 MB.', 'summary', 413);
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$_FILES['bstorm_summary_bg'] = $file;
		$id = media_handle_upload('bstorm_summary_bg', 0, [], ['test_form' => false, 'mimes' => $mimes]);

		if (is_wp_error($id)) {
			throw new ValidationException('upload_failed', 'Nie udało się zapisać obrazu: ' . $id->get_error_message(), 'summary');
		}

		return (int) $id;
	}
}
