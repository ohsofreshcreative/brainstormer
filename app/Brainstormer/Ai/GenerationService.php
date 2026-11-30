<?php

namespace App\Brainstormer\Ai;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Zlecanie generowania. Przebieg (generation_runs) przypina tryb, wersję promptu i schematu, kontekst oraz hash
 * wejścia; wykonanie odbywa się w jobie (idempotencja: klucz żądania z formularza → ten sam przebieg i job).
 * Status wyłącznie z bazy (jobs.status). Anulowanie i ponowienie działają na tym samym jobie.
 */
class GenerationService
{
	public const JOB_TYPE = 'ai_generate';

	public static function request(int $userId, array $project, string $kind, array $params, string $requestToken, array $options = []): array
	{
		global $wpdb;

		self::authorize($userId, $project);
		$config = AiConfig::get();
		$status = AiConfig::status((int) $project['id']);

		if ($status['state'] === 'off') {
			throw new ValidationException('ai_off', 'Generowanie AI jest wyłączone w konfiguracji serwera.', null, 409);
		}

		if ($status['state'] === 'unconfigured') {
			throw new ValidationException('ai_unconfigured', 'AI live nie jest skonfigurowane (brak: ' . implode(', ', $status['missing']) . '). Nie uruchomiono generowania i nie podstawiono przykładowego wyniku.', null, 409);
		}

		if (! isset(Prompts::KINDS[$kind])) {
			throw new ValidationException('kind_invalid', 'Wybierz rodzaj generowania.', 'kind');
		}

		if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $requestToken)) {
			throw new ValidationException('request_token_invalid', 'Formularz wygasł — odśwież stronę i spróbuj ponownie.', null, 400);
		}

		$projectId = (int) $project['id'];
		$requestKey = hash('sha256', $projectId . '|' . $requestToken);

		if ($existing = self::findByKey($projectId, $requestKey)) {
			return $existing; // ponowione żądanie (odświeżenie, podwójne kliknięcie) → ten sam przebieg, bez nowego joba
		}

		$active = (int) $wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM ' . Tables::name('generation_runs') . ' r JOIN ' . Tables::name('jobs') . " j ON j.project_id = r.project_id AND j.idempotency_key = r.job_key
			WHERE r.project_id = %d AND j.status IN ('queued', 'running')",
			$projectId
		));

		if ($active >= $config['max_active_runs_per_project']) {
			throw new ValidationException('too_many_runs', sprintf('W projekcie działa już %d generowań — poczekaj na ich zakończenie lub anuluj któreś.', $active), null, 429);
		}

		$prompt = Prompts::get($kind);
		$mode = $status['state'];
		$provider = AiConfig::provider($mode, $config);
		$context = ContextBuilder::build($project, $kind, $params, $prompt, $config);
		$user = ContextBuilder::userMessage($context, $prompt, $kind);
		$uuid = wp_generate_uuid4();
		$now = current_time('mysql', true);
		$scenario = $mode === 'fixture' ? (string) ($options['fixture_scenario'] ?? 'valid') : null;

		$suppress = $wpdb->suppress_errors(true);
		$wpdb->insert(Tables::name('generation_runs'), [
			'uuid' => $uuid,
			'project_id' => $projectId,
			'request_key' => $requestKey,
			'job_key' => 'ai:' . $uuid,
			'kind' => $kind,
			'mode' => $mode,
			'provider' => $provider->name(),
			'model' => $provider->model(),
			'prompt_id' => $prompt['id'],
			'prompt_version' => $prompt['version'],
			'prompt_hash' => $prompt['hash'],
			'schema_version' => $prompt['schema_version'],
			'snapshot_id' => $context['snapshot_id'],
			'params' => wp_json_encode(array_intersect_key($params, ['snapshot' => 1, 'section' => 1, 'session' => 1, 'document' => 1, 'page' => 1, 'action' => 1])),
			'context' => wp_json_encode($context),
			'context_meta' => wp_json_encode([
				'items' => count($context['items']),
				'knowledge' => count(array_filter($context['items'], fn ($i) => $i['kind'] === 'knowledge')),
				'omitted' => $context['omitted'],
				'tokens_est' => $context['tokens_est'],
				'section' => $context['section_key'],
			]),
			'input_hash' => hash('sha256', $prompt['hash'] . "\0" . $user),
			'fixture_scenario' => $scenario,
			'status' => 'queued',
			'created_by' => $userId,
			'created_at' => $now,
			'updated_at' => $now,
		]); // UNIQUE(project_id, request_key): równoległy duplikat nie wstawi drugiego przebiegu
		$wpdb->suppress_errors($suppress);

		$run = self::findByKey($projectId, $requestKey);

		if ($run['uuid'] !== $uuid) {
			return $run; // równoległe żądanie z tym samym kluczem wygrało wyścig
		}

		JobQueue::enqueue($projectId, self::JOB_TYPE, $run['job_key'], ['run' => $uuid], $userId, $config['max_attempts']);
		Activity::log($userId, 'ai.request', 'generation_run', $uuid, $projectId, ['kind' => $kind, 'mode' => $mode, 'prompt' => $prompt['id'] . '@' . $prompt['version']]);

		return self::find($projectId, $uuid);
	}

	public static function cancel(int $userId, array $project, array $run): void
	{
		self::authorize($userId, $project);

		if (! in_array($run['job_status'], ['queued', 'running'], true)) {
			throw new ValidationException('not_cancellable', 'Generowanie już się zakończyło — nie można go anulować.', null, 409);
		}

		JobQueue::cancelForKey((int) $project['id'], $run['job_key']);
		self::update((int) $run['id'], ['status' => 'cancelled', 'finished_at' => current_time('mysql', true)]);
		Activity::log($userId, 'ai.cancel', 'generation_run', $run['uuid'], (int) $project['id']);
	}

	public static function retry(int $userId, array $project, array $run): void
	{
		self::authorize($userId, $project);

		if (! in_array($run['job_status'], ['failed', 'cancelled'], true)) {
			throw new ValidationException('not_retryable', 'Ponowić można tylko generowanie zakończone błędem lub anulowane.', null, 409);
		}

		if ($run['mode'] === 'live' && AiConfig::status()['state'] !== 'live') {
			throw new ValidationException('ai_unconfigured', 'AI live nie jest skonfigurowane — ponowienie niemożliwe.', null, 409);
		}

		JobQueue::retry((int) $project['id'], $run['job_key']);
		self::update((int) $run['id'], ['status' => 'queued', 'error_code' => null, 'error_message' => null, 'finished_at' => null]);
		Activity::log($userId, 'ai.retry', 'generation_run', $run['uuid'], (int) $project['id']);
	}

	public static function authorize(int $userId, array $project): void
	{
		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Nie masz uprawnień do generowania w tym projekcie.', null, 403);
		}

		if (($project['status'] ?? 'active') !== 'active') {
			throw new ValidationException('project_archived', 'Projekt jest zarchiwizowany — generowanie niedostępne.', null, 409);
		}
	}

	public static function find(int $projectId, string $uuid): ?array
	{
		return self::query($projectId, 'r.uuid = %s', [$uuid])[0] ?? null;
	}

	public static function findByKey(int $projectId, string $requestKey): ?array
	{
		return self::query($projectId, 'r.request_key = %s', [$requestKey])[0] ?? null;
	}

	public static function findById(int $projectId, int $id): ?array
	{
		return self::query($projectId, 'r.id = %d', [$id])[0] ?? null;
	}

	public static function forProject(int $projectId, int $limit = 30): array
	{
		return self::query($projectId, '1 = 1', [], $limit);
	}

	public static function update(int $id, array $fields): void
	{
		global $wpdb;

		$wpdb->update(Tables::name('generation_runs'), $fields + ['updated_at' => current_time('mysql', true)], ['id' => $id]);
	}

	/** Przebiegi z trwałym statusem joba (źródło prawdy) — bez kolumny context i checkpointu. */
	private static function query(int $projectId, string $where, array $args, int $limit = 1): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT r.id, r.uuid, r.project_id, r.request_key, r.job_key, r.kind, r.mode, r.provider, r.model, r.prompt_id, r.prompt_version, r.prompt_hash, r.schema_version,
				r.snapshot_id, r.params, r.context_meta, r.input_hash, r.fixture_scenario, r.status, r.response_hash, r.input_tokens, r.output_tokens, r.cost_micros,
				r.proposal_count, r.rejected_count, r.error_code, r.error_message, r.created_by, r.created_at, r.finished_at, (r.checkpoint_response IS NOT NULL) AS has_checkpoint,
				j.id AS job_id, j.status AS job_status, j.attempts, j.max_attempts, j.available_at, j.error_code AS job_error_code, j.error_message AS job_error_message,
				s.uuid AS snapshot_uuid, s.label AS snapshot_label, u.display_name AS author
			FROM ' . Tables::name('generation_runs') . ' r
			LEFT JOIN ' . Tables::name('jobs') . ' j ON j.project_id = r.project_id AND j.idempotency_key = r.job_key
			LEFT JOIN ' . Tables::name('knowledge_snapshots') . ' s ON s.id = r.snapshot_id AND s.project_id = r.project_id
			LEFT JOIN ' . $wpdb->users . " u ON u.ID = r.created_by
			WHERE r.project_id = %d AND {$where} ORDER BY r.id DESC LIMIT %d",
			$projectId, ...array_merge($args, [$limit])
		), ARRAY_A) ?: [];

		foreach ($rows as &$row) {
			$row['meta'] = json_decode((string) $row['context_meta'], true) ?: [];
			$row['params_data'] = json_decode((string) $row['params'], true) ?: [];
			$row['job_status'] ??= 'missing';
		}

		return $rows;
	}
}
