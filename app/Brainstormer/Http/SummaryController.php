<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Ai\AiConfig;
use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Discovery\SummaryService;
use App\Brainstormer\Export\ExportService;
use App\Brainstormer\Export\Renderer;
use App\Brainstormer\Strategy\AssetService;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/** /projekty/{p}/discovery/podsumowanie — notatki → AI → strony A4 z tłem → PDF dla klienta. */
final class SummaryController
{
	public static function handle(int $userId, array $project): never
	{
		$pid = (int) $project['id'];
		$canEdit = ProjectPolicy::canEdit($userId, $pid) && $project['status'] !== 'archived';
		$errors = [];
		$status = 200;

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$do = sanitize_key(wp_unslash($_POST['do'] ?? ''));

			try {
				match ($do) {
					'generate' => SummaryService::generate($userId, $project, (string) wp_unslash($_POST['notes'] ?? ''), (string) ($_POST['request_token'] ?? '')),
					'save' => SummaryService::save($userId, $project, wp_unslash($_POST)),
					'upload' => SummaryService::uploadBackground($userId, $project, $_FILES['file'] ?? [], (string) ($_POST['slot'] ?? '')),
					default => throw new ValidationException('action_invalid', 'Nieznana akcja.'),
				};

				$message = ['generate' => 'podsumowanie-generowane', 'save' => 'podsumowanie-zapisane', 'upload' => 'tlo-dodane'][$do];
				Router::redirect(ProjectsController::projectUrl($project, 'discovery/podsumowanie', $message) . ($do === 'generate' ? '' : '#strony'), 303);
			} catch (ValidationException $e) {
				$errors[$e->field ?? 'form'] = $e->getMessage();
				$status = $e->status;
			}
		}

		$summary = SummaryService::get($pid);
		$run = $summary['run'] !== '' ? self::run($pid, $summary['run']) : null;

		ProjectsController::renderProject('brainstormer.discovery.summary', $userId, $project, 'discovery', [
			'summary' => $summary,
			'notes' => isset($_POST['notes']) ? sanitize_textarea_field(wp_unslash($_POST['notes'])) : ($summary['notes'] !== '' ? $summary['notes'] : self::defaultNotes($pid)),
			'running' => $run && in_array($run['job_status'] ?? $run['status'], ['queued', 'running'], true),
			'failed' => $run && ($run['job_status'] ?? $run['status']) === 'failed' ? $run : null,
			'canEdit' => $canEdit,
			'ai' => AiConfig::status($pid),
			'backgrounds' => AssetService::library($pid),
			'assetUrl' => fn ($uuid) => ProjectsController::projectUrl($project, 'zasoby/' . $uuid),
			'pdfUrl' => ProjectsController::projectUrl($project, 'discovery/podsumowanie/pdf'),
			'css' => SummaryService::css(),
			'requestToken' => wp_generate_uuid4(),
			'formErrors' => $errors,
		], $status);
	}

	/** PDF renderowany od razu (kilka sekund) tym samym izolowanym rendererem co raporty; pobranie pliku. */
	public static function pdf(int $userId, array $project): never
	{
		if (! ProjectPolicy::canView($userId, (int) $project['id'])) {
			ProjectsController::notFound();
		}

		$summary = SummaryService::get((int) $project['id']);

		if (empty($summary['doc']['pages'])) {
			Router::redirect(ProjectsController::projectUrl($project, 'discovery/podsumowanie'), 303);
		}

		$dir = ExportService::tmpRoot() . '/summary-' . wp_generate_uuid4();
		wp_mkdir_p($dir);
		chmod($dir, 0700);

		try {
			$renderer = Renderer::locate();
			file_put_contents($dir . '/input.html', SummaryService::pdfHtml($project, $summary));
			file_put_contents($dir . '/job.json', wp_json_encode([
				'chrome' => $renderer['chrome'], 'expected_version' => $renderer['version'], 'timeout_ms' => (int) round(Renderer::timeout() * 1000),
				'width' => 794, 'height' => 1123, 'overflow_limit' => 2,
			]));
			Renderer::run($renderer, $dir, (int) ceil(Renderer::timeout()) + 10, fn () => true);
			$result = json_decode((string) @file_get_contents($dir . '/result.json'), true) ?: [];

			if (($result['status'] ?? '') === 'overflow') {
				$pages = implode(', ', array_column($result['overflow'], 'id'));
				throw new ValidationException('overflow', 'Treść nie mieści się na stronie: ' . $pages . '. Skróć ją albo przenieś sekcję na nową stronę.', null, 422);
			}

			if (($result['status'] ?? '') !== 'ok' || ! is_file($dir . '/output.pdf')) {
				throw new ValidationException('pdf_failed', 'Nie udało się przygotować PDF (' . ($result['status'] ?? 'błąd renderera') . ').', null, 500);
			}

			while (ob_get_level() > 0) {
				ob_end_clean();
			}

			$name = sanitize_file_name('podsumowanie-warsztatu-' . $project['name'] . '.pdf');
			status_header(200);
			header('Content-Type: application/pdf');
			header('Content-Disposition: attachment; filename="' . $name . '"');
			header('Content-Length: ' . filesize($dir . '/output.pdf'));
			header('Cache-Control: private, no-store');
			header('X-Content-Type-Options: nosniff');
			readfile($dir . '/output.pdf');
			self::cleanup($dir);
			exit;
		} catch (\App\Brainstormer\Export\ExportError | ValidationException $e) {
			self::cleanup($dir);
			Router::redirect(add_query_arg('pdf_blad', rawurlencode($e->getMessage()), ProjectsController::projectUrl($project, 'discovery/podsumowanie')) . '#strony', 303);
		}
	}

	/** Domyślnie podpowiadamy odpowiedzi z warsztatu (pytanie → odpowiedź), żeby nie trzeba było ich przepisywać. */
	private static function defaultNotes(int $projectId): string
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT q.text AS q, a.text AS a, sec.title AS s FROM ' . Tables::name('discovery_questions') . ' q
			JOIN ' . Tables::name('discovery_answers') . ' a ON a.id = (SELECT MAX(id) FROM ' . Tables::name('discovery_answers') . ' WHERE question_id = q.id)
			LEFT JOIN ' . Tables::name('discovery_sections') . " sec ON sec.id = q.section_id
			WHERE q.project_id = %d AND q.status = 'active' AND a.state = 'answered' ORDER BY sec.position, q.id LIMIT 300",
			$projectId
		), ARRAY_A) ?: [];

		$out = [];
		$last = null;

		foreach ($rows as $r) {
			if ($r['s'] !== $last) {
				$out[] = "\n" . ($r['s'] ?: 'Inne');
				$last = $r['s'];
			}

			$out[] = '- ' . $r['q'] . ' → ' . $r['a'];
		}

		$session = $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . Tables::name('discovery_sessions') . ' WHERE project_id = %d ORDER BY id LIMIT 1', $projectId));
		$notes = $session ? \App\Brainstormer\Discovery\LiveService::workshopNotes((int) $session) : [];

		if ($notes) {
			$out[] = "\nNotatki z warsztatu";

			foreach ($notes as $n) {
				$out[] = '- ' . $n['body'];
			}
		}

		return trim(implode("\n", $out));
	}

	private static function run(int $projectId, string $uuid): ?array
	{
		global $wpdb;

		return $wpdb->get_row($wpdb->prepare(
			'SELECT r.uuid, r.status, r.error_message, j.status AS job_status FROM ' . Tables::name('generation_runs') . ' r
			LEFT JOIN ' . Tables::name('jobs') . ' j ON j.project_id = r.project_id AND j.idempotency_key = r.job_key WHERE r.project_id = %d AND r.uuid = %s',
			$projectId, $uuid
		), ARRAY_A) ?: null;
	}

	private static function cleanup(string $dir): void
	{
		foreach (['input.html', 'job.json', 'result.json', 'output.pdf', 'stdout.log', 'stderr.log'] as $f) {
			@unlink($dir . '/' . $f);
		}

		if (is_dir($dir . '/tmp')) {
			exec('/bin/rm -rf ' . escapeshellarg($dir . '/tmp'));
		}

		@rmdir($dir);
	}
}
