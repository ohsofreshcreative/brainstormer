<?php

namespace App\Brainstormer\Strategy;

use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Wspólny edytor plansz raportów UX i marketingowych (etap 11). Klient wysyła cały dokument z `lock_version`;
 * serwer jest źródłem prawdy:
 *  - schemat, szablon, typ dokumentu, okładka (id) i metadane sekcji (pochodzenie, snapshot, przebieg, braki,
 *    założenia) pochodzą z serwera; sekcje szablonu można ukryć, ale nie usunąć; sekcje własne mają klucz `custom_…`,
 *  - pola bloków są czyszczone według schematu bstorm.page_block.v1, odwołania tylko do tokenów obecnych już w
 *    dokumencie albo do wiedzy ze snapshotu dokumentu; podstawa i pewność liczone na nowo (Blocks::applyAssessment),
 *  - sekcja bez zmian zostaje bajt w bajt (hash propozycji AI zleconych wcześniej pozostaje ważny),
 *  - niekompletne bloki to stan pośredni pracy: zapis przechodzi, a edytor dostaje ostrzeżenia,
 *  - nieaktualna wersja → 409 z treścią serwera (klient pokazuje porównanie i wybór; nigdy cichy last-write-wins).
 */
class EditorService
{
	public const MAX_BYTES = 2_000_000;

	/** Pola edytowalne per typ bloku (kolejność = kolejność w inspektorze). */
	public const FIELDS = [
		'text' => ['title', 'text'],
		'list' => ['title', 'items'],
		'card' => ['title', 'text'],
		'table' => ['title', 'columns', 'rows'],
		'persona' => ['title', 'persona'],
		'swot' => ['title', 'quadrants'],
		'journey' => ['title', 'stages'],
		'ia' => ['title', 'tree'],
		'flow' => ['title', 'steps'],
		'recommendation' => ['title', 'rationale', 'priority', 'metric'],
		'kpi' => ['title', 'kpis'],
		'budget' => ['title', 'currency', 'period', 'scenarios'],
		'funnel' => ['title', 'funnel'],
		'campaign' => ['title', 'objective', 'audience', 'channels', 'timing', 'message', 'assumptions'],
		'channel' => ['title', 'role', 'content', 'cadence', 'assumptions'],
		'image' => ['title', 'asset_id', 'alt'],
	];

	public const LABELS = [
		'title' => 'Tytuł', 'text' => 'Treść', 'items' => 'Pozycje (jedna w linii)', 'columns' => 'Kolumny (jedna w linii)', 'rows' => 'Wiersze (komórki rozdzielone „|”)',
		'persona' => 'Persona', 'name' => 'Nazwa', 'role' => 'Rola', 'goals' => 'Cele', 'needs' => 'Potrzeby', 'pains' => 'Problemy', 'basis' => 'Podstawa',
		'quadrants' => 'Ćwiartki', 'strengths' => 'Mocne strony', 'weaknesses' => 'Słabe strony', 'opportunities' => 'Szanse', 'threats' => 'Zagrożenia',
		'stages' => 'Etapy', 'actions' => 'Działania', 'emotion' => 'Emocja', 'barriers' => 'Bariery', 'tree' => 'Drzewo', 'label' => 'Etykieta', 'children' => 'Podstrony',
		'steps' => 'Kroki (jeden w linii)', 'rationale' => 'Uzasadnienie', 'priority' => 'Priorytet', 'metric' => 'Miernik',
		'kpis' => 'KPI', 'unit' => 'Jednostka', 'period' => 'Okres', 'baseline' => 'Baseline', 'baseline_ref' => 'Źródło baseline (fakt)', 'target' => 'Cel', 'actual' => 'Wynik rzeczywisty', 'actual_source' => 'Źródło pomiaru wyniku', 'assumption' => 'Założenie',
		'currency' => 'Waluta', 'scenarios' => 'Scenariusze', 'amount' => 'Kwota', 'assumptions' => 'Założenia (jedno w linii)',
		'funnel' => 'Lejek', 'tofu' => 'TOFU — świadomość', 'mofu' => 'MOFU — rozważanie', 'bofu' => 'BOFU — decyzja', 'goal' => 'Cel etapu', 'channels' => 'Kanały (jeden w linii)', 'content' => 'Treści (jedna w linii)',
		'objective' => 'Cel kampanii', 'audience' => 'Odbiorcy', 'timing' => 'Termin', 'message' => 'Przekaz', 'cadence' => 'Częstotliwość',
		'asset_id' => 'Obraz z materiałów', 'alt' => 'Tekst alternatywny',
	];

	public const ENUM_LABELS = [
		'basis' => ['research' => 'Wynik badań (wymaga faktów)', 'hypothesis' => 'Proto-persona (hipoteza)'],
		'emotion' => Blocks::EMOTIONS,
		'priority' => Blocks::PRIORITIES,
		'period' => Blocks::PERIODS,
		'currency' => Blocks::CURRENCIES,
		'size' => ['auto' => 'Automatyczny', 's' => 'Mały', 'm' => 'Średni', 'l' => 'Duży'],
		'align' => ['start' => 'Do góry / lewej', 'center' => 'Środek', 'end' => 'Do dołu / prawej'],
	];

	public const IMAGE_EXT = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'];

	private const SYSTEM = ['id', 'type', 'refs', 'basis', 'confidence', 'layout', 'copied_from'];

	private static ?array $schema = null;

	/**
	 * @return array{status: string, doc: array, warnings: array, changed: string[]}
	 */
	public static function save(int $userId, array $project, array $doc, array $incoming, int $lockVersion, string $draftId = ''): array
	{
		DocumentService::authorize($userId, $project);
		$projectId = (int) $project['id'];

		if (strlen((string) wp_json_encode($incoming)) > self::MAX_BYTES) {
			throw new ValidationException('content_too_large', 'Dokument przekracza dopuszczalny rozmiar zapisu.', null, 413);
		}

		if (! is_array($incoming['cover'] ?? null) || ! is_array($incoming['sections'] ?? null) || ! array_is_list($incoming['sections'])) {
			throw new ValidationException('content_invalid', 'Niepoprawna struktura dokumentu (okładka i lista sekcji).', null, 422);
		}

		$changed = [];
		$revision = DocumentService::mutate($userId, $project, $doc, $lockVersion, function (array $server) use ($incoming, $projectId, $doc, &$changed) {
			$ctx = self::context($projectId, $doc, $server);
			$content = $server;
			$title = self::line($incoming['title'] ?? '', 190);
			$content['title'] = $title !== '' ? $title : $server['title'];

			if ($content['title'] !== $server['title']) {
				$changed[] = 'title';
			}

			$cover = self::page(['type' => 'cover', 'id' => $server['cover']['id']] + $incoming['cover'], $ctx, true);
			$serverCover = self::page($server['cover'], $ctx, true);

			if (Blocks::hash($cover) !== Blocks::hash($serverCover)) {
				$content['cover'] = $cover;
				$changed[] = 'cover';
			}

			$theme = Theme::overrides($incoming['theme'] ?? null, $doc['type'], $ctx['assets']);

			if ($theme !== ($server['theme'] ?? [])) {
				$changed[] = 'theme';
			}

			if ($theme === []) {
				unset($content['theme']);
			} else {
				$content['theme'] = $theme;
			}

			[$sections, $sectionChanges, $removed] = self::sections($incoming['sections'], $server, $ctx);
			$content['sections'] = $sections;
			$changed = array_merge($changed, $sectionChanges);

			if (array_column($sections, 'key') !== array_column($server['sections'], 'key')) {
				$changed[] = 'order';
			}

			if ($changed === []) {
				return null;
			}

			$touched = array_values(array_filter($sections, fn ($s) => in_array($s['key'], $sectionChanges, true)));

			foreach ($removed as $key) {
				$touched[] = ['key' => $key, 'pages' => [], 'gaps' => []]; // usunięta sekcja własna: zależności znikają
			}

			return [
				'content' => $content,
				'draft' => true,
				'origin' => 'editor',
				'note' => 'Edytor plansz: ' . implode(', ', array_map(fn ($k) => ['order' => 'kolejność sekcji', 'cover' => 'okładka', 'title' => 'tytuł', 'theme' => 'motyw i tła'][$k] ?? $k, array_unique($changed))),
				'keys' => array_values(array_unique($changed)),
				'snapshot_id' => (int) $doc['knowledge_snapshot_id'],
				'sections' => $touched,
			];
		});

		$fresh = DocumentService::find($projectId, $doc['uuid']);
		self::rememberDraft($userId, $doc, $draftId);

		if ($revision) {
			AssetService::pinBlocks($userId, $project, $fresh['content']); // obrazy bloków przypięte do rewizji
		}

		if ($revision) {
			Activity::log($userId, 'strategy.editor_save', 'strategy_document', $doc['uuid'], $projectId, ['revision' => $revision['revision_no'], 'changed' => count($changed)]);
		}

		return ['status' => $revision ? 'saved' : 'unchanged', 'doc' => $fresh, 'warnings' => DocumentSchema::warnings($fresh['content']), 'changed' => array_values(array_unique($changed))];
	}

	/**
	 * Identyfikatory szkiców przeglądarki, których treść serwer już zapisał (np. zapis keepalive przy opuszczaniu strony):
	 * edytor po powrocie odrzuca taki szkic zamiast pokazywać fałszywy konflikt. Tylko losowe ID — bez treści.
	 */
	public static function savedDrafts(int $userId, array $doc): array
	{
		$all = get_user_meta($userId, 'bstorm_editor_drafts', true);

		return is_array($all) ? array_values($all[$doc['uuid']] ?? []) : [];
	}

	private static function rememberDraft(int $userId, array $doc, string $draftId): void
	{
		if (! wp_is_uuid($draftId)) {
			return;
		}

		$all = get_user_meta($userId, 'bstorm_editor_drafts', true);
		$all = is_array($all) ? $all : [];
		$all[$doc['uuid']] = array_slice(array_values(array_unique(array_merge([$draftId], $all[$doc['uuid']] ?? []))), 0, 20);
		update_user_meta($userId, 'bstorm_editor_drafts', array_slice($all, -30, null, true));
	}

	/** Przywrócenie treści starej rewizji jako NOWA rewizja (historia pozostaje nienaruszona). */
	public static function restore(int $userId, array $project, array $doc, int $revisionNo, int $lockVersion): array
	{
		DocumentService::authorize($userId, $project);
		$projectId = (int) $project['id'];
		$old = DocumentService::revision($projectId, (int) $doc['id'], $revisionNo) ?? throw new ValidationException('not_found', 'Rewizja nie istnieje.', null, 404);

		if (! $old['intact'] || ! is_array($old['content_data'])) {
			throw new ValidationException('revision_corrupt', 'Suma kontrolna rewizji jest niezgodna — nie można jej przywrócić.', null, 422);
		}

		if ($revisionNo === (int) $doc['revision_no']) {
			throw new ValidationException('revision_current', 'To jest bieżąca rewizja — nie ma czego przywracać.', null, 422);
		}

		$revision = DocumentService::mutate($userId, $project, $doc, $lockVersion, function (array $server) use ($old, $revisionNo, $doc) {
			$content = $old['content_data'];
			$byKey = array_column($server['sections'], null, 'key');
			$keys = [];
			$touched = [];

			foreach ($content['sections'] as $section) {
				if (! isset($byKey[$section['key']]) || Blocks::hash($byKey[$section['key']]) !== Blocks::hash($section)) {
					$keys[] = $section['key'];
					$touched[] = $section;
				}
			}

			foreach (array_diff(array_keys($byKey), array_column($content['sections'], 'key')) as $key) {
				$keys[] = $key;
				$touched[] = ['key' => $key, 'pages' => [], 'gaps' => []];
			}

			return [
				'content' => $content,
				'draft' => true,
				'origin' => 'restore',
				'note' => 'Przywrócono treść rewizji r' . $revisionNo,
				'keys' => $keys ?: ['restore'],
				'snapshot_id' => (int) $doc['knowledge_snapshot_id'],
				'sections' => $touched,
			];
		});

		Activity::log($userId, 'strategy.restore', 'strategy_document', $doc['uuid'], $projectId, ['from' => $revisionNo, 'revision' => $revision['revision_no']]);

		return $revision;
	}

	/** Dane startowe edytora (bez sekretów; tylko dane projektu, do którego użytkownik ma dostęp). */
	public static function bootstrap(int $userId, array $project, array $doc, bool $canEdit): array
	{
		$projectId = (int) $project['id'];
		$template = Template::get($doc['type'], (int) $doc['template_version']);
		$knowledge = [];

		foreach ((int) $doc['knowledge_snapshot_id'] ? SnapshotService::items($projectId, (int) $doc['knowledge_snapshot_id']) : [] as $row) {
			$knowledge[] = ['token' => 'knowledge:' . $row['item_uuid'], 'type' => $row['type'], 'category' => $row['category'], 'label' => $row['title']];
		}

		$schema = self::schema();
		$fields = [];

		foreach (self::FIELDS as $type => $list) {
			foreach ($list as $field) {
				$fields[$type][] = ['key' => $field, 'node' => $schema[$field]];
			}
		}

		return [
			'user' => $userId,
			'doc' => $doc['uuid'],
			'type' => $doc['type'],
			'lock' => (int) $doc['lock_version'],
			'revision' => (int) $doc['revision_no'],
			'content' => $doc['content'],
			'readonly' => ! $canEdit,
			'warnings' => DocumentSchema::warnings($doc['content']),
			'template' => array_map(fn ($s) => ['key' => $s['key'], 'title' => $s['title'], 'blocks' => $s['blocks']], $template['sections']),
			'blockTypes' => Blocks::TYPES,
			'large' => Blocks::LARGE,
			'proposalTypes' => Blocks::PROPOSAL,
			'skeletons' => array_combine(array_keys(self::FIELDS), array_map([self::class, 'skeleton'], array_keys(self::FIELDS))),
			'fields' => $fields,
			'layoutNode' => $schema['layout'],
			'labels' => self::LABELS,
			'enumLabels' => self::ENUM_LABELS + ['basisBlock' => Blocks::BASIS, 'confidence' => Blocks::CONFIDENCE],
			'knowledge' => $knowledge,
			'refLabels' => DocumentService::refLabels($projectId, $doc['content']['sections']),
			'images' => self::images($projectId),
			'suggestions' => self::suggestions($projectId, $doc),
			'savedDrafts' => self::savedDrafts($userId, $doc),
			'theme' => self::themeData($project, $doc['type'], $doc['content']),
		];
	}

	/** Dane motywu dla edytora i podglądu: presety typu, ustawienia projektu, biblioteka teł (z luminancją), adresy assetów. */
	public static function themeData(array $project, string $type, array $content): array
	{
		$pid = (int) $project['id'];
		$library = AssetService::library($pid);
		$used = AssetService::backgroundRefs($content);
		$projectTheme = ProjectThemeService::get($pid, $type)['settings'];
		$used = array_merge($used, array_filter(array_map(fn ($s) => $projectTheme[$s]['image']['asset'] ?? null, array_keys(Theme::SLOTS))));

		return [
			'presets' => Theme::presets($type),
			'presetDefault' => Theme::DEFAULT_PRESET[$type],
			'project' => $projectTheme ?: (object) [],
			'assets' => array_map(fn ($a) => ['id' => $a['uuid'], 'label' => $a['label'] !== '' ? $a['label'] : 'Obraz', 'width' => (int) $a['width'], 'height' => (int) $a['height']], $library),
			'luma' => (object) AssetService::luma($pid, array_merge(array_column($library, 'uuid'), $used)),
			'assetBase' => \App\Brainstormer\Support\Config::url('projekty/' . $project['uuid'] . '/zasoby'),
			'typeLabel' => SlideRenderer::TYPE_LABELS[$type],
			'slots' => Theme::SLOTS,
			'kinds' => Theme::KINDS,
			'fits' => Theme::FITS,
			'texts' => Theme::TEXTS,
			'images' => self::images($pid),
		];
	}

	/** Pusty blok danego typu (domyślne wartości ze schematu; listy obiektów z jednym pustym wierszem). */
	public static function skeleton(string $type): array
	{
		$schema = self::schema();
		$block = ['id' => '', 'type' => $type];

		foreach (self::FIELDS[$type] as $field) {
			$block[$field] = self::starter($schema[$field]);
		}

		if ($type === 'table') {
			$block['columns'] = ['Kolumna 1', 'Kolumna 2'];
			$block['rows'] = [['', '']];
		}

		return $block + ['refs' => [], 'basis' => 'none', 'confidence' => 'none', 'layout' => ['span' => 1, 'size' => 'auto', 'align' => 'start']];
	}

	/** Obrazy z materiałów projektu (bieżące, nieusunięte wersje PNG/JPG/WebP) — `asset_id` = UUID wersji. */
	public static function images(int $projectId): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT v.uuid, s.title, v.extension FROM ' . Tables::name('sources') . ' s
			JOIN ' . Tables::name('source_versions') . " v ON v.id = s.current_version_id AND v.project_id = s.project_id
			WHERE s.project_id = %d AND s.status = 'active' AND v.purged_at IS NULL ORDER BY s.title",
			$projectId
		), ARRAY_A) ?: [];

		return array_values(array_map(fn ($r) => ['id' => $r['uuid'], 'label' => $r['title']], array_filter($rows, fn ($r) => isset(self::IMAGE_EXT[strtolower($r['extension'])]))));
	}

	/** Ścieżka pliku obrazu wersji materiału tego projektu (albo null). */
	public static function imageFile(int $projectId, string $versionUuid): ?array
	{
		global $wpdb;

		if (! wp_is_uuid($versionUuid)) {
			return null;
		}

		$row = $wpdb->get_row($wpdb->prepare(
			'SELECT v.storage_key, v.extension FROM ' . Tables::name('source_versions') . ' v
			JOIN ' . Tables::name('sources') . " s ON s.id = v.source_id AND s.project_id = v.project_id AND s.status = 'active'
			WHERE v.project_id = %d AND v.uuid = %s AND v.purged_at IS NULL",
			$projectId, $versionUuid
		), ARRAY_A);
		$mime = $row ? (self::IMAGE_EXT[strtolower($row['extension'])] ?? null) : null;
		$path = $mime ? \App\Brainstormer\Sources\SourceStorage::path($row['storage_key']) : null;

		return $path ? ['path' => $path, 'mime' => $mime] : null;
	}

	/**
	 * Zmiana wiedzy: sugerowany zakres (sekcje z otwartymi znacznikami nieaktualności w tym raporcie + liczba sekcji
	 * do przejrzenia w drugim typie raportu). Nic nie jest regenerowane samoczynnie.
	 */
	public static function suggestions(int $projectId, array $doc): array
	{
		global $wpdb;

		$out = ['sections' => [], 'other' => []];

		foreach (DocumentService::staleMarks($projectId, $doc) as $key => $marks) {
			$out['sections'][] = ['key' => $key, 'items' => array_values(array_unique(array_column($marks, 'item_title')))];
		}

		foreach (DocumentService::TYPES as $type => $label) {
			if ($type === $doc['type']) {
				continue;
			}

			$count = (int) $wpdb->get_var($wpdb->prepare(
				'SELECT COUNT(DISTINCT target_id) FROM ' . Tables::name('stale_marks') . " WHERE project_id = %d AND target_type = %s AND status = 'open'",
				$projectId, DocumentService::targetType($type)
			));

			if ($count > 0) {
				$out['other'][] = ['type' => $type, 'label' => $label, 'sections' => $count];
			}
		}

		return $out;
	}

	public static function schema(): array
	{
		if (self::$schema === null) {
			$doc = json_decode((string) file_get_contents(get_theme_file_path('resources/strategy/schemas/page_block.v1.json')), true, 64, JSON_THROW_ON_ERROR);
			self::$schema = $doc['properties']['sections']['items']['properties']['pages']['items']['properties']['blocks']['items']['properties'];
		}

		return self::$schema;
	}

	/** Kontekst czyszczenia: dozwolone tokeny odwołań i ich typy. */
	private static function context(int $projectId, array $doc, array $server): array
	{
		$types = (int) $doc['knowledge_snapshot_id'] ? DocumentService::refTypes($projectId, (int) $doc['knowledge_snapshot_id']) : [];
		$known = [];

		foreach ($server['sections'] as $section) {
			if ($section['snapshot'] !== '' && ($snapshotId = DocumentService::snapshotIdOf($projectId, $section)) && ! isset($known[$snapshotId])) {
				$known[$snapshotId] = true;
				$types += DocumentService::refTypes($projectId, $snapshotId);
			}
		}

		$allowed = array_fill_keys(array_keys($types), true);
		array_walk_recursive($server, function ($value, $key) use (&$allowed) {
			if (is_string($value) && preg_match('/^(knowledge|chunk|note|answer|question):[0-9a-f-]{36}(:\d+:\d+)?$/', $value)) {
				$allowed[$value] = true;
			}
		});

		return ['types' => $types, 'allowed' => $allowed, 'schema' => self::schema(), 'assets' => AssetService::allowed($projectId, AssetService::backgroundRefs($server))];
	}

	/** @return array{0: array[], 1: string[], 2: string[]} sekcje, klucze zmienionych, klucze usuniętych sekcji własnych */
	private static function sections(array $incoming, array $server, array $ctx): array
	{
		$byKey = array_column($server['sections'], null, 'key');
		$templateKeys = Template::keys(Template::get($server['template']['id'], (int) $server['template']['version']));
		$out = [];
		$changed = [];
		$seen = [];

		if (count($incoming) > 40) {
			throw new ValidationException('too_many_sections', 'Dokument może mieć najwyżej 40 sekcji.', null, 422);
		}

		foreach ($incoming as $raw) {
			$key = is_array($raw) ? (string) ($raw['key'] ?? '') : '';

			if (isset($seen[$key]) || (! isset($byKey[$key]) && ! preg_match(DocumentSchema::CUSTOM_KEY, $key))) {
				throw new ValidationException('section_invalid', 'Niepoprawny albo powtórzony klucz sekcji.', null, 422);
			}

			$seen[$key] = true;
			$current = $byKey[$key] ?? null;
			$section = self::section($raw, $current, $ctx);

			if ($current !== null && Blocks::hash($section) === Blocks::hash(self::section($current, $current, $ctx))) {
				$out[] = $current; // bez zmian: sekcja zostaje dokładnie w zapisanej postaci
				continue;
			}

			$section['origin'] = $current === null || $current['origin'] === 'custom' ? 'custom' : 'manual';
			$section['edited'] = true;
			$out[] = $section;
			$changed[] = $key;
		}

		if ($missing = array_diff($templateKeys, array_keys($seen))) {
			throw new ValidationException('section_required', 'Sekcji szablonu nie można usunąć — możesz ją ukryć. Brakuje: ' . implode(', ', $missing) . '.', null, 422);
		}

		$removed = array_values(array_diff(array_keys($byKey), array_keys($seen)));

		return [$out, $changed, $removed];
	}

	private static function section(array $raw, ?array $current, array $ctx): array
	{
		$pages = is_array($raw['pages'] ?? null) && array_is_list($raw['pages']) ? $raw['pages'] : [];

		if ($pages === [] || count($pages) > 24) {
			throw new ValidationException('pages_invalid', 'Sekcja musi mieć od 1 do 24 plansz.', null, 422);
		}

		$title = self::line($raw['title'] ?? '', 190);
		$section = [
			'key' => (string) $raw['key'],
			'title' => $title !== '' ? $title : ($current['title'] ?? 'Nowa sekcja'),
			'hidden' => (bool) ($raw['hidden'] ?? false),
			'origin' => $current['origin'] ?? 'custom',
			'edited' => (bool) ($current['edited'] ?? true),
			'snapshot' => $current['snapshot'] ?? '',
			'run' => $current['run'] ?? '',
			'confidence' => 'none',
			'gaps' => $current['gaps'] ?? [],
			'assumptions' => $current['assumptions'] ?? [],
			'pages' => array_map(fn ($p) => self::page(is_array($p) ? $p : [], $ctx), $pages),
		];

		if ($current === null || isset($current['copied_from'])) {
			$from = (string) ($raw['copied_from'] ?? ($current['copied_from'] ?? ''));

			if ($from !== '' && preg_match('/^[a-z_0-9]{2,40}$/', $from)) {
				$section['copied_from'] = $from;
			}
		}

		if (! array_key_exists('run', $current ?? ['run' => 1])) {
			unset($section['run']);
		}

		$section['confidence'] = Blocks::sectionConfidence(Blocks::flatten($section));

		return $section;
	}

	private static function page(array $raw, array $ctx, bool $cover = false): array
	{
		$id = (string) ($raw['id'] ?? '');

		if (! wp_is_uuid($id)) {
			throw new ValidationException('page_invalid', 'Plansza ma niepoprawny identyfikator.', null, 422);
		}

		$blocks = is_array($raw['blocks'] ?? null) && array_is_list($raw['blocks']) ? $raw['blocks'] : [];

		if (count($blocks) > 6) {
			throw new ValidationException('blocks_limit', 'Plansza może mieć najwyżej 6 bloków.', null, 422);
		}

		$page = [
			'id' => $id,
			'type' => $cover ? 'cover' : (in_array($raw['type'] ?? '', ['section', 'content'], true) ? $raw['type'] : 'content'),
			'title' => self::line($raw['title'] ?? '', 190),
			'layout' => in_array($raw['layout'] ?? '', ['single', 'two_col', 'three_col'], true) ? $raw['layout'] : 'single',
		];

		if (! empty($raw['hidden']) && ! $cover) {
			$page['hidden'] = true;
		}

		if (isset($raw['copied_from']) && wp_is_uuid((string) $raw['copied_from'])) {
			$page['copied_from'] = (string) $raw['copied_from'];
		}

		if (isset($raw['background']) && is_array($raw['background'])) {
			$page['background'] = Theme::background($raw['background'], $ctx['assets']);
		}

		$page['blocks'] = array_map(fn ($b) => self::block(is_array($b) ? $b : [], $ctx), $blocks);

		return $page;
	}

	private static function block(array $raw, array $ctx): array
	{
		$type = (string) ($raw['type'] ?? '');

		if (! isset(self::FIELDS[$type]) || ! wp_is_uuid((string) ($raw['id'] ?? ''))) {
			throw new ValidationException('block_invalid', 'Blok ma niepoprawny typ albo identyfikator.', null, 422);
		}

		$schema = $ctx['schema'];
		$block = ['id' => (string) $raw['id'], 'type' => $type];

		foreach ($schema as $field => $node) {
			if (in_array($field, self::SYSTEM, true)) {
				continue;
			}

			if (in_array($field, self::FIELDS[$type], true) || array_key_exists($field, $raw)) {
				$block[$field] = self::clean($raw[$field] ?? null, $node, $field);
			}
		}

		$refs = [];

		foreach (is_array($raw['refs'] ?? null) ? $raw['refs'] : [] as $token) {
			if (is_string($token) && isset($ctx['allowed'][$token]) && count($refs) < 20) {
				$refs[$token] = true;
			}
		}

		$block['refs'] = array_keys($refs);
		$layout = is_array($raw['layout'] ?? null) ? $raw['layout'] : [];
		$block['layout'] = [
			'span' => max(1, min(3, (int) ($layout['span'] ?? 1))),
			'size' => in_array($layout['size'] ?? '', ['auto', 's', 'm', 'l'], true) ? $layout['size'] : 'auto',
			'align' => in_array($layout['align'] ?? '', ['start', 'center', 'end'], true) ? $layout['align'] : 'start',
		];

		if (isset($raw['copied_from']) && wp_is_uuid((string) $raw['copied_from'])) {
			$block['copied_from'] = (string) $raw['copied_from'];
		}

		if ($type === 'kpi') {
			foreach ($block['kpis'] as &$row) {
				if ($row['baseline_ref'] !== '' && ! in_array($row['baseline_ref'], $block['refs'], true)) {
					$row['baseline_ref'] = ''; // baseline tylko ze źródłem obecnym w odwołaniach bloku
				}
			}

			unset($row);
		}

		if ($type === 'image' && $block['asset_id'] !== '' && ! wp_is_uuid($block['asset_id'])) {
			$block['asset_id'] = '';
		}

		[$block] = Blocks::applyAssessment($block, array_map(fn ($t) => $ctx['types'][$t] ?? 'hypothesis', $block['refs']));

		return $block;
	}

	/** Wartość według węzła schematu: tekst bez HTML i znaków sterujących, enum z listy, liczba albo null. */
	private static function clean(mixed $value, array $node, string $field = ''): mixed
	{
		$type = $node['type'] ?? null;

		if (isset($node['enum'])) {
			return in_array($value, $node['enum'], true) ? $value : self::fallback($node);
		}

		if ($type === 'string') {
			$max = (int) ($node['maxLength'] ?? 300);

			return is_scalar($value) ? ($max > 500 || $field === 'message' ? self::multiline((string) $value, $max) : self::line((string) $value, $max)) : '';
		}

		if ($type === ['number', 'null'] || $type === 'number') {
			return self::number($value);
		}

		if ($type === 'integer') {
			return is_numeric($value) ? (int) $value : 0;
		}

		if ($type === 'boolean') {
			return (bool) $value;
		}

		if ($type === 'array') {
			$items = is_array($value) ? array_values($value) : [];

			return array_map(fn ($v) => self::clean($v, $node['items']), array_slice($items, 0, (int) ($node['maxItems'] ?? 20)));
		}

		if ($type === 'object') {
			$value = is_array($value) ? $value : [];
			$out = [];

			foreach ($node['properties'] as $k => $child) {
				if (array_key_exists($k, $value) || in_array($k, $node['required'] ?? [], true)) {
					$out[$k] = self::clean($value[$k] ?? null, $child, $k);
				}
			}

			return $out;
		}

		return null;
	}

	private static function fallback(array $node): mixed
	{
		if (isset($node['enum'])) {
			return in_array('', $node['enum'], true) ? '' : $node['enum'][0];
		}

		return match ($node['type'] ?? null) {
			'string' => '',
			'array' => [],
			'boolean' => false,
			'integer' => 0,
			'object' => self::clean([], $node),
			default => null,
		};
	}

	private static function starter(array $node): mixed
	{
		if (($node['type'] ?? null) === 'array' && ($node['items']['type'] ?? null) === 'object') {
			return [self::starterObject($node['items'])];
		}

		return ($node['type'] ?? null) === 'object' ? self::starterObject($node) : self::fallback($node);
	}

	private static function starterObject(array $node): array
	{
		$out = [];

		foreach ($node['properties'] as $k => $child) {
			if (in_array($k, $node['required'] ?? [], true)) {
				$out[$k] = ($child['type'] ?? null) === 'object' ? self::starterObject($child) : self::fallback($child);
			}
		}

		return $out;
	}

	private static function number(mixed $value): int|float|null
	{
		if (is_int($value) || is_float($value)) {
			return is_finite((float) $value) ? $value : null;
		}

		if (! is_string($value)) {
			return null;
		}

		$normalized = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim($value));

		if ($normalized === '' || ! is_numeric($normalized)) {
			return null;
		}

		return str_contains($normalized, '.') ? (float) $normalized : (int) $normalized;
	}

	private static function line(mixed $value, int $max): string
	{
		return is_scalar($value) ? mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', wp_strip_all_tags((string) $value))), 0, $max) : '';
	}

	private static function multiline(string $value, int $max): string
	{
		$value = wp_strip_all_tags(str_replace("\r\n", "\n", $value));

		return mb_substr(trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $value)), 0, $max);
	}
}
