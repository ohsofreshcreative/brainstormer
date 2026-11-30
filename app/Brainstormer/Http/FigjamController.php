<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Figjam\BoardExport;
use App\Brainstormer\Figjam\ImportRejected;
use App\Brainstormer\Figjam\ImportService;
use App\Brainstormer\Figjam\NodeMap;
use App\Brainstormer\Support\ValidationException;

/**
 * Wymiana sesji Discovery z FigJam przez plik (…/discovery/{sesja}/figjam/…). Eksport = pobranie pliku
 * app_to_figjam, import = wczytanie pliku figjam_to_app → podgląd → zastosowanie po decyzjach. Aplikacja nie łączy
 * się z Figmą; plugin uruchamia operator. Odczyt: członek projektu; zapis: edytor + nonce.
 */
class FigjamController
{
	public static function handle(int $userId, array $project, array $session, array $sub): never
	{
		match (true) {
			$sub === [] => self::index($userId, $project, $session),
			$sub === ['import'] => self::upload($userId, $project, $session),
			count($sub) === 2 && $sub[0] === 'import' => self::preview($userId, $project, $session, $sub[1]),
			count($sub) === 3 && $sub[0] === 'eksport' && $sub[2] === 'pobierz' => self::download($userId, $project, $session, $sub[1]),
			default => ProjectsController::notFound(),
		};
	}

	private static function index(int $userId, array $project, array $session, array $errors = [], array $rejected = [], int $status = 200, array $old = []): never
	{
		if ($status === 200 && ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$old = ['file_key' => sanitize_text_field(wp_unslash($_POST['file_key'] ?? ''))];

			try {
				$batch = BoardExport::create($userId, $project, $session, $old['file_key']);
				Router::redirect(self::url($project, $session, 'eksport/' . $batch['uuid'] . '/pobierz'), 303);
			} catch (ValidationException $e) {
				self::forbiddenOr($e);
				$errors = [$e->field ?? 'export' => $e->getMessage()];
				$status = $e->status;
			}
		}

		ProjectsController::renderProject('brainstormer.discovery.figjam', $userId, $project, 'discovery', [
			'session' => $session,
			'bindings' => NodeMap::bindings((int) $project['id'], (int) $session['id']),
			'batches' => BoardExport::forSession((int) $project['id'], (int) $session['id']),
			'old' => $old,
			'formErrors' => $errors,
			'rejected' => $rejected,
		], $status);
	}

	private static function upload(int $userId, array $project, array $session): never
	{
		ProjectsController::requirePost();
		ProjectsController::verifyProjectNonce($project);
		$raw = self::rawInput();

		try {
			$batch = ImportService::preview($userId, $project, $session, $raw);
			$message = $batch['status'] === 'applied' ? 'figjam-bez-zmian' : 'figjam-podglad';
			Router::redirect(self::url($project, $session, 'import/' . $batch['uuid'], $message), 303);
		} catch (ImportRejected $e) {
			self::index($userId, $project, $session, ['import' => $e->getMessage()], $e->details, $e->status);
		} catch (ValidationException $e) {
			self::forbiddenOr($e);
			self::index($userId, $project, $session, ['import' => $e->getMessage()], [], $e->status);
		}
	}

	private static function preview(int $userId, array $project, array $session, string $uuid): never
	{
		$batch = BoardExport::find((int) $project['id'], (int) $session['id'], $uuid, 'import');

		if (! $batch) {
			ProjectsController::notFound();
		}

		$errors = [];
		$status = 200;
		$decisions = [];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$decisions = array_map(fn ($v) => sanitize_key((string) $v), array_filter((array) wp_unslash($_POST['decisions'] ?? []), 'is_string'));

			try {
				$result = ImportService::apply($userId, $project, $session, $batch, $decisions, sanitize_text_field(wp_unslash($_POST['plan_hash'] ?? '')));
				Router::redirect(self::url($project, $session, 'import/' . $uuid, $result['noop'] ? 'figjam-bez-zmian' : 'figjam-zapisano'), 303);
			} catch (ValidationException $e) {
				self::forbiddenOr($e);
				$errors = [$e->field ?? 'apply' => $e->getMessage()];
				$status = $e->status;
				$batch = BoardExport::find((int) $project['id'], (int) $session['id'], $uuid, 'import');
			}
		}

		ProjectsController::renderProject('brainstormer.discovery.figjam-import', $userId, $project, 'discovery', [
			'session' => \App\Brainstormer\Discovery\DiscoveryService::find((int) $project['id'], $session['uuid']) ?? $session,
			'batch' => $batch,
			'decisions' => $decisions,
			'formErrors' => $errors,
		], $status);
	}

	private static function download(int $userId, array $project, array $session, string $uuid): never
	{
		$batch = BoardExport::find((int) $project['id'], (int) $session['id'], $uuid, 'export');

		if (! $batch) {
			ProjectsController::notFound();
		}

		BoardExport::download($userId, $project, $batch);
	}

	/** Plik z formularza (multipart) albo wklejona treść; limit rozmiaru sprawdza Exchange. */
	private static function rawInput(): string
	{
		$file = $_FILES['file'] ?? null;

		if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
			if ($file['error'] !== UPLOAD_ERR_OK || ! is_uploaded_file($file['tmp_name']) || $file['size'] > \App\Brainstormer\Figjam\Exchange::MAX_BYTES) {
				return '';
			}

			return (string) file_get_contents($file['tmp_name']);
		}

		return (string) wp_unslash($_POST['json'] ?? '');
	}

	private static function forbiddenOr(ValidationException $e): void
	{
		if ($e->status === 403) {
			ProjectsController::fromException($e);
		}
	}

	private static function url(array $project, array $session, string $path = '', ?string $message = null): string
	{
		return ProjectsController::projectUrl($project, 'discovery/' . $session['uuid'] . '/figjam' . ($path !== '' ? '/' . $path : ''), $message);
	}
}
