<?php

namespace App\Brainstormer\Discovery;

use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Odpowiedzi Discovery jako niemutowalne wersje (autor, źródło, wersja pytania, której dotyczą).
 * Stan: empty (brak / wyczyszczono) · answered (wymaga treści) · unknown · not_applicable.
 * Zapis podaje wersję bazową; jeśli w międzyczasie powstała nowsza → AnswerConflictException (409) z aktualną
 * odpowiedzią, a treść użytkownika wraca do formularza — nic nie jest nadpisywane po cichu.
 */
class AnswerService
{
	/**
	 * @param array{import_batch_id?: int} $options import z FigJam: źródło `figjam` dozwolone wyłącznie razem z import_batch_id (ImportService)
	 */
	public static function save(int $userId, array $project, array $session, array $question, array $input, int $baseVersion, array $options = []): array
	{
		global $wpdb;

		DiscoveryService::authorize($userId, $project);
		$batchId = (int) ($options['import_batch_id'] ?? 0);
		$data = self::data($input, $batchId > 0);
		$answers = Tables::name('discovery_answers');
		$wpdb->query('START TRANSACTION');

		try {
			$locked = $wpdb->get_row($wpdb->prepare(
				'SELECT id, uuid, version FROM ' . Tables::name('discovery_questions') . " WHERE id = %d AND session_id = %d AND project_id = %d AND status = 'active' FOR UPDATE",
				(int) $question['id'], (int) $session['id'], (int) $project['id']
			), ARRAY_A);

			if (! $locked) {
				throw new ValidationException('question_missing', 'Pytanie nie istnieje albo zostało usunięte.', null, 404);
			}

			$current = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$answers} WHERE question_id = %d ORDER BY version_no DESC LIMIT 1", (int) $locked['id']), ARRAY_A);
			$currentVersion = (int) ($current['version_no'] ?? 0);

			if ($currentVersion !== $baseVersion) {
				$wpdb->query('ROLLBACK');

				throw new AnswerConflictException(self::history((int) $project['id'], (int) $locked['id'])[0] ?? null, $data);
			}

			if ($current && $current['state'] === $data['state'] && (string) $current['text'] === (string) $data['text'] && $current['source'] === $data['source'] && (string) $current['source_note'] === (string) $data['source_note']) {
				$wpdb->query('ROLLBACK');

				return ['version' => $currentVersion, 'changed' => false];
			}

			if (! $current && $data['state'] === 'empty') {
				$wpdb->query('ROLLBACK');

				return ['version' => 0, 'changed' => false];
			}

			$uuid = wp_generate_uuid4();
			$wpdb->insert($answers, $data + [
				'uuid' => $uuid,
				'project_id' => (int) $project['id'],
				'session_id' => (int) $session['id'],
				'question_id' => (int) $locked['id'],
				'version_no' => $currentVersion + 1,
				'question_version' => (int) $locked['version'],
				'import_batch_id' => $batchId > 0 ? $batchId : null,
				'created_by' => $userId,
				'created_at' => current_time('mysql', true),
			]);

			$wpdb->query('COMMIT');
		} catch (AnswerConflictException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		ProjectService::touch((int) $project['id'], $userId);
		Activity::log($userId, 'discovery.answer_save', 'discovery_question', $question['uuid'], (int) $project['id'], ['version' => $currentVersion + 1, 'state' => $data['state']] + ($batchId > 0 ? ['source' => 'figjam'] : []));

		return ['version' => $currentVersion + 1, 'changed' => true, 'uuid' => $uuid];
	}

	public static function history(int $projectId, int $questionId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT a.*, u.display_name AS author, src.uuid AS copied_from_uuid FROM ' . Tables::name('discovery_answers') . " a
			LEFT JOIN {$wpdb->users} u ON u.ID = a.created_by
			LEFT JOIN " . Tables::name('discovery_answers') . ' src ON src.id = a.copied_from_answer_id AND src.project_id = a.project_id
			WHERE a.question_id = %d AND a.project_id = %d ORDER BY a.version_no DESC',
			$questionId,
			$projectId
		), ARRAY_A) ?: [];
	}

	/** @return array{state: string, text: ?string, source: string, source_note: ?string} */
	private static function data(array $input, bool $import = false): array
	{
		$state = (string) ($input['state'] ?? '');
		$text = trim(sanitize_textarea_field((string) ($input['text'] ?? '')));
		$source = (string) ($input['source'] ?? 'workshop');
		$note = trim(sanitize_text_field((string) ($input['source_note'] ?? '')));

		if (! isset(Catalog::ANSWER_STATES[$state])) {
			throw new ValidationException('state_invalid', 'Wybierz stan odpowiedzi.', 'state');
		}

		if (! in_array($source, Catalog::MANUAL_SOURCES, true) && ! ($import && $source === 'figjam')) {
			throw new ValidationException('source_invalid', 'Wybierz źródło odpowiedzi.', 'source');
		}

		if ($state === 'answered' && $text === '') {
			throw new ValidationException('text_required', 'Stan „Odpowiedź” wymaga treści. Jeśli nikt nie zna odpowiedzi, wybierz „Nie wiadomo”.', 'text');
		}

		if (mb_strlen($text) > Catalog::LONG_MAX) {
			throw new ValidationException('too_long', sprintf('Odpowiedź może mieć do %d znaków.', Catalog::LONG_MAX), 'text');
		}

		if ($state === 'empty') {
			$text = '';
		}

		return [
			'state' => $state,
			'text' => $text !== '' ? $text : null,
			'source' => $source,
			'source_note' => $note !== '' ? mb_substr($note, 0, 255) : null,
		];
	}
}
