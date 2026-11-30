<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Cases\CaseService;
use App\Brainstormer\Support\Config;
use App\Brainstormer\Support\ValidationException;

/** /realizacje — biblioteka realizacji agencji: lista, /realizacje/nowa, /realizacje/{uuid} (edycja). */
final class CasesController
{
	private const NONCE = 'bstorm_cases';

	public static function handle(int $userId, array $rest): never
	{
		$case = null;

		if ($rest !== [] && $rest !== ['nowa']) {
			$case = count($rest) === 1 ? CaseService::find($rest[0]) : null;

			if (! $case) {
				Router::render('brainstormer.message', ['title' => 'Nie znaleziono', 'message' => 'Ta realizacja nie istnieje.', 'stateType' => 'empty', 'activeNav' => 'realizacje'], 404);
			}
		}

		$errors = [];
		$old = [];
		$status = 200;

		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
			if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_bstorm_nonce'] ?? '')), self::NONCE)) {
				Router::render('brainstormer.message', ['title' => 'Brak uprawnień', 'message' => 'Formularz wygasł. Odśwież stronę i spróbuj ponownie.'], 403);
			}

			$old = wp_unslash($_POST);

			try {
				if (($old['do'] ?? '') === 'delete' && $case) {
					CaseService::delete($userId, $case);
					Router::redirect(add_query_arg('komunikat', 'realizacja-usunieta', Config::url('realizacje')), 303);
				}

				$saved = CaseService::save($userId, $case, $old, $_FILES['image'] ?? []);
				$query = ['komunikat' => CaseService::$snapshotError ? 'realizacja-bez-zrzutu' : 'realizacja-zapisana'];

				if (CaseService::$snapshotError) {
					$query['zrzut'] = rawurlencode(CaseService::$snapshotError);
				}

				Router::redirect(add_query_arg($query, Config::url('realizacje/' . $saved['uuid'])), 303);
			} catch (ValidationException $e) {
				$errors[$e->field ?? 'form'] = $e->getMessage();
				$status = $e->status;
			}
		}

		$messages = ['realizacja-bez-zrzutu' => 'Realizacja została zapisana. ' . sanitize_text_field(rawurldecode(wp_unslash($_GET['zrzut'] ?? ''))), 'realizacja-zapisana' => 'Realizacja została zapisana.', 'realizacja-usunieta' => 'Realizacja została usunięta.'];
		$flash = $messages[sanitize_key(wp_unslash($_GET['komunikat'] ?? ''))] ?? null;

		Router::render('brainstormer.cases.index', [
			'activeNav' => 'realizacje',
			'cases' => CaseService::all(),
			'case' => $case,
			'editing' => $case !== null || $rest === ['nowa'],
			'canManage' => CaseService::canManage($userId),
			'needs' => CaseService::NEEDS,
			'nonce' => wp_create_nonce(self::NONCE),
			'old' => $old,
			'formErrors' => $errors,
			'flash' => $flash,
			'baseUrl' => Config::url('realizacje'),
		], $status);
	}
}
