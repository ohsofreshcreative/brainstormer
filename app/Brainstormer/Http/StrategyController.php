<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Ai\AiConfig;
use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Ai\ProposalService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Strategy\AssetService;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Strategy\DraftService;
use App\Brainstormer\Strategy\EditorService;
use App\Brainstormer\Strategy\PageAiService;
use App\Brainstormer\Strategy\Template;
use App\Brainstormer\Support\ValidationException;

/**
 * UX Strategy (/brainstormer/projekty/{uuid}/ux/…) i Marketing Strategy (/…/marketing/…) — niezależne raporty tego
 * samego silnika: dokumenty, generowanie (całość/sekcja) przez silnik AI, podgląd i akceptacja propozycji, ręczna
 * poprawka sekcji, historia rewizji, wspólny edytor plansz (etap 11: /{doc}/edytor + JSON pod /{doc}/edytor/…).
 * Dokument innego typu pod adresem typu → 404.
 * Odczyt: członek projektu (obcy → 404 w ProjectsController). Zapis: POST + nonce projektu, uprawnienia w serwisach.
 */
class StrategyController
{
	/** Typ dokumentu → segment adresu i teksty interfejsu (odmiana). */
	public const TYPES = [
		'ux' => ['route' => 'ux', 'label' => 'UX Strategy', 'one' => 'raport UX', 'gen' => 'raportu UX', 'plural' => 'Raporty UX', 'other' => 'Raport marketingowy nie jest potrzebny.'],
		'marketing' => ['route' => 'marketing', 'label' => 'Marketing Strategy', 'one' => 'raport marketingowy', 'gen' => 'raportu marketingowego', 'plural' => 'Raporty marketingowe', 'other' => 'Raport UX nie jest potrzebny.'],
	];

	private static string $type = 'ux';

	public static function picker(int $userId, string $type = 'ux'): never
	{
		self::$type = $type;
		$projects = ProjectRepository::visibleTo($userId, ['status' => 'all']);

		foreach ($projects as &$project) {
			$project['documents_count'] = count(DocumentService::forProject((int) $project['id'], $type));
		}

		unset($project);

		Router::render('brainstormer.strategy.picker', ['activeNav' => $type, 'projects' => $projects] + self::labels());
	}

	public static function handle(int $userId, array $project, array $rest, string $type = 'ux'): never
	{
		self::$type = $type;

		if ($rest === []) {
			self::index($userId, $project);
		}

		$doc = DocumentService::find((int) $project['id'], $rest[0]) ?? ProjectsController::notFound();

		if ($doc['type'] !== $type) {
			ProjectsController::notFound();
		}

		$tail = array_slice($rest, 1);

		match (true) {
			$tail === [] => self::show($userId, $project, $doc),
			$tail === ['historia'] => self::history($userId, $project, $doc),
			count($tail) === 2 && $tail[0] === 'historia' && ctype_digit($tail[1]) => self::revision($userId, $project, $doc, (int) $tail[1]),
			count($tail) === 2 && $tail[0] === 'sekcje' => self::edit($userId, $project, $doc, $tail[1]),
			count($tail) === 2 && $tail[0] === 'generowanie' => self::run($userId, $project, $doc, $tail[1]),
			count($tail) === 3 && $tail[0] === 'historia' && ctype_digit($tail[1]) && $tail[2] === 'przywroc' => self::restore($userId, $project, $doc, (int) $tail[1]),
			$tail === ['edytor'] => self::editor($userId, $project, $doc),
			$tail[0] === 'edytor' => EditorApi::handle($userId, $project, $doc, array_slice($tail, 1)),
			count($tail) === 2 && $tail[0] === 'obraz' => self::image($userId, $project, $tail[1]),
			$tail[0] === 'eksport' => ExportController::handle($userId, $project, $doc, array_slice($tail, 1), self::$type),
			default => ProjectsController::notFound(),
		};
	}

	private static function index(int $userId, array $project): never
	{
		$pid = (int) $project['id'];
		$errors = [];
		$status = 200;
		$old = ['snapshot' => '', 'title' => ''];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$old = array_map('sanitize_text_field', ProjectsController::input(['snapshot', 'title', 'request_token']));

			try {
				$doc = DocumentService::create($userId, $project, $old['snapshot'], $old['title'], $old['request_token'], self::$type);
				Router::redirect(self::url($project, $doc['uuid'], 'ux-utworzono'), 303);
			} catch (ValidationException $e) {
				self::fail($e, $errors, $status);
			}
		}

		$snapshots = SnapshotService::forProject($pid);
		usort($snapshots, fn ($a, $b) => [($b['purpose'] ?? '') === 'strategy', $b['id']] <=> [($a['purpose'] ?? '') === 'strategy', $a['id']]);

		self::render('index', $userId, $project, [
			'documents' => DocumentService::forProject($pid, self::$type),
			'snapshots' => $snapshots,
			'old' => $old,
			'formErrors' => $errors,
			'requestToken' => wp_generate_uuid4(),
			'template' => Template::get(self::$type),
		], $status);
	}

	private static function show(int $userId, array $project, array $doc): never
	{
		$pid = (int) $project['id'];
		$errors = [];
		$status = 200;
		$preselect = sanitize_key(wp_unslash($_GET['sekcja'] ?? ''));
		$old = ['section' => in_array($preselect, Template::keys(Template::get($doc['type'], (int) $doc['template_version'])), true) ? $preselect : 'all', 'snapshot' => $doc['snapshot_uuid']];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$do = sanitize_key(wp_unslash($_POST['do'] ?? ''));

			try {
				if ($do === 'ack') {
					$key = sanitize_key(wp_unslash($_POST['section'] ?? ''));
					DocumentService::acknowledge($userId, $project, $doc, $key);
					Router::redirect(self::url($project, $doc['uuid'], 'ux-przejrzano') . '#s-' . $key, 303);
				}

				if ($do !== 'generate') {
					throw new ValidationException('action_invalid', 'Nieznana akcja.', null, 400);
				}

				$old = array_map('sanitize_text_field', ProjectsController::input(['section', 'snapshot', 'request_token']));
				$run = DraftService::request($userId, $project, $doc, $old['section'], $old['snapshot'], $old['request_token']);
				Router::redirect(self::url($project, $doc['uuid'] . '/generowanie/' . $run['uuid'], 'ux-zlecono'), 303);
			} catch (ValidationException $e) {
				self::fail($e, $errors, $status);
			}
		}

		$snapshots = SnapshotService::forProject($pid);

		self::render('document', $userId, $project, [
			'doc' => $doc,
			'template' => Template::get($doc['type'], (int) $doc['template_version']),
			'refLabels' => DocumentService::refLabels($pid, $doc['content']['sections']),
			'stale' => DocumentService::staleMarks($pid, $doc),
			'pending' => DraftService::pendingBySection($pid, $doc),
			'runs' => DraftService::runs($pid, $doc, 5),
			'ai' => AiConfig::status($pid),
			'snapshots' => $snapshots,
			'newerSnapshot' => ($snapshots[0]['id'] ?? 0) > (int) $doc['knowledge_snapshot_id'] ? $snapshots[0] : null,
			'old' => $old,
			'formErrors' => $errors,
			'requestToken' => wp_generate_uuid4(),
		], $status);
	}

	private static function run(int $userId, array $project, array $doc, string $runUuid): never
	{
		$pid = (int) $project['id'];
		$run = GenerationService::find($pid, $runUuid);

		if (! $run || ! DraftService::runBelongs($run, $doc)) {
			ProjectsController::notFound();
		}

		$errors = [];
		$status = 200;
		$resultsKey = 'bstorm_strategy_' . $userId . '_' . $run['uuid'];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$do = sanitize_key(wp_unslash($_POST['do'] ?? ''));
			$uuid = sanitize_text_field(wp_unslash($_POST['proposal'] ?? ''));
			$all = DraftService::proposals($pid, $doc, (int) $run['id']);

			try {
				if ($do === 'accept_all' || $do === 'accept') {
					$chosen = $do === 'accept_all' ? array_values(array_filter($all, fn ($p) => $p['status'] === 'pending')) : array_values(array_filter($all, fn ($p) => $p['uuid'] === $uuid));

					if ($chosen === []) {
						throw new ValidationException($do === 'accept' ? 'not_found' : 'nothing_pending', $do === 'accept' ? 'Propozycja nie istnieje w tym przebiegu.' : 'Brak oczekujących propozycji w tym przebiegu.', null, $do === 'accept' ? 404 : 409);
					}

					$result = DraftService::accept($userId, $project, $doc, $chosen);
					set_transient($resultsKey, $result['outcomes'], 300);
					$outcomes = array_values($result['outcomes']);
					$message = match (true) {
						in_array('accepted', $outcomes, true) && in_array('conflict', $outcomes, true) => 'ux-czesciowo',
						in_array('accepted', $outcomes, true) => 'ux-zaakceptowano',
						in_array('conflict', $outcomes, true) => 'ux-konflikt',
						default => 'ux-juz',
					};
					Router::redirect(add_query_arg('wynik', '1', self::url($project, $doc['uuid'] . '/generowanie/' . $run['uuid'], $message)), 303);
				}

				if ($do === 'reject') {
					$proposal = collect($all)->firstWhere('uuid', $uuid) ?? throw new ValidationException('not_found', 'Propozycja nie istnieje w tym przebiegu.', null, 404);
					$outcome = DraftService::reject($userId, $project, $doc, $proposal, (string) wp_unslash($_POST['note'] ?? ''));
					Router::redirect(self::url($project, $doc['uuid'] . '/generowanie/' . $run['uuid'], $outcome === 'already' ? 'ux-juz' : 'ux-odrzucono') . '#p-' . $uuid, 303);
				}

				throw new ValidationException('action_invalid', 'Nieznana akcja.', null, 400);
			} catch (ValidationException $e) {
				// Podwójne kliknięcie „Zastosuj wszystkie”: wszystko już rozstrzygnięte — ten sam wynik, bez błędu
				if ($e->errorCode === 'proposal_decided' || ($e->errorCode === 'nothing_pending' && $all !== [])) {
					Router::redirect(self::url($project, $doc['uuid'] . '/generowanie/' . $run['uuid'], 'ux-juz'), 303);
				}

				self::fail($e, $errors, $status);
			}
		}

		$proposals = DraftService::proposals($pid, $doc, (int) $run['id']);
		$reviews = [];

		foreach ($proposals as $p) {
			$reviews[$p['uuid']] = DraftService::review($pid, $doc, $p);
		}

		$outcomes = isset($_GET['wynik']) ? get_transient($resultsKey) : false;

		if ($outcomes !== false) {
			delete_transient($resultsKey);
		}

		self::render('run', $userId, $project, [
			'doc' => $doc,
			'run' => $run,
			'proposals' => $proposals,
			'reviews' => $reviews,
			'refLabels' => DocumentService::refLabels($pid, array_merge(array_column($reviews, 'proposed'), array_column($reviews, 'current'))),
			'outcomes' => is_array($outcomes) ? $outcomes : null,
			'titles' => Template::titles(Template::get($doc['type'], (int) $doc['template_version'])),
			'formErrors' => $errors,
		], $status);
	}

	private static function edit(int $userId, array $project, array $doc, string $key): never
	{
		$pid = (int) $project['id'];
		$section = DocumentService::section($doc['content'], sanitize_key($key)) ?? ProjectsController::notFound();
		$errors = [];
		$status = 200;
		$posted = null;
		$conflict = null;
		$lock = $doc['lock_version'];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$posted = wp_unslash($_POST);

			try {
				DocumentService::saveSection($userId, $project, $doc, $section['key'], $posted, (int) ($posted['lock_version'] ?? 0));
				Router::redirect(self::url($project, $doc['uuid'], 'ux-zapisano') . '#s-' . $section['key'], 303);
			} catch (ValidationException $e) {
				if ($e->errorCode === 'no_changes') {
					Router::redirect(self::url($project, $doc['uuid'], 'bez-zmian') . '#s-' . $section['key'], 303);
				}

				if ($e->errorCode === 'document_changed') {
					// Twoja treść zostaje w formularzu; formularz wskazuje teraz bieżącą wersję — ponowny zapis to świadoma decyzja.
					$fresh = DocumentService::find($pid, $doc['uuid']);
					$freshSection = DocumentService::section($fresh['content'], $section['key']);

					try {
						$mine = \App\Brainstormer\Strategy\SectionForm::apply($section, $posted, DocumentService::refTypes($pid, (int) $doc['knowledge_snapshot_id']));
					} catch (ValidationException) {
						$mine = $section;
					}

					$conflict = ['diff' => DocumentService::diff($freshSection, $mine), 'revision_no' => (int) $fresh['revision_no'], 'author' => $fresh['author']];
					$lock = $fresh['lock_version'];
				}

				self::fail($e, $errors, $status);
			}
		}

		self::render('edit', $userId, $project, [
			'doc' => $doc,
			'section' => $section,
			'posted' => $posted,
			'lock' => $lock,
			'conflict' => $conflict,
			'formErrors' => $errors,
			'refLabels' => DocumentService::refLabels($pid, [$section]),
			'dependencies' => DocumentService::dependencies($pid, $doc, $section['key']),
		], $status);
	}

	private static function editor(int $userId, array $project, array $doc): never
	{
		$canEdit = ProjectPolicy::canEdit($userId, (int) $project['id']);

		self::render('editor', $userId, $project, [
			'doc' => $doc,
			'canEdit' => $canEdit,
			'editor' => EditorService::bootstrap($userId, $project, $doc, $canEdit),
			'ai' => AiConfig::status((int) $project['id']),
			'actions' => \App\Brainstormer\Ai\Prompts::PAGE_ACTIONS,
		]);
	}

	/** Przywrócenie rewizji jako nowej (formularz w podglądzie rewizji; lock_version z formularza). */
	private static function restore(int $userId, array $project, array $doc, int $no): never
	{
		ProjectsController::requirePost();
		ProjectsController::verifyProjectNonce($project);

		try {
			EditorService::restore($userId, $project, $doc, $no, (int) ($_POST['lock_version'] ?? 0));
		} catch (ValidationException $e) {
			if ($e->status === 403 || $e->status === 404) {
				$e->status === 403 ? ProjectsController::fromException($e) : ProjectsController::notFound();
			}

			$revision = DocumentService::revision((int) $project['id'], (int) $doc['id'], $no) ?? ProjectsController::notFound();
			$fresh = DocumentService::find((int) $project['id'], $doc['uuid']);
			self::render('revision', $userId, $project, [
				'doc' => $fresh,
				'revision' => $revision,
				'template' => Template::get($doc['type'], (int) $doc['template_version']),
				'refLabels' => DocumentService::refLabels((int) $project['id'], $revision['content_data']['sections'] ?? []),
				'formErrors' => ['form' => $e->getMessage()],
			], $e->status);
		}

		Router::redirect(self::url($project, $doc['uuid'], 'ux-przywrocono'), 303);
	}

	/** Obraz z materiałów projektu dla bloku image (inline, bez wykonywania treści; tylko członkowie projektu). */
	private static function image(int $userId, array $project, string $versionUuid): never
	{
		// Obraz materiału, a gdy materiał usunięto — kopia przypięta do rewizji (prywatny asset projektu).
		$file = EditorService::imageFile((int) $project['id'], $versionUuid) ?? AssetService::blockImage((int) $project['id'], $versionUuid) ?? ProjectsController::notFound();

		while (ob_get_level() > 0) {
			ob_end_clean();
		}

		status_header(200);
		header('Content-Type: ' . $file['mime']);
		header('Content-Length: ' . filesize($file['path']));
		header("Content-Security-Policy: default-src 'none'; sandbox");
		header('Cache-Control: private, max-age=300');
		header('X-Content-Type-Options: nosniff');
		readfile($file['path']);
		exit;
	}

	private static function history(int $userId, array $project, array $doc): never
	{
		self::render('history', $userId, $project, [
			'doc' => $doc,
			'revisions' => DocumentService::revisions((int) $project['id'], (int) $doc['id']),
		]);
	}

	private static function revision(int $userId, array $project, array $doc, int $no): never
	{
		$revision = DocumentService::revision((int) $project['id'], (int) $doc['id'], $no) ?? ProjectsController::notFound();

		self::render('revision', $userId, $project, [
			'doc' => $doc,
			'revision' => $revision,
			'template' => Template::get($doc['type'], (int) $doc['template_version']),
			'refLabels' => DocumentService::refLabels((int) $project['id'], $revision['content_data']['sections'] ?? []),
		]);
	}

	private static function fail(ValidationException $e, array &$errors, int &$status): void
	{
		if ($e->status === 403) {
			ProjectsController::fromException($e);
		}

		if ($e->status === 404) {
			ProjectsController::notFound();
		}

		$errors = [$e->field ?? 'form' => $e->getMessage()];
		$status = $e->status;
	}

	private static function labels(): array
	{
		$t = self::TYPES[self::$type];

		return ['docType' => self::$type, 'typeLabel' => $t['label'], 'typeOne' => $t['one'], 'typeGen' => $t['gen'], 'typePlural' => $t['plural'], 'typeOther' => $t['other'], 'typeRoute' => $t['route']];
	}

	private static function render(string $view, int $userId, array $project, array $data, int $status = 200): never
	{
		ProjectsController::renderProject('brainstormer.strategy.' . $view, $userId, $project, self::TYPES[self::$type]['route'], $data + self::labels() + [
			'strategyBase' => ProjectsController::projectUrl($project, self::TYPES[self::$type]['route']),
		], $status);
	}

	private static function url(array $project, string $path = '', ?string $message = null): string
	{
		return ProjectsController::projectUrl($project, self::TYPES[self::$type]['route'] . ($path !== '' ? '/' . $path : ''), $message);
	}
}
