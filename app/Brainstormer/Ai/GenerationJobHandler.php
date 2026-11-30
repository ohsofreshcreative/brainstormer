<?php

namespace App\Brainstormer\Ai;

use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;

/**
 * Wykonanie przebiegu generowania (job `ai_generate`):
 *  1. kontrola: przebieg istnieje, job nadal running (nie anulowany), prompt bez zmian od zlecenia,
 *  2. budżet (live) i wywołanie dostawcy; błąd przejściowy → kolejka z backoffem / Retry-After,
 *  3. CHECKPOINT: surowa odpowiedź zapisana przed walidacją — restart po awarii nie wywołuje dostawcy ponownie
 *     (brak podwójnego kosztu), tylko dokańcza walidację i zapis,
 *  4. ponowna kontrola anulowania (anulowany w trakcie → wynik odrzucony),
 *  5. walidacja i zapis propozycji (UNIQUE run+pozycja — powtórka nie duplikuje), checkpoint usuwany.
 * Log wywołań (`ai_calls`) zawiera tylko metadane: tryb, model, wersję promptu, tokeny, koszt, czas, wynik.
 */
class GenerationJobHandler
{
	public static function handle(array $job, ?float $deadline = null): void
	{
		global $wpdb;

		$payload = json_decode((string) $job['payload'], true) ?: [];
		$run = self::runRow((int) $job['project_id'], (string) ($payload['run'] ?? ''));

		if (! $run) {
			JobQueue::fail((int) $job['id'], 'run_missing', 'Przebieg generowania nie istnieje.', false);

			return;
		}

		GenerationService::update((int) $run['id'], ['status' => 'running']);
		$config = AiConfig::get();
		$prompt = Prompts::get($run['kind']);

		if (! hash_equals($run['prompt_hash'], $prompt['hash'])) {
			self::failRun($job, $run, 'prompt_changed', 'Szablon promptu zmienił się od zlecenia — zleć generowanie ponownie (nowa wersja wejścia).');

			return;
		}

		$context = json_decode((string) $run['context'], true);
		$response = $run['checkpoint_response'];

		if ($response === null) {
			if (! self::stillRunning($job)) {
				return;
			}

			try {
				$provider = AiConfig::provider($run['mode'], $config);
				$user = ContextBuilder::userMessage($context, $prompt, $run['kind']);

				if ($run['mode'] === 'live') {
					Budget::reserve($config, (int) $run['project_id'], ContextBuilder::tokens($prompt['system'] . $user));
				}

				$result = $provider->complete([
					'system' => $prompt['system'],
					'user' => $user,
					'max_output_tokens' => (int) $config['max_output_tokens'],
					'timeout' => (int) $config['timeout'],
					'kind' => $run['kind'],
					'section_key' => $context['section_key'] ?? null,
					'context_ids' => array_column($context['items'], 'id'),
					'scenario' => $run['fixture_scenario'],
				]);
			} catch (ProviderError $e) {
				self::logCall($job, $run, $e->kind, $e->httpStatus);
				$status = JobQueue::fail((int) $job['id'], $e->kind, $e->getMessage(), $e->retryable, $e->retryAfter);
				GenerationService::update((int) $run['id'], [
					'status' => $status,
					'error_code' => $e->kind,
					'error_message' => $e->getMessage(),
					'finished_at' => $status === 'failed' ? current_time('mysql', true) : null,
				]);

				return;
			}

			$cost = $run['mode'] === 'live' ? Budget::cost($config, $result['input_tokens'], $result['output_tokens']) : 0;
			self::logCall($job, $run, 'ok', $result['http_status'], $result);

			$wpdb->query($wpdb->prepare(
				'UPDATE ' . Tables::name('generation_runs') . ' SET checkpoint_response = %s, checkpoint_at = %s, input_tokens = input_tokens + %d,
					output_tokens = output_tokens + %d, cost_micros = cost_micros + %d, updated_at = %s WHERE id = %d',
				$result['text'], current_time('mysql', true), $result['input_tokens'], $result['output_tokens'], $cost, current_time('mysql', true), (int) $run['id']
			));
			$response = $result['text'];

			/** Punkt testowy: symulacja awarii procesu zaraz po zapisaniu checkpointu. */
			do_action('bstorm_ai_after_checkpoint', $run, $job);
		}

		if (! self::stillRunning($job)) {
			GenerationService::update((int) $run['id'], ['checkpoint_response' => null, 'status' => 'cancelled', 'error_code' => 'cancelled', 'error_message' => 'Anulowano w trakcie — odpowiedź odrzucona bez zapisu propozycji.']);

			return;
		}

		try {
			$out = OutputValidator::process((string) $response, $run['kind'], $prompt, $context, $config);
		} catch (OutputError $e) {
			GenerationService::update((int) $run['id'], ['checkpoint_response' => null, 'response_hash' => hash('sha256', (string) $response)]);
			self::failRun($job, $run, $e->errorCode, $e->getMessage());

			return;
		}

		$now = current_time('mysql', true);
		$wpdb->query('START TRANSACTION');

		try {
			foreach ($out['proposals'] as $position => $proposal) {
				$wpdb->query($wpdb->prepare(
					'INSERT IGNORE INTO ' . Tables::name('generation_proposals') . ' (uuid, project_id, run_id, position, kind, mode, target_type, target_id, base_revision_id, payload, refs, evidence, flags, status, created_at)
					VALUES (%s, %d, %d, %d, %s, %s, %s, ' . ($proposal['target_id'] === null ? 'NULL' : $wpdb->prepare('%s', $proposal['target_id'])) . ', '
					. ($proposal['base_revision_id'] === null ? 'NULL' : (int) $proposal['base_revision_id']) . ", %s, %s, %s, %s, 'pending', %s)",
					wp_generate_uuid4(), (int) $run['project_id'], (int) $run['id'], $position + 1, $run['kind'], $run['mode'], $proposal['target_type'],
					wp_json_encode($proposal['payload'], JSON_UNESCAPED_UNICODE), wp_json_encode($proposal['refs']), $proposal['refs']['tokens'] ? 'sourced' : 'none',
					implode(',', $proposal['flags']), $now
				));
			}

			GenerationService::update((int) $run['id'], [
				'status' => 'succeeded',
				'checkpoint_response' => null,
				'response_hash' => $out['response_hash'],
				'proposal_count' => count($out['proposals']),
				'rejected_count' => $out['rejected'],
				'error_code' => null,
				'error_message' => $out['rejected'] ? sprintf('Odrzucono elementów: %d (%s).', $out['rejected'], implode(', ', array_keys($out['reasons']))) : null,
				'finished_at' => $now,
			]);
			$wpdb->query('COMMIT');
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		JobQueue::succeed((int) $job['id'], $run['uuid']);

		if (in_array($run['kind'], ['discovery_plan', 'concept_plan'], true)) {
			self::placeQuestions($run);
		}

		if ($run['kind'] === 'discovery_summary' && isset($out['proposals'][0])) {
			\App\Brainstormer\Discovery\SummaryService::fromRun($run, $out['proposals'][0]['payload']);
		}

		Activity::log((int) $run['created_by'], 'ai.proposals', 'generation_run', $run['uuid'], (int) $run['project_id'], ['count' => count($out['proposals']), 'rejected' => $out['rejected'], 'mode' => $run['mode']]);
	}

	/**
	 * Pytania do sekcji trafiają od razu do swoich sekcji jako robocze pytania (w imieniu osoby, która zleciła
	 * generowanie). Zestaw nadal wymaga zatwierdzenia przez człowieka przed eksportem; każde pytanie można poprawić lub usunąć.
	 */
	private static function placeQuestions(array $run): void
	{
		$project = \App\Brainstormer\Projects\ProjectRepository::find((int) $run['project_id']);

		if (! $project) {
			return;
		}

		foreach (ProposalService::forRun((int) $run['project_id'], (int) $run['id']) as $proposal) {
			if ($proposal['status'] !== 'pending') {
				continue;
			}

			try {
				ProposalService::accept((int) $run['created_by'], $project, $proposal);
			} catch (\Throwable $e) {
				// np. sekcję usunięto w trakcie generowania albo limit pytań — propozycja zostaje do ręcznego przeglądu
			}
		}
	}

	/** Proces potomny zabity (timeout/crash): status przebiegu odzwierciedla status joba po decyzji kolejki. */
	public static function afterFailure(array $job, string $status, string $reason): void
	{
		$payload = json_decode((string) $job['payload'], true) ?: [];
		$run = self::runRow((int) $job['project_id'], (string) ($payload['run'] ?? ''));

		if ($run) {
			GenerationService::update((int) $run['id'], [
				'status' => $status,
				'error_code' => $reason,
				'error_message' => $reason === 'timeout' ? 'Generowanie przekroczyło limit czasu procesu.' : 'Proces generowania przerwany.',
			]);
		}
	}

	private static function failRun(array $job, array $run, string $code, string $message): void
	{
		JobQueue::fail((int) $job['id'], $code, $message, false);
		GenerationService::update((int) $run['id'], ['status' => 'failed', 'error_code' => $code, 'error_message' => mb_substr($message, 0, 500), 'finished_at' => current_time('mysql', true)]);
		Activity::log((int) $run['created_by'], 'ai.rejected_output', 'generation_run', $run['uuid'], (int) $run['project_id'], ['code' => $code]);
	}

	private static function stillRunning(array $job): bool
	{
		return (JobQueue::find((int) $job['id'])['status'] ?? '') === 'running';
	}

	private static function logCall(array $job, array $run, string $outcome, ?int $httpStatus, ?array $result = null): void
	{
		global $wpdb;

		$config = AiConfig::get();
		$wpdb->insert(Tables::name('ai_calls'), [
			'project_id' => (int) $run['project_id'],
			'run_id' => (int) $run['id'],
			'job_id' => (int) $job['id'],
			'attempt' => (int) $job['attempts'],
			'mode' => $run['mode'],
			'provider' => $run['provider'],
			'model' => $run['model'],
			'prompt_id' => $run['prompt_id'],
			'prompt_version' => (int) $run['prompt_version'],
			'outcome' => substr($outcome, 0, 30),
			'http_status' => $httpStatus,
			'input_tokens' => (int) ($result['input_tokens'] ?? 0),
			'output_tokens' => (int) ($result['output_tokens'] ?? 0),
			'cost_micros' => $result && $run['mode'] === 'live' ? Budget::cost($config, (int) $result['input_tokens'], (int) $result['output_tokens']) : 0,
			'latency_ms' => (int) ($result['latency_ms'] ?? 0),
			'created_at' => current_time('mysql', true),
		]);
	}

	private static function runRow(int $projectId, string $uuid): ?array
	{
		global $wpdb;

		return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('generation_runs') . ' WHERE project_id = %d AND uuid = %s', $projectId, $uuid), ARRAY_A) ?: null;
	}
}
