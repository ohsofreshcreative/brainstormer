<?php

namespace App\Brainstormer\Sources;

use App\Brainstormer\Support\ValidationException;

/**
 * Walidacja pliku przed zapisem: allowlista rozszerzeń, MIME z treści (finfo), sygnatura,
 * rozmiar, wymiary obrazu z nagłówka (bez dekodowania bitmapy), tekst jako czysty UTF-8 bez markupu.
 * Nazwa od klienta służy tylko do wyświetlania — nigdy do ścieżki.
 */
class UploadValidator
{
	/** rozszerzenie => [rodzaj, dozwolone MIME z finfo, MIME przy pobieraniu] */
	public const TYPES = [
		'pdf' => ['pdf', ['application/pdf'], 'application/pdf'],
		'txt' => ['text', ['text/plain'], 'text/plain; charset=utf-8'],
		'md' => ['markdown', ['text/plain', 'text/markdown', 'text/x-markdown'], 'text/plain; charset=utf-8'],
		'png' => ['image', ['image/png'], 'image/png'],
		'jpg' => ['image', ['image/jpeg'], 'image/jpeg'],
		'jpeg' => ['image', ['image/jpeg'], 'image/jpeg'],
		'webp' => ['image', ['image/webp'], 'image/webp'],
	];

	private const IMAGE_TYPES = ['png' => IMAGETYPE_PNG, 'jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'webp' => IMAGETYPE_WEBP];

	/**
	 * @return array{name: string, extension: string, kind: string, mime: string, size: int, width: ?int, height: ?int}
	 */
	public static function validate(string $path, string $clientName): array
	{
		$name = self::safeName($clientName);
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

		if (! isset(self::TYPES[$extension])) {
			throw new ValidationException('type_not_allowed', 'Niedozwolony typ pliku. Dozwolone: PDF, TXT, MD, PNG, JPEG, WebP.', 'file');
		}

		if (! is_file($path) || is_link($path)) {
			throw new ValidationException('upload_missing', 'Nie otrzymano pliku.', 'file');
		}

		$size = (int) filesize($path);

		if ($size <= 0) {
			throw new ValidationException('empty_file', 'Plik jest pusty.', 'file');
		}

		if ($size > Limits::MAX_FILE_BYTES) {
			throw new ValidationException('file_too_large', 'Plik jest za duży (limit ' . Limits::human(Limits::MAX_FILE_BYTES) . ').', 'file', 413);
		}

		[$kind, $allowedMimes] = self::TYPES[$extension];
		$detected = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
		$head = (string) file_get_contents($path, false, null, 0, 4096);

		if (in_array($detected, ['text/html', 'image/svg+xml', 'application/xhtml+xml', 'text/xml', 'application/xml'], true)) {
			throw new ValidationException('markup_not_allowed', 'Pliki HTML, SVG i XML są niedozwolone.', 'file');
		}

		if (! in_array($detected, $allowedMimes, true)) {
			throw new ValidationException('mime_mismatch', 'Zawartość pliku nie odpowiada rozszerzeniu .' . $extension . '.', 'file');
		}

		if (! self::signatureMatches($extension, $head)) {
			throw new ValidationException('signature_mismatch', 'Sygnatura pliku nie odpowiada typowi .' . $extension . '.', 'file');
		}

		$width = $height = null;

		if ($kind === 'image') {
			$info = @getimagesize($path);

			if (! $info || $info[2] !== self::IMAGE_TYPES[$extension]) {
				throw new ValidationException('image_invalid', 'Nie można odczytać nagłówka obrazu.', 'file');
			}

			[$width, $height] = [(int) $info[0], (int) $info[1]];

			if ($width <= 0 || $height <= 0 || $width > Limits::MAX_IMAGE_SIDE || $height > Limits::MAX_IMAGE_SIDE || $width * $height > Limits::MAX_IMAGE_PIXELS) {
				throw new ValidationException('image_too_large', sprintf('Obraz ma za duże wymiary (%d×%d px; limit %d MP i %d px na bok).', $width, $height, Limits::MAX_IMAGE_PIXELS / 1_000_000, Limits::MAX_IMAGE_SIDE), 'file', 413);
			}
		}

		if ($kind === 'text' || $kind === 'markdown') {
			self::validateText($path);
		}

		return [
			'name' => $name,
			'extension' => $extension,
			'kind' => $kind,
			'mime' => $detected,
			'size' => $size,
			'width' => $width,
			'height' => $height,
		];
	}

	/** Nazwa do wyświetlania: bez ścieżki, znaków sterujących i sekwencji `..`; długość ≤ 120. */
	public static function safeName(string $clientName): string
	{
		$name = str_replace('\\', '/', $clientName);
		$name = basename($name);
		$name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';
		$name = sanitize_file_name($name);
		$name = preg_replace('/\.{2,}/', '.', $name) ?? '';
		$name = ltrim($name, '.-_');

		if (mb_strlen($name) > 120) {
			$extension = pathinfo($name, PATHINFO_EXTENSION);
			$name = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 110) . ($extension !== '' ? '.' . $extension : '');
		}

		return $name !== '' ? $name : 'plik';
	}

	public static function downloadMime(string $extension): string
	{
		return self::TYPES[$extension][2] ?? 'application/octet-stream';
	}

	private static function signatureMatches(string $extension, string $head): bool
	{
		return match ($extension) {
			'pdf' => str_starts_with($head, '%PDF-'),
			'png' => str_starts_with($head, "\x89PNG\r\n\x1a\n"),
			'jpg', 'jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
			'webp' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
			'txt', 'md' => ! str_contains($head, "\0"),
			default => false,
		};
	}

	private static function validateText(string $path): void
	{
		$content = (string) file_get_contents($path);

		if (str_contains($content, "\0") || ! mb_check_encoding($content, 'UTF-8')) {
			throw new ValidationException('text_encoding', 'Plik tekstowy musi być zapisany w UTF-8 (bez danych binarnych).', 'file');
		}

		$start = strtolower(ltrim(substr($content, 0, 512), "\xEF\xBB\xBF \t\r\n"));

		foreach (['<!doctype', '<html', '<svg', '<?xml', '<script', '<head', '<body', '<iframe'] as $markup) {
			if (str_starts_with($start, $markup)) {
				throw new ValidationException('markup_not_allowed', 'Pliki HTML, SVG i XML są niedozwolone.', 'file');
			}
		}
	}
}
