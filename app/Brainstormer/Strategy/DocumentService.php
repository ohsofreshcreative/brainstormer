<?php

namespace App\Brainstormer\Strategy;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Knowledge\Catalog;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\TextDiff;
use App\Brainstormer\Support\ValidationException;

/**
 * StrategyDocument (etap 09: typ `ux`, etap 10: typ `marketing` — niezależne; wspólna baza wiedzy i ten sam schemat). Dokument przypina snapshot wiedzy, szablon (id@wersja) i wersję schematu
 * Page/Block. Treść żyje w niemutowalnych rewizjach (`document_revisions`): każda zmiana — ręczna albo akceptacja
 * propozycji AI — tworzy nową rewizję w transakcji z blokadą wiersza dokumentu i kontrolą `lock_version`
 * (ręczny zapis) lub hasha sekcji (propozycja). Konflikt = 409 z porównaniem, nigdy ciche nadpisanie.
 * Zależności wiedza → sekcja (`knowledge_dependencies`, target `{typ}_section`, np. `ux_section`, `marketing_section`) wynikają z odwołań bloków i braków;
 * zmiana zatwierdzonej rewizji wpisu oznacza wyłącznie zależne sekcje jako nieaktualne (DependencyService).
 */
class DocumentService
{
	public const TYPES = ['ux' => 'UX Strategy', 'marketing' => 'Marketing Strategy'];

	public const ORIGINS = ['template' => 'Szablon', 'manual' => 'Ręczna edycja', 'ai_fixture' => 'Propozycja AI (FIXTURE)', 'ai' => 'Propozycja AI (LIVE)', 'editor' => 'Edytor plansz', 'restore' => 'Przywrócenie rewizji'];

	public static function authorize(int $userId, array $project): void
	{
		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Nie masz uprawnień do edycji raportów w tym projekcie.', null, 403);
		}

		if (($project['status'] ?? 'active') !== 'active') {
			throw new ValidationException('project_archived', 'Projekt jest zarchiwizowany — raport jest dostępny tylko do odczytu.', null, 409);
		}
	}

	public static function targetType(string $type): string
	{
		return $type . '_section';
	}

	/**
	 * Nowy raport z szablonu typu (ux/marketing): rewizja 1 zawiera strukturę sekcji, metodę i źródła oraz braki ze snapshotu —
	 * bez treści AI. Raport nie wymaga istnienia raportu drugiego typu.
	 */
	public static function create(int $userId, array $project, string $snapshotUuid, string $title, string $requestToken, string $type = 'ux'): array
	{
		global $wpdb;

		self::authorize($userId, $project);
		$projectId = (int) $project['id'];

		if (! isset(self::TYPES[$type])) {
			throw new ValidationException('type_invalid', 'Nieznany typ raportu.', null, 400);
		}

		if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $requestToken)) {
			throw new ValidationException('request_token_invalid', 'Formularz wygasł — odśwież stronę i spróbuj ponownie.', null, 400);
		}

		$requestKey = hash('sha256', $projectId . '|' . $type . '|' . $requestToken);

		if ($existing = self::findBy($projectId, 'd.request_key = %s', [$requestKey])) {
			return $existing; // ponowione żądanie → ten sam dokument
		}

		$snapshot = $snapshotUuid !== '' ? SnapshotService::find($projectId, $snapshotUuid) : null;

		if (! $snapshot) {
			throw new ValidationException('snapshot_invalid', 'Wybierz snapshot wiedzy z tego projektu — raport powstaje wyłącznie z zatwierdzonej wiedzy.', 'snapshot');
		}

		$title = trim(mb_substr(sanitize_text_field($title), 0, 190));

		if ($title === '') {
			$title = self::TYPES[$type] . ' — ' . $project['name'];
		}

		$template = Template::get($type);
		$content = self::fromTemplate($project, $template, $title, $snapshot);
		self::assertValid($content);

		$uuid = wp_generate_uuid4();
		$now = current_time('mysql', true);
		$wpdb->query('START TRANSACTION');

		try {
			$suppress = $wpdb->suppress_errors(true);
			$inserted = $wpdb->insert(Tables::name('strategy_documents'), [
				'uuid' => $uuid,
				'project_id' => $projectId,
				'type' => $type,
				'title' => $title,
				'template_id' => $template['id'],
				'template_version' => $template['version'],
				'schema_version' => DocumentSchema::VERSION,
				'knowledge_snapshot_id' => (int) $snapshot['id'],
				'status' => 'draft',
				'lock_version' => 1,
				'request_key' => $requestKey,
				'created_by' => $userId,
				'updated_by' => $userId,
				'created_at' => $now,
				'updated_at' => $now,
			]);
			$wpdb->suppress_errors($suppress);

			if (! $inserted) {
				$wpdb->query('ROLLBACK');

				return self::findBy($projectId, 'd.request_key = %s', [$requestKey]) ?? throw new \RuntimeException('Nie udało się utworzyć dokumentu.');
			}

			$documentId = (int) $wpdb->insert_id;
			$revisionId = self::insertRevision($projectId, $documentId, 1, null, (int) $snapshot['id'], 'template', 'Utworzono z szablonu ' . $template['id'] . '@' . $template['version'], Template::keys($template), $content, $userId);
			$wpdb->update(Tables::name('strategy_documents'), ['current_revision_id' => $revisionId], ['id' => $documentId]);
			$doc = self::findBy($projectId, 'd.id = %d', [$documentId]);

			foreach ($content['sections'] as $section) {
				self::relink($projectId, $doc, $section, (int) $snapshot['id'], $userId);
			}

			$wpdb->query('COMMIT');
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		Activity::log($userId, 'strategy.create', 'strategy_document', $uuid, $projectId, ['type' => $type, 'snapshot' => $snapshot['uuid'], 'template' => $template['id'] . '@' . $template['version']]);

		return self::find($projectId, $uuid);
	}

	/**
	 * Ręczna poprawka sekcji. `lock_version` z formularza musi być aktualny — inaczej 409 `document_changed`
	 * (nic nie zapisano; formularz zachowuje wpisaną treść i pokazuje porównanie).
	 */
	public static function saveSection(int $userId, array $project, array $doc, string $key, array $input, int $lockVersion): array
	{
		self::authorize($userId, $project);
		$projectId = (int) $project['id'];
		$current = self::section($doc['content'], $key) ?? throw new ValidationException('not_found', 'Sekcja nie istnieje w tym dokumencie.', null, 404);
		$snapshotId = self::snapshotIdOf($projectId, $current) ?? (int) $doc['knowledge_snapshot_id'];
		$section = SectionForm::apply($current, $input, self::refTypes($projectId, $snapshotId));

		// Najpierw wersja: nieaktualny formularz to zawsze konflikt, także gdy treść wygląda na niezmienioną
		if ((int) $doc['lock_version'] !== $lockVersion) {
			throw new ValidationException('document_changed', 'Dokument zmienił się od otwarcia formularza (ktoś zapisał nowszą wersję). Twoja treść nie została zapisana — porównaj zmiany poniżej.', null, 409);
		}

		$bare = fn (array $s) => Blocks::hash(array_diff_key($s, ['origin' => 1, 'edited' => 1]));

		if ($bare($section) === $bare($current)) {
			throw new ValidationException('no_changes', 'Brak zmian do zapisania.', null, 422);
		}

		$revision = self::mutate($userId, $project, $doc, $lockVersion, function (array $content) use ($key, $section, $snapshotId) {
			$content['sections'] = array_map(fn ($s) => $s['key'] === $key ? $section : $s, $content['sections']);

			return ['content' => $content, 'origin' => 'manual', 'note' => 'Ręczna poprawka sekcji', 'keys' => [$key], 'snapshot_id' => $snapshotId, 'sections' => [$section]];
		});

		Activity::log($userId, 'strategy.section_save', 'strategy_document', $doc['uuid'], $projectId, ['section' => $key, 'revision' => $revision['revision_no']]);

		return self::find($projectId, $doc['uuid']);
	}

	/**
	 * Zmiana treści w transakcji: blokada wiersza dokumentu, kontrola wersji, walidacja schematu, nowa rewizja,
	 * zależności sekcji. `$change(content, doc)` zwraca null (bez nowej rewizji — efekty uboczne zostają zatwierdzone)
	 * albo ['content', 'origin', 'note', 'keys', 'snapshot_id', 'sections' (zmienione sekcje), 'after' (callable|null)].
	 */
	public static function mutate(int $userId, array $project, array $doc, ?int $expectedLock, callable $change): ?array
	{
		global $wpdb;

		$projectId = (int) $project['id'];
		$wpdb->query('START TRANSACTION');

		try {
			$locked = $wpdb->get_row($wpdb->prepare('SELECT id, lock_version, current_revision_id FROM ' . Tables::name('strategy_documents') . ' WHERE id = %d AND project_id = %d FOR UPDATE', (int) $doc['id'], $projectId), ARRAY_A);

			if (! $locked) {
				throw new ValidationException('not_found', 'Dokument nie istnieje.', null, 404);
			}

			if ($expectedLock !== null && (int) $locked['lock_version'] !== $expectedLock) {
				throw new ValidationException('document_changed', 'Dokument zmienił się od otwarcia formularza (ktoś zapisał nowszą wersję). Twoja treść nie została zapisana — porównaj zmiany poniżej.', null, 409);
			}

			$fresh = self::findBy($projectId, 'd.id = %d', [(int) $doc['id']]);
			$result = $change($fresh['content'], $fresh);

			if ($result === null) {
				$wpdb->query('COMMIT');

				return null;
			}

			self::assertValid($result['content'], (bool) ($result['draft'] ?? false));
			$no = (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(revision_no) FROM ' . Tables::name('document_revisions') . ' WHERE document_id = %d', (int) $doc['id'])) + 1;
			$revisionId = self::insertRevision($projectId, (int) $doc['id'], $no, (int) $locked['current_revision_id'], $result['snapshot_id'], $result['origin'], $result['note'], $result['keys'], $result['content'], $userId);
			$wpdb->query($wpdb->prepare(
				'UPDATE ' . Tables::name('strategy_documents') . ' SET current_revision_id = %d, lock_version = lock_version + 1, title = %s, updated_by = %d, updated_at = %s WHERE id = %d',
				$revisionId, $result['content']['title'], $userId, current_time('mysql', true), (int) $doc['id']
			));

			foreach ($result['sections'] as $section) {
				self::relink($projectId, $fresh, $section, $result['snapshot_id'], $userId);
			}

			$revision = self::revisionById($projectId, $revisionId);

			if (isset($result['after'])) {
				($result['after'])($revision);
			}

			$wpdb->query('COMMIT');
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		return $revision;
	}

	public static function find(int $projectId, string $uuid): ?array
	{
		return wp_is_uuid($uuid) ? self::findBy($projectId, 'd.uuid = %s', [$uuid]) : null;
	}

	public static function forProject(int $projectId, string $type = 'ux'): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT d.*, r.revision_no, s.uuid AS snapshot_uuid, s.label AS snapshot_label, u.display_name AS author
			FROM ' . Tables::name('strategy_documents') . ' d
			LEFT JOIN ' . Tables::name('document_revisions') . ' r ON r.id = d.current_revision_id
			LEFT JOIN ' . Tables::name('knowledge_snapshots') . ' s ON s.id = d.knowledge_snapshot_id AND s.project_id = d.project_id
			LEFT JOIN ' . $wpdb->users . " u ON u.ID = d.updated_by
			WHERE d.project_id = %d AND d.type = %s ORDER BY d.updated_at DESC, d.id DESC",
			$projectId, $type
		), ARRAY_A) ?: [];
	}

	public static function revisions(int $projectId, int $documentId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT r.id, r.uuid, r.revision_no, r.base_revision_id, r.origin, r.change_note, r.sections_changed, r.content_hash, r.created_at, s.uuid AS snapshot_uuid, s.label AS snapshot_label, u.display_name AS author
			FROM ' . Tables::name('document_revisions') . ' r
			LEFT JOIN ' . Tables::name('knowledge_snapshots') . ' s ON s.id = r.snapshot_id AND s.project_id = r.project_id
			LEFT JOIN ' . $wpdb->users . ' u ON u.ID = r.created_by
			WHERE r.project_id = %d AND r.document_id = %d ORDER BY r.revision_no DESC',
			$projectId, $documentId
		), ARRAY_A) ?: [];
	}

	public static function revision(int $projectId, int $documentId, int $no): ?array
	{
		global $wpdb;

		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('document_revisions') . ' WHERE project_id = %d AND document_id = %d AND revision_no = %d', $projectId, $documentId, $no), ARRAY_A);

		return $row ? self::decodeRevision($row) : null;
	}

	public static function revisionById(int $projectId, int $id): ?array
	{
		global $wpdb;

		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('document_revisions') . ' WHERE project_id = %d AND id = %d', $projectId, $id), ARRAY_A);

		return $row ? self::decodeRevision($row) : null;
	}

	public static function section(array $content, string $key): ?array
	{
		foreach ($content['sections'] as $section) {
			if ($section['key'] === $key) {
				return $section;
			}
		}

		return null;
	}

	public static function targetId(array $doc, string $key): string
	{
		return $doc['uuid'] . ':' . $key;
	}

	/** Otwarte znaczniki „nieaktualna” per sekcja dokumentu. @return array<string, array> */
	public static function staleMarks(int $projectId, array $doc): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT m.id, m.target_id, m.item_id, m.created_at, i.uuid AS item_uuid, r.title AS item_title, e.kind AS event_kind
			FROM ' . Tables::name('stale_marks') . ' m
			JOIN ' . Tables::name('knowledge_items') . ' i ON i.id = m.item_id AND i.project_id = m.project_id
			JOIN ' . Tables::name('knowledge_revisions') . ' r ON r.id = i.current_revision_id
			JOIN ' . Tables::name('knowledge_change_events') . " e ON e.id = m.event_id
			WHERE m.project_id = %d AND m.target_type = %s AND m.target_id LIKE %s AND m.status = 'open' ORDER BY m.id",
			$projectId, self::targetType($doc['type']), $wpdb->esc_like($doc['uuid'] . ':') . '%'
		), ARRAY_A) ?: [];
		$out = [];

		foreach ($rows as $row) {
			$out[substr($row['target_id'], 37)][] = $row;
		}

		return $out;
	}

	/** Zależności sekcji (wpisy wiedzy, na których się opiera, i rewizje ze snapshotu). */
	public static function dependencies(int $projectId, array $doc, string $key): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT d.item_id, d.based_on_revision_id, i.uuid AS item_uuid, r.title, r.type, r.revision_no, (i.approved_revision_id <> d.based_on_revision_id) AS newer
			FROM ' . Tables::name('knowledge_dependencies') . ' d
			JOIN ' . Tables::name('knowledge_items') . ' i ON i.id = d.item_id AND i.project_id = d.project_id
			LEFT JOIN ' . Tables::name('knowledge_revisions') . ' r ON r.id = d.based_on_revision_id
			WHERE d.project_id = %d AND d.target_type = %s AND d.target_id = %s ORDER BY r.title',
			$projectId, self::targetType($doc['type']), self::targetId($doc, $key)
		), ARRAY_A) ?: [];
	}

	/** Przegląd znaczników sekcji: zależność wskazuje odtąd bieżącą zatwierdzoną rewizję. Treść bez zmian. */
	public static function acknowledge(int $userId, array $project, array $doc, string $key): int
	{
		global $wpdb;

		self::authorize($userId, $project);
		$marks = self::staleMarks((int) $project['id'], $doc)[$key] ?? [];

		foreach ($marks as $mark) {
			\App\Brainstormer\Knowledge\DependencyService::acknowledge($userId, $project, (int) $mark['id']);
		}

		if ($marks) {
			Activity::log($userId, 'strategy.stale_ack', 'strategy_document', $doc['uuid'], (int) $project['id'], ['section' => $key, 'marks' => count($marks)]);
		}

		return count($marks);
	}

	/**
	 * Etykiety odwołań (wyłącznie wpisy tego projektu): token → tytuł, typ, uuid. Token spoza projektu nie dostaje etykiety
	 * (widok pokazuje „źródło niedostępne”).
	 * @return array<string, array{title: string, type: string, uuid: string}>
	 */
	public static function refLabels(int $projectId, array $sections): array
	{
		global $wpdb;

		$uuids = [];

		foreach ($sections as $section) {
			foreach ($section ? Blocks::sectionRefs($section) : [] as $token) {
				if (str_starts_with($token, 'knowledge:') && wp_is_uuid(substr($token, 10))) {
					$uuids[substr($token, 10)] = true;
				}
			}
		}

		if ($uuids === []) {
			return [];
		}

		$in = implode(',', array_map(fn ($u) => $wpdb->prepare('%s', $u), array_keys($uuids)));
		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT i.uuid, r.title, r.type FROM ' . Tables::name('knowledge_items') . ' i JOIN ' . Tables::name('knowledge_revisions') . " r ON r.id = COALESCE(i.approved_revision_id, i.current_revision_id)
			WHERE i.project_id = %d AND i.uuid IN ({$in})",
			$projectId
		), ARRAY_A) ?: [];
		$out = [];

		foreach ($rows as $row) {
			$out['knowledge:' . $row['uuid']] = $row;
		}

		return $out;
	}

	/** Porównanie dwóch sekcji (diff liniowy). */
	public static function diff(?array $old, ?array $new): array
	{
		return TextDiff::lines(Blocks::toText($old), Blocks::toText($new));
	}

	/** Typy wpisów w snapshotcie: token knowledge:{uuid} → typ (fact/hypothesis/…). */
	public static function refTypes(int $projectId, int $snapshotId): array
	{
		$out = [];

		foreach (SnapshotService::items($projectId, $snapshotId) as $row) {
			$out['knowledge:' . $row['item_uuid']] = $row['type'];
		}

		return $out;
	}

	/** Braki danych ze snapshotu dla sekcji (wpisy typu „brak” z kategorii sekcji). */
	public static function snapshotGaps(int $projectId, int $snapshotId, array $templateSection): array
	{
		$gaps = [];

		foreach (SnapshotService::items($projectId, $snapshotId) as $row) {
			if ($row['type'] === 'gap' && in_array($row['category'], $templateSection['categories'], true)) {
				$gaps[] = ['text' => mb_substr($row['title'], 0, 300), 'refs' => ['knowledge:' . $row['item_uuid']], 'origin' => 'template'];
			}
		}

		return $gaps;
	}

	public static function snapshotIdOf(int $projectId, array $section): ?int
	{
		$snapshot = $section['snapshot'] !== '' ? SnapshotService::find($projectId, $section['snapshot']) : null;

		return $snapshot ? (int) $snapshot['id'] : null;
	}

	private static function fromTemplate(array $project, array $template, string $title, array $snapshot): array
	{
		$projectId = (int) $project['id'];
		$items = SnapshotService::items($projectId, (int) $snapshot['id']);
		$types = array_count_values(array_column($items, 'type'));
		$sections = [];

		foreach ($template['sections'] as $tpl) {
			$blocks = [];
			$gaps = self::snapshotGaps($projectId, (int) $snapshot['id'], $tpl);

			if (! empty($tpl['deterministic'])) {
				[$blocks, $extraGaps] = self::methodBlocks($items, $types, $snapshot, $template['document_type']);
				$gaps = array_merge($gaps, $extraGaps);
			}

			$sections[] = [
				'key' => $tpl['key'],
				'title' => $tpl['title'],
				'hidden' => false,
				'origin' => 'template',
				'edited' => false,
				'snapshot' => $snapshot['uuid'],
				'run' => '',
				'confidence' => Blocks::sectionConfidence($blocks),
				'gaps' => $gaps,
				'assumptions' => [],
				'pages' => Blocks::paginate($tpl['title'], $blocks),
			];
		}

		return [
			'schema' => DocumentSchema::VERSION,
			'document_type' => $template['document_type'],
			'template' => ['id' => $template['id'], 'version' => (int) $template['version']],
			'format' => '16:9',
			'title' => $title,
			'cover' => ['id' => wp_generate_uuid4(), 'type' => 'cover', 'title' => $title, 'layout' => 'single', 'blocks' => [
				self::block('text', ['text' => mb_substr($project['name'] . ($project['company'] ? ' · ' . $project['company'] : '') . "\n" . self::TYPES[$template['document_type']] . ' · szkic na podstawie snapshotu „' . $snapshot['label'] . '”', 0, 4000)], []),
			]],
			'sections' => $sections,
		];
	}

	/**
	 * Sekcja deterministyczna (UX: „Cele, metoda i źródła”, marketing: „Cele i baseline”) bez AI: metoda i źródła ze
	 * snapshotu oraz zatwierdzone cele (z odwołaniami). Marketing: zasada baseline (brak = brak danych, nie zero).
	 */
	private static function methodBlocks(array $items, array $types, array $snapshot, string $docType = 'ux'): array
	{
		$label = fn (string $type) => Catalog::TYPES[$type] ?? $type;
		$blocks = [self::block('text', [
			'title' => 'Metoda',
			'text' => sprintf(
				"Raport powstaje wyłącznie z zatwierdzonej wiedzy snapshotu „%s” (%s). Wpisy: %d — fakty: %d, hipotezy: %d, rekomendacje: %d, braki: %d.\nTreść sekcji to szkic do przeglądu: propozycje AI i ręczne poprawki trafiają do raportu dopiero po akceptacji.",
				$snapshot['label'], get_date_from_gmt($snapshot['created_at'], 'Y-m-d H:i'), count($items),
				$types['fact'] ?? 0, $types['hypothesis'] ?? 0, $types['recommendation'] ?? 0, $types['gap'] ?? 0
			),
		], [])];

		$goals = array_values(array_filter($items, fn ($row) => in_array($row['category'], ['goals', 'company'], true) && $row['type'] !== 'gap'));
		$gaps = [];

		if ($goals) {
			$blocks[] = self::block('list', [
				'title' => 'Cele i kontekst (zatwierdzona wiedza)',
				'items' => array_map(fn ($row) => mb_substr($row['title'] . ' — ' . $label($row['type']), 0, 500), array_slice($goals, 0, 20)),
			], array_map(fn ($row) => ['token' => 'knowledge:' . $row['item_uuid'], 'type' => $row['type']], array_slice($goals, 0, 20)));
		} else {
			$gaps[] = ['text' => 'Brak zatwierdzonych celów i kontekstu firmy w snapshotcie — uzupełnij w Discovery lub w module Wiedza.', 'refs' => [], 'origin' => 'template'];
		}

		if ($docType === 'marketing') {
			$facts = count(array_filter($goals, fn ($row) => $row['type'] === 'fact' && $row['category'] === 'goals'));
			$blocks[] = self::block('text', [
				'title' => 'Baseline',
				'text' => 'Wartości wyjściowe (baseline) KPI przyjmujemy wyłącznie z faktów ze źródłem. Brak baseline oznacza „brak danych”, nie zero — cel liczbowy jest wtedy hipotezą do weryfikacji po pierwszym pomiarze. Prognozy i scenariusze budżetu nie są gwarancją wyniku; wartości rzeczywiste wpisuje się ręcznie z opisem źródła (bez integracji z systemami reklamowymi).',
			], []);

			if ($facts === 0) {
				$gaps[] = ['text' => 'Brak baseline: snapshot nie zawiera faktów o obecnych wynikach (cele i KPI) — uzupełnij dane przed ustaleniem celów liczbowych.', 'refs' => [], 'origin' => 'template'];
			}
		}

		$blocks[] = self::block('table', [
			'title' => 'Źródła',
			'columns' => ['Źródło', 'Wartość'],
			'rows' => [
				['Snapshot wiedzy', mb_substr($snapshot['label'], 0, 500)],
				['Data snapshotu', get_date_from_gmt($snapshot['created_at'], 'Y-m-d H:i')],
				['Liczba wpisów', (string) count($items)],
				['Suma kontrolna (SHA-256)', substr($snapshot['checksum'], 0, 16) . '…'],
			],
		], []);

		return [$blocks, $gaps];
	}

	/** @param array<int, array{token: string, type: string}> $refs */
	private static function block(string $type, array $fields, array $refs): array
	{
		return Blocks::applyAssessment(['id' => wp_generate_uuid4(), 'type' => $type] + $fields + ['refs' => array_column($refs, 'token')], array_column($refs, 'type'))[0];
	}

	private static function assertValid(array $content, bool $draft = false): void
	{
		$errors = DocumentSchema::validate($content, $draft);

		if ($errors !== []) {
			throw new ValidationException('schema_invalid', 'Treść dokumentu jest niezgodna ze schematem ' . DocumentSchema::VERSION . ': ' . implode('; ', array_slice($errors, 0, 3)), null, 422);
		}
	}

	private static function insertRevision(int $projectId, int $documentId, int $no, ?int $baseId, ?int $snapshotId, string $origin, string $note, array $keys, array $content, int $userId): int
	{
		global $wpdb;

		$json = (string) wp_json_encode($content, JSON_UNESCAPED_UNICODE);
		$ok = $wpdb->insert(Tables::name('document_revisions'), [
			'uuid' => wp_generate_uuid4(),
			'project_id' => $projectId,
			'document_id' => $documentId,
			'revision_no' => $no,
			'base_revision_id' => $baseId,
			'snapshot_id' => $snapshotId,
			'origin' => $origin,
			'change_note' => mb_substr($note, 0, 500),
			'sections_changed' => mb_substr(implode(',', $keys), 0, 500),
			'content' => $json,
			'content_hash' => hash('sha256', $json),
			'created_by' => $userId,
			'created_at' => current_time('mysql', true),
		]);

		if (! $ok) {
			throw new \RuntimeException('Nie udało się zapisać rewizji dokumentu.');
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Zależności sekcji = odwołania jej bloków i braków. `based_on_revision_id` = rewizja ze snapshotu, na którym
	 * sekcja się opiera. Znaczniki stale dla wpisów, których sekcja już nie używa albo których bieżącą rewizję
	 * sekcja teraz odzwierciedla, są zamykane jako przejrzane (sekcja została zbudowana na nowo).
	 */
	public static function relink(int $projectId, array $doc, array $section, ?int $snapshotId, int $userId): void
	{
		global $wpdb;

		$targetId = self::targetId($doc, $section['key']);
		$pinned = [];

		foreach ($snapshotId ? SnapshotService::items($projectId, $snapshotId) : [] as $row) {
			$pinned[$row['item_uuid']] = ['item_id' => (int) $row['item_id'], 'revision_id' => (int) $row['id']];
		}

		$deps = [];

		foreach (Blocks::sectionRefs($section) as $token) {
			$uuid = str_starts_with($token, 'knowledge:') ? substr($token, 10) : '';

			if (isset($pinned[$uuid])) {
				$deps[$pinned[$uuid]['item_id']] = $pinned[$uuid]['revision_id'];
			}
		}

		$table = Tables::name('knowledge_dependencies');
		$keep = $deps ? ' AND item_id NOT IN (' . implode(',', array_map('intval', array_keys($deps))) . ')' : '';
		$targetType = self::targetType($doc['type']);
		$wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE project_id = %d AND target_type = %s AND target_id = %s{$keep}", $projectId, $targetType, $targetId));

		foreach ($deps as $itemId => $revisionId) {
			$wpdb->query($wpdb->prepare(
				"INSERT INTO {$table} (project_id, item_id, target_type, target_id, document_type, based_on_revision_id, created_at) VALUES (%d, %d, %s, %s, %s, %d, %s)
				ON DUPLICATE KEY UPDATE based_on_revision_id = VALUES(based_on_revision_id)",
				$projectId, $itemId, $targetType, $targetId, $doc['type'], $revisionId, current_time('mysql', true)
			));
		}

		$marks = Tables::name('stale_marks');
		$events = Tables::name('knowledge_change_events');
		$reflected = $deps ? ' OR (' . implode(' OR ', array_map(fn ($item, $rev) => sprintf('(m.item_id = %d AND e.to_revision_id = %d)', $item, $rev), array_keys($deps), $deps)) . ')' : '';
		$wpdb->query($wpdb->prepare(
			"UPDATE {$marks} m JOIN {$events} e ON e.id = m.event_id SET m.status = 'acknowledged', m.acknowledged_by = %d, m.acknowledged_at = %s
			WHERE m.project_id = %d AND m.target_type = %s AND m.target_id = %s AND m.status = 'open' AND (m.item_id NOT IN (" . ($deps ? implode(',', array_map('intval', array_keys($deps))) : '0') . "){$reflected})",
			$userId, current_time('mysql', true), $projectId, $targetType, $targetId
		));
	}

	private static function findBy(int $projectId, string $where, array $args): ?array
	{
		global $wpdb;

		$row = $wpdb->get_row($wpdb->prepare(
			'SELECT d.*, r.revision_no, r.uuid AS revision_uuid, r.content, r.content_hash, r.origin AS revision_origin, r.created_at AS revision_at,
				s.uuid AS snapshot_uuid, s.label AS snapshot_label, s.purpose AS snapshot_purpose, u.display_name AS author
			FROM ' . Tables::name('strategy_documents') . ' d
			LEFT JOIN ' . Tables::name('document_revisions') . ' r ON r.id = d.current_revision_id AND r.project_id = d.project_id
			LEFT JOIN ' . Tables::name('knowledge_snapshots') . ' s ON s.id = d.knowledge_snapshot_id AND s.project_id = d.project_id
			LEFT JOIN ' . $wpdb->users . " u ON u.ID = d.updated_by
			WHERE d.project_id = %d AND {$where}",
			$projectId, ...$args
		), ARRAY_A);

		if (! $row) {
			return null;
		}

		$row['content'] = $row['content'] !== null ? json_decode((string) $row['content'], true) : null;
		$row['lock_version'] = (int) $row['lock_version'];

		return $row;
	}

	private static function decodeRevision(array $row): array
	{
		$row['content_data'] = json_decode((string) $row['content'], true);
		$row['intact'] = hash_equals((string) $row['content_hash'], hash('sha256', (string) $row['content']));

		return $row;
	}
}
