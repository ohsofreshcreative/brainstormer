<?php

namespace App\Brainstormer\Support;

/**
 * Nazwy tabel z rzeczywistym prefiksem WP i namespace `bstorm_`.
 */
class Tables
{
	public static function name(string $table): string
	{
		global $wpdb;

		return $wpdb->prefix . 'bstorm_' . $table;
	}
}
