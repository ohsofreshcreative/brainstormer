<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Auth\Roles;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Projects\CurrentProject;
use App\Brainstormer\Projects\NoteService;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Sources\Limits;
use App\Brainstormer\Sources\SourceRepository;
use App\Brainstormer\Sources\SourceService;
use App\Brainstormer\Sources\SourceStorage;
use App\Brainstormer\Sources\UploadValidator;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Config;
use App\Brainstormer\Support\Paging;
use App\Brainstormer\Support\ValidationException;

/**
 * Projekty, członkowie, notatki, materiały i wiedza (/brainstormer/projekty/…; wiedza → KnowledgeController).
 * Projekt bez prawa odczytu → 404 (bez ujawniania istnienia). Zapisy: POST + nonce per projekt,
 * a uprawnienia edycji sprawdzają serwisy domenowe.
 */
class ProjectsController
{
	/** Projekty na stronę listy (siatka 3 kolumny). */
	private const PER_PAGE = 24;

	private const MESSAGES = [
		'utworzono' => 'Projekt został utworzony. Dodaj brief, notatki i pliki klienta — z nich AI przygotuje pytania Discovery.',
		'zapisano-brief' => 'Brief został zapisany.',
		'warsztat-rozpoczety' => 'Warsztat rozpoczęty. Pytania można już tylko dopisywać — generowanie i edycja są w trybie przygotowania.',
		'warsztat-przygotowanie' => 'Wróciłeś do przygotowania warsztatu.',
		'podsumowanie-generowane' => 'AI układa podsumowanie. Strona odświeży się sama.',
		'podsumowanie-zapisane' => 'Podsumowanie zostało zapisane.',
		'strona-pobrana' => 'Strona klienta została odczytana i dodana do plików (Użyj w AI). Tekst jest przetwarzany w tle.',
		'szablon-zapisany' => 'Ustawienia szablonu zostały zapisane — dokumenty bez własnych teł dziedziczą je od razu, wyjątki zostały zachowane.',
		'tlo-dodane' => 'Obraz tła dodano do prywatnej biblioteki projektu.',
		'tlo-zarchiwizowane' => 'Obraz zarchiwizowano — nie jest już proponowany, a rewizje, które go używają, nadal go mają.',
		'eksport-zlecony' => 'Eksport PDF zlecono — postęp jest widoczny poniżej.',
		'eksport-anulowany' => 'Eksport anulowano.',
		'eksport-ponowiony' => 'Eksport wrócił do kolejki (ten sam snapshot rewizji).',
		'zapisano' => 'Zmiany zostały zapisane.',
		'zarchiwizowano' => 'Projekt został zarchiwizowany — jest dostępny tylko do odczytu.',
		'przywrocono' => 'Projekt został przywrócony.',
		'dodano-czlonka' => 'Członkostwo zostało zapisane.',
		'usunieto-czlonka' => 'Członek został usunięty z projektu.',
		'dodano-notatke' => 'Notatka została dodana.',
		'usunieto-notatke' => 'Notatka została usunięta.',
		'przeslano' => 'Plik został przesłany. Odczyt tekstu odbywa się w tle — status poniżej pochodzi z bazy.',
		'nowa-wersja' => 'Dodano nową wersję. Poprzednie wersje pozostają bez zmian.',
		'ponowiono' => 'Odczyt został ponownie zlecony.',
		'usunieto-material' => 'Materiał i pliki wszystkich jego wersji zostały usunięte.',
		'dodano-wpis' => 'Wpis wiedzy został zapisany jako rewizja 1 — czeka na przegląd.',
		'nowa-rewizja' => 'Zapisano nową rewizję. Zatwierdzona wersja obowiązuje do czasu zatwierdzenia nowej.',
		'zatwierdzono' => 'Rewizja została zatwierdzona.',
		'odrzucono' => 'Rewizja została odrzucona.',
		'zastosowano-odlozony' => 'Odłożona wersja została zapisana jako nowa rewizja.',
		'odrzucono-odlozony' => 'Odłożona wersja została odrzucona (pozostaje w historii audytu).',
		'zgloszono-konflikt' => 'Rozbieżność została zapisana jako konflikt do rozstrzygnięcia.',
		'rozstrzygnieto' => 'Konflikt został rozstrzygnięty.',
		'snapshot' => 'Utworzono snapshot zatwierdzonej wiedzy.',
		'ai-dozwolone' => 'Materiał może być używany w kontekście AI (od następnego zlecenia).',
		'ai-zablokowane' => 'Materiał nie będzie używany w kontekście AI (od następnego zlecenia).',
		'zlecono' => 'Generowanie zostało zlecone. Status pochodzi z bazy — wynik pojawi się jako propozycje do przeglądu.',
		'anulowano' => 'Generowanie zostało anulowane.',
		'ponowiono-ai' => 'Generowanie zostało ponownie zlecone (ten sam przebieg).',
		'zaakceptowano' => 'Propozycja została zastosowana jako rewizja do przeglądu — nic nie zostało zatwierdzone automatycznie.',
		'odrzucono-propozycje' => 'Propozycja została odrzucona.',
		'pytania-generowane' => 'AI przygotowuje pytania — pojawią się w sekcjach za chwilę (strona odświeży się sama).',
		'pytanie-usuniete-krotko' => 'Pytanie zostało usunięte.',
		'sesja-utworzona' => 'Sesja Discovery została utworzona. Dodaj pytania ręcznie, z sugestii braków lub z propozycji AI.',
		'sesja-zapisana' => 'Dane sesji zostały zapisane.',
		'sesja-usunieta' => 'Sesja została usunięta (eksporty i odpowiedzi pozostają w historii audytu).',
		'sesja-zduplikowana' => 'Utworzono kopię sesji z nowymi identyfikatorami. Zestaw pytań wymaga zatwierdzenia.',
		'pytanie-dodane' => 'Pytanie zostało dodane (wersja 1).',
		'pytanie-zapisane' => 'Zapisano nową wersję pytania.',
		'pytanie-usuniete' => 'Pytanie zostało usunięte z zestawu — odpowiedzi i historia pozostają; możesz je przywrócić.',
		'pytanie-przywrocone' => 'Pytanie zostało przywrócone na koniec swojej sekcji.',
		'bez-zmian' => 'Brak zmian do zapisania.',
		'przesunieto' => 'Kolejność została zapisana.',
		'zestaw-zmieniony' => 'Zestaw pytań został zmieniony.',
		'sekcja-zapisana' => 'Sekcja została zapisana.',
		'sekcja-usunieta' => 'Sekcja została usunięta — jej pytania przeniesiono do „Bez sekcji”.',
		'sugestia-dodana' => 'Sugerowane pytanie zostało dodane do sesji.',
		'zestaw-zatwierdzony' => 'Zestaw pytań został zatwierdzony. Możesz przeprowadzić warsztat i przygotować eksport.',
		'warsztat-zakonczony' => 'Warsztat oznaczono jako zakończony. Odpowiedzi nadal można uzupełniać.',
		'warsztat-wznowiony' => 'Warsztat został wznowiony.',
		'odpowiedz-zapisana' => 'Odpowiedź została zapisana jako nowa wersja.',
		'eksport-gotowy' => 'Przygotowano snapshot eksportu. Nic nie zostało wysłane — plik możesz pobrać poniżej.',
		'synteza-gotowa' => 'Synteza gotowa. Propozycje czekają na przegląd — nic nie trafiło jeszcze do wiedzy.',
		'synteza-zaakceptowano' => 'Propozycja zaakceptowana: zapisano i zatwierdzono nową rewizję wiedzy. Odpowiedzi Discovery pozostały bez zmian.',
		'synteza-pytanie' => 'Pytanie uzupełniające dodano do listy braków (trafi do snapshotu do strategii).',
		'synteza-juz' => 'Ta decyzja została już zapisana wcześniej — nic nie zmieniono.',
		'synteza-konflikt' => 'Wpis wiedzy zmienił się od syntezy — nic nie nadpisano. Odśwież propozycję względem bieżącej rewizji.',
		'synteza-odrzucono' => 'Propozycja została odrzucona — nie trafi do wiedzy ani do snapshotu.',
		'synteza-odswiezono' => 'Propozycja odnosi się teraz do bieżącej rewizji wpisu. Sprawdź różnice i zdecyduj ponownie.',
		'synteza-zapisano' => 'Zapisano zmiany propozycji (oryginał pozostaje w historii propozycji).',
		'synteza-brak-wiedzy' => 'Nie utworzono snapshotu: brak zatwierdzonej wiedzy w projekcie.',
		'snapshot-strategia' => 'Utworzono snapshot do strategii: tylko zatwierdzona wiedza oraz przypięta lista braków i sprzeczności.',
		'figjam-podglad' => 'Plik wczytany. Sprawdź podgląd zmian — nic nie zostało jeszcze zapisane.',
		'figjam-zapisano' => 'Import z FigJam został zastosowany.',
		'figjam-bez-zmian' => 'Ten import był już zastosowany — nic nie zmieniono.',
		'ux-utworzono' => 'Utworzono raport (rewizja 1 z szablonu). Treść sekcji wygeneruj jako propozycje AI albo uzupełnij ręcznie.',
		'ux-zlecono' => 'Generowanie zostało zlecone. Status pochodzi z bazy — gotowe sekcje pojawią się tu jako propozycje do akceptacji.',
		'ux-zaakceptowano' => 'Zastosowano propozycje: powstała nowa rewizja dokumentu. Poprzednie rewizje pozostają w historii.',
		'ux-czesciowo' => 'Część propozycji zastosowano. Pozostałe są w konflikcie — sekcja zmieniła się od zlecenia, nic w niej nie nadpisano.',
		'ux-konflikt' => 'Sekcja zmieniła się od zlecenia generowania (np. ręczna poprawka) — nic nie nadpisano. Porównaj zmiany i zleć nową propozycję.',
		'ux-juz' => 'Ta decyzja została już zapisana wcześniej — nic nie zmieniono.',
		'ux-odrzucono' => 'Propozycja została odrzucona — dokument pozostał bez zmian.',
		'ux-zapisano' => 'Zapisano poprawkę sekcji jako nową rewizję dokumentu.',
		'ux-przejrzano' => 'Oznaczono zmiany wiedzy jako przejrzane — treść sekcji bez zmian.',
		'ux-przywrocono' => 'Przywrócono treść wybranej rewizji jako nową rewizję. Wcześniejsze rewizje pozostają w historii.',
	];

	public static function handle(string $route): never
	{
		$segments = array_values(array_filter(explode('/', $route), 'strlen'));
		$userId = get_current_user_id();

		if (count($segments) === 1) {
			self::index($userId);
		}

		if ($segments[1] === 'nowy' && count($segments) === 2) {
			self::create($userId);
		}

		$project = ProjectRepository::findByUuid($segments[1]);

		if (! $project || ! ProjectPolicy::canView($userId, (int) $project['id'])) {
			self::notFound();
		}

		$rest = array_slice($segments, 2);

		match (true) {
			// Przegląd usunięty z uproszczonego UI — projekt otwiera się na etapie Discovery (komunikat przechodzi dalej).
			$rest === [] => Router::redirect(self::projectUrl($project, 'discovery', self::flashKey()), 302),
			$rest === ['edycja'] => self::edit($userId, $project),
			$rest === ['status'] => self::status($userId, $project),
			$rest === ['czlonkowie'] => self::members($userId, $project),
			$rest === ['notatki'] => Router::redirect(self::projectUrl($project, 'materialy') . '#notatki', 301),
			count($rest) === 2 && $rest[0] === 'notatki' => self::note($userId, $project, $rest[1]),
			$rest === ['materialy'] => self::sources($userId, $project),
			count($rest) === 2 && $rest[0] === 'materialy' => self::source($userId, $project, $rest[1]),
			count($rest) === 3 && $rest[0] === 'materialy' && $rest[2] === 'usun' => self::deleteSource($userId, $project, $rest[1]),
			count($rest) === 5 && $rest[0] === 'materialy' && $rest[2] === 'wersje' && $rest[4] === 'pobierz' => self::download($userId, $project, $rest[1], $rest[3]),
			$rest[0] === 'wiedza' => KnowledgeController::handle($userId, $project, array_slice($rest, 1)),
			$rest[0] === 'synteza' => SynthesisController::handle($userId, $project, array_slice($rest, 1)),
			$rest === ['szablony'] => ThemeController::handle($userId, $project),
			$rest[0] === 'zasoby' => ThemeController::assets($userId, $project, array_slice($rest, 1)),
			$rest[0] === 'ux' => StrategyController::handle($userId, $project, array_slice($rest, 1), 'ux'),
			$rest[0] === 'marketing' => StrategyController::handle($userId, $project, array_slice($rest, 1), 'marketing'),
			$rest[0] === 'ai' => AiController::handle($userId, $project, array_slice($rest, 1)),
			$rest === ['koncepcja'] => DiscoveryController::concept($userId, $project),
			$rest[0] === 'discovery' => DiscoveryController::handle($userId, $project, array_slice($rest, 1)),
			default => self::notFound(),
		};
	}

	private static function index(int $userId): never
	{
		$filters = [
			'q' => isset($_GET['q']) ? mb_substr(sanitize_text_field(wp_unslash($_GET['q'])), 0, 100) : '',
			'status' => isset($_GET['status']) && in_array($_GET['status'], ['active', 'archived', 'all'], true) ? $_GET['status'] : 'active',
			'industry' => isset($_GET['branza']) ? mb_substr(sanitize_text_field(wp_unslash($_GET['branza'])), 0, 120) : '',
		];

		$paging = Paging::make(ProjectRepository::countVisible($userId, $filters), self::PER_PAGE);

		Router::render('brainstormer.projects.index', [
			'activeNav' => 'projekty',
			'projects' => ProjectRepository::visibleTo($userId, $filters, $paging['per_page'], $paging['offset']),
			'paging' => $paging,
			'filters' => $filters,
			'filtered' => $filters['q'] !== '' || $filters['industry'] !== '' || $filters['status'] !== 'active',
			'industries' => ProjectRepository::industriesFor($userId),
			'canCreate' => user_can($userId, Roles::CREATE_PROJECTS),
			'flash' => self::flash(),
		]);
	}

	private static function create(int $userId): never
	{
		if (! user_can($userId, Roles::CREATE_PROJECTS)) {
			self::forbidden('Twoja rola nie pozwala tworzyć projektów.');
		}

		$errors = [];
		$old = [];

		if (self::isPost()) {
			self::verifyNonce('bstorm_project_create');
			$old = self::input(['name', 'company', 'industry']);

			try {
				$project = ProjectService::create($userId, $old);
				Router::redirect(self::projectUrl($project, 'materialy', 'utworzono'), 303);
			} catch (ValidationException $e) {
				$errors = [$e->field ?? 'form' => $e->getMessage()];
			}
		}

		Router::render('brainstormer.projects.form', [
			'activeNav' => 'projekty',
			'mode' => 'create',
			'project' => null,
			'old' => $old,
			'formErrors' => $errors,
			'action' => Config::url('projekty/nowy'),
			'nonceAction' => 'bstorm_project_create',
		], $errors ? 422 : 200);
	}

	private static function edit(int $userId, array $project): never
	{
		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			self::forbidden('Nie masz uprawnień do edycji tego projektu.');
		}

		$errors = [];
		$old = [];
		$status = 200;
		$current = null;

		if (self::isPost()) {
			self::verifyProjectNonce($project);
			$old = self::input(['name', 'company', 'industry']);

			try {
				// Brief edytuje się w zakładce Materiały — tu zostaje bez zmian.
				ProjectService::update($userId, $project, $old + ['brief' => (string) $project['brief']], (int) ($_POST['lock_version'] ?? 0));
				Router::redirect(self::projectUrl($project, '', 'zapisano'), 303);
			} catch (ValidationException $e) {
				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;

				if ($e->errorCode === 'conflict') {
					$current = ProjectRepository::find((int) $project['id']);
					$project['lock_version'] = $current['lock_version'];
				}
			}
		}

		self::renderProject('brainstormer.projects.form', $userId, $project, 'edycja', [
			'mode' => 'edit',
			'old' => $old,
			'formErrors' => $errors,
			'conflictCurrent' => $current,
			'action' => self::projectUrl($project, 'edycja'),
			'nonceAction' => self::nonceAction($project),
		], $status);
	}

	private static function status(int $userId, array $project): never
	{
		self::requirePost();
		self::verifyProjectNonce($project);

		$target = ($_POST['status'] ?? '') === 'archived' ? 'archived' : 'active';

		try {
			ProjectService::setStatus($userId, $project, $target);
		} catch (ValidationException $e) {
			self::fromException($e);
		}

		Router::redirect(self::projectUrl($project, '', $target === 'archived' ? 'zarchiwizowano' : 'przywrocono'), 303);
	}

	private static function members(int $userId, array $project): never
	{
		$errors = [];
		$status = 200;

		if (self::isPost()) {
			self::verifyProjectNonce($project);
			$target = (int) ($_POST['user_id'] ?? 0);

			try {
				if (($_POST['do'] ?? '') === 'remove') {
					ProjectService::removeMember($userId, $project, $target);
					Router::redirect(self::projectUrl($project, 'czlonkowie', 'usunieto-czlonka'), 303);
				}

				ProjectService::setMember($userId, $project, $target, sanitize_key((string) ($_POST['role'] ?? '')));
				Router::redirect(self::projectUrl($project, 'czlonkowie', 'dodano-czlonka'), 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					self::fromException($e);
				}

				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
			}
		}

		$canManage = ProjectPolicy::canManageMembers($userId, (int) $project['id']);

		self::renderProject('brainstormer.projects.members', $userId, $project, 'czlonkowie', [
			'members' => ProjectRepository::members((int) $project['id']),
			'candidates' => $canManage ? ProjectService::candidateUsers((int) $project['id']) : [],
			'formErrors' => $errors,
		], $status);
	}

	private static function notes(int $userId, array $project): never
	{
		$errors = [];
		$old = [];
		$status = 200;

		if (self::isPost()) {
			self::verifyProjectNonce($project);
			$old = self::input(['title', 'body']);

			try {
				NoteService::create($userId, $project, $old);
				Router::redirect(self::projectUrl($project, 'notatki', 'dodano-notatke'), 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					self::fromException($e);
				}

				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
			}
		}

		self::renderProject('brainstormer.projects.notes', $userId, $project, 'notatki', [
			'notes' => NoteService::forProject((int) $project['id']),
			'old' => $old,
			'formErrors' => $errors,
		], $status);
	}

	private static function note(int $userId, array $project, string $uuid): never
	{
		$note = NoteService::find((int) $project['id'], $uuid);

		if (! $note) {
			self::notFound();
		}

		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			self::forbidden('Nie masz uprawnień do edycji notatek tego projektu.');
		}

		$errors = [];
		$old = [];
		$status = 200;
		$current = null;

		if (self::isPost()) {
			self::verifyProjectNonce($project);

			try {
				if (($_POST['do'] ?? '') === 'delete') {
					NoteService::delete($userId, $project, $note);
					Router::redirect(self::projectUrl($project, 'materialy', 'usunieto-notatke'), 303);
				}

				$old = self::input(['title', 'body']);
				NoteService::update($userId, $project, $note, $old, (int) ($_POST['lock_version'] ?? 0));
				Router::redirect(self::projectUrl($project, 'materialy', 'zapisano'), 303);
			} catch (ValidationException $e) {
				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;

				if ($e->errorCode === 'conflict') {
					$current = NoteService::find((int) $project['id'], $uuid);
					$note['lock_version'] = $current['lock_version'] ?? $note['lock_version'];
				}
			}
		}

		self::renderProject('brainstormer.projects.note', $userId, $project, 'notatki', [
			'note' => $note,
			'old' => $old,
			'formErrors' => $errors,
			'conflictCurrent' => $current,
		], $status);
	}

	/**
	 * Materiały projektu — jedno miejsce na wszystko, z czego korzysta AI: brief, notatki (np. z warsztatów
	 * koncepcyjnych) i pliki klienta. Brief i notatki AI widzi zawsze; plik tylko z zaznaczonym „Użyj w AI”.
	 */
	private static function sources(int $userId, array $project): never
	{
		$errors = [];
		$old = [];
		$status = 200;

		if (self::isPost()) {
			self::verifyProjectNonce($project);
			$do = sanitize_key(wp_unslash($_POST['do'] ?? 'upload'));

			try {
				if ($do === 'brief') {
					if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
						self::forbidden('Nie masz uprawnień do edycji tego projektu.');
					}

					$old = ['brief' => (string) wp_unslash($_POST['brief'] ?? '')];
					ProjectService::update($userId, $project, ['name' => $project['name'], 'company' => $project['company'], 'industry' => $project['industry']] + $old, (int) ($_POST['lock_version'] ?? 0));
					Router::redirect(self::projectUrl($project, 'materialy', 'zapisano-brief') . '#brief', 303);
				}

				if ($do === 'note') {
					$old = self::input(['title', 'body']);
					NoteService::create($userId, $project, $old);
					Router::redirect(self::projectUrl($project, 'materialy', 'dodano-notatke') . '#notatki', 303);
				}

				if ($do === 'website') {
					$old = ['site_url' => sanitize_text_field(wp_unslash($_POST['site_url'] ?? ''))];
					$site = \App\Brainstormer\Sources\WebsiteService::analyze($userId, $project, $old['site_url']);
					Router::redirect(add_query_arg('stron', $site['pages'], self::projectUrl($project, 'materialy', 'strona-pobrana')) . '#strona', 303);
				}

				if (in_array($do, ['ai_allow', 'ai_deny'], true)) {
					$source = SourceRepository::find((int) $project['id'], sanitize_text_field(wp_unslash($_POST['source'] ?? ''))) ?? self::notFound();
					SourceService::setAiAllowed($userId, $project, $source, $do === 'ai_allow');
					Router::redirect(self::projectUrl($project, 'materialy', $do === 'ai_allow' ? 'ai-dozwolone' : 'ai-zablokowane') . '#pliki', 303);
				}

				$source = SourceService::upload($userId, $project, $_FILES['file'] ?? [], (string) wp_unslash($_POST['title'] ?? ''));

				if (($_POST['ai_allowed'] ?? '') === '1') {
					SourceService::setAiAllowed($userId, $project, $source, true);
				}

				Router::redirect(self::projectUrl($project, 'materialy', 'przeslano') . '#pliki', 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					self::fromException($e);
				}

				$errors = [match ($do) { 'brief', 'note' => $do, 'website' => 'site_url', default => 'file' } => $e->getMessage()];
				$status = $e->status;

				if ($e->errorCode === 'conflict') {
					$project = ProjectRepository::find((int) $project['id']) ?? $project;
				}
			}
		}

		self::renderProject('brainstormer.projects.sources', $userId, $project, 'materialy', [
			'sources' => SourceRepository::forProject((int) $project['id']),
			'notes' => NoteService::forProject((int) $project['id']),
			'siteUrl' => \App\Brainstormer\Sources\WebsiteService::url((int) $project['id']),
			'usedBytes' => SourceRepository::projectBytes((int) $project['id']),
			'old' => $old,
			'formErrors' => $errors,
		], $status);
	}

	private static function source(int $userId, array $project, string $uuid): never
	{
		$source = SourceRepository::find((int) $project['id'], $uuid);

		if (! $source) {
			self::notFound();
		}

		$errors = [];
		$status = 200;

		if (self::isPost()) {
			self::verifyProjectNonce($project);

			try {
				if (in_array($_POST['do'] ?? '', ['ai_allow', 'ai_deny'], true)) {
					SourceService::setAiAllowed($userId, $project, $source, $_POST['do'] === 'ai_allow');
					Router::redirect(self::projectUrl($project, 'materialy/' . $source['uuid'], $_POST['do'] === 'ai_allow' ? 'ai-dozwolone' : 'ai-zablokowane'), 303);
				}

				if (($_POST['do'] ?? '') === 'retry') {
					$version = SourceRepository::version((int) $project['id'], (int) $source['id'], (int) ($_POST['version'] ?? 0));

					if (! $version || $version['purged_at'] !== null) {
						self::notFound();
					}

					SourceService::retryParse($userId, $project, $version);
					Router::redirect(self::projectUrl($project, 'materialy/' . $source['uuid'], 'ponowiono'), 303);
				}

				SourceService::addVersion($userId, $project, $source, $_FILES['file'] ?? []);
				Router::redirect(self::projectUrl($project, 'materialy/' . $source['uuid'], 'nowa-wersja'), 303);
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					self::fromException($e);
				}

				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
			}
		}

		$versions = SourceRepository::versions((int) $project['id'], (int) $source['id']);
		$current = $versions[0] ?? null;

		foreach ($versions as &$version) {
			$version['job'] = JobQueue::findByKey((int) $project['id'], SourceService::jobKey($version));
			$version['detail'] = json_decode((string) $version['parse_detail'], true) ?: [];
			$version['fragments'] = SourceRepository::chunkCount((int) $version['id']);
		}

		unset($version);

		self::renderProject('brainstormer.projects.source', $userId, $project, 'materialy', [
			'source' => $source,
			'versions' => $versions,
			'chunks' => $current ? SourceRepository::chunks((int) $project['id'], (int) $current['id'], 30) : [],
			'references' => SourceRepository::referenceCount((int) $project['id'], (int) $source['id']),
			'formErrors' => $errors,
		], $status);
	}

	private static function deleteSource(int $userId, array $project, string $uuid): never
	{
		$source = SourceRepository::find((int) $project['id'], $uuid);

		if (! $source) {
			self::notFound();
		}

		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			self::forbidden('Nie masz uprawnień do usuwania materiałów tego projektu.');
		}

		$errors = [];
		$status = 200;

		if (self::isPost()) {
			self::verifyProjectNonce($project);

			if (($_POST['confirm'] ?? '') !== $source['title']) {
				$errors = ['confirm' => 'Aby potwierdzić, wpisz dokładnie nazwę materiału.'];
				$status = 422;
			} else {
				try {
					SourceService::delete($userId, $project, $source);
					Router::redirect(self::projectUrl($project, 'materialy', 'usunieto-material'), 303);
				} catch (ValidationException $e) {
					$errors = ['form' => $e->getMessage()];
					$status = $e->status;
				}
			}
		}

		self::renderProject('brainstormer.projects.source-delete', $userId, $project, 'materialy', [
			'source' => $source,
			'versions' => SourceRepository::versions((int) $project['id'], (int) $source['id']),
			'references' => SourceRepository::referenceCount((int) $project['id'], (int) $source['id']),
			'formErrors' => $errors,
		], $status);
	}

	/** Prywatne pobranie oryginału: odczyt projektu + materiał i wersja z tego projektu, zawsze jako załącznik. */
	private static function download(int $userId, array $project, string $uuid, string $versionNo): never
	{
		$source = SourceRepository::find((int) $project['id'], $uuid);
		$version = $source && ctype_digit($versionNo) ? SourceRepository::version((int) $project['id'], (int) $source['id'], (int) $versionNo) : null;
		$path = $version && $version['purged_at'] === null ? SourceStorage::path($version['storage_key']) : null;

		if (! $path) {
			self::notFound();
		}

		Activity::log($userId, 'source.download', 'source_version', $version['uuid'], (int) $project['id']);

		while (ob_get_level() > 0) {
			ob_end_clean();
		}

		$filename = UploadValidator::safeName($version['original_name']);
		$ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', remove_accents($filename)) ?: 'plik';

		status_header(200);
		header('Content-Type: ' . UploadValidator::downloadMime($version['extension']));
		header('Content-Length: ' . filesize($path));
		header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
		header("Content-Security-Policy: sandbox; default-src 'none'");
		header('Cache-Control: private, no-store');
		header('X-Content-Type-Options: nosniff');

		readfile($path);
		exit;
	}

	public static function renderProject(string $view, int $userId, array $project, string $tab, array $data, int $status = 200): never
	{
		$base = Config::url('projekty/' . $project['uuid']);
		$canEdit = ProjectPolicy::canEdit($userId, (int) $project['id']);
		CurrentProject::remember($userId, $project);

		// Uproszczona struktura (dashboard.png): 3 etapy jako zakładki; reszta w sidebarze, „Udostępnij” i menu „⋯”.
		$tabs = [
			'materialy' => ['Materiały', $base . '/materialy', 'folder'],
			'koncepcja' => ['Warsztat koncepcyjny', $base . '/koncepcja', 'sparkles'],
			'discovery' => ['Discovery', $base . '/discovery', 'discovery'],
			'ux' => ['UX Strategy', $base . '/ux', 'ux'],
			'marketing' => ['Marketing Strategy', $base . '/marketing', 'target'],
		];

		$sectionLabels = [
			'koncepcja' => 'Warsztat koncepcyjny', 'discovery' => 'Discovery', 'ux' => 'UX Strategy', 'marketing' => 'Marketing Strategy',
			'wiedza' => 'Baza wiedzy', 'materialy' => 'Materiały', 'notatki' => 'Materiały',
			'szablony' => 'Szablony', 'czlonkowie' => 'Udostępnianie', 'edycja' => 'Ustawienia projektu',
			'synteza' => 'Baza wiedzy', 'ai' => 'Propozycje AI',
		];

		$menu = [
			['Baza wiedzy', $base . '/wiedza'],
			['Szablony raportów', $base . '/szablony'],
		];

		if ($canEdit) {
			$menu[] = ['Ustawienia projektu', $base . '/edycja'];
		}

		$activeNav = match ($tab) {
			'koncepcja', 'discovery', 'ux', 'marketing', 'szablony' => $tab,
			'materialy', 'notatki' => 'materialy',
			'wiedza', 'synteza' => 'wiedza',
			default => 'projekty',
		};

		Router::render($view, array_merge([
			'activeNav' => $activeNav,
			'project' => $project,
			'projectBase' => $base,
			'projectTabs' => $tabs,
			'sectionLabels' => $sectionLabels,
			'projectMenu' => $menu,
			'activeTab' => $tab,
			'canEdit' => $canEdit && $project['status'] === 'active',
			'canEditArchived' => $canEdit,
			'canManage' => ProjectPolicy::canManageMembers($userId, (int) $project['id']),
			'memberRole' => ProjectPolicy::membership($userId, (int) $project['id']),
			'contextProject' => ['name' => $project['name'], 'url' => $base, 'status' => $project['status']],
			'nonceAction' => self::nonceAction($project),
			'flash' => self::flash(),
			'limits' => [
				'file' => Limits::human(Limits::MAX_FILE_BYTES),
				'project' => Limits::human(Limits::MAX_PROJECT_BYTES),
				'projectBytes' => Limits::MAX_PROJECT_BYTES,
				'sources' => Limits::MAX_SOURCES_PER_PROJECT,
				'versions' => Limits::MAX_VERSIONS_PER_SOURCE,
				'pages' => Limits::MAX_PDF_PAGES,
				'imageMp' => Limits::MAX_IMAGE_PIXELS / 1_000_000,
			],
		], $data), $status);
	}

	public static function nonceAction(array $project): string
	{
		return 'bstorm_project_' . $project['id'];
	}

	public static function projectUrl(array $project, string $path = '', ?string $message = null): string
	{
		$url = Config::url('projekty/' . $project['uuid'] . ($path !== '' ? '/' . $path : ''));

		return $message ? add_query_arg('komunikat', $message, $url) : $url;
	}

	private static function flashKey(): ?string
	{
		return isset($_GET['komunikat']) ? sanitize_key(wp_unslash($_GET['komunikat'])) : null;
	}

	public static function flash(): ?string
	{
		$key = isset($_GET['komunikat']) ? sanitize_key(wp_unslash($_GET['komunikat'])) : '';

		return self::MESSAGES[$key] ?? null;
	}

	public static function input(array $fields): array
	{
		$out = [];

		foreach ($fields as $field) {
			$out[$field] = isset($_POST[$field]) ? (string) wp_unslash($_POST[$field]) : '';
		}

		return $out;
	}

	public static function isPost(): bool
	{
		return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
	}

	public static function requirePost(): void
	{
		if (! self::isPost()) {
			Router::render('brainstormer.message', ['title' => 'Niedozwolona metoda', 'message' => 'Ta akcja wymaga wysłania formularza.', 'stateType' => 'error'], 405);
		}
	}

	public static function verifyProjectNonce(array $project): void
	{
		self::verifyNonce(self::nonceAction($project));
	}

	private static function verifyNonce(string $action): void
	{
		$nonce = isset($_POST['_bstorm_nonce']) ? sanitize_text_field(wp_unslash($_POST['_bstorm_nonce'])) : '';

		if (! wp_verify_nonce($nonce, $action)) {
			Router::render('brainstormer.message', [
				'title' => 'Formularz wygasł',
				'message' => 'Token formularza jest nieprawidłowy lub wygasł. Wróć, odśwież stronę i spróbuj ponownie.',
				'stateType' => 'error',
			], 403);
		}
	}

	public static function fromException(ValidationException $e): never
	{
		Router::render('brainstormer.message', [
			'title' => $e->status === 403 ? 'Brak uprawnień' : 'Nie można wykonać akcji',
			'message' => $e->getMessage(),
			'stateType' => $e->status === 403 ? 'forbidden' : 'error',
		], $e->status);
	}

	public static function forbidden(string $message): never
	{
		Router::render('brainstormer.message', ['title' => 'Brak uprawnień', 'message' => $message, 'stateType' => 'forbidden'], 403);
	}

	public static function notFound(): never
	{
		Router::render('brainstormer.message', [
			'title' => 'Nie znaleziono',
			'message' => 'Ten zasób nie istnieje albo nie masz do niego dostępu.',
			'stateType' => 'empty',
		], 404);
	}
}
