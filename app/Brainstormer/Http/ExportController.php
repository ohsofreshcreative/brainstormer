<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Export\ExportService;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\ValidationException;

/**
 * Eksport PDF dokumentu: /projekty/{p}/{ux|marketing}/{doc}/eksport
 *  GET  ''                 lista eksportów + formularz (wybór zapisanej rewizji),
 *  POST ''                 zlecenie (idempotentne po request_token),
 *  GET  {uuid}/stan        stan JSON z bazy (polling UI),
 *  POST {uuid}/anuluj      anulowanie, POST {uuid}/ponow — ponowienie z tego samego snapshotu,
 *  GET  {uuid}/pobierz     prywatne pobranie (członek projektu, kontrola SHA-256, no-store).
 * Eksport należy do dokumentu i projektu z URL — UUID z innego projektu/dokumentu = 404 (IDOR).
 */
class ExportController
{
	public static function handle(int $userId, array $project, array $doc, array $rest, string $type): never
	{
		$base = ProjectsController::projectUrl($project, $type . '/' . $doc['uuid'] . '/eksport');

		if ($rest === []) {
			self::index($userId, $project, $doc, $type, $base);
		}

		$export = ExportService::find((int) $project['id'], $rest[0]);

		if (! $export || (int) $export['document_id'] !== (int) $doc['id'] || count($rest) !== 2) {
			ProjectsController::notFound();
		}

		match ($rest[1]) {
			'stan' => EditorApi::json(200, ExportService::state($export)),
			'pobierz' => self::download($userId, $project, $doc, $export),
			'anuluj', 'ponow' => self::action($userId, $project, $export, $rest[1], $base),
			default => ProjectsController::notFound(),
		};
	}

	private static function index(int $userId, array $project, array $doc, string $type, string $base): never
	{
		$errors = [];
		$status = 200;

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);

			try {
				$input = ProjectsController::input(['revision', 'request_token']);
				$export = ExportService::request($userId, $project, $doc, (int) $input['revision'], sanitize_text_field($input['request_token']));
				Router::redirect(add_query_arg('komunikat', 'eksport-zlecony', $base) . '#eksport-' . $export['uuid'], 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					ProjectsController::fromException($e);
				}

				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
			}
		}

		$exports = ExportService::forDocument((int) $project['id'], (int) $doc['id']);

		ProjectsController::renderProject('brainstormer.strategy.export', $userId, $project, $type, [
			'doc' => $doc,
			'type' => $type,
			'typeLabel' => $type === 'ux' ? 'UX Strategy' : 'Marketing Strategy',
			'strategyBase' => ProjectsController::projectUrl($project, $type),
			'exportBase' => $base,
			'exports' => array_map(fn ($e) => $e + ['state' => ExportService::state($e + ['project_id' => $project['id']])], $exports),
			'revisions' => DocumentService::revisions((int) $project['id'], (int) $doc['id']),
			'selected' => (int) ($_POST['revision'] ?? $_GET['rewizja'] ?? $doc['revision_no']),
			'formErrors' => $errors,
			'flash' => ProjectsController::flash(),
			'retention' => ExportService::retentionDays(),
		], $status);
	}

	private static function action(int $userId, array $project, array $export, string $action, string $base): never
	{
		ProjectsController::requirePost();
		ProjectsController::verifyProjectNonce($project);

		try {
			$action === 'anuluj' ? ExportService::cancel($userId, $project, $export) : ExportService::retry($userId, $project, $export);
		} catch (ValidationException $e) {
			ProjectsController::fromException($e);
		}

		Router::redirect(add_query_arg('komunikat', $action === 'anuluj' ? 'eksport-anulowany' : 'eksport-ponowiony', $base) . '#eksport-' . $export['uuid'], 303);
	}

	private static function download(int $userId, array $project, array $doc, array $export): never
	{
		$path = ExportService::file($export);

		if (! $path) {
			Router::render('brainstormer.message', [
				'title' => 'Plik niedostępny',
				'message' => $export['status'] === 'succeeded' ? 'Plik eksportu wygasł albo jego suma kontrolna jest niezgodna — zleć eksport ponownie.' : 'Eksport nie zakończył się powodzeniem — brak pliku do pobrania.',
				'stateType' => 'error',
			], 410);
		}

		Activity::log($userId, 'export.download', 'export', $export['uuid'], (int) $project['id'], []);
		$name = sanitize_file_name(sanitize_title($doc['title']) . '-r' . (int) $export['revision_no'] . '.pdf');

		while (ob_get_level() > 0) {
			ob_end_clean();
		}

		status_header(200);
		header('Content-Type: application/pdf');
		header('Content-Length: ' . filesize($path));
		header('Content-Disposition: attachment; filename="' . $name . '"');
		header('Cache-Control: private, no-store');
		header('X-Content-Type-Options: nosniff');
		header("Content-Security-Policy: default-src 'none'; sandbox");
		header('X-Bstorm-Sha256: ' . $export['sha256']);
		readfile($path);
		exit;
	}
}
