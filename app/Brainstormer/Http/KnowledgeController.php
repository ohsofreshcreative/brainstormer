<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Knowledge\Catalog;
use App\Brainstormer\Knowledge\ConflictService;
use App\Brainstormer\Knowledge\DependencyService;
use App\Brainstormer\Knowledge\EditConflictException;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Knowledge\SourceRefs;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Support\Paging;
use App\Brainstormer\Support\TextDiff;
use App\Brainstormer\Support\ValidationException;

/**
 * Moduł Wiedza projektu (/brainstormer/projekty/{uuid}/wiedza/…). Dostęp do projektu sprawdza
 * ProjectsController (brak odczytu → 404); zapisy: POST + nonce projektu, uprawnienia w serwisach.
 */
class KnowledgeController
{
	/** Wpisów wiedzy na stronę listy. */
	private const PER_PAGE = 100;

	/** Wejście globalne /brainstormer/wiedza — wybór projektu. */
	public static function picker(int $userId): never
	{
		$projects = ProjectRepository::visibleTo($userId, ['status' => 'all']);

		foreach ($projects as &$project) {
			$project['knowledge'] = KnowledgeRepository::statusCounts((int) $project['id']);
		}

		unset($project);

		Router::render('brainstormer.knowledge.picker', ['activeNav' => 'wiedza', 'projects' => $projects]);
	}

	public static function handle(int $userId, array $project, array $rest): never
	{
		$count = count($rest);

		match (true) {
			$rest === [] => self::index($userId, $project),
			$rest === ['nowy'] => self::form($userId, $project, null),
			$rest === ['konflikty'] => self::conflicts($userId, $project),
			$count === 2 && $rest[0] === 'konflikty' => self::conflict($userId, $project, $rest[1]),
			$rest === ['snapshoty'] => self::snapshots($userId, $project),
			$count === 2 && $rest[0] === 'snapshoty' => self::snapshot($userId, $project, $rest[1]),
			$count === 1 => self::show($userId, $project, self::item($project, $rest[0])),
			$count === 2 && $rest[1] === 'edycja' => self::form($userId, $project, self::item($project, $rest[0])),
			$count === 2 && $rest[1] === 'przeglad' => self::review($userId, $project, self::item($project, $rest[0])),
			$count === 2 && $rest[1] === 'porownaj' => self::compare($userId, $project, self::item($project, $rest[0])),
			$count === 2 && $rest[1] === 'konflikt' => self::openConflict($userId, $project, self::item($project, $rest[0])),
			$count === 3 && $rest[1] === 'odlozone' => self::pending($userId, $project, self::item($project, $rest[0]), $rest[2]),
			default => ProjectsController::notFound(),
		};
	}

	private static function index(int $userId, array $project): never
	{
		$filters = [
			'category' => self::pick($_GET['kategoria'] ?? '', Catalog::CATEGORIES),
			'type' => self::pick($_GET['typ'] ?? '', Catalog::TYPES),
			'status' => self::pick($_GET['status'] ?? '', Catalog::STATUSES),
			'q' => isset($_GET['q']) ? mb_substr(sanitize_text_field(wp_unslash($_GET['q'])), 0, 100) : '',
		];
		$pid = (int) $project['id'];
		$paging = Paging::make(KnowledgeRepository::countForProject($pid, $filters), self::PER_PAGE);

		self::render('index', $userId, $project, [
			'items' => KnowledgeRepository::forProject($pid, $filters, $paging['per_page'], $paging['offset']),
			'paging' => $paging,
			'filters' => $filters,
			'filtered' => array_filter($filters) !== [],
			'counts' => KnowledgeRepository::statusCounts($pid),
			'openConflicts' => ConflictService::forProject($pid, 'open'),
			'pendingEdits' => KnowledgeRepository::pendingEdits($pid),
			'staleMarks' => DependencyService::openMarks($pid),
		]);
	}

	private static function form(int $userId, array $project, ?array $item): never
	{
		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			ProjectsController::forbidden('Nie masz uprawnień do edycji wiedzy tego projektu.');
		}

		$errors = [];
		$old = null;
		$status = 200;

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$old = ProjectsController::input(['type', 'category', 'title', 'body', 'confidence', 'evidence_note', 'change_note', 'base_revision']);
			$old['refs'] = array_map('sanitize_text_field', array_map('strval', (array) wp_unslash($_POST['refs'] ?? [])));

			try {
				if ($item === null) {
					$created = KnowledgeService::create($userId, $project, $old);
					Router::redirect(self::url($project, $created['uuid'], 'dodano-wpis'), 303);
				}

				KnowledgeService::update($userId, $project, $item, $old, (int) ($_POST['lock_version'] ?? 0));
				Router::redirect(self::url($project, $item['uuid'], 'nowa-rewizja'), 303);
			} catch (EditConflictException $e) {
				Router::redirect(self::url($project, $item['uuid'] . '/odlozone/' . $e->pendingUuid), 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					ProjectsController::fromException($e);
				}

				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
			}
		}

		$values = $old ?? ($item ? [
			'type' => $item['type'],
			'category' => $item['category'],
			'title' => $item['title'],
			'body' => $item['body'],
			'confidence' => (string) $item['confidence'],
			'evidence_note' => (string) $item['evidence_note'],
			'change_note' => '',
			'refs' => array_column(SourceRefs::forRevision((int) $project['id'], (int) $item['current_revision_id']), 'token'),
		] : [
			'type' => 'hypothesis', 'category' => self::pick($_GET['kategoria'] ?? '', Catalog::CATEGORIES) ?: 'company',
			'title' => '', 'body' => '', 'confidence' => '', 'evidence_note' => '', 'change_note' => '',
			'refs' => array_filter([sanitize_text_field(wp_unslash($_GET['zrodlo'] ?? ''))]),
		]);

		self::render('form', $userId, $project, [
			'item' => $item,
			'values' => $values,
			'refOptions' => SourceRefs::options((int) $project['id']),
			'formErrors' => $errors,
		], $status);
	}

	private static function show(int $userId, array $project, array $item): never
	{
		$pid = (int) $project['id'];

		self::render('show', $userId, $project, [
			'item' => $item,
			'refs' => SourceRefs::forRevision($pid, (int) $item['current_revision_id']),
			'approved' => $item['approved_revision_id'] && (int) $item['approved_revision_id'] !== (int) $item['current_revision_id']
				? KnowledgeRepository::revisionById($pid, (int) $item['approved_revision_id']) : null,
			'revisions' => KnowledgeRepository::revisions($pid, (int) $item['id']),
			'conflicts' => ConflictService::forItem($pid, (int) $item['id']),
			'pendingEdits' => KnowledgeRepository::pendingEdits($pid, (int) $item['id']),
			'dependencies' => DependencyService::forItem($pid, (int) $item['id']),
			'otherItems' => KnowledgeRepository::choices($pid, (int) $item['id']),
			'formErrors' => [],
		]);
	}

	private static function review(int $userId, array $project, array $item): never
	{
		ProjectsController::requirePost();
		ProjectsController::verifyProjectNonce($project);
		$decision = ($_POST['decision'] ?? '') === 'approve' ? 'approve' : 'reject';

		try {
			KnowledgeService::review($userId, $project, $item, $decision, (int) ($_POST['lock_version'] ?? 0), (string) wp_unslash($_POST['review_note'] ?? ''));
		} catch (ValidationException $e) {
			ProjectsController::fromException($e);
		}

		Router::redirect(self::url($project, $item['uuid'], $decision === 'approve' ? 'zatwierdzono' : 'odrzucono'), 303);
	}

	private static function compare(int $userId, array $project, array $item): never
	{
		$pid = (int) $project['id'];
		$latest = (int) $item['revision_no'];
		$to = isset($_GET['do']) ? max(1, min($latest, (int) $_GET['do'])) : $latest;
		$from = isset($_GET['od']) ? max(1, min($latest, (int) $_GET['od'])) : max(1, $to - 1);
		$a = KnowledgeRepository::revision($pid, (int) $item['id'], $from);
		$b = KnowledgeRepository::revision($pid, (int) $item['id'], $to);

		self::render('compare', $userId, $project, [
			'item' => $item,
			'a' => $a,
			'b' => $b,
			'diff' => self::revisionDiff($pid, $a, $b),
			'revisionNumbers' => range($latest, 1),
		]);
	}

	private static function pending(int $userId, array $project, array $item, string $uuid): never
	{
		$pid = (int) $project['id'];
		$pending = KnowledgeRepository::pendingEdit($pid, $uuid);

		if (! $pending || (int) $pending['item_id'] !== (int) $item['id']) {
			ProjectsController::notFound();
		}

		$errors = [];
		$status = 200;

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);

			try {
				if (($_POST['do'] ?? '') === 'discard') {
					KnowledgeService::discardPending($userId, $project, $item, $pending);
					Router::redirect(self::url($project, $item['uuid'], 'odrzucono-odlozony'), 303);
				}

				KnowledgeService::applyPending($userId, $project, $item, $pending, (int) ($_POST['lock_version'] ?? 0));
				Router::redirect(self::url($project, $item['uuid'], 'zastosowano-odlozony'), 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					ProjectsController::fromException($e);
				}

				$errors = ['form' => $e->getMessage()];
				$status = $e->status;
				$item = KnowledgeRepository::find($pid, $item['uuid']);
			}
		}

		$payload = json_decode((string) $pending['payload'], true) ?: [];
		$current = KnowledgeRepository::revisionById($pid, (int) $item['current_revision_id']);
		$proposed = $payload + ['revision_no' => null, 'status' => 'pending', 'id' => 0, 'evidence' => ($payload['refs'] ?? []) ? 'sourced' : 'none'];

		self::render('pending', $userId, $project, [
			'item' => $item,
			'pending' => $pending,
			'payload' => $payload,
			'diff' => self::revisionDiff($pid, $current, $proposed, $payload['refs'] ?? []),
			'base' => $pending['base_revision_id'] ? KnowledgeRepository::revisionById($pid, (int) $pending['base_revision_id']) : null,
			'formErrors' => $errors,
		], $status);
	}

	private static function openConflict(int $userId, array $project, array $item): never
	{
		ProjectsController::requirePost();
		ProjectsController::verifyProjectNonce($project);
		$other = KnowledgeRepository::find((int) $project['id'], sanitize_text_field(wp_unslash($_POST['other'] ?? '')));

		try {
			if (! $other) {
				throw new ValidationException('not_found', 'Wybierz wpis z listy.', 'other');
			}

			$conflict = ConflictService::open($userId, $project, $item, $other, (string) wp_unslash($_POST['description'] ?? ''));
		} catch (ValidationException $e) {
			ProjectsController::fromException($e);
		}

		Router::redirect(self::url($project, 'konflikty/' . $conflict['uuid'], 'zgloszono-konflikt'), 303);
	}

	private static function conflicts(int $userId, array $project): never
	{
		self::render('conflicts', $userId, $project, ['conflicts' => ConflictService::forProject((int) $project['id'])]);
	}

	private static function conflict(int $userId, array $project, string $uuid): never
	{
		$conflict = ConflictService::find((int) $project['id'], $uuid);

		if (! $conflict) {
			ProjectsController::notFound();
		}

		$errors = [];
		$status = 200;
		$old = [];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$old = ProjectsController::input(['resolution', 'note']);

			try {
				ConflictService::resolve($userId, $project, $conflict, sanitize_key($old['resolution']), $old['note']);
				Router::redirect(self::url($project, 'konflikty/' . $conflict['uuid'], 'rozstrzygnieto'), 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					ProjectsController::fromException($e);
				}

				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
				$conflict = ConflictService::find((int) $project['id'], $uuid);
			}
		}

		self::render('conflict', $userId, $project, [
			'conflict' => $conflict,
			'refsA' => SourceRefs::forRevision((int) $project['id'], (int) $conflict['revision_a_id']),
			'refsB' => SourceRefs::forRevision((int) $project['id'], (int) $conflict['revision_b_id']),
			'old' => $old,
			'formErrors' => $errors,
		], $status);
	}

	private static function snapshots(int $userId, array $project): never
	{
		$errors = [];
		$status = 200;

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);

			try {
				$snapshot = SnapshotService::create($userId, $project, (string) wp_unslash($_POST['label'] ?? ''));
				Router::redirect(self::url($project, 'snapshoty/' . $snapshot['uuid'], 'snapshot'), 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					ProjectsController::fromException($e);
				}

				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
			}
		}

		self::render('snapshots', $userId, $project, [
			'snapshots' => SnapshotService::forProject((int) $project['id']),
			'approvedCount' => KnowledgeRepository::statusCounts((int) $project['id'])['approved'] ?? 0,
			'formErrors' => $errors,
		], $status);
	}

	private static function snapshot(int $userId, array $project, string $uuid): never
	{
		$snapshot = SnapshotService::find((int) $project['id'], $uuid);

		if (! $snapshot) {
			ProjectsController::notFound();
		}

		self::render('snapshot', $userId, $project, [
			'snapshot' => $snapshot,
			'items' => SnapshotService::items((int) $project['id'], (int) $snapshot['id']),
			'intact' => SnapshotService::verify((int) $project['id'], $snapshot),
			'strategy' => \App\Brainstormer\Synthesis\StrategySnapshot::extras($snapshot),
		]);
	}

	/** Porównanie dwóch rewizji (albo rewizji z odłożoną wersją): pola, tytuł, treść i źródła. */
	private static function revisionDiff(int $projectId, ?array $a, ?array $b, ?array $bRefTokens = null): array
	{
		if (! $a || ! $b) {
			return [];
		}

		$refsA = SourceRefs::forRevision($projectId, (int) $a['id']);
		$labelsA = array_column($refsA, 'label', 'token');
		$labelsB = $bRefTokens === null ? array_column(SourceRefs::forRevision($projectId, (int) $b['id']), 'label', 'token') : array_fill_keys($bRefTokens, null);

		foreach ($labelsB as $token => $label) {
			$labelsB[$token] = $label ?? $labelsA[$token] ?? self::tokenLabel($projectId, $token);
		}

		$fields = [];

		foreach ([
			'type' => ['Typ', Catalog::TYPES],
			'category' => ['Kategoria', Catalog::CATEGORIES],
			'confidence' => ['Ocena pewności', Catalog::CONFIDENCE],
			'evidence' => ['Evidence', ['sourced' => 'Ze źródłami', 'none' => 'Brak evidence']],
		] as $key => [$label, $map]) {
			$fields[] = [
				'label' => $label,
				'a' => Catalog::label($map, (string) ($a[$key] ?? '')),
				'b' => Catalog::label($map, (string) ($b[$key] ?? '')),
				'changed' => (string) ($a[$key] ?? '') !== (string) ($b[$key] ?? ''),
			];
		}

		return [
			'fields' => $fields,
			'title' => TextDiff::lines((string) $a['title'], (string) $b['title']),
			'body' => TextDiff::lines((string) $a['body'], (string) $b['body']),
			'evidence_note' => TextDiff::lines((string) ($a['evidence_note'] ?? ''), (string) ($b['evidence_note'] ?? '')),
			'refsRemoved' => array_values(array_diff_key($labelsA, $labelsB)),
			'refsAdded' => array_values(array_diff_key($labelsB, $labelsA)),
			'refsKept' => array_values(array_intersect_key($labelsA, $labelsB)),
		];
	}

	private static function tokenLabel(int $projectId, string $token): string
	{
		try {
			$row = SourceRefs::resolve($projectId, [$token])[0];

			return match ($row['ref_kind']) {
				'note' => 'Notatka: ',
				'answer' => 'Odpowiedź Discovery: ',
				'question' => 'Pytanie Discovery: ',
				default => 'Fragment: ',
			} . mb_substr($row['excerpt'], 0, 60);
		} catch (ValidationException) {
			return 'Źródło niedostępne (usunięte lub spoza projektu)';
		}
	}

	private static function item(array $project, string $uuid): array
	{
		$item = KnowledgeRepository::find((int) $project['id'], $uuid);

		if (! $item) {
			ProjectsController::notFound();
		}

		return $item;
	}

	private static function render(string $view, int $userId, array $project, array $data, int $status = 200): never
	{
		ProjectsController::renderProject('brainstormer.knowledge.' . $view, $userId, $project, 'wiedza', $data + [
			'activeNav' => 'wiedza',
			'knowledgeBase' => self::url($project),
			'catalog' => [
				'types' => Catalog::TYPES,
				'typeHints' => Catalog::TYPE_HINTS,
				'categories' => Catalog::CATEGORIES,
				'statuses' => Catalog::STATUSES,
				'confidence' => Catalog::CONFIDENCE,
				'resolutions' => Catalog::CONFLICT_RESOLUTIONS,
				'documents' => Catalog::DOCUMENT_TYPES,
			],
		], $status);
	}

	private static function url(array $project, string $path = '', ?string $message = null): string
	{
		return ProjectsController::projectUrl($project, 'wiedza' . ($path !== '' ? '/' . $path : ''), $message);
	}

	private static function pick(mixed $value, array $allowed): string
	{
		$value = is_string($value) ? sanitize_key(wp_unslash($value)) : '';

		return isset($allowed[$value]) ? $value : '';
	}
}
