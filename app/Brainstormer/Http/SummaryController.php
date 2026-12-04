<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Ai\AiConfig;
use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Discovery\SummaryService;
use App\Brainstormer\Strategy\AssetService;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/** /projekty/{p}/discovery/podsumowanie — notatki → AI → strony A4 z tłem → wersja do druku (PDF z przeglądarki). */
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
			'pdfName' => sanitize_file_name('podsumowanie-warsztatu-' . $project['name'] . '.pdf'),
			'css' => SummaryService::css(),
			'requestToken' => wp_generate_uuid4(),
			'formErrors' => $errors,
		], $status);
	}

	/** Wersja do druku stron A4 — PDF zapisuje przeglądarka (okno drukowania otwiera się samo). */
	public static function pdf(int $userId, array $project): never
	{
		if (! ProjectPolicy::canView($userId, (int) $project['id'])) {
			ProjectsController::notFound();
		}

		$summary = SummaryService::get((int) $project['id']);

		if (empty($summary['doc']['pages'])) {
			Router::redirect(ProjectsController::projectUrl($project, 'discovery/podsumowanie'), 303);
		}

		while (ob_get_level() > 0) {
			ob_end_clean();
		}

		status_header(200);
		header('Content-Type: text/html; charset=utf-8');
		header('Cache-Control: private, no-store');
		header('X-Content-Type-Options: nosniff');
		// ?tryb=pdf — czysty dokument dla generatora PDF w przeglądarce (bez paska i automatycznego drukowania).
		echo SummaryService::printHtml($project, $summary, ($_GET['tryb'] ?? '') !== 'pdf');
		exit;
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
}
