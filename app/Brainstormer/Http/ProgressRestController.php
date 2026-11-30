<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Auth\Roles;
use App\Brainstormer\Progress\ProgressRepository;
use App\Brainstormer\Progress\ProgressView;
use App\Brainstormer\Progress\ReportReader;
use App\Brainstormer\Support\Config;

/**
 * REST: odczyt postępu (polling) dla użytkowników z dostępem, import tylko dla operatora.
 * Uwierzytelnianie cookie WP wymaga nagłówka X-WP-Nonce (CSRF).
 */
class ProgressRestController
{
	public static function register(): void
	{
		add_action('rest_api_init', function () {
			register_rest_route(Config::REST_NAMESPACE, '/progress', [
				'methods' => 'GET',
				'callback' => [self::class, 'index'],
				'permission_callback' => fn () => self::allow(Roles::ACCESS),
			]);

			register_rest_route(Config::REST_NAMESPACE, '/progress/import', [
				'methods' => 'POST',
				'callback' => [self::class, 'import'],
				'permission_callback' => fn () => self::allow(Roles::MANAGE_PROGRESS),
			]);
		});
	}

	public static function index(): \WP_REST_Response
	{
		return new \WP_REST_Response([
			'stages' => ProgressView::stages(),
			'last_import' => ProgressRepository::lastImport(),
		]);
	}

	public static function import(): \WP_REST_Response|\WP_Error
	{
		try {
			$counts = ProgressRepository::import(ReportReader::evaluate(Config::reportsDir()), get_current_user_id());
		} catch (\Throwable $e) {
			return new \WP_Error('bstorm_import_failed', 'Import raportów nie powiódł się.', ['status' => 500]);
		}

		return new \WP_REST_Response(['result' => $counts, 'stages' => ProgressView::stages()]);
	}

	private static function allow(string $cap): bool|\WP_Error
	{
		if (! is_user_logged_in()) {
			return new \WP_Error('rest_not_logged_in', 'Wymagane zalogowanie.', ['status' => 401]);
		}

		if (! current_user_can($cap)) {
			return new \WP_Error('rest_forbidden', 'Brak uprawnień.', ['status' => 403]);
		}

		return true;
	}
}
