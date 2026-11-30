<?php

namespace App\Brainstormer\Strategy;

use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Ai\ProposalService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\TextDiff;
use App\Brainstormer\Support\ValidationException;

/**
 * AI na poziomie planszy (edytor, etap 11): rozbuduj / skróć / alternatywa / generuj z Discovery. Wynik to zawsze
 * propozycja (generation_proposals, target `document_page`) z diffem względem bieżącej planszy. Akceptacja:
 *  - wymaga aktualnej `lock_version` edytora (niezapisane zmiany najpierw trafiają do dokumentu),
 *  - porównuje hash planszy z chwili zlecenia z bieżącym — ręczna zmiana planszy po zleceniu = `conflict`, nic nie
 *    jest nadpisywane (AI respektuje ręczne poprawki),
 *  - tworzy jedną nową rewizję z zastąpionymi blokami tej planszy (nowe ID bloków, układ domyślny).
 * Odrzucenie nie zmienia dokumentu. AI nie zatwierdza własnych propozycji.
 */
class PageAiService
{
	public const TARGET = 'document_page';

	/** @return array{0: array, 1: array}|null [sekcja, plansza] */
	public static function locate(array $content, string $pageId): ?array
	{
		foreach ($content['sections'] as $section) {
			foreach ($section['pages'] as $page) {
				if ($page['id'] === $pageId) {
					return [$section, $page];
				}
			}
		}

		return null;
	}

	public static function pageHash(array $page): string
	{
		return Blocks::hash(['title' => $page['title'], 'layout' => $page['layout'], 'blocks' => $page['blocks']]);
	}

	/** Bloki dozwolone na planszy: z sekcji szablonu (sekcja własna — wszystkie typy treści), bez obrazów. */
	public static function allowedBlocks(array $doc, string $sectionKey): array
	{
		$section = Template::section(Template::get($doc['type'], (int) $doc['template_version']), $sectionKey);

		return array_values(array_diff($section['blocks'] ?? array_keys(Blocks::TYPES), ['image']));
	}

	public static function request(int $userId, array $project, array $doc, string $pageId, string $action, string $requestToken, array $options = []): array
	{
		DocumentService::authorize($userId, $project);

		return GenerationService::request($userId, $project, 'page_edit', [
			'snapshot' => (string) $doc['snapshot_uuid'],
			'document' => $doc['uuid'],
			'page' => $pageId,
			'action' => $action,
		], $requestToken, $options);
	}

	public static function runBelongs(array $run, array $doc): bool
	{
		return $run['kind'] === 'page_edit' && ($run['params_data']['document'] ?? '') === $doc['uuid'];
	}

	/** Propozycje przebiegu z podglądem: bieżąca plansza, proponowana, diff i informacja o zmianie od zlecenia. */
	public static function review(int $projectId, array $doc, array $run): array
	{
		$out = [];

		foreach (ProposalService::forRun($projectId, (int) $run['id']) as $p) {
			if ($p['target_type'] !== self::TARGET || ! str_starts_with((string) $p['target_id'], $doc['uuid'] . ':')) {
				continue;
			}

			$payload = $p['payload_data'];
			$found = self::locate($doc['content'], $payload['page_id']);
			$current = $found[1] ?? null;
			$proposed = $current ? self::build($current, $payload) : null;
			$out[] = [
				'uuid' => $p['uuid'],
				'status' => $p['status'],
				'mode' => $p['mode'],
				'action' => $payload['action'],
				'page_id' => $payload['page_id'],
				'section_key' => $payload['section_key'],
				'flags' => $p['flag_list'],
				'notes' => $payload['notes'] ?? [],
				'changed_since' => ! $current || self::pageHash($current) !== $payload['base_page_hash'],
				'missing' => $current === null,
				'diff' => TextDiff::lines(self::text($current), self::text($proposed)),
				'proposed' => $proposed,
			];
		}

		return $out;
	}

	/** @return array{outcome: string, revision: ?array} outcome: accepted | conflict | already | decided */
	public static function accept(int $userId, array $project, array $doc, array $proposal, int $lockVersion): array
	{
		global $wpdb;

		DocumentService::authorize($userId, $project);
		$projectId = (int) $project['id'];

		if ($proposal['target_type'] !== self::TARGET || ! str_starts_with((string) $proposal['target_id'], $doc['uuid'] . ':')) {
			throw new ValidationException('not_found', 'Propozycja nie dotyczy tego dokumentu.', null, 404);
		}

		$table = Tables::name('generation_proposals');
		$outcome = 'decided';
		$revision = DocumentService::mutate($userId, $project, $doc, $lockVersion, function (array $content) use ($proposal, $projectId, $table, $wpdb, $userId, &$outcome) {
			$status = $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE id = %d AND project_id = %d FOR UPDATE", (int) $proposal['id'], $projectId));

			if ($status !== 'pending') {
				$outcome = $status === 'accepted' ? 'already' : ($status === 'conflict' ? 'conflict' : 'decided');

				return null;
			}

			$payload = $proposal['payload_data'];
			$found = self::locate($content, $payload['page_id']);

			if (! $found || self::pageHash($found[1]) !== $payload['base_page_hash']) {
				$wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'conflict' WHERE id = %d AND status = 'pending'", (int) $proposal['id']));
				$outcome = 'conflict';

				return null;
			}

			[$section, $page] = $found;
			$newPage = self::build($page, $payload);
			$section['pages'] = array_map(fn ($p) => $p['id'] === $page['id'] ? $newPage : $p, $section['pages']);
			$section['origin'] = $proposal['mode'] === 'live' ? 'ai' : 'ai_fixture';
			$section['run'] = $proposal['run_uuid'] ?? ($section['run'] ?? '');
			$section['confidence'] = Blocks::sectionConfidence(Blocks::flatten($section));
			$content['sections'] = array_map(fn ($s) => $s['key'] === $section['key'] ? $section : $s, $content['sections']);
			$outcome = 'accepted';

			return [
				'content' => $content,
				'draft' => true,
				'origin' => $proposal['mode'] === 'live' ? 'ai' : 'ai_fixture',
				'note' => sprintf('Akceptacja propozycji AI planszy (%s, %s)', \App\Brainstormer\Ai\Prompts::PAGE_ACTIONS[$payload['action']] ?? $payload['action'], strtoupper($proposal['mode'])),
				'keys' => [$section['key']],
				'snapshot_id' => (int) $proposal['snapshot_id'] ?: null,
				'sections' => [$section],
				'after' => function (array $revision) use ($proposal, $table, $userId, $wpdb) {
					$wpdb->query($wpdb->prepare(
						"UPDATE {$table} SET status = 'accepted', decided_by = %d, decided_at = %s, applied_ref = %s WHERE id = %d AND status = 'pending'",
						$userId, current_time('mysql', true), $revision['uuid'], (int) $proposal['id']
					));
				},
			];
		});

		Activity::log($userId, 'strategy.page_ai_' . $outcome, 'strategy_document', $doc['uuid'], $projectId, ['proposal' => $proposal['uuid'], 'revision' => $revision['revision_no'] ?? null]);

		return ['outcome' => $outcome, 'revision' => $revision];
	}

	public static function reject(int $userId, array $project, array $doc, array $proposal): string
	{
		DocumentService::authorize($userId, $project);

		if ($proposal['target_type'] !== self::TARGET || ! str_starts_with((string) $proposal['target_id'], $doc['uuid'] . ':')) {
			throw new ValidationException('not_found', 'Propozycja nie dotyczy tego dokumentu.', null, 404);
		}

		if ($proposal['status'] === 'rejected') {
			return 'already';
		}

		ProposalService::reject($userId, $project, $proposal, 'Odrzucono w edytorze plansz');
		Activity::log($userId, 'strategy.page_ai_reject', 'strategy_document', $doc['uuid'], (int) $project['id'], ['proposal' => $proposal['uuid']]);

		return 'rejected';
	}

	/** Plansza po zastosowaniu propozycji: te same id i układ planszy, bloki z nowymi id. */
	private static function build(array $page, array $payload): array
	{
		$page['blocks'] = array_map(fn ($b) => ['id' => wp_generate_uuid4()] + $b + ['layout' => ['span' => 1, 'size' => 'auto', 'align' => 'start']], array_slice($payload['blocks'], 0, 6));

		if (trim((string) ($payload['title'] ?? '')) !== '') {
			$page['title'] = mb_substr($payload['title'], 0, 190);
		}

		return $page;
	}

	private static function text(?array $page): string
	{
		return $page ? Blocks::toText(['title' => $page['title'] ?: 'Plansza', 'pages' => [$page], 'gaps' => [], 'assumptions' => []]) : '';
	}
}
