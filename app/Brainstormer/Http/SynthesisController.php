<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Knowledge\Catalog;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\SourceRefs;
use App\Brainstormer\Synthesis\ReviewService;
use App\Brainstormer\Synthesis\StrategySnapshot;
use App\Brainstormer\Synthesis\SynthesisService;
use App\Brainstormer\Support\ValidationException;

/**
 * Synteza Discovery i przegląd propozycji wiedzy (/brainstormer/projekty/{uuid}/synteza/…).
 * Odczyt: członek projektu (ProjectsController → 404 dla obcych). Zapis: POST + nonce projektu, uprawnienia w serwisach.
 */
class SynthesisController
{
	public static function handle(int $userId, array $project, array $rest): never
	{
		$count = count($rest);

		match (true) {
			$rest === [] => self::index($userId, $project),
			$rest === ['snapshot'] => self::snapshot($userId, $project),
			$count === 1 => self::run($userId, $project, self::findRun($project, $rest[0])),
			$count === 2 => self::edit($userId, $project, self::findRun($project, $rest[0]), $rest[1]),
			default => ProjectsController::notFound(),
		};
	}

	private static function index(int $userId, array $project): never
	{
		$pid = (int) $project['id'];
		$errors = [];
		$status = 200;
		$selected = [];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$selected = array_map('sanitize_text_field', array_map('strval', (array) wp_unslash($_POST['sessions'] ?? [])));

			try {
				$run = SynthesisService::build($userId, $project, $selected, sanitize_text_field(wp_unslash($_POST['request_token'] ?? '')));
				Router::redirect(self::url($project, $run['uuid'], 'synteza-gotowa'), 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					ProjectsController::fromException($e);
				}

				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
			}
		}

		$runs = SynthesisService::forProject($pid);

		foreach ($runs as &$r) {
			$r['counts'] = SynthesisService::statusCounts($pid, (int) $r['id']);
		}

		unset($r);

		self::render('index', $userId, $project, [
			'sessions' => DiscoveryService::forProject($pid),
			'selectedSessions' => $selected,
			'runs' => $runs,
			'formErrors' => $errors,
			'requestToken' => wp_generate_uuid4(),
		], $status);
	}

	private static function run(int $userId, array $project, array $run): never
	{
		$pid = (int) $project['id'];
		$errors = [];
		$status = 200;
		$resultsKey = 'bstorm_synth_' . $userId . '_' . $run['uuid'];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$versions = array_map('intval', (array) wp_unslash($_POST['versions'] ?? []));
			$notes = array_map('strval', (array) wp_unslash($_POST['notes'] ?? []));
			$single = explode(':', sanitize_text_field(wp_unslash($_POST['single'] ?? '')), 2);
			$action = count($single) === 2 ? sanitize_key($single[0]) : sanitize_key(wp_unslash($_POST['action_type'] ?? ''));
			$uuid = count($single) === 2 ? $single[1] : sanitize_text_field(wp_unslash($_POST['proposal'] ?? ''));

			try {
				if (in_array($action, ['batch_accept', 'batch_reject'], true)) {
					$results = ReviewService::batch($userId, $project, $run, $action === 'batch_accept' ? 'accept' : 'reject', (array) wp_unslash($_POST['selected'] ?? []), $versions, (string) wp_unslash($_POST['note'] ?? ''), $notes);
					set_transient($resultsKey, $results, 300);
					Router::redirect(add_query_arg('wynik', '1', self::url($project, $run['uuid'])) . self::filterQuery('&'), 303);
				}

				$proposal = self::findProposal($project, $run, $uuid);
				$version = isset($versions[$uuid]) ? (int) $versions[$uuid] : (isset($_POST['version']) ? (int) $_POST['version'] : null);
				$note = $notes[$uuid] ?? (string) wp_unslash($_POST['note'] ?? '');
				$message = match ($action) {
					'accept' => ['accepted' => $proposal['kind'] === 'followup' ? 'synteza-pytanie' : 'synteza-zaakceptowano', 'already' => 'synteza-juz', 'conflict' => 'synteza-konflikt'][ReviewService::accept($userId, $project, $proposal, $version)['outcome']],
					'reject' => ReviewService::reject($userId, $project, $proposal, $note, $version)['outcome'] === 'already' ? 'synteza-juz' : 'synteza-odrzucono',
					'rebase' => (ReviewService::rebase($userId, $project, $proposal) ? 'synteza-odswiezono' : null),
					default => throw new ValidationException('action_invalid', 'Nieznana akcja.', null, 400),
				};

				Router::redirect(self::url($project, $run['uuid'], $message) . self::filterQuery('&') . '#p-' . $proposal['uuid'], 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					ProjectsController::fromException($e);
				}

				$errors = ['form' => $e->getMessage(), 'proposal' => $uuid];
				$status = $e->status;
			}
		}

		$kind = self::pick($_GET['rodzaj'] ?? '', SynthesisService::KINDS);
		$filterStatus = self::pick($_GET['status'] ?? '', SynthesisService::STATUSES);
		$proposals = SynthesisService::proposals($pid, (int) $run['id'], $kind, $filterStatus);

		foreach ($proposals as &$p) {
			$p['provenance'] = SynthesisService::provenance($pid, $p);
			$p['target'] = $p['target_item_id'] ? KnowledgeRepository::findById($pid, (int) $p['target_item_id']) : null;
			$p['base'] = $p['base_revision_id'] ? KnowledgeRepository::revisionById($pid, (int) $p['base_revision_id']) : null;
		}

		unset($p);

		$results = null;

		if (isset($_GET['wynik'])) {
			$results = get_transient($resultsKey) ?: null;
			delete_transient($resultsKey);
		}

		self::render('run', $userId, $project, [
			'run' => $run,
			'isLatest' => (SynthesisService::latest($pid)['id'] ?? 0) === $run['id'],
			'proposals' => $proposals,
			'counts' => SynthesisService::statusCounts($pid, (int) $run['id']),
			'filters' => ['rodzaj' => $kind, 'status' => $filterStatus],
			'batchResults' => $results,
			'formErrors' => $errors,
		], $status);
	}

	private static function edit(int $userId, array $project, array $run, string $uuid): never
	{
		$pid = (int) $project['id'];
		$proposal = self::findProposal($project, $run, $uuid);

		if (! ProjectPolicy::canEdit($userId, $pid)) {
			ProjectsController::forbidden('Nie masz uprawnień do edycji propozycji syntezy.');
		}

		$errors = [];
		$status = 200;
		$values = ['type' => $proposal['type'], 'category' => $proposal['category'], 'title' => $proposal['title'], 'body' => $proposal['body'], 'refs' => $proposal['refs_data']];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$input = array_intersect_key(ProjectsController::input(['type', 'category', 'title', 'body']), array_filter(['type' => isset($_POST['type']), 'category' => isset($_POST['category']), 'title' => isset($_POST['title']), 'body' => isset($_POST['body'])]));

			if (isset($_POST['refs_present'])) {
				$input['refs'] = array_map('sanitize_text_field', array_map('strval', (array) wp_unslash($_POST['refs'] ?? [])));
			}
			$values = $input + $values;

			try {
				ReviewService::edit($userId, $project, $proposal, $input, (int) ($_POST['version'] ?? 0));
				Router::redirect(self::url($project, $run['uuid'], 'synteza-zapisano') . '#p-' . $proposal['uuid'], 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					ProjectsController::fromException($e);
				}

				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
			}
		}

		$current = [];

		foreach (SynthesisService::provenance($pid, $proposal) as $ref) {
			$current[$ref['token']] = $ref['label'];
		}

		self::render('edit', $userId, $project, [
			'run' => $run,
			'proposal' => $proposal,
			'values' => $values,
			'refOptions' => ['Źródła propozycji' => $current] + SourceRefs::options($pid),
			'formErrors' => $errors,
		], $status);
	}

	private static function snapshot(int $userId, array $project): never
	{
		ProjectsController::requirePost();
		ProjectsController::verifyProjectNonce($project);
		$pid = (int) $project['id'];
		$run = SynthesisService::find($pid, sanitize_text_field(wp_unslash($_POST['run'] ?? '')));

		try {
			$snapshot = StrategySnapshot::create($userId, $project, $run, (string) wp_unslash($_POST['label'] ?? ''));
		} catch (ValidationException $e) {
			if ($e->status === 403) {
				ProjectsController::fromException($e);
			}

			Router::redirect(($run ? self::url($project, $run['uuid'], 'synteza-brak-wiedzy') : self::url($project, '', 'synteza-brak-wiedzy')), 303);
		}

		Router::redirect(ProjectsController::projectUrl($project, 'wiedza/snapshoty/' . $snapshot['uuid'], 'snapshot-strategia'), 303);
	}

	private static function findRun(array $project, string $uuid): array
	{
		return SynthesisService::find((int) $project['id'], $uuid) ?? ProjectsController::notFound();
	}

	private static function findProposal(array $project, array $run, string $uuid): array
	{
		$proposal = SynthesisService::proposal((int) $project['id'], $uuid);

		if (! $proposal || (int) $proposal['run_id'] !== (int) $run['id']) {
			ProjectsController::notFound();
		}

		return $proposal;
	}

	private static function render(string $view, int $userId, array $project, array $data, int $status = 200): never
	{
		ProjectsController::renderProject('brainstormer.synthesis.' . $view, $userId, $project, 'synteza', $data + [
			'synthesisBase' => self::url($project),
			'catalog' => [
				'types' => Catalog::TYPES,
				'typeHints' => Catalog::TYPE_HINTS,
				'categories' => Catalog::CATEGORIES,
				'kinds' => SynthesisService::KINDS,
				'statuses' => SynthesisService::STATUSES,
				'flags' => SynthesisService::FLAGS,
			],
		], $status);
	}

	private static function url(array $project, string $path = '', ?string $message = null): string
	{
		return ProjectsController::projectUrl($project, 'synteza' . ($path !== '' ? '/' . $path : ''), $message);
	}

	private static function filterQuery(string $glue): string
	{
		$query = array_filter([
			'rodzaj' => self::pick($_GET['rodzaj'] ?? '', SynthesisService::KINDS),
			'status' => self::pick($_GET['status'] ?? '', SynthesisService::STATUSES),
		]);

		return $query ? $glue . http_build_query($query) : '';
	}

	private static function pick(mixed $value, array $allowed): string
	{
		$value = is_string($value) ? sanitize_key(wp_unslash($value)) : '';

		return isset($allowed[$value]) ? $value : '';
	}
}
