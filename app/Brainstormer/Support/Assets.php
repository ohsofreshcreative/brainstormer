<?php

namespace App\Brainstormer\Support;

use Illuminate\Support\Facades\Vite;

/**
 * Assety powłoki z osobnego entry Vite. Brak wpisu w manifeście (przed `yarn build`)
 * nie może zrywać widoku — zwracamy null i layout pokazuje stan „unconfigured”.
 */
class Assets
{
	public const ENTRIES = ['resources/css/brainstormer.css', 'resources/js/brainstormer.js'];

	public static function tags(): ?string
	{
		try {
			return Vite::withEntryPoints(self::ENTRIES)->toHtml();
		} catch (\Throwable $e) {
			return null;
		}
	}
}
