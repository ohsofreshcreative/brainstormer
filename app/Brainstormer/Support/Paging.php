<?php

namespace App\Brainstormer\Support;

/**
 * Stronicowanie list bez cichego ucinania: numer strony z adresu (domyślnie ?strona=), licznik „X–Y z N”.
 * Strona spoza zakresu → ostatnia istniejąca; wartość inna niż liczba naturalna → strona 1.
 */
final class Paging
{
	/** @return array{page: int, pages: int, per_page: int, total: int, offset: int, from: int, to: int, param: string} */
	public static function make(int $total, int $perPage, string $param = 'strona'): array
	{
		$perPage = max(1, $perPage);
		$pages = max(1, (int) ceil($total / $perPage));
		$raw = is_scalar($_GET[$param] ?? null) ? (string) wp_unslash($_GET[$param]) : '1';
		$page = min($pages, max(1, ctype_digit($raw) ? (int) $raw : 1));
		$offset = ($page - 1) * $perPage;

		return [
			'page' => $page,
			'pages' => $pages,
			'per_page' => $perPage,
			'total' => $total,
			'offset' => $offset,
			'from' => $total > 0 ? $offset + 1 : 0,
			'to' => min($total, $offset + $perPage),
			'param' => $param,
		];
	}
}
