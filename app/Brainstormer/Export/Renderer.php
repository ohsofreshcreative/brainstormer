<?php

namespace App\Brainstormer\Export;

/**
 * Lokalny renderer PDF (ADR-003): Node + playwright-core (dokładna wersja w package.json) + chrome-headless-shell
 * w wersji przypiętej w resources/pdf/renderer.json. Ścieżki: BSTORM_CHROME_BIN / BSTORM_NODE_BIN (wp-config albo env),
 * inaczej cache Playwright dla przypiętej rewizji. Proces dostaje minimalne środowisko (bez sekretów), prywatny TMPDIR
 * w katalogu joba, limit pamięci V8 i twardy timeout (SIGKILL).
 */
class Renderer
{
	public static function config(): array
	{
		return json_decode((string) file_get_contents(get_theme_file_path('resources/pdf/renderer.json')), true);
	}

	/** Limit czasu renderu w sekundach (domyślnie 40; ułamki dozwolone — testy limitu). */
	public static function timeout(): float
	{
		$value = defined('BSTORM_PDF_TIMEOUT') ? (float) BSTORM_PDF_TIMEOUT : (float) (getenv('BSTORM_PDF_TIMEOUT') ?: 40);

		return max(0.05, min(300.0, $value));
	}

	/** @return array{node: string, chrome: string, script: string, version: string} */
	public static function locate(): array
	{
		$config = self::config();
		$node = self::setting('BSTORM_NODE_BIN') ?? self::firstExecutable(['/opt/homebrew/bin/node', '/usr/local/bin/node', '/usr/bin/node']);
		$chrome = self::setting('BSTORM_CHROME_BIN');

		if ($chrome === null) {
			$home = getenv('HOME') ?: (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '');
			$chrome = self::firstExecutable(glob($home . '/Library/Caches/ms-playwright/chromium_headless_shell-' . $config['browser_revision'] . '/*/chrome-headless-shell') ?: []);
			$chrome ??= self::firstExecutable(glob($home . '/.cache/ms-playwright/chromium_headless_shell-' . $config['browser_revision'] . '/*/chrome-headless-shell') ?: []);
		}

		$script = get_theme_file_path('resources/pdf/render.mjs');

		if (! $node || ! $chrome || ! is_file(get_theme_file_path('node_modules/playwright-core/package.json'))) {
			throw new ExportError('renderer_unavailable', sprintf(
				'Renderer PDF jest niedostępny (%s). Zainstaluj zależności (yarn) i chrome-headless-shell %s albo ustaw BSTORM_CHROME_BIN / BSTORM_NODE_BIN.',
				implode(', ', array_filter([! $node ? 'brak Node' : null, ! $chrome ? 'brak chrome-headless-shell ' . $config['browser_revision'] : null, ! is_file(get_theme_file_path('node_modules/playwright-core/package.json')) ? 'brak playwright-core' : null])),
				$config['browser_version']
			));
		}

		return ['node' => $node, 'chrome' => $chrome, 'script' => $script, 'version' => $config['browser_version']];
	}

	/**
	 * Uruchamia renderer i czeka z twardym limitem. `$alive` = callback sprawdzający, czy job nie został anulowany.
	 * @return string done|timeout|cancelled|crashed
	 */
	public static function run(array $renderer, string $dir, int $hardTimeout, callable $alive): string
	{
		$tmp = $dir . '/tmp';
		@mkdir($tmp, 0700);
		$env = ['PATH' => '/usr/bin:/bin', 'HOME' => $tmp, 'TMPDIR' => $tmp, 'NODE_OPTIONS' => '', 'PLAYWRIGHT_SKIP_BROWSER_GC' => '1'];
		// --disable-wasm-trap-handler: bez tego V8 rezerwuje ~10 GB pamięci wirtualnej na WebAssembly (undici/fetch),
		// czego hosting współdzielony z limitem RLIMIT_AS nie pozwala — Node pada z „Cannot allocate Wasm memory”.
		$process = proc_open([$renderer['node'], '--max-old-space-size=256', '--disable-wasm-trap-handler', $renderer['script'], $dir], [0 => ['pipe', 'r'], 1 => ['file', $dir . '/stdout.log', 'w'], 2 => ['file', $dir . '/stderr.log', 'w']], $pipes, get_theme_file_path('resources/pdf'), $env);

		if (! is_resource($process)) {
			return 'crashed';
		}

		fclose($pipes[0]);
		$start = microtime(true);
		$lastCheck = $start;

		while (true) {
			$state = proc_get_status($process);

			if (! $state['running']) {
				proc_close($process);

				// Renderer padł, zanim zapisał wynik — do logu idzie tylko ogon stderr (komunikat Node/Chrome, bez treści dokumentu).
				if (! is_file($dir . '/result.json')) {
					error_log(sprintf('[bstorm renderer] exit %d, brak result.json: %s', $state['exitcode'], trim(substr((string) @file_get_contents($dir . '/stderr.log'), -600))));
				} else {
					$result = json_decode((string) file_get_contents($dir . '/result.json'), true) ?: [];

					if (($result['status'] ?? '') === 'error') {
						preg_match('/^Max address space.*$/m', (string) @file_get_contents('/proc/self/limits'), $limit);
						error_log('[bstorm renderer] error (' . trim($limit[0] ?? 'limit pamięci nieznany') . '): ' . ($result['error'] ?? '?'));
					}
				}

				return 'done';
			}

			if (microtime(true) - $start > $hardTimeout) {
				self::kill($process, $state['pid']);
				file_put_contents($dir . '/result.json', wp_json_encode(['status' => 'timeout']));

				return 'timeout';
			}

			if (microtime(true) - $lastCheck > 0.5) {
				$lastCheck = microtime(true);

				if (! $alive()) {
					self::kill($process, $state['pid']);

					return 'cancelled';
				}
			}

			usleep(100_000);
		}
	}

	private static function kill($process, int $pid): void
	{
		// Node uruchamia Chromium jako proces potomny — zabijamy całe drzewo procesu renderera.
		// Na hostingu współdzielonym exec() bywa wyłączone — wtedy zostaje samo proc_terminate.
		if (function_exists('exec')) {
			@exec('/usr/bin/pkill -9 -P ' . (int) $pid . ' 2>/dev/null');
		}

		proc_terminate($process, 9);
		proc_close($process);
	}

	public static function removeTree(string $path): void
	{
		if (! is_dir($path)) {
			return;
		}

		$items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($items as $item) {
			$item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}

		@rmdir($path);
	}

	private static function setting(string $name): ?string
	{
		$value = defined($name) ? (string) constant($name) : (string) getenv($name);

		return $value !== '' && is_executable($value) ? $value : null;
	}

	private static function firstExecutable(array $paths): ?string
	{
		foreach ($paths as $path) {
			if (is_file($path) && is_executable($path)) {
				return $path;
			}
		}

		return null;
	}
}
