<?php

namespace App\Brainstormer\Sources;

use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\ValidationException;

/**
 * Strona klienta jako materiał projektu: pobiera stronę główną i kilka podstron z menu (ta sama domena),
 * wyciąga tytuł, opis, nagłówki i tekst, i zapisuje to jako materiał Markdown „Strona klienta: domena”
 * z „Użyj w AI”. Ponowna analiza = nowa wersja tego samego materiału.
 *
 * Bezpieczeństwo: tylko http(s) z publicznym hostem; wp_safe_remote_get odrzuca adresy lokalne i prywatne
 * (także po przekierowaniu); limit rozmiaru odpowiedzi, liczby stron i łącznego czasu. Treść strony to
 * niezaufane dane — trafia do AI w tym samym trybie co inne materiały.
 */
final class WebsiteService
{
	private const OPTION = 'bstorm_project_sites';
	private const MAX_PAGES = 8;
	private const PAGE_TIMEOUT = 8;
	private const TOTAL_SECONDS = 30;
	private const MAX_BYTES = 2_000_000;
	private const PAGE_CHARS = 5_000;

	public static function url(int $projectId): string
	{
		$sites = get_option(self::OPTION, []);

		return is_array($sites) ? (string) ($sites[$projectId] ?? '') : '';
	}

	/** @return array{source: array, pages: int, url: string} */
	public static function analyze(int $userId, array $project, string $raw): array
	{
		$url = self::normalize($raw);
		$started = microtime(true);
		$home = self::fetch($url);

		if (! $home) {
			throw new ValidationException('site_unreachable', 'Nie udało się pobrać strony. Sprawdź adres (musi być publiczny) i spróbuj ponownie.', 'site_url', 422);
		}

		$host = self::host($home['url']);
		$pages = [self::extract($home['body'], $home['url'])];
		$queue = $pages[0]['links'];
		$seen = [self::key($home['url']) => true];

		while ($queue && count($pages) < self::MAX_PAGES && microtime(true) - $started < self::TOTAL_SECONDS) {
			$next = array_shift($queue);

			if (isset($seen[self::key($next)]) || self::host($next) !== $host) {
				continue;
			}

			$seen[self::key($next)] = true;

			if ($page = self::fetch($next)) {
				$pages[] = self::extract($page['body'], $page['url']);
			}
		}

		$markdown = self::markdown($home['url'], $pages);
		$tmp = (string) tempnam(get_temp_dir(), 'bsws');
		file_put_contents($tmp, $markdown);
		$file = ['tmp_name' => $tmp, 'name' => 'strona-klienta.md', 'error' => UPLOAD_ERR_OK];
		$projectId = (int) $project['id'];
		$title = 'Strona klienta: ' . $host;

		try {
			$existing = null;

			foreach (SourceRepository::forProject($projectId) as $s) {
				if ($s['title'] === $title) {
					$existing = $s;
					break;
				}
			}

			if ($existing) {
				SourceService::addVersion($userId, $project, SourceRepository::find($projectId, $existing['uuid']), $file, false);
				$source = SourceRepository::find($projectId, $existing['uuid']);
			} else {
				$source = SourceService::upload($userId, $project, $file, $title, false);
			}
		} finally {
			@unlink($tmp);
		}

		if (! (int) $source['ai_allowed']) {
			SourceService::setAiAllowed($userId, $project, $source, true);
		}

		$sites = get_option(self::OPTION, []);
		$sites = is_array($sites) ? $sites : [];
		$sites[$projectId] = $home['url'];
		update_option(self::OPTION, $sites, false);

		Activity::log($userId, 'source.website', 'source', $source['uuid'], $projectId, ['host' => $host, 'pages' => count($pages)]);

		return ['source' => $source, 'pages' => count($pages), 'url' => $home['url']];
	}

	private static function normalize(string $raw): string
	{
		$raw = trim($raw);

		if ($raw !== '' && ! preg_match('#^https?://#i', $raw)) {
			$raw = 'https://' . $raw;
		}

		$url = esc_url_raw($raw, ['http', 'https']);
		$parts = wp_parse_url($url);
		$host = strtolower((string) ($parts['host'] ?? ''));

		if ($url === '' || $host === '' || isset($parts['user']) || ! str_contains($host, '.') || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)
			|| preg_match('/(^|\.)(localhost|local|internal|lan|test)$/', $host)) {
			throw new ValidationException('site_url_invalid', 'Podaj publiczny adres strony, np. https://firma.pl.', 'site_url', 422);
		}

		return $url;
	}

	/** @return array{url: string, body: string}|null */
	private static function fetch(string $url): ?array
	{
		$response = wp_safe_remote_get($url, [
			'timeout' => self::PAGE_TIMEOUT,
			'redirection' => 3,
			'limit_response_size' => self::MAX_BYTES,
			'user-agent' => 'Mozilla/5.0 (compatible; BrainstormerSiteReader/1.0)',
			'headers' => ['accept' => 'text/html,application/xhtml+xml'],
		]);

		if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
			return null;
		}

		$type = (string) wp_remote_retrieve_header($response, 'content-type');

		if ($type !== '' && ! str_contains($type, 'html')) {
			return null;
		}

		$final = $url;
		$http = $response['http_response'] ?? null;

		if ($http instanceof \WP_HTTP_Requests_Response && ($r = $http->get_response_object()) && ! empty($r->url)) {
			$final = (string) $r->url;
		}

		return ['url' => $final, 'body' => (string) wp_remote_retrieve_body($response)];
	}

	/** @return array{url: string, title: string, description: string, headings: string[], text: string, links: string[]} */
	private static function extract(string $html, string $url): array
	{
		$dom = new \DOMDocument();
		$prev = libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);
		$xp = new \DOMXPath($dom);

		$title = trim((string) ($xp->query('//title')->item(0)?->textContent ?? ''));
		$description = trim((string) ($xp->query('//meta[@name="description"]/@content')->item(0)?->nodeValue ?? ''));

		// Linki: najpierw menu (nav/header), potem reszta strony.
		$links = [];

		foreach (['//nav//a[@href] | //header//a[@href]', '//a[@href]'] as $query) {
			foreach ($xp->query($query) as $a) {
				$href = self::absolute(trim((string) $a->getAttribute('href')), $url);

				if ($href && ! preg_match('/\.(pdf|jpe?g|png|gif|webp|svg|zip|docx?|xlsx?|mp4)(\?|$)/i', $href)) {
					$links[self::key($href)] = $href;
				}
			}
		}

		foreach ($xp->query('//script | //style | //noscript | //svg | //template | //iframe') as $node) {
			$node->parentNode?->removeChild($node);
		}

		$headings = [];

		foreach ($xp->query('//h1 | //h2 | //h3') as $h) {
			$t = trim(preg_replace('/\s+/u', ' ', (string) $h->textContent));

			if ($t !== '' && mb_strlen($t) < 200) {
				$headings[] = str_repeat('#', (int) substr($h->nodeName, 1) + 1) . ' ' . $t;
			}
		}

		$body = $xp->query('//main')->item(0) ?? $xp->query('//body')->item(0);
		$text = trim(preg_replace('/\s+/u', ' ', (string) ($body?->textContent ?? '')));

		return [
			'url' => $url,
			'title' => mb_substr($title, 0, 200),
			'description' => mb_substr($description, 0, 400),
			'headings' => array_slice(array_values(array_unique($headings)), 0, 40),
			'text' => mb_substr($text, 0, self::PAGE_CHARS),
			'links' => array_values($links),
		];
	}

	private static function markdown(string $url, array $pages): string
	{
		$out = ['# Strona klienta: ' . $url, '', 'Pobrano ' . wp_date('Y-m-d H:i') . ' · stron: ' . count($pages) . '. Treść publicznej strony (automatycznie odczytany tekst).', ''];

		foreach ($pages as $p) {
			$out[] = '## ' . ($p['title'] !== '' ? $p['title'] : $p['url']);
			$out[] = 'Adres: ' . $p['url'];

			if ($p['description'] !== '') {
				$out[] = 'Opis (meta): ' . $p['description'];
			}

			if ($p['headings']) {
				$out[] = '';
				$out[] = 'Nagłówki:';

				foreach ($p['headings'] as $h) {
					$out[] = '- ' . ltrim($h, '# ');
				}
			}

			$out[] = '';
			$out[] = 'Tekst:';
			$out[] = $p['text'];
			$out[] = '';
		}

		return implode("\n", $out);
	}

	private static function absolute(string $href, string $base): ?string
	{
		if ($href === '' || str_starts_with($href, '#') || preg_match('#^(mailto|tel|javascript|data):#i', $href)) {
			return null;
		}

		$b = wp_parse_url($base);

		if (str_starts_with($href, '//')) {
			$href = ($b['scheme'] ?? 'https') . ':' . $href;
		} elseif (! preg_match('#^https?://#i', $href)) {
			$root = ($b['scheme'] ?? 'https') . '://' . $b['host'];
			$href = str_starts_with($href, '/') ? $root . $href : $root . rtrim(dirname($b['path'] ?? '/') . '/', '/') . '/' . $href;
		}

		return strtok($href, '#') ?: null;
	}

	private static function host(string $url): string
	{
		return preg_replace('/^www\./', '', strtolower((string) wp_parse_url($url, PHP_URL_HOST)));
	}

	private static function key(string $url): string
	{
		$p = wp_parse_url($url);

		return self::host($url) . rtrim((string) ($p['path'] ?? ''), '/') . (isset($p['query']) ? '?' . $p['query'] : '');
	}
}
