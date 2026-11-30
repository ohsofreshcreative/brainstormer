<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Ai\ProposalService;
use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Strategy\DocumentSchema;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Strategy\EditorService;
use App\Brainstormer\Strategy\PageAiService;
use App\Brainstormer\Support\ValidationException;

/**
 * JSON edytora plansz (/projekty/{p}/{ux|marketing}/{doc}/edytor/…). Odczyt: członek projektu. Zapis: POST z nagłówkiem
 * `X-Bstorm-Nonce` (nonce projektu; CSRF) + uprawnienie edycji w serwisach. Odpowiedzi nie zawierają danych innych projektów.
 *  - GET  stan                → bieżąca wersja (lock, rewizja, treść, ostrzeżenia)
 *  - POST zapis {content, lock} → 200 saved/unchanged | 409 document_changed (+ wersja serwera do porównania) | 422 | 403
 *  - POST ai {page, action, token} → przebieg AI (zawsze propozycja)
 *  - GET  ai/{run}            → status przebiegu i propozycje z diffem
 *  - POST decyzja {proposal, decision, lock} → accepted / conflict / rejected
 */
class EditorApi
{
	public static function handle(int $userId, array $project, array $doc, array $rest): never
	{
		$pid = (int) $project['id'];

		try {
			match (true) {
				$rest === ['stan'] => self::json(200, self::state($doc)),
				$rest === ['zapis'] => self::save($userId, $project, $doc),
				$rest === ['ai'] => self::requestAi($userId, $project, $doc),
				count($rest) === 2 && $rest[0] === 'ai' => self::run($pid, $doc, $rest[1]),
				$rest === ['decyzja'] => self::decide($userId, $project, $doc),
				default => self::json(404, ['code' => 'not_found', 'message' => 'Nie znaleziono.']),
			};
		} catch (ValidationException $e) {
			self::json($e->status, ['code' => $e->errorCode, 'message' => $e->getMessage()]);
		}
	}

	public static function state(array $doc): array
	{
		return [
			'lock' => (int) $doc['lock_version'],
			'revision' => (int) $doc['revision_no'],
			'author' => (string) $doc['author'],
			'at' => (string) $doc['updated_at'],
			'content' => $doc['content'],
			'warnings' => DocumentSchema::warnings($doc['content']),
		];
	}

	private static function save(int $userId, array $project, array $doc): never
	{
		$body = self::body($project);

		try {
			$result = EditorService::save($userId, $project, $doc, is_array($body['content'] ?? null) ? $body['content'] : [], (int) ($body['lock'] ?? 0), (string) ($body['draft'] ?? ''));
		} catch (ValidationException $e) {
			if ($e->errorCode === 'document_changed') {
				$fresh = DocumentService::find((int) $project['id'], $doc['uuid']);
				self::json(409, ['code' => 'document_changed', 'message' => 'Dokument zmienił się w innej sesji. Twoje zmiany nie zostały zapisane — porównaj wersje i wybierz, co zachować.', 'server' => self::state($fresh)]);
			}

			throw $e;
		}

		self::json(200, ['status' => $result['status'], 'changed' => $result['changed']] + self::state($result['doc']));
	}

	private static function requestAi(int $userId, array $project, array $doc): never
	{
		$body = self::body($project);
		$run = PageAiService::request($userId, $project, $doc, (string) ($body['page'] ?? ''), (string) ($body['action'] ?? ''), (string) ($body['token'] ?? ''), array_filter(['fixture_scenario' => (string) ($body['scenario'] ?? '')]));

		self::json(202, ['run' => $run['uuid'], 'status' => $run['status']]);
	}

	private static function run(int $projectId, array $doc, string $uuid): never
	{
		$run = GenerationService::find($projectId, $uuid);

		if (! $run || ! PageAiService::runBelongs($run, $doc)) {
			self::json(404, ['code' => 'not_found', 'message' => 'Nie znaleziono przebiegu.']);
		}

		$fresh = DocumentService::find($projectId, $doc['uuid']);

		self::json(200, [
			'run' => $run['uuid'],
			'status' => $run['status'],
			'mode' => $run['mode'],
			'error' => $run['error_message'] ?? null,
			'proposals' => in_array($run['status'], ['succeeded', 'partial'], true) ? PageAiService::review($projectId, $fresh, $run) : [],
		]);
	}

	private static function decide(int $userId, array $project, array $doc): never
	{
		$body = self::body($project);
		$proposal = ProposalService::find((int) $project['id'], (string) ($body['proposal'] ?? '')) ?? throw new ValidationException('not_found', 'Propozycja nie istnieje.', null, 404);

		if (($body['decision'] ?? '') === 'reject') {
			self::json(200, ['outcome' => PageAiService::reject($userId, $project, $doc, $proposal)]);
		}

		if (($body['decision'] ?? '') !== 'accept') {
			throw new ValidationException('decision_invalid', 'Nieznana decyzja.', null, 422);
		}

		try {
			$result = PageAiService::accept($userId, $project, $doc, $proposal, (int) ($body['lock'] ?? 0));
		} catch (ValidationException $e) {
			if ($e->errorCode === 'document_changed') {
				$fresh = DocumentService::find((int) $project['id'], $doc['uuid']);
				self::json(409, ['code' => 'document_changed', 'message' => 'Dokument zmienił się od ostatniego zapisu edytora — najpierw rozstrzygnij wersję dokumentu.', 'server' => self::state($fresh)]);
			}

			throw $e;
		}

		$fresh = DocumentService::find((int) $project['id'], $doc['uuid']);
		self::json($result['outcome'] === 'conflict' ? 409 : 200, ['outcome' => $result['outcome']] + self::state($fresh));
	}

	/** Treść JSON żądania POST z kontrolą nonce (nagłówek) i uprawnień edycji (czytelnik → 403 bez zmian w danych). */
	private static function body(array $project): array
	{
		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
			self::json(405, ['code' => 'method', 'message' => 'Ta akcja wymaga POST.']);
		}

		$nonce = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_BSTORM_NONCE'] ?? ''));

		if (! wp_verify_nonce($nonce, ProjectsController::nonceAction($project))) {
			self::json(403, ['code' => 'nonce', 'message' => 'Sesja edytora wygasła — odśwież stronę (niezapisane zmiany zostały zachowane w tej przeglądarce).']);
		}

		if (! ProjectPolicy::canEdit(get_current_user_id(), (int) $project['id'])) {
			self::json(403, ['code' => 'forbidden', 'message' => 'Masz dostęp tylko do odczytu — zmiany nie są zapisywane.']);
		}

		$raw = (string) file_get_contents('php://input');

		if (strlen($raw) > EditorService::MAX_BYTES) {
			self::json(413, ['code' => 'content_too_large', 'message' => 'Dokument przekracza dopuszczalny rozmiar zapisu.']);
		}

		$data = json_decode($raw, true, 64);

		if (! is_array($data)) {
			self::json(400, ['code' => 'invalid_json', 'message' => 'Niepoprawne dane żądania.']);
		}

		return $data;
	}

	public static function json(int $status, array $data): never
	{
		while (ob_get_level() > 0) {
			ob_end_clean();
		}

		status_header($status);
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		echo wp_json_encode($data, JSON_UNESCAPED_UNICODE);
		exit;
	}
}
