<?php

namespace App\Brainstormer\Support;

/**
 * Konfiguracja lokalna Brainstormer. Wartości można nadpisać stałymi w wp-config.php
 * (poza Git motywu); domyślne ścieżki leżą poza webrootem i poza repozytorium.
 */
class Config
{
	/** Aplikacja działa w katalogu głównym domeny; dawny prefiks /brainstormer/ przekierowuje 301. */
	public const ROUTE_BASE = '';

	public const LEGACY_BASE = 'brainstormer';
	public const REST_NAMESPACE = 'brainstormer/v1';

	/** Katalog prywatny aplikacji (poza `public/`): konta testowe, przyszły storage. */
	public static function privateDir(): string
	{
		if (defined('BSTORM_PRIVATE_DIR')) {
			return rtrim((string) BSTORM_PRIVATE_DIR, '/');
		}

		return dirname(rtrim(ABSPATH, '/')) . '/bstorm-private';
	}

	/** Autoryzowane źródło raportów etapów (STAGE-XX.json/md). */
	public static function reportsDir(): string
	{
		if (defined('BSTORM_REPORTS_DIR')) {
			return rtrim((string) BSTORM_REPORTS_DIR, '/');
		}

		return get_theme_file_path('.ai-workflow/reports');
	}

	/** Prywatny storage materiałów (poza webrootem i Git; ADR-001 §7). */
	public static function storageDir(): string
	{
		if (defined('BSTORM_STORAGE_DIR')) {
			return rtrim((string) BSTORM_STORAGE_DIR, '/');
		}

		return dirname(rtrim(ABSPATH, '/')) . '/bstorm-storage';
	}

	public static function url(string $path = ''): string
	{
		return home_url('/' . ltrim($path, '/'));
	}
}
