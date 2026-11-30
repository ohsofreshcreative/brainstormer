<?php

namespace App\Brainstormer\Discovery;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Wspólna praca na warsztacie bez websocketów: przeglądarki co kilka sekund pytają o stan (polling).
 * - `stamp` zmienia się przy każdej zmianie pytań, sekcji lub odpowiedzi → klient dociąga świeży widok;
 * - obecność: kto jest na warsztacie (ostatnie 30 s) i w którym polu pisze;
 * - czat zespołu: tylko członkowie projektu, wiadomości od podanego id.
 */
final class LiveService
{
	public const ONLINE_SECONDS = 30;
	public const MESSAGE_MAX = 2_000;

	public static function poll(int $userId, array $project, array $session, int $afterMessage, string $field): array
	{
		global $wpdb;

		$sid = (int) $session['id'];
		$field = preg_match('/^[a-z]-[0-9a-f-]{36}$/', $field) ? $field : null;

		$wpdb->query($wpdb->prepare(
			'REPLACE INTO ' . Tables::name('live_presence') . ' (session_id, user_id, project_id, field, seen_at) VALUES (%d, %d, %d, ' . ($field ? '%s' : 'NULL') . ', %s)',
			...array_values(array_filter([$sid, $userId, (int) $project['id'], $field, current_time('mysql', true)], fn ($v) => $v !== null))
		));

		$people = $wpdb->get_results($wpdb->prepare(
			'SELECT p.user_id, p.field, u.display_name FROM ' . Tables::name('live_presence') . " p JOIN {$wpdb->users} u ON u.ID = p.user_id
			WHERE p.session_id = %d AND p.seen_at >= %s ORDER BY u.display_name",
			$sid, gmdate('Y-m-d H:i:s', time() - self::ONLINE_SECONDS)
		), ARRAY_A) ?: [];

		return [
			'stamp' => self::stamp($sid),
			'me' => $userId,
			'people' => array_map(fn ($p) => ['id' => (int) $p['user_id'], 'name' => $p['display_name'], 'initials' => self::initials($p['display_name']), 'field' => $p['field']], $people),
			'messages' => self::messages($sid, $afterMessage),
		];
	}

	public static function send(int $userId, array $project, array $session, string $body): array
	{
		global $wpdb;

		if (! ProjectPolicy::canView($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Brak dostępu do projektu.', null, 403);
		}

		$body = trim(sanitize_textarea_field($body));

		if ($body === '') {
			throw new ValidationException('message_empty', 'Wpisz wiadomość.', 'body', 422);
		}

		if (mb_strlen($body) > self::MESSAGE_MAX) {
			throw new ValidationException('message_too_long', sprintf('Wiadomość może mieć do %d znaków.', self::MESSAGE_MAX), 'body', 422);
		}

		$wpdb->insert(Tables::name('chat_messages'), [
			'uuid' => wp_generate_uuid4(),
			'project_id' => (int) $project['id'],
			'session_id' => (int) $session['id'],
			'user_id' => $userId,
			'body' => $body,
			'created_at' => current_time('mysql', true),
		]);

		return ['id' => (int) $wpdb->insert_id];
	}

	/**
	 * Wpis jednej osoby przy pytaniu (każdy pisze we własnym polu, bez nadpisywania innych). Oficjalna odpowiedź
	 * jest składana z wpisów: jedna osoba → sam tekst, kilka → „Imię: tekst” jeden pod drugim.
	 */
	public static function saveNote(int $userId, array $project, array $session, array $question, string $text): void
	{
		global $wpdb;

		$t = Tables::name('answer_notes');
		$text = mb_substr(trim(sanitize_textarea_field($text)), 0, Catalog::LONG_MAX);
		$qid = (int) $question['id'];
		$now = current_time('mysql', true);

		// Odpowiedź sprzed wpisów (np. import z FigJam) zostaje jako wpis jej autora, żeby nie zginęła.
		if (! $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE question_id = %d", $qid)) && $question['answer_state'] === 'answered' && trim((string) $question['answer_text']) !== '') {
			$author = (int) $wpdb->get_var($wpdb->prepare('SELECT created_by FROM ' . Tables::name('discovery_answers') . ' WHERE question_id = %d ORDER BY version_no DESC LIMIT 1', $qid));
			$wpdb->insert($t, ['project_id' => (int) $project['id'], 'session_id' => (int) $session['id'], 'question_id' => $qid, 'user_id' => $author ?: $userId, 'text' => (string) $question['answer_text'], 'created_at' => $now, 'updated_at' => $now]);
		}

		if ($text === '') {
			$wpdb->delete($t, ['question_id' => $qid, 'user_id' => $userId]);
		} else {
			$wpdb->query($wpdb->prepare(
				"INSERT INTO {$t} (project_id, session_id, question_id, user_id, text, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, %s)
				ON DUPLICATE KEY UPDATE text = VALUES(text), updated_at = VALUES(updated_at)",
				(int) $project['id'], (int) $session['id'], $qid, $userId, $text, $now, $now
			));
		}

		$notes = self::notes((int) $session['id'])[$qid] ?? [];
		$combined = count($notes) === 1 ? $notes[0]['text'] : implode("\n\n", array_map(fn ($n) => $n['name'] . ': ' . $n['text'], $notes));

		// Zapis oficjalnej odpowiedzi na najnowszej wersji (równoległe zapisy: ponów kilka razy).
		for ($i = 0; $i < 4; $i++) {
			$fresh = DiscoveryService::findQuestion((int) $project['id'], (int) $session['id'], $question['uuid'], true);

			try {
				AnswerService::save($userId, $project, $session, $fresh ?? $question, ['state' => $combined === '' ? 'empty' : 'answered', 'text' => $combined, 'source' => 'workshop'], (int) ($fresh['answer_version'] ?? 0));

				return;
			} catch (AnswerConflictException) {
				usleep(100_000);
			}
		}
	}

	/** @return array<int, array<int, array{user: int, name: string, text: string}>> wpisy wg question_id */
	public static function notes(int $sessionId): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT n.question_id, n.user_id, n.text, u.display_name FROM ' . Tables::name('answer_notes') . " n LEFT JOIN {$wpdb->users} u ON u.ID = n.user_id
			WHERE n.session_id = %d ORDER BY n.created_at, n.id",
			$sessionId
		), ARRAY_A) ?: [];
		$out = [];

		foreach ($rows as $r) {
			$out[(int) $r['question_id']][] = ['user' => (int) $r['user_id'], 'name' => (string) ($r['display_name'] ?? 'Usunięty użytkownik'), 'text' => (string) $r['text']];
		}

		return $out;
	}

	/** Tryb warsztatu: przygotowanie (generowanie i edycja pytań) albo prowadzenie (tylko dopisywanie pytań i odpowiedzi). */
	public static function runMode(array $session): bool
	{
		return (bool) get_option('bstorm_ws_run_' . (int) $session['id'], false);
	}

	public static function setRunMode(array $session, bool $run): void
	{
		$run ? update_option('bstorm_ws_run_' . (int) $session['id'], 1, false) : delete_option('bstorm_ws_run_' . (int) $session['id']);
	}

	/** Wspólne notatki warsztatu: dodaje każdy członek zespołu z prawem edycji; usunąć może autor. */
	public static function addNote(int $userId, array $project, array $session, string $body): void
	{
		global $wpdb;

		$body = mb_substr(trim(sanitize_textarea_field($body)), 0, 5_000);

		if ($body === '') {
			throw new ValidationException('note_empty', 'Wpisz notatkę.', 'body', 422);
		}

		$now = current_time('mysql', true);
		$wpdb->insert(Tables::name('workshop_notes'), ['uuid' => wp_generate_uuid4(), 'project_id' => (int) $project['id'], 'session_id' => (int) $session['id'], 'user_id' => $userId, 'body' => $body, 'created_at' => $now, 'updated_at' => $now]);
	}

	public static function deleteNote(int $userId, array $session, string $uuid): void
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('workshop_notes') . " SET status = 'deleted', updated_at = %s WHERE uuid = %s AND session_id = %d AND user_id = %d",
			current_time('mysql', true), $uuid, (int) $session['id'], $userId
		));
	}

	public static function workshopNotes(int $sessionId): array
	{
		global $wpdb;

		return array_map(fn ($r) => ['uuid' => $r['uuid'], 'user' => (int) $r['user_id'], 'name' => (string) ($r['display_name'] ?? 'Usunięty użytkownik'), 'body' => $r['body'], 'time' => get_date_from_gmt($r['created_at'], 'H:i')],
			$wpdb->get_results($wpdb->prepare(
				'SELECT n.uuid, n.user_id, n.body, n.created_at, u.display_name FROM ' . Tables::name('workshop_notes') . " n LEFT JOIN {$wpdb->users} u ON u.ID = n.user_id
				WHERE n.session_id = %d AND n.status = 'active' ORDER BY n.id LIMIT 500",
				$sessionId
			), ARRAY_A) ?: []);
	}

	/** Ostatnie wiadomości (pierwsze wczytanie: 50 najnowszych; potem tylko nowsze niż $after). */
	public static function messages(int $sessionId, int $after = 0): array
	{
		global $wpdb;

		$t = Tables::name('chat_messages');
		$rows = $after > 0
			? $wpdb->get_results($wpdb->prepare("SELECT m.id, m.user_id, m.body, m.created_at, u.display_name FROM {$t} m LEFT JOIN {$wpdb->users} u ON u.ID = m.user_id WHERE m.session_id = %d AND m.id > %d ORDER BY m.id LIMIT 100", $sessionId, $after), ARRAY_A)
			: array_reverse($wpdb->get_results($wpdb->prepare("SELECT m.id, m.user_id, m.body, m.created_at, u.display_name FROM {$t} m LEFT JOIN {$wpdb->users} u ON u.ID = m.user_id WHERE m.session_id = %d ORDER BY m.id DESC LIMIT 50", $sessionId), ARRAY_A) ?: []);

		return array_map(fn ($m) => [
			'id' => (int) $m['id'],
			'user' => (int) $m['user_id'],
			'name' => (string) ($m['display_name'] ?? 'Usunięty użytkownik'),
			'body' => (string) $m['body'],
			'time' => get_date_from_gmt($m['created_at'], 'H:i'),
		], $rows ?: []);
	}

	/** Odcisk stanu warsztatu: wersja zestawu, ostatnia zmiana pytań i najnowsza odpowiedź. */
	public static function stamp(int $sessionId): string
	{
		global $wpdb;

		$row = $wpdb->get_row($wpdb->prepare(
			'SELECT s.set_version, s.status, s.updated_at,
				(SELECT CONCAT(COUNT(*), ":", COALESCE(MAX(q.updated_at), "")) FROM ' . Tables::name('discovery_questions') . " q WHERE q.session_id = s.id AND q.status = 'active') AS q,
				(SELECT COALESCE(MAX(a.id), 0) FROM " . Tables::name('discovery_answers') . ' a WHERE a.session_id = s.id) AS a,
				(SELECT CONCAT(COUNT(*), ":", COALESCE(MAX(n.updated_at), "")) FROM ' . Tables::name('answer_notes') . ' n WHERE n.session_id = s.id) AS n,
				(SELECT CONCAT(COUNT(*), ":", COALESCE(MAX(w.updated_at), "")) FROM ' . Tables::name('workshop_notes') . ' w WHERE w.session_id = s.id) AS w
			FROM ' . Tables::name('discovery_sessions') . ' s WHERE s.id = %d',
			$sessionId
		), ARRAY_A);

		$row['run'] = (bool) get_option('bstorm_ws_run_' . $sessionId, false);

		return substr(hash('sha256', (string) wp_json_encode($row)), 0, 16);
	}

	private static function initials(string $name): string
	{
		$parts = preg_split('/\s+/u', trim($name)) ?: [];

		return mb_strtoupper(implode('', array_map(fn ($p) => mb_substr($p, 0, 1), array_slice($parts, 0, 2)))) ?: '?';
	}
}
