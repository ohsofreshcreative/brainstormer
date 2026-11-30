<?php

namespace App\Brainstormer\Synthesis;

use App\Brainstormer\Knowledge\EditConflictException;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SourceRefs;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Przegląd propozycji syntezy (pojedynczo i zbiorczo).
 *  - Edycja zmienia propozycję (wersja++), oryginał zostaje w `original`.
 *  - Akceptacja = decyzja recenzenta: nowa rewizja wspólnej wiedzy (create/update) i jej zatwierdzenie.
 *    Odpowiedzi Discovery i dokumenty nie są zmieniane.
 *  - Idempotencja: atomowe przejęcie (pending → accepting) — drugie kliknięcie / równoległe żądanie nie tworzy
 *    drugiej rewizji; zaakceptowana propozycja zwraca wynik „już zaakceptowano”.
 *  - base_revision: propozycja aktualizacji wpisu pamięta rewizję z chwili syntezy; inna rewizja bieżąca → konflikt
 *    (nic nie jest nadpisywane), rozwiązanie: „Odśwież względem bieżącej rewizji” i ponowna decyzja.
 */
class ReviewService
{
	private const CLAIM_TTL = 600;
	private const BATCH_MAX = 100;

	public static function edit(int $userId, array $project, array $proposal, array $input, int $version): array
	{
		global $wpdb;

		KnowledgeService::authorize($userId, $project);
		$projectId = (int) $project['id'];
		self::requireOpen($proposal);

		$title = (string) ($input['title'] ?? $proposal['title']);

		if ($proposal['kind'] === 'followup') {
			$data = KnowledgeService::sanitize(['type' => 'gap', 'category' => $proposal['category'], 'title' => $title, 'body' => $proposal['body']]);
			$fields = ['title' => $data['title']];
		} elseif ($proposal['kind'] === 'contradiction') {
			// Sprzeczność pozostaje jawna: typ (brak) i referencje do obu odpowiedzi nie podlegają edycji
			$data = KnowledgeService::sanitize(['type' => 'gap', 'category' => (string) ($input['category'] ?? $proposal['category']), 'title' => $title, 'body' => (string) ($input['body'] ?? $proposal['body'])]);
			$fields = ['category' => $data['category'], 'title' => $data['title'], 'body' => $data['body']];
		} else {
			$tokens = array_key_exists('refs', $input) ? (array) $input['refs'] : $proposal['refs_data'];
			$data = KnowledgeService::sanitize([
				'type' => (string) ($input['type'] ?? $proposal['type']),
				'category' => (string) ($input['category'] ?? $proposal['category']),
				'title' => $title,
				'body' => (string) ($input['body'] ?? $proposal['body']),
				'refs' => $tokens,
			]);
			$refs = SourceRefs::resolve($projectId, $data['refs']);

			if ($data['type'] === 'fact' && array_filter($refs, [SourceRefs::class, 'isEvidence']) === []) {
				throw new ValidationException('fact_requires_source', 'Fakt wymaga źródła (odpowiedź Discovery, fragment materiału lub notatka). Brak odpowiedzi nie może stać się faktem — zostaw typ „Brak” albo „Hipoteza”.', 'type');
			}

			$fields = ['type' => $data['type'], 'category' => $data['category'], 'title' => $data['title'], 'body' => $data['body'], 'refs' => wp_json_encode(array_values(array_unique($data['refs'])))];
		}

		$changed = array_filter($fields, fn ($v, $k) => (string) $proposal[$k] !== (string) $v, ARRAY_FILTER_USE_BOTH);

		if ($changed === []) {
			throw new ValidationException('no_changes', 'Brak zmian w propozycji.', 'title');
		}

		$sets = [];
		$args = [];

		foreach ($fields as $column => $value) {
			$sets[] = "{$column} = %s";
			$args[] = $value;
		}

		$updated = $wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('synthesis_proposals') . ' SET ' . implode(', ', $sets) . ", edited = 1, version = version + 1, updated_at = %s
			WHERE id = %d AND project_id = %d AND version = %d AND status IN ('pending', 'conflict')",
			...array_merge($args, [current_time('mysql', true), (int) $proposal['id'], $projectId, $version])
		));

		if (! $updated) {
			throw new ValidationException('proposal_changed', 'Propozycja zmieniła się od otwarcia formularza (inna wersja lub decyzja). Odśwież stronę — Twoja edycja nie została zapisana.', null, 409);
		}

		Activity::log($userId, 'synthesis.edit', 'synthesis_proposal', $proposal['uuid'], $projectId, ['fields' => array_keys($changed), 'version' => $version + 1]);

		return SynthesisService::proposal($projectId, $proposal['uuid']);
	}

	/**
	 * @return array{outcome: string, message: string, proposal: array}
	 *   outcome: accepted | already | conflict
	 */
	public static function accept(int $userId, array $project, array $proposal, ?int $version = null): array
	{
		global $wpdb;

		KnowledgeService::authorize($userId, $project);
		$projectId = (int) $project['id'];
		$table = Tables::name('synthesis_proposals');
		$token = wp_generate_uuid4();
		$now = current_time('mysql', true);
		$stale = gmdate('Y-m-d H:i:s', time() - self::CLAIM_TTL);

		$claimed = $wpdb->query($wpdb->prepare(
			"UPDATE {$table} SET status = 'accepting', claim_token = %s, claimed_at = %s, updated_at = %s
			WHERE id = %d AND project_id = %d AND (status = 'pending' OR (status = 'accepting' AND claimed_at < %s))" . ($version !== null ? ' AND version = %d' : ''),
			...array_merge([$token, $now, $now, (int) $proposal['id'], $projectId, $stale], $version !== null ? [$version] : [])
		));

		if (! $claimed) {
			$fresh = SynthesisService::proposal($projectId, $proposal['uuid']);

			return match ($fresh['status']) {
				'accepted' => ['outcome' => 'already', 'message' => 'Propozycja była już zaakceptowana — nie utworzono kolejnej rewizji.', 'proposal' => $fresh],
				'accepting' => throw new ValidationException('accept_in_progress', 'Ta propozycja jest właśnie akceptowana w innym żądaniu — odśwież stronę za chwilę.', null, 409),
				'conflict' => throw new ValidationException('proposal_stale', 'Wpis wiedzy zmienił się od syntezy. Odśwież propozycję względem bieżącej rewizji i zdecyduj ponownie.', null, 409),
				'pending' => throw new ValidationException('proposal_changed', 'Propozycja została zmieniona od otwarcia strony — sprawdź jej aktualną treść i zdecyduj ponownie.', null, 409),
				default => throw new ValidationException('proposal_decided', 'Ta propozycja została już rozstrzygnięta (' . (SynthesisService::STATUSES[$fresh['status']] ?? $fresh['status']) . ').', null, 409),
			};
		}

		try {
			$result = $proposal['kind'] === 'followup'
				? ['item' => null, 'revision' => null, 'approved' => false, 'note' => null]
				: self::applyToKnowledge($userId, $project, SynthesisService::proposal($projectId, $proposal['uuid']));
		} catch (\Throwable $e) {
			$wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'pending', claim_token = NULL, claimed_at = NULL WHERE id = %d AND claim_token = %s", (int) $proposal['id'], $token));
			throw $e;
		}

		if ($result === null) {
			$wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'conflict', claim_token = NULL, claimed_at = NULL, updated_at = %s WHERE id = %d AND claim_token = %s", current_time('mysql', true), (int) $proposal['id'], $token));
			Activity::log($userId, 'synthesis.conflict', 'synthesis_proposal', $proposal['uuid'], $projectId);

			return ['outcome' => 'conflict', 'message' => 'Wpis wiedzy zmienił się od syntezy (inna rewizja bazowa) — nic nie nadpisano.', 'proposal' => SynthesisService::proposal($projectId, $proposal['uuid'])];
		}

		$wpdb->update($table, [
			'status' => 'accepted',
			'claim_token' => null,
			'claimed_at' => null,
			'result_item_id' => $result['item'],
			'result_revision_id' => $result['revision'],
			'result_approved' => $result['approved'] ? 1 : 0,
			'decision_note' => $result['note'],
			'decided_by' => $userId,
			'decided_at' => current_time('mysql', true),
			'updated_at' => current_time('mysql', true),
		], ['id' => (int) $proposal['id'], 'claim_token' => $token]);

		Activity::log($userId, 'synthesis.accept', 'synthesis_proposal', $proposal['uuid'], $projectId, array_filter(['kind' => $proposal['kind'], 'approved' => $result['approved'], 'edited' => (bool) $proposal['edited']]));

		return ['outcome' => 'accepted', 'message' => $result['note'] ?? 'Zaakceptowano.', 'proposal' => SynthesisService::proposal($projectId, $proposal['uuid'])];
	}

	/** @return array{outcome: string, message: string, proposal: array} */
	public static function reject(int $userId, array $project, array $proposal, string $note, ?int $version = null): array
	{
		global $wpdb;

		KnowledgeService::authorize($userId, $project);
		$projectId = (int) $project['id'];
		$note = trim(mb_substr(sanitize_textarea_field($note), 0, 500));

		if ($proposal['status'] === 'rejected') {
			return ['outcome' => 'already', 'message' => 'Propozycja była już odrzucona.', 'proposal' => $proposal];
		}

		if ($proposal['kind'] === 'contradiction' && mb_strlen($note) < 3) {
			throw new ValidationException('note_required', 'Odrzucenie sprzeczności wymaga uzasadnienia (np. „odpowiedzi dotyczą różnych okresów”) — sprzeczność nie może zniknąć bez śladu.', 'note');
		}

		$now = current_time('mysql', true);
		$done = $wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('synthesis_proposals') . " SET status = 'rejected', decision_note = %s, decided_by = %d, decided_at = %s, updated_at = %s
			WHERE id = %d AND project_id = %d AND status IN ('pending', 'conflict')" . ($version !== null ? ' AND version = %d' : ''),
			...array_merge([$note !== '' ? $note : null, $userId, $now, $now, (int) $proposal['id'], $projectId], $version !== null ? [$version] : [])
		));

		if (! $done) {
			$fresh = SynthesisService::proposal($projectId, $proposal['uuid']);

			if ($fresh['status'] === 'rejected') {
				return ['outcome' => 'already', 'message' => 'Propozycja była już odrzucona.', 'proposal' => $fresh];
			}

			self::requireOpen($fresh);

			throw new ValidationException('proposal_changed', 'Propozycja została zmieniona od otwarcia strony — sprawdź jej aktualną treść i zdecyduj ponownie.', null, 409);
		}

		Activity::log($userId, 'synthesis.reject', 'synthesis_proposal', $proposal['uuid'], $projectId, ['kind' => $proposal['kind']]);

		return ['outcome' => 'rejected', 'message' => 'Odrzucono.', 'proposal' => SynthesisService::proposal($projectId, $proposal['uuid'])];
	}

	/** Konflikt wersji → propozycja liczona względem bieżącej rewizji wpisu (recenzent widzi bieżącą treść i decyduje ponownie). */
	public static function rebase(int $userId, array $project, array $proposal): array
	{
		global $wpdb;

		KnowledgeService::authorize($userId, $project);
		$projectId = (int) $project['id'];

		if ($proposal['status'] !== 'conflict') {
			throw new ValidationException('not_conflict', 'Odświeżyć można tylko propozycję w konflikcie wersji.', null, 409);
		}

		$item = KnowledgeRepository::findById($projectId, (int) $proposal['target_item_id']);

		if (! $item) {
			throw new ValidationException('not_found', 'Wpis docelowy nie istnieje.', null, 404);
		}

		$wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('synthesis_proposals') . " SET status = 'pending', base_revision_id = %d, version = version + 1, updated_at = %s WHERE id = %d AND project_id = %d AND status = 'conflict'",
			(int) $item['current_revision_id'], current_time('mysql', true), (int) $proposal['id'], $projectId
		));
		Activity::log($userId, 'synthesis.rebase', 'synthesis_proposal', $proposal['uuid'], $projectId, ['base_revision' => (int) $item['revision_no']]);

		return SynthesisService::proposal($projectId, $proposal['uuid']);
	}

	/**
	 * Decyzja zbiorcza: każda propozycja rozstrzygana niezależnie (konflikt jednej nie blokuje pozostałych).
	 * @param array<string, int> $versions uuid → wersja widziana przez recenzenta
	 * @return array<int, array{uuid: string, title: string, outcome: string, message: string}>
	 */
	public static function batch(int $userId, array $project, array $run, string $decision, array $uuids, array $versions, string $note = '', array $notes = []): array
	{
		KnowledgeService::authorize($userId, $project);
		$uuids = array_values(array_unique(array_filter(array_map('strval', $uuids), 'wp_is_uuid')));

		if ($uuids === []) {
			throw new ValidationException('selection_empty', 'Zaznacz co najmniej jedną propozycję.', 'selected');
		}

		if (count($uuids) > self::BATCH_MAX) {
			throw new ValidationException('selection_too_large', sprintf('Jednorazowo można rozstrzygnąć najwyżej %d propozycji.', self::BATCH_MAX), 'selected');
		}

		$projectId = (int) $project['id'];
		$results = [];

		foreach ($uuids as $uuid) {
			$proposal = SynthesisService::proposal($projectId, $uuid);

			if (! $proposal || (int) $proposal['run_id'] !== (int) $run['id']) {
				$results[] = ['uuid' => $uuid, 'title' => '—', 'outcome' => 'error', 'message' => 'Propozycja nie należy do tej syntezy.'];
				continue;
			}

			$version = isset($versions[$uuid]) ? (int) $versions[$uuid] : null;

			try {
				$r = $decision === 'accept'
					? self::accept($userId, $project, $proposal, $version)
					: self::reject($userId, $project, $proposal, trim((string) ($notes[$uuid] ?? '')) !== '' ? (string) $notes[$uuid] : $note, $version);
				$results[] = ['uuid' => $uuid, 'title' => $proposal['title'], 'outcome' => $r['outcome'], 'message' => $r['message']];
			} catch (ValidationException $e) {
				$results[] = ['uuid' => $uuid, 'title' => $proposal['title'], 'outcome' => $e->status === 409 ? 'conflict' : 'error', 'message' => $e->getMessage()];
			}
		}

		Activity::log($userId, 'synthesis.batch_' . $decision, 'synthesis_run', $run['uuid'], $projectId, array_count_values(array_column($results, 'outcome')));

		return $results;
	}

	/**
	 * Nowa rewizja wiedzy + zatwierdzenie. Zwraca null przy konflikcie rewizji bazowej.
	 * Wznowienie po przerwanym żądaniu: utworzony wcześniej wpis (result_item_id) jest używany ponownie, bez duplikatu.
	 */
	private static function applyToKnowledge(int $userId, array $project, array $proposal): ?array
	{
		global $wpdb;

		$projectId = (int) $project['id'];
		$input = [
			'type' => $proposal['type'],
			'category' => $proposal['category'],
			'title' => $proposal['title'],
			'body' => $proposal['body'],
			'confidence' => '',
			'evidence_note' => '',
			'change_note' => sprintf('Synteza Discovery %s · propozycja #%d%s', substr((string) $proposal['run_uuid'], 0, 8), (int) $proposal['position'], $proposal['edited'] ? ' (edytowana)' : ''),
			'refs' => $proposal['refs_data'],
		];

		if ($proposal['result_item_id']) {
			$item = KnowledgeRepository::findById($projectId, (int) $proposal['result_item_id']);
		} elseif ($proposal['target_item_id'] === null) {
			$created = KnowledgeService::create($userId, $project, $input, 'discovery');
			$wpdb->update(Tables::name('synthesis_proposals'), ['result_item_id' => (int) $created['id']], ['id' => (int) $proposal['id']]);
			$item = KnowledgeRepository::findById($projectId, (int) $created['id']);
		} else {
			$item = KnowledgeRepository::findById($projectId, (int) $proposal['target_item_id']);

			if (! $item || (int) $item['current_revision_id'] !== (int) $proposal['base_revision_id']) {
				return null;
			}

			try {
				KnowledgeService::update($userId, $project, $item, $input + ['base_revision' => (int) $item['revision_no']], (int) $item['lock_version']);
			} catch (EditConflictException) {
				return null; // równoległa zmiana wpisu — treść propozycji zachowana jako odłożony zapis wpisu
			} catch (ValidationException $e) {
				if ($e->errorCode !== 'no_changes') {
					throw $e; // brak zmian = bieżąca rewizja już ma tę treść; przechodzimy do zatwierdzenia
				}
			}

			$wpdb->update(Tables::name('synthesis_proposals'), ['result_item_id' => (int) $item['id']], ['id' => (int) $proposal['id']]);
			$item = KnowledgeRepository::findById($projectId, (int) $item['id']);
		}

		$approved = $item['status'] === 'approved';
		$note = null;

		if (! $approved) {
			try {
				KnowledgeService::review($userId, $project, $item, 'approve', (int) $item['lock_version'], 'Akceptacja w przeglądzie syntezy Discovery');
				$approved = true;
			} catch (ValidationException $e) {
				$note = 'Rewizję zapisano, ale nie zatwierdzono: ' . $e->getMessage();
			}
		}

		$item = KnowledgeRepository::findById($projectId, (int) $item['id']);

		return ['item' => (int) $item['id'], 'revision' => (int) $item['current_revision_id'], 'approved' => $approved, 'note' => $note];
	}

	private static function requireOpen(array $proposal): void
	{
		if (! in_array($proposal['status'], ['pending', 'conflict'], true)) {
			throw new ValidationException('proposal_decided', 'Ta propozycja została już rozstrzygnięta (' . (SynthesisService::STATUSES[$proposal['status']] ?? $proposal['status']) . ').', null, 409);
		}
	}
}
