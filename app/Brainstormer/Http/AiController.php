<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Ai\AiConfig;
use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Ai\Prompts;
use App\Brainstormer\Ai\ProposalService;
use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Propozycje AI projektu (/brainstormer/projekty/{uuid}/ai/…): stan konfiguracji (bez sekretów), zlecanie,
 * przebiegi z trwałym statusem joba, przegląd propozycji. Odczyt: członek projektu; akcje: POST + nonce + canEdit.
 */
class AiController
{
	public static function handle(int $userId, array $project, array $rest): never
	{
		match (true) {
			$rest === [] => self::index($userId, $project),
			count($rest) === 2 && $rest[0] === 'propozycje' => self::proposal($userId, $project, $rest[1]),
			count($rest) === 1 => self::run($userId, $project, $rest[0]),
			default => ProjectsController::notFound(),
		};
	}

	private static function index(int $userId, array $project): never
	{
		$errors = [];
		$status = 200;
		$old = ['kind' => 'knowledge_synthesis', 'snapshot' => '', 'section' => ''];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$old = array_map('sanitize_text_field', ProjectsController::input(['kind', 'snapshot', 'section', 'request_token']));

			try {
				$run = GenerationService::request($userId, $project, $old['kind'], $old, $old['request_token']);
				Router::redirect(ProjectsController::projectUrl($project, 'ai/' . $run['uuid'], 'zlecono'), 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					ProjectsController::fromException($e);
				}

				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
			}
		}

		$pid = (int) $project['id'];

		ProjectsController::renderProject('brainstormer.ai.index', $userId, $project, 'ai', [
			'ai' => AiConfig::status($pid),
			'kinds' => array_filter(Prompts::KINDS, fn ($k) => ! isset($k['document']) && ! isset($k['page']) && ! isset($k['discovery'])),
			'sections' => Prompts::SECTIONS,
			'snapshots' => SnapshotService::forProject($pid),
			'aiSources' => self::aiSourceCount($pid),
			'runs' => GenerationService::forProject($pid),
			'pending' => ProposalService::forProject($pid, 'pending', 20),
			'proposalCounts' => ProposalService::counts($pid),
			'old' => $old,
			'requestToken' => wp_generate_uuid4(),
			'formErrors' => $errors,
		], $status);
	}

	private static function run(int $userId, array $project, string $uuid): never
	{
		$run = GenerationService::find((int) $project['id'], $uuid);

		if (! $run) {
			ProjectsController::notFound();
		}

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);

			try {
				match ($_POST['do'] ?? '') {
					'cancel' => GenerationService::cancel($userId, $project, $run),
					'retry' => GenerationService::retry($userId, $project, $run),
					default => throw new ValidationException('action_invalid', 'Nieznana akcja.'),
				};
				Router::redirect(ProjectsController::projectUrl($project, 'ai/' . $run['uuid'], $_POST['do'] === 'cancel' ? 'anulowano' : 'ponowiono-ai'), 303);
			} catch (ValidationException $e) {
				ProjectsController::fromException($e);
			}
		}

		ProjectsController::renderProject('brainstormer.ai.run', $userId, $project, 'ai', [
			'run' => $run,
			'kindLabel' => Prompts::KINDS[$run['kind']]['label'] ?? $run['kind'],
			'proposals' => ProposalService::forRun((int) $project['id'], (int) $run['id']),
		]);
	}

	private static function proposal(int $userId, array $project, string $uuid): never
	{
		$proposal = ProposalService::find((int) $project['id'], $uuid);

		if (! $proposal) {
			ProjectsController::notFound();
		}

		$errors = [];
		$status = 200;

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);

			try {
				if (($_POST['do'] ?? '') === 'accept') {
					$edits = [];

					foreach (['title', 'body', 'text', 'category'] as $field) {
						$value = isset($_POST[$field]) ? (string) wp_unslash($_POST[$field]) : null;

						if ($value !== null && $value !== ($proposal['payload_data'][$field] ?? null)) {
							$edits[$field] = $value;
						}
					}

					if (! empty($_POST['session'])) {
						$edits['session'] = sanitize_text_field(wp_unslash($_POST['session']));
					}

					ProposalService::accept($userId, $project, $proposal, $edits);
					Router::redirect(ProjectsController::projectUrl($project, 'ai/propozycje/' . $proposal['uuid'], 'zaakceptowano'), 303);
				}

				if (($_POST['do'] ?? '') === 'reject') {
					ProposalService::reject($userId, $project, $proposal, (string) wp_unslash($_POST['note'] ?? ''));
					Router::redirect(ProjectsController::projectUrl($project, 'ai/propozycje/' . $proposal['uuid'], 'odrzucono-propozycje'), 303);
				}

				throw new ValidationException('action_invalid', 'Nieznana akcja.');
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					ProjectsController::fromException($e);
				}

				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
				$proposal = ProposalService::find((int) $project['id'], $uuid);
			}
		}

		ProjectsController::renderProject('brainstormer.ai.proposal', $userId, $project, 'ai', [
			'proposal' => $proposal,
			'review' => ProposalService::review($project, $proposal),
			'kindLabel' => Prompts::KINDS[$proposal['kind']]['label'] ?? $proposal['kind'],
			'appliesIn' => Prompts::KINDS[$proposal['kind']]['applies_in'] ?? null,
			'formErrors' => $errors,
			'canDecide' => ProjectPolicy::canEdit($userId, (int) $project['id']) && $project['status'] === 'active',
			'sessions' => $proposal['target_type'] === 'discovery_question' ? \App\Brainstormer\Discovery\DiscoveryService::forProject((int) $project['id']) : [],
			'appliedSession' => $proposal['target_type'] === 'discovery_question' && $proposal['applied_ref'] ? \App\Brainstormer\Discovery\DiscoveryService::sessionOfQuestion((int) $project['id'], $proposal['applied_ref']) : null,
		], $status);
	}

	private static function aiSourceCount(int $projectId): int
	{
		global $wpdb;

		return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . Tables::name('sources') . " WHERE project_id = %d AND status = 'active' AND ai_allowed = 1", $projectId));
	}
}
