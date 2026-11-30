<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Auth\Roles;
use App\Brainstormer\Progress\ProgressRepository;
use App\Brainstormer\Projects\CurrentProject;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Progress\ProgressView;
use App\Brainstormer\Progress\ReportReader;
use App\Brainstormer\Settings\UiPreferences;
use App\Brainstormer\Support\Assets;
use App\Brainstormer\Support\Config;
use App\Brainstormer\Support\DemoData;
use App\Brainstormer\Support\Navigation;

use function Roots\view;

/**
 * Routing aplikacji w katalogu głównym domeny (bez reguł rewrite — ścieżka z $wp->request).
 * Każdy widok sprawdza zalogowanie i capability po stronie serwera.
 */
class Router
{
	public static function register(): void
	{
		add_action('template_redirect', [self::class, 'dispatch'], 0);
	}

	public static function dispatch(): void
	{
		global $wp;

		$path = trim((string) ($wp->request ?? ''), '/');

		// Pliki obsługiwane przez WordPress (robots, sitemap) zostają poza aplikacją.
		if (in_array($path, ['robots.txt', 'favicon.ico'], true) || str_starts_with($path, 'wp-sitemap')) {
			return;
		}

		// Dawny adres /brainstormer/… → ten sam widok w katalogu głównym (z zachowaniem query string).
		if ($path === Config::LEGACY_BASE || str_starts_with($path, Config::LEGACY_BASE . '/')) {
			$query = isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== '' ? '?' . wp_unslash($_SERVER['QUERY_STRING']) : '';
			self::redirect(Config::url(trim(substr($path, strlen(Config::LEGACY_BASE)), '/')) . $query, 301);
		}

		$route = $path;

		nocache_headers();
		header('X-Frame-Options: DENY');
		header('X-Content-Type-Options: nosniff');
		header('Referrer-Policy: same-origin');
		header('X-Robots-Tag: noindex, nofollow');

		if (! get_option('bstorm_schema_version')) {
			self::render('brainstormer.message', [
				'title' => 'Aplikacja nie jest skonfigurowana',
				'message' => 'Brak migracji bazy Brainstormer. Operator uruchamia: wp bstorm migrate.',
				'stateType' => 'unconfigured',
			], 503);
		}

		if ($route === 'logowanie') {
			self::login();
		}

		self::requireAccess();

		$modules = Navigation::modules();

		match (true) {
			$route === '' => self::redirect(Config::url('projekty')),
			$route === 'postep' => self::progress(),
			$route === 'projekty' || str_starts_with($route, 'projekty/') => ProjectsController::handle($route),
			$route === 'wiedza' => KnowledgeController::picker(get_current_user_id()),
			$route === 'discovery' => DiscoveryController::picker(get_current_user_id()),
			$route === 'ux' => StrategyController::picker(get_current_user_id(), 'ux'),
			$route === 'marketing' => StrategyController::picker(get_current_user_id(), 'marketing'),
			$route === 'szablony' => ThemeController::picker(get_current_user_id()),
			$route === 'realizacje' || str_starts_with($route, 'realizacje/') => CasesController::handle(get_current_user_id(), array_values(array_filter(explode('/', substr($route, 10))))),
			$route === 'ustawienia' || str_starts_with($route, 'ustawienia/') => SettingsController::handle($route),
			$route === 'wzorce' || str_starts_with($route, 'wzorce/') => self::reference(trim(substr($route, 6), '/')),
			isset($modules[$route]) => self::module($route),
			default => self::render('brainstormer.message', [
				'title' => 'Nie znaleziono',
				'message' => 'Ten widok nie istnieje.',
				'stateType' => 'empty',
			], 404),
		};
	}

	private static function login(): void
	{
		if (is_user_logged_in() && current_user_can(Roles::ACCESS)) {
			self::redirect(Config::url('projekty'));
		}

		self::render('brainstormer.login', [
			'loggedInWithoutAccess' => is_user_logged_in(),
			'redirectTo' => Config::url('projekty'),
		]);
	}

	/** Moduł niegotowy: uczciwy placeholder z etapem realizacji; menu i dostęp wg capability. */
	private static function module(string $key): void
	{
		$module = Navigation::modules()[$key];

		if (! current_user_can($module['cap'])) {
			self::render('brainstormer.message', [
				'title' => 'Brak uprawnień',
				'message' => 'Twoja rola nie ma dostępu do modułu „' . $module['label'] . '”.',
			], 403);
		}

		self::render('brainstormer.module', [
			'activeNav' => $key,
			'module' => $module,
			'demoUrl' => $module['demo'] ? Config::url($module['demo']) : null,
		]);
	}

	/** Widoki wzorcowe (dane demonstracyjne) — allowlista szablonów. */
	private static function reference(string $page): void
	{
		$pages = [
			'' => 'index',
			'komponenty' => 'components',
			'stany' => 'states',
			'discovery' => 'discovery',
			'ux' => 'ux',
			'marketing' => 'marketing',
			'edytor' => 'editor',
		];

		if (! isset($pages[$page])) {
			self::render('brainstormer.message', ['title' => 'Nie znaleziono', 'message' => 'Ten widok wzorcowy nie istnieje.', 'stateType' => 'empty'], 404);
		}

		self::render('brainstormer.reference.' . $pages[$page], [
			'activeNav' => 'wzorce',
			'referencePage' => $page,
			'demoProject' => DemoData::PROJECT,
		]);
	}

	private static function progress(): void
	{
		self::requireAccess();

		$canManage = current_user_can(Roles::MANAGE_PROGRESS);

		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
			$nonce = isset($_POST['_bstorm_nonce']) ? sanitize_text_field(wp_unslash($_POST['_bstorm_nonce'])) : '';

			if (! $canManage || ! wp_verify_nonce($nonce, 'bstorm_progress_import')) {
				self::render('brainstormer.message', [
					'title' => 'Brak uprawnień',
					'message' => 'Import raportów może wykonać tylko uprawniony operator z ważnym tokenem formularza.',
				], 403);
			}

			try {
				ProgressRepository::import(ReportReader::evaluate(Config::reportsDir()), get_current_user_id());
				$result = 'ok';
			} catch (\Throwable $e) {
				$result = 'error';
			}

			self::redirect(add_query_arg('import', $result, Config::url('postep')), 303);
		}

		$import = isset($_GET['import']) ? sanitize_key(wp_unslash($_GET['import'])) : null;

		self::render('brainstormer.progress', [
			'activeNav' => 'postep',
			'stages' => ProgressView::stages(),
			'lastImport' => ProgressRepository::lastImport(),
			'canManage' => $canManage,
			'progressEndpoint' => rest_url(Config::REST_NAMESPACE . '/progress'),
			'importResult' => in_array($import, ['ok', 'error'], true) ? $import : null,
		]);
	}

	private static function requireAccess(): void
	{
		if (! is_user_logged_in()) {
			self::redirect(Config::url('logowanie'));
		}

		if (! current_user_can(Roles::ACCESS)) {
			self::render('brainstormer.message', [
				'title' => 'Brak dostępu',
				'message' => 'Twoje konto nie ma dostępu do Brainstormer. Skontaktuj się z administratorem.',
			], 403);
		}
	}

	/** wp_logout_url() zwraca URL już escapowany do HTML; Blade escapuje go ponownie przy wypisaniu. */
	private static function logoutUrl(): string
	{
		return html_entity_decode(wp_logout_url(Config::url('logowanie')), ENT_QUOTES);
	}

	/**
	 * Wybór projektu w sidebarze: bieżący (otwarty lub zapamiętany) + lista aktywnych projektów użytkownika.
	 * Link projektu prowadzi do tej samej sekcji (np. UX Strategy), w której użytkownik jest teraz.
	 */
	private static function projectSwitcher(int $userId, array $data): array
	{
		$current = $data['project'] ?? CurrentProject::get($userId);
		$section = Navigation::modules()[$data['activeNav'] ?? '']['project'] ?? 'discovery';
		$item = fn (array $p) => ['uuid' => $p['uuid'], 'name' => $p['name'], 'url' => CurrentProject::base($p), 'link' => CurrentProject::base($p) . '/' . $section];
		$items = array_map($item, ProjectRepository::visibleTo($userId, ['status' => 'active'], 50));

		return [
			'current' => $current ? $item($current) : null,
			'items' => $items,
			'allUrl' => Config::url('projekty'),
			'newUrl' => user_can($userId, Roles::CREATE_PROJECTS) ? Config::url('projekty/nowy') : null,
		];
	}

	public static function redirect(string $url, int $status = 302): never
	{
		wp_safe_redirect($url, $status);
		exit;
	}

	public static function render(string $template, array $data = [], int $status = 200): never
	{
		status_header($status);
		header('Content-Type: text/html; charset=utf-8');

		$user = wp_get_current_user();

		$hasAccess = $user->exists() && user_can($user, Roles::ACCESS);
		$switcher = $hasAccess ? self::projectSwitcher((int) $user->ID, $data) : null;
		$projectBase = $data['projectBase'] ?? ($switcher['current']['url'] ?? null);

		echo view($template, array_merge([
			'currentUser' => $user->exists() ? $user : null,
			'roleLabel' => $user->exists() ? Navigation::roleLabel($user) : null,
			'projectSwitcher' => $switcher,
			'uiPrefs' => UiPreferences::get($user->exists() ? (int) $user->ID : 0),
			'navigation' => $hasAccess ? Navigation::forCurrentUser($data['activeNav'] ?? null, $projectBase) : [],
			'assets' => Assets::tags(),
			'logoutUrl' => self::logoutUrl(),
			'progressUrl' => Config::url('postep'),
			'projectsUrl' => Config::url('projekty'),
		], $data))->render();

		exit;
	}
}
