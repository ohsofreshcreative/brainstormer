<?php

namespace App\Brainstormer\Sources;

/**
 * Limity materiałów (ADR-001 §8 — propozycja zaakceptowana lokalnie, właściciel może zmienić).
 */
class Limits
{
	public const MAX_FILE_BYTES = 25 * 1024 * 1024;
	public const MAX_PROJECT_BYTES = 100 * 1024 * 1024;
	public const MAX_SOURCES_PER_PROJECT = 100;
	public const MAX_VERSIONS_PER_SOURCE = 20;

	public const MAX_IMAGE_PIXELS = 40_000_000;
	public const MAX_IMAGE_SIDE = 20_000;

	public const MAX_PDF_PAGES = 100;
	public const RASTER_DPI = 150;
	public const MIN_RASTER_DPI = 36;
	public const MAX_TILE_PIXELS = 40_000_000;
	public const MAX_TILES_PER_PAGE = 400;

	public const MAX_TEXT_CHARS = 2_000_000;
	public const FRAGMENT_CHARS = 2_000;

	/** Twardy limit procesu parsera (s) i budżet czasu sprawdzany między stronami. */
	public const PARSER_TIMEOUT = 60;
	public const PARSER_TIME_BUDGET = 45;
	public const PARSER_MEMORY = '512M';

	public static function human(int $bytes): string
	{
		return $bytes >= 1048576
			? number_format_i18n($bytes / 1048576, 1) . ' MiB'
			: number_format_i18n(max(1, (int) ceil($bytes / 1024))) . ' KiB';
	}
}
