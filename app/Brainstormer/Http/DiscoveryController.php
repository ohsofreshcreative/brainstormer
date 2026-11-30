<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Ai\AiConfig;
use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Discovery\AnswerConflictException;
use App\Brainstormer\Discovery\AnswerService;
use App\Brainstormer\Discovery\Catalog;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Discovery\ExportService;
use App\Brainstormer\Discovery\Gaps;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Support\ValidationException;

/**
 * Discovery Studio (/brainstormer/projekty/{uuid}/discovery/…). Odczyt: członek projektu (viewer bez formularzy);
 * zapisy: POST + nonce projektu, uprawnienia i blokady wersji w serwisach domenowych. Sesja/pytanie/eksport
 * spoza projektu → 404. Działa bez FigJam: cały stan jest w bazie aplikacji.
 */
class DiscoveryController
{
	public static function picker(int $userId): never
	{
		$projects = ProjectRepository::visibleTo($userId, ['status' => 'all']);

		foreach ($projects as &$project) {
			$project['sessions'] = DiscoveryService::forProject((int) $project['id']);
		}

		unset($project);

		Router::render('brainstormer.discovery.picker', ['activeNav' => 'discovery', 'projects' => $projects]);
	}

	public static function handle(int $userId, array $project, array $rest): never
	{
		if ($rest === []) {
			self::index($userId, $project);
		}

		if ($rest === ['podsumowanie']) {
			SummaryController::handle($userId, $project);
		}

		if ($rest === ['podsumowanie', 'pdf']) {
			SummaryController::pdf($userId, $project);
		}

		$session = DiscoveryService::find((int) $project['id'], $rest[0]);

		if (! $session) {
			ProjectsController::notFound();
		}

		$sub = array_slice($rest, 1);
		$count = count($sub);

		match (true) {
			$sub === [] => self::session($userId, $project, $session),
			$sub === ['live'] => self::live($userId, $project, $session),
			$sub === ['czat'] => self::chat($userId, $project, $session),
			$sub === ['notatki'] => self::workshopNote($userId, $project, $session),
			$sub === ['odpowiedz'] => self::answerJson($userId, $project, $session),
			$sub === ['edycja'] => self::edit($userId, $project, $session),
			$sub === ['warsztat'] => self::workshop($userId, $project, $session),
			$sub === ['duplikuj'] => self::duplicate($userId, $project, $session),
			$sub === ['ai'] => self::generate($userId, $project, $session),
			$sub === ['pytania', 'nowe'] => self::question($userId, $project, $session, null),
			$count === 2 && $sub[0] === 'pytania' => self::question($userId, $project, $session, self::questionOr404($project, $session, $sub[1])),
			$sub === ['eksport'] => self::exports($userId, $project, $session),
			($sub[0] ?? '') === 'figjam' => FigjamController::handle($userId, $project, $session, array_slice($sub, 1)),
			$count === 2 && $sub[0] === 'eksport' => self::export($userId, $project, $session, $sub[1], false),
			$count === 3 && $sub[0] === 'eksport' && $sub[2] === 'pobierz' => self::export($userId, $project, $session, $sub[1], true),
			default => ProjectsController::notFound(),
		};
	}

	/**
	 * Uproszczony ekran Discovery: jeden warsztat na projekt (tworzony automatycznie z domyślnymi sekcjami),
	 * sekcje z pytaniami generowanymi przez AI z briefu i materiałów, edycja w miejscu i eksport do FigJam.
	 * Starsze adresy sesji (/discovery/{uuid}/…) nadal działają.
	 */
	/** /projekty/{p}/koncepcja — warsztat koncepcyjny przed umową (ten sam ekran i mechanizmy co Discovery). */
	public static function concept(int $userId, array $project): never
	{
		self::index($userId, $project, 'concept');
	}

	private static function index(int $userId, array $project, string $kind = 'discovery'): never
	{
		$pid = (int) $project['id'];
		$canEdit = ProjectPolicy::canEdit($userId, $pid) && $project['status'] !== 'archived';
		$session = self::primary($userId, $project, $canEdit, $kind);
		$path = Catalog::KINDS[$kind]['path'];
		$errors = [];
		$status = 200;

		if ($session && ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$do = sanitize_key(wp_unslash($_POST['do'] ?? ''));
			$sectionUuid = sanitize_text_field(wp_unslash($_POST['section'] ?? ''));
			$text = (string) wp_unslash($_POST['text'] ?? '');
			$anchor = '';

			try {
				$question = isset($_POST['question']) ? self::questionOr404($project, $session, sanitize_text_field(wp_unslash($_POST['question']))) : null;
				$set = (int) DiscoveryService::find($pid, $session['uuid'])['set_version'];

				$runMode = \App\Brainstormer\Discovery\LiveService::runMode($session);

				if ($runMode && in_array($do, ['generate', 'question_save', 'question_delete', 'section_add', 'section_rename', 'section_delete'], true)) {
					throw new ValidationException('workshop_running', 'Warsztat jest w toku — wróć do przygotowania, żeby generować i edytować pytania.', null, 409);
				}

				$message = match ($do) {
					'generate' => self::generatePlan($userId, $project, $session, $sectionUuid, Catalog::KINDS[$kind]['generator']),
					'question_add' => (function () use ($userId, $project, $session, $sectionUuid, $text, $set, &$anchor) {
						$anchor = '#s-' . $sectionUuid;
						DiscoveryService::addQuestion($userId, $project, $session, ['text' => $text, 'category' => 'company', 'section' => $sectionUuid], 'manual', null, $set);

						return 'pytanie-dodane';
					})(),
					'question_save' => (function () use ($userId, $project, $session, $question, $text, &$anchor) {
						$q = self::need($question);
						$anchor = '#q-' . $q['uuid'];
						$r = DiscoveryService::updateQuestion($userId, $project, $session, $q, ['text' => $text, 'category' => $q['category'], 'help' => (string) $q['help'], 'section' => (string) $q['section_uuid']], (int) ($_POST['lock_version'] ?? 0));

						return $r['changed'] ? 'pytanie-zapisane' : 'bez-zmian';
					})(),
					'question_delete' => (function () use ($userId, $project, $session, $question, $set) {
						DiscoveryService::setQuestionStatus($userId, $project, $session, self::need($question), false, $set);

						return 'pytanie-usuniete-krotko';
					})(),
					'section_add' => (function () use ($userId, $project, $session, $text, $set) {
						DiscoveryService::addSection($userId, $project, $session, $text, $set);

						return 'sekcja-zapisana';
					})(),
					'section_rename' => (function () use ($userId, $project, $session, $sectionUuid, $text, $set, &$anchor) {
						$anchor = '#s-' . $sectionUuid;
						DiscoveryService::renameSection($userId, $project, $session, $sectionUuid, $text, $set);

						return 'sekcja-zapisana';
					})(),
					'section_delete' => (function () use ($userId, $project, $session, $sectionUuid, $set) {
						DiscoveryService::deleteSection($userId, $project, $session, $sectionUuid, $set);

						return 'sekcja-usunieta';
					})(),
					'figjam' => self::approveForExport($userId, $project, $session),
					'mode' => (function () use ($session) {
						\App\Brainstormer\Discovery\LiveService::setRunMode($session, ($_POST['mode'] ?? '') === 'run');

						return ($_POST['mode'] ?? '') === 'run' ? 'warsztat-rozpoczety' : 'warsztat-przygotowanie';
					})(),
					'industry' => (function () use ($pid, &$anchor) {
						\App\Brainstormer\Cases\CaseService::setIndustry($pid, (string) wp_unslash($_POST['industry'] ?? ''));
						$anchor = '#realizacje';

						return 'zapisano';
					})(),
					default => throw new ValidationException('action_invalid', 'Nieznana akcja.'),
				};

				Router::redirect(ProjectsController::projectUrl($project, $path, $message) . $anchor, 303);
			} catch (ValidationException $e) {
				self::forbiddenOr($e);
				$errors = ['form' => $e->getMessage()];
				$status = $e->status;
				$session = DiscoveryService::find($pid, $session['uuid']) ?? $session;
			}
		}

		$runs = $session ? self::planRuns($pid, $session) : ['active' => [], 'failed' => null];

		ProjectsController::renderProject('brainstormer.discovery.home', $userId, $project, $kind === 'concept' ? 'koncepcja' : 'discovery', [
			'kind' => $kind,
			'runMode' => $session ? \App\Brainstormer\Discovery\LiveService::runMode($session) : false,
			'cases' => $kind === 'concept' ? \App\Brainstormer\Cases\CaseService::forProject($project) : null,
			'session' => $session,
			'sections' => $session ? DiscoveryService::sections((int) $session['id']) : [],
			'questions' => $session ? DiscoveryService::questions((int) $session['id']) : [],
			'canEdit' => $canEdit,
			'ai' => AiConfig::status($pid),
			'activeRuns' => $runs['active'],
			'failedRun' => $runs['failed'],
			'figjamUrl' => $session ? self::url($project, $session, 'figjam') : null,
			'inputs' => [
				'brief' => trim((string) $project['brief']) !== '',
				'notes' => count(\App\Brainstormer\Projects\NoteService::forProject($pid)),
				'files' => count(array_filter(\App\Brainstormer\Sources\SourceRepository::forProject($pid), fn ($s) => (int) $s['ai_allowed'] === 1)),
			],
			'requestToken' => wp_generate_uuid4(),
			'liveUrl' => $session ? self::url($project, $session, 'live') : null,
			'chatUrl' => $session ? self::url($project, $session, 'czat') : null,
			'answerUrl' => $session ? self::url($project, $session, 'odpowiedz') : null,
			'stamp' => $session ? \App\Brainstormer\Discovery\LiveService::stamp((int) $session['id']) : '',
			'notesUrl' => $session ? self::url($project, $session, 'notatki') : null,
			'workshopNotes' => $session ? \App\Brainstormer\Discovery\LiveService::workshopNotes((int) $session['id']) : [],
			'answerNotes' => $session ? \App\Brainstormer\Discovery\LiveService::notes((int) $session['id']) : [],
			'me' => $userId,
			'formErrors' => $errors,
		], $status);
	}

	/** Polling wspólnej pracy: obecność, odcisk stanu i nowe wiadomości czatu (GET ?po=&pole=). */
	private static function live(int $userId, array $project, array $session): never
	{
		EditorApi::json(200, \App\Brainstormer\Discovery\LiveService::poll(
			$userId, $project, $session,
			absint($_GET['po'] ?? 0),
			sanitize_text_field(wp_unslash($_GET['pole'] ?? ''))
		));
	}

	private static function chat(int $userId, array $project, array $session): never
	{
		$body = self::jsonBody($project, false);

		try {
			EditorApi::json(200, \App\Brainstormer\Discovery\LiveService::send($userId, $project, $session, (string) ($body['body'] ?? '')));
		} catch (ValidationException $e) {
			EditorApi::json($e->status, ['code' => $e->errorCode, 'message' => $e->getMessage()]);
		}
	}

	private static function workshopNote(int $userId, array $project, array $session): never
	{
		$body = self::jsonBody($project, true);

		try {
			if (! empty($body['delete'])) {
				\App\Brainstormer\Discovery\LiveService::deleteNote($userId, $session, (string) $body['delete']);
			} else {
				\App\Brainstormer\Discovery\LiveService::addNote($userId, $project, $session, (string) ($body['body'] ?? ''));
			}

			EditorApi::json(200, ['saved' => true]);
		} catch (ValidationException $e) {
			EditorApi::json($e->status, ['code' => $e->errorCode, 'message' => $e->getMessage()]);
		}
	}

	/** Autozapis wpisu osoby przy pytaniu (każdy we własnym polu); oficjalna odpowiedź składana z wpisów. */
	private static function answerJson(int $userId, array $project, array $session): never
	{
		$body = self::jsonBody($project, true);
		$question = DiscoveryService::findQuestion((int) $project['id'], (int) $session['id'], (string) ($body['question'] ?? ''), true);

		if (! $question) {
			EditorApi::json(404, ['code' => 'question_missing', 'message' => 'Pytanie zostało usunięte.']);
		}

		try {
			\App\Brainstormer\Discovery\LiveService::saveNote($userId, $project, $session, $question, (string) ($body['text'] ?? ''));
			EditorApi::json(200, ['saved' => true]);
		} catch (ValidationException $e) {
			EditorApi::json($e->status, ['code' => $e->errorCode, 'message' => $e->getMessage()]);
		}
	}

	private static function jsonBody(array $project, bool $edit): array
	{
		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
			EditorApi::json(405, ['code' => 'method', 'message' => 'Ta akcja wymaga POST.']);
		}

		if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_SERVER['HTTP_X_BSTORM_NONCE'] ?? '')), ProjectsController::nonceAction($project))) {
			EditorApi::json(403, ['code' => 'nonce', 'message' => 'Sesja wygasła — odśwież stronę.']);
		}

		if ($edit && (! ProjectPolicy::canEdit(get_current_user_id(), (int) $project['id']) || $project['status'] === 'archived')) {
			EditorApi::json(403, ['code' => 'forbidden', 'message' => 'Masz dostęp tylko do odczytu.']);
		}

		$data = json_decode((string) file_get_contents('php://input', false, null, 0, 70_000), true, 8);

		return is_array($data) ? $data : [];
	}

	/** Najstarsza sesja projektu = warsztat; brak sesji → nowa z domyślnymi sekcjami (tylko przy prawie edycji). */
	private static function primary(int $userId, array $project, bool $canEdit, string $kind = 'discovery'): ?array
	{
		$sessions = array_values(array_filter(DiscoveryService::forProject((int) $project['id']), fn ($s) => ($s['kind'] ?? 'discovery') === $kind));

		if ($sessions !== []) {
			usort($sessions, fn ($a, $b) => (int) $a['id'] <=> (int) $b['id']);

			return DiscoveryService::find((int) $project['id'], $sessions[0]['uuid']);
		}

		if (! $canEdit) {
			return null;
		}

		global $wpdb;

		$session = DiscoveryService::create($userId, $project, ['title' => Catalog::KINDS[$kind]['title']]);
		$wpdb->update(Tables::name('discovery_sessions'), ['kind' => $kind], ['id' => (int) $session['id']]);

		foreach ($kind === 'concept' ? Catalog::CONCEPT_SECTIONS : Catalog::DEFAULT_SECTIONS as $title) {
			$session = DiscoveryService::find((int) $project['id'], $session['uuid']);
			DiscoveryService::addSection($userId, $project, $session, $title, (int) $session['set_version']);
		}

		return DiscoveryService::find((int) $project['id'], $session['uuid']);
	}

	private static function generatePlan(int $userId, array $project, array $session, string $sectionUuid, string $generator = 'discovery_plan'): string
	{
		$token = sanitize_text_field(wp_unslash($_POST['request_token'] ?? ''));
		GenerationService::request($userId, $project, $generator, ['session' => $session['uuid'], 'section' => $sectionUuid], $token);

		return 'pytania-generowane';
	}

	/** Eksport do FigJam wymaga zatwierdzonego zestawu: kliknięcie „Eksportuj do FigJam” to świadome zatwierdzenie bieżących pytań. */
	private static function approveForExport(int $userId, array $project, array $session): string
	{
		$fresh = DiscoveryService::find((int) $project['id'], $session['uuid']);

		if ($fresh['status'] === 'draft' || (int) $fresh['approved_set_version'] !== (int) $fresh['set_version']) {
			DiscoveryService::approveSet($userId, $project, $fresh, (int) $fresh['set_version']);
		}

		Router::redirect(self::url($project, $session, 'figjam'), 303);
	}

	/** Trwające generowania pytań (sekcja z parametrów; '' = wszystkie) i ostatni błąd, jeśli był najnowszy. */
	private static function planRuns(int $projectId, array $session): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT r.uuid, r.params, r.status, r.error_message, j.status AS job_status FROM ' . Tables::name('generation_runs') . ' r
			LEFT JOIN ' . Tables::name('jobs') . " j ON j.project_id = r.project_id AND j.idempotency_key = r.job_key
			WHERE r.project_id = %d AND r.kind IN ('discovery_plan', 'concept_plan') AND r.params LIKE %s ORDER BY r.id DESC LIMIT 10",
			$projectId, '%' . $wpdb->esc_like($session['uuid']) . '%'
		), ARRAY_A) ?: [];

		$active = [];

		foreach ($rows as $row) {
			if (in_array($row['job_status'] ?? $row['status'], ['queued', 'running'], true)) {
				$active[] = (string) (json_decode((string) $row['params'], true)['section'] ?? '');
			}
		}

		$latest = $rows[0] ?? null;

		return ['active' => $active, 'failed' => $latest && ($latest['job_status'] ?? $latest['status']) === 'failed' ? $latest : null];
	}

	private static function session(int $userId, array $project, array $session): never
	{
		$errors = [];
		$status = 200;

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$do = (string) ($_POST['do'] ?? '');
			$set = (int) ($_POST['set_version'] ?? 0);
			$sectionUuid = sanitize_text_field(wp_unslash($_POST['section'] ?? ''));
			$question = null;

			if (isset($_POST['question'])) {
				$question = DiscoveryService::findQuestion((int) $project['id'], (int) $session['id'], sanitize_text_field(wp_unslash($_POST['question'])), true);

				if (! $question) {
					ProjectsController::notFound();
				}
			}

			try {
				$title = (string) wp_unslash($_POST['section_title'] ?? '');
				$actions = [
					'approve' => [fn () => DiscoveryService::approveSet($userId, $project, $session, $set), 'zestaw-zatwierdzony'],
					'complete' => [fn () => DiscoveryService::setCompleted($userId, $project, $session, true), 'warsztat-zakonczony'],
					'reopen' => [fn () => DiscoveryService::setCompleted($userId, $project, $session, false), 'warsztat-wznowiony'],
					'select' => [fn () => DiscoveryService::setSelected($userId, $project, $session, self::need($question), true, $set), 'zestaw-zmieniony'],
					'unselect' => [fn () => DiscoveryService::setSelected($userId, $project, $session, self::need($question), false, $set), 'zestaw-zmieniony'],
					'up' => [fn () => DiscoveryService::moveQuestion($userId, $project, $session, self::need($question), 'up', $set), 'przesunieto'],
					'down' => [fn () => DiscoveryService::moveQuestion($userId, $project, $session, self::need($question), 'down', $set), 'przesunieto'],
					'restore' => [fn () => DiscoveryService::setQuestionStatus($userId, $project, $session, self::need($question), true, $set), 'pytanie-przywrocone'],
					'section_add' => [fn () => DiscoveryService::addSection($userId, $project, $session, $title, $set), 'sekcja-zapisana'],
					'section_rename' => [fn () => DiscoveryService::renameSection($userId, $project, $session, $sectionUuid, $title, $set), 'sekcja-zapisana'],
					'section_up' => [fn () => DiscoveryService::moveSection($userId, $project, $session, $sectionUuid, 'up', $set), 'przesunieto'],
					'section_down' => [fn () => DiscoveryService::moveSection($userId, $project, $session, $sectionUuid, 'down', $set), 'przesunieto'],
					'section_delete' => [fn () => DiscoveryService::deleteSection($userId, $project, $session, $sectionUuid, $set), 'sekcja-usunieta'],
					'suggest' => [fn () => self::addSuggestion($userId, $project, $session, sanitize_text_field(wp_unslash($_POST['key'] ?? '')), $set), 'sugestia-dodana'],
					'delete_session' => [fn () => self::deleteSession($userId, $project, $session), ''],
				];

				if (! isset($actions[$do])) {
					throw new ValidationException('action_invalid', 'Nieznana akcja.');
				}

				[$action, $message] = $actions[$do];
				$action();

				Router::redirect(self::url($project, $session, '', $message) . ($question ? '#q-' . $question['uuid'] : ''), 303);
			} catch (ValidationException $e) {
				self::forbiddenOr($e);
				$errors = [in_array($e->field, ['section_title'], true) ? $e->field : 'form' => $e->getMessage()];
				$status = $e->status;
				$session = DiscoveryService::find((int) $project['id'], $session['uuid']) ?? $session;
			}
		}

		self::renderSession($userId, $project, $session, $errors, $status);
	}

	private static function renderSession(int $userId, array $project, array $session, array $errors, int $status): never
	{
		$pid = (int) $project['id'];
		$questions = DiscoveryService::questions((int) $session['id']);

		ProjectsController::renderProject('brainstormer.discovery.session', $userId, $project, 'discovery', [
			'session' => $session,
			'sections' => DiscoveryService::sections((int) $session['id']),
			'questions' => $questions,
			'deleted' => DiscoveryService::questions((int) $session['id'], 'deleted'),
			'gaps' => Gaps::analyze($pid, $questions),
			'ai' => AiConfig::status($pid),
			'snapshots' => SnapshotService::forProject($pid),
			'proposals' => DiscoveryService::pendingProposals($pid, $session['uuid']),
			'exports' => ExportService::forSession($pid, (int) $session['id']),
			'requestToken' => wp_generate_uuid4(),
			'formErrors' => $errors,
		], $status);
	}

	private static function edit(int $userId, array $project, array $session): never
	{
		self::requireEdit($userId, $project);
		$errors = [];
		$old = [];
		$status = 200;
		$current = null;

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$old = ProjectsController::input(['title', 'goal', 'scope', 'agenda']);

			try {
				DiscoveryService::update($userId, $project, $session, $old, (int) ($_POST['lock_version'] ?? 0));
				Router::redirect(self::url($project, $session, '', 'sesja-zapisana'), 303);
			} catch (ValidationException $e) {
				self::forbiddenOr($e);
				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;

				if ($e->errorCode === 'conflict') {
					$current = DiscoveryService::find((int) $project['id'], $session['uuid']);
					$session['lock_version'] = $current['lock_version'] ?? $session['lock_version'];
				}
			}
		}

		ProjectsController::renderProject('brainstormer.discovery.form', $userId, $project, 'discovery', [
			'session' => $session,
			'old' => $old,
			'formErrors' => $errors,
			'conflictCurrent' => $current,
		], $status);
	}

	private static function question(int $userId, array $project, array $session, ?array $question): never
	{
		$errors = [];
		$old = [];
		$status = 200;
		$current = null;

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);

			try {
				if ($question && ($_POST['do'] ?? '') === 'delete') {
					DiscoveryService::setQuestionStatus($userId, $project, $session, $question, false, (int) ($_POST['set_version'] ?? 0));
					Router::redirect(self::url($project, $session, '', 'pytanie-usuniete'), 303);
				}

				$old = ProjectsController::input(['text', 'help', 'category', 'section', 'change_note']);

				if ($question) {
					$result = DiscoveryService::updateQuestion($userId, $project, $session, $question, $old, (int) ($_POST['lock_version'] ?? 0));
					Router::redirect(self::url($project, $session, 'pytania/' . $question['uuid'], $result['changed'] ? 'pytanie-zapisane' : 'bez-zmian'), 303);
				}

				$uuid = DiscoveryService::addQuestion($userId, $project, $session, $old, 'manual', null, (int) ($_POST['set_version'] ?? 0));
				Router::redirect(self::url($project, $session, '', 'pytanie-dodane') . '#q-' . $uuid, 303);
			} catch (ValidationException $e) {
				self::forbiddenOr($e);
				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;

				if ($question && $e->errorCode === 'conflict') {
					$current = DiscoveryService::findQuestion((int) $project['id'], (int) $session['id'], $question['uuid']);
					$question['lock_version'] = $current['lock_version'] ?? $question['lock_version'];
				}

				$session = DiscoveryService::find((int) $project['id'], $session['uuid']) ?? $session;
			}
		} elseif (! $question) {
			self::requireEdit($userId, $project);
		}

		ProjectsController::renderProject('brainstormer.discovery.question', $userId, $project, 'discovery', [
			'session' => $session,
			'question' => $question,
			'sections' => DiscoveryService::sections((int) $session['id']),
			'versions' => $question ? DiscoveryService::questionVersions((int) $project['id'], (int) $question['id']) : [],
			'answers' => $question ? AnswerService::history((int) $project['id'], (int) $question['id']) : [],
			'old' => $old,
			'formErrors' => $errors,
			'conflictCurrent' => $current,
		], $status);
	}

	private static function workshop(int $userId, array $project, array $session): never
	{
		$errors = [];
		$status = 200;
		$conflict = null;
		$target = null;
		$old = [];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$question = DiscoveryService::findQuestion((int) $project['id'], (int) $session['id'], sanitize_text_field(wp_unslash($_POST['question'] ?? '')));

			if (! $question) {
				ProjectsController::notFound();
			}

			$target = $question['uuid'];
			$old = ProjectsController::input(['state', 'text', 'source', 'source_note']);

			try {
				$result = AnswerService::save($userId, $project, $session, $question, $old, (int) ($_POST['base_version'] ?? -1));
				Router::redirect(self::url($project, $session, 'warsztat', $result['changed'] ? 'odpowiedz-zapisana' : 'bez-zmian') . '#q-' . $question['uuid'], 303);
			} catch (AnswerConflictException $e) {
				$errors = ['text' => $e->getMessage()];
				$status = 409;
				$conflict = $e->current;
			} catch (ValidationException $e) {
				self::forbiddenOr($e);
				// Błąd pokazujemy w karcie pytania (klucz „answer”), nie w ogólnym banerze nad listą.
				$errors = [$e->field ?? 'answer' => $e->getMessage()];
				$status = $e->status;
			}
		}

		$questions = array_values(array_filter(DiscoveryService::questions((int) $session['id']), fn ($q) => (int) $q['selected'] === 1));

		ProjectsController::renderProject('brainstormer.discovery.workshop', $userId, $project, 'discovery', [
			'session' => $session,
			'sections' => DiscoveryService::sections((int) $session['id']),
			'questions' => $questions,
			'gaps' => Gaps::analyze((int) $project['id'], $questions),
			'target' => $target,
			'old' => $old,
			'formErrors' => $errors,
			'conflict' => $conflict,
		], $status);
	}

	private static function duplicate(int $userId, array $project, array $session): never
	{
		self::requireEdit($userId, $project);
		$errors = [];
		$status = 200;
		$old = ['title' => 'Kopia — ' . $session['title'], 'copy_answers' => ''];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$old = ProjectsController::input(['title', 'copy_answers']);

			try {
				$copy = DiscoveryService::duplicate($userId, $project, $session, $old['title'], $old['copy_answers'] === '1');
				Router::redirect(self::url($project, $copy, '', 'sesja-zduplikowana'), 303);
			} catch (ValidationException $e) {
				self::forbiddenOr($e);
				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
			}
		}

		$questions = DiscoveryService::questions((int) $session['id']);

		ProjectsController::renderProject('brainstormer.discovery.duplicate', $userId, $project, 'discovery', [
			'session' => $session,
			'questionCount' => count($questions),
			'answerCount' => count(array_filter($questions, fn ($q) => $q['answer_state'] !== 'empty')),
			'old' => $old,
			'formErrors' => $errors,
		], $status);
	}

	private static function generate(int $userId, array $project, array $session): never
	{
		ProjectsController::requirePost();
		ProjectsController::verifyProjectNonce($project);
		$input = array_map('sanitize_text_field', ProjectsController::input(['snapshot', 'request_token']));

		try {
			$run = GenerationService::request($userId, $project, 'discovery_questions', ['snapshot' => $input['snapshot'], 'session' => $session['uuid']], $input['request_token']);
			Router::redirect(ProjectsController::projectUrl($project, 'ai/' . $run['uuid'], 'zlecono'), 303);
		} catch (ValidationException $e) {
			self::forbiddenOr($e);
			self::renderSession($userId, $project, $session, ['ai' => $e->getMessage()], $e->status);
		}
	}

	private static function exports(int $userId, array $project, array $session): never
	{
		$errors = [];
		$status = 200;
		$old = null;

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);
			$old = [
				'sections' => array_map(fn ($v) => sanitize_text_field(wp_unslash($v)), (array) ($_POST['sections'] ?? [])),
				'include_answers' => ($_POST['include_answers'] ?? '') === '1',
				'include_help' => ($_POST['include_help'] ?? '') === '1',
			];

			try {
				$export = ExportService::create($userId, $project, $session, $old, (int) ($_POST['set_version'] ?? 0));
				Router::redirect(self::url($project, $session, 'eksport/' . $export['uuid'], 'eksport-gotowy'), 303);
			} catch (ValidationException $e) {
				self::forbiddenOr($e);
				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
				$session = DiscoveryService::find((int) $project['id'], $session['uuid']) ?? $session;
			}
		}

		$questions = array_values(array_filter(DiscoveryService::questions((int) $session['id']), fn ($q) => (int) $q['selected'] === 1));

		ProjectsController::renderProject('brainstormer.discovery.exports', $userId, $project, 'discovery', [
			'session' => $session,
			'sections' => DiscoveryService::sections((int) $session['id']),
			'questions' => $questions,
			'exports' => ExportService::forSession((int) $project['id'], (int) $session['id']),
			'old' => $old,
			'formErrors' => $errors,
		], $status);
	}

	private static function export(int $userId, array $project, array $session, string $uuid, bool $download): never
	{
		$export = ExportService::find((int) $project['id'], (int) $session['id'], $uuid);

		if (! $export) {
			ProjectsController::notFound();
		}

		if ($download) {
			ExportService::download($userId, $project, $export);
		}

		ProjectsController::renderProject('brainstormer.discovery.export', $userId, $project, 'discovery', [
			'session' => $session,
			'export' => $export,
		]);
	}

	private static function addSuggestion(int $userId, array $project, array $session, string $key, int $set): void
	{
		$suggestion = Gaps::analyze((int) $project['id'], DiscoveryService::questions((int) $session['id']))['suggestions'][$key] ?? null;

		if (! $suggestion) {
			throw new ValidationException('suggestion_invalid', 'Ta sugestia nie jest już aktualna (pytanie zostało dodane lub braki się zmieniły).', null, 409);
		}

		DiscoveryService::addQuestion($userId, $project, $session, ['text' => $suggestion['text'], 'category' => $suggestion['category'], 'help' => 'Sugestia: ' . $suggestion['reason']], 'suggested', null, $set);
	}

	private static function deleteSession(int $userId, array $project, array $session): never
	{
		if (($_POST['confirm'] ?? '') !== '1') {
			throw new ValidationException('confirm_required', 'Zaznacz potwierdzenie usunięcia sesji.', null, 422);
		}

		DiscoveryService::delete($userId, $project, $session);
		Router::redirect(ProjectsController::projectUrl($project, 'discovery', 'sesja-usunieta'), 303);
	}

	private static function questionOr404(array $project, array $session, string $uuid): array
	{
		return DiscoveryService::findQuestion((int) $project['id'], (int) $session['id'], $uuid, true) ?? ProjectsController::notFound();
	}

	private static function need(?array $question): array
	{
		return $question ?? throw new ValidationException('question_required', 'Brak pytania.', null, 422);
	}

	private static function requireEdit(int $userId, array $project): void
	{
		if (! \App\Brainstormer\Auth\ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			ProjectsController::forbidden('Nie masz uprawnień do edycji Discovery w tym projekcie.');
		}
	}

	private static function forbiddenOr(ValidationException $e): void
	{
		if ($e->status === 403) {
			ProjectsController::fromException($e);
		}
	}

	private static function url(array $project, array $session, string $path = '', ?string $message = null): string
	{
		return ProjectsController::projectUrl($project, 'discovery/' . $session['uuid'] . ($path !== '' ? '/' . $path : ''), $message);
	}
}
