<?php

namespace App\Brainstormer\Sources;

use App\Brainstormer\Support\Config;

/**
 * Prywatny storage oryginałów: poza webrootem, nazwy z UUID wersji (bez nazwy od klienta),
 * pliki tylko do odczytu (0440) — oryginał nie jest modyfikowany przez parser.
 */
class SourceStorage
{
	public static function root(): string
	{
		$root = Config::storageDir();

		if (! is_dir($root)) {
			if (! wp_mkdir_p($root)) {
				throw new \RuntimeException('Nie można utworzyć prywatnego storage.');
			}

			chmod($root, 0700);
		}

		$publicRoot = realpath(ABSPATH);
		$real = realpath($root);

		if ($real === false || ($publicRoot !== false && str_starts_with($real . '/', rtrim($publicRoot, '/') . '/'))) {
			throw new \RuntimeException('Storage materiałów nie może leżeć w webroocie.');
		}

		return $real;
	}

	public static function key(string $projectUuid, string $versionUuid): string
	{
		if (! wp_is_uuid($projectUuid) || ! wp_is_uuid($versionUuid)) {
			throw new \InvalidArgumentException('Niepoprawny identyfikator storage.');
		}

		return 'projects/' . $projectUuid . '/' . $versionUuid . '.bin';
	}

	/** Zapisuje plik pod kluczem. `$uploaded` = plik z formularza (move_uploaded_file). */
	public static function put(string $key, string $sourcePath, bool $uploaded): void
	{
		$target = self::root() . '/' . $key;
		$dir = dirname($target);

		if (! is_dir($dir)) {
			wp_mkdir_p($dir);
			chmod($dir, 0700);
		}

		if (file_exists($target)) {
			throw new \RuntimeException('Plik o tym kluczu już istnieje — oryginały nie są nadpisywane.');
		}

		$ok = $uploaded ? move_uploaded_file($sourcePath, $target) : copy($sourcePath, $target);

		if (! $ok) {
			throw new \RuntimeException('Nie udało się zapisać pliku w storage.');
		}

		chmod($target, 0440);
	}

	/** Ścieżka absolutna z kontrolą, że po rozwiązaniu nadal leży w storage. */
	public static function path(string $key): ?string
	{
		if (! preg_match('#^projects/[0-9a-f-]{36}/[0-9a-f-]{36}\.bin$#', $key)) {
			return null;
		}

		$root = self::root();
		$real = realpath($root . '/' . $key);

		return $real !== false && str_starts_with($real, $root . '/') && is_file($real) ? $real : null;
	}

	public static function delete(string $key): bool
	{
		$path = self::path($key);

		return $path === null || unlink($path);
	}
}
