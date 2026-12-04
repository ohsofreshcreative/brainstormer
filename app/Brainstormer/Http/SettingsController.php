<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Ai\AiConfig;
use App\Brainstormer\Ai\AiSettings;
use App\Brainstormer\Ai\ContractCheck;
use App\Brainstormer\Ai\Prompts;
use App\Brainstormer\Auth\Roles;
use App\Brainstormer\Discovery\SummaryDefaults;
use App\Brainstormer\Export\ExportHtml;
use App\Brainstormer\Export\Renderer;
use App\Brainstormer\Settings\UiPreferences;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Config;
use App\Brainstormer\Support\ValidationException;

/**
 * Ustawienia (/ustawienia): wygląd per użytkownik oraz stan integracji.
 * Sekrety (klucz AI) zostają po stronie serwera — tu tylko status, braki i test kontraktu bez treści.
 */
class SettingsController
{
	private const NONCE = 'bstorm_settings';

	private const MESSAGES = ['wyglad-zapisany' => 'Zapisano wygląd aplikacji.', 'ai-zapisane' => 'Zapisano ustawienia AI.', 'podsumowania-zapisane' => 'Zapisano domyślny wygląd podsumowań.', 'wytyczne-zapisane' => 'Zapisano wytyczne AI do podsumowań.'];

	public static function handle(string $route): never
	{
		$userId = get_current_user_id();
		$rest = trim(substr($route, strlen('ustawienia')), '/');

		match ($rest) {
			'' => self::index($userId),
			'figjam-plugin.zip' => self::pluginZip($userId),
			default => Router::render('brainstormer.message', ['title' => 'Nie znaleziono', 'message' => 'Ten widok nie istnieje.', 'stateType' => 'empty'], 404),
		};
	}

	private static function index(int $userId): never
	{
		$isAdmin = user_can($userId, Roles::MANAGE_PROJECTS);
		$contract = null;
		$error = null;
		$aiErrors = [];
		$aiOld = null;
		$summaryError = null;
		$status = 200;

		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
			$nonce = isset($_POST['_bstorm_nonce']) ? sanitize_text_field(wp_unslash($_POST['_bstorm_nonce'])) : '';

			if (! wp_verify_nonce($nonce, self::NONCE)) {
				Router::render('brainstormer.message', ['title' => 'Brak uprawnień', 'message' => 'Formularz wygasł lub nie pochodzi z aplikacji. Odśwież stronę i spróbuj ponownie.'], 403);
			}

			$do = sanitize_key(wp_unslash($_POST['do'] ?? ''));

			if ($do === 'appearance') {
				$theme = sanitize_key(wp_unslash($_POST['theme'] ?? ''));
				$accent = sanitize_key(wp_unslash($_POST['accent'] ?? ''));

				$scale = preg_replace('/\D/', '', (string) wp_unslash($_POST['scale'] ?? ''));

				if (UiPreferences::save($userId, $theme, $accent, $scale)) {
					Router::redirect(add_query_arg('komunikat', 'wyglad-zapisany', Config::url('ustawienia')), 303);
				}

				$error = 'Wybierz tryb, kolor i skalę z listy.';
				$status = 422;
			} elseif ($do === 'ai_save') {
				if (! $isAdmin) {
					Router::render('brainstormer.message', ['title' => 'Brak uprawnień', 'message' => 'Ustawienia AI może zmienić tylko administrator aplikacji.'], 403);
				}

				$aiOld = [];

				foreach (['mode', 'provider', 'endpoint', 'model', 'price_in', 'price_out', 'daily_budget', 'project_daily_budget', 'data_scope_ack', 'remove_key'] as $f) {
					$aiOld[$f] = sanitize_text_field(wp_unslash((string) ($_POST[$f] ?? '')));
				}

				try {
					// Klucz nie przechodzi przez sanitize_text_field (mógłby zostać zmieniony); walidacja w AiSettings.
					$changed = AiSettings::save($userId, $aiOld + ['api_key' => (string) wp_unslash($_POST['api_key'] ?? '')]);
					Activity::log($userId, 'ai.settings', 'settings', 'ai', null, ['changed' => $changed]);
					Router::redirect(add_query_arg('komunikat', 'ai-zapisane', Config::url('ustawienia')) . '#ai', 303);
				} catch (ValidationException $e) {
					$aiErrors = [$e->field ?? 'form' => $e->getMessage()];
					$status = 422;
				}
			} elseif ($do === 'summary_defaults') {
				if (! $isAdmin) {
					Router::render('brainstormer.message', ['title' => 'Brak uprawnień', 'message' => 'Domyślny wygląd podsumowań może zmienić tylko administrator aplikacji.'], 403);
				}

				try {
					SummaryDefaults::save(wp_unslash($_POST), $_FILES['bg'] ?? []);
					Router::redirect(add_query_arg('komunikat', 'podsumowania-zapisane', Config::url('ustawienia')) . '#podsumowania', 303);
				} catch (ValidationException $e) {
					$summaryError = $e->getMessage();
					$status = $e->status;
				}
			} elseif ($do === 'summary_prompt') {
				if (! $isAdmin) {
					Router::render('brainstormer.message', ['title' => 'Brak uprawnień', 'message' => 'Wytyczne AI może zmienić tylko administrator aplikacji.'], 403);
				}

				Prompts::saveExtra('discovery_summary', (string) wp_unslash($_POST['prompt_extra'] ?? ''));
				Activity::log($userId, 'ai.prompt_extra', 'settings', 'discovery_summary', null, []);
				Router::redirect(add_query_arg('komunikat', 'wytyczne-zapisane', Config::url('ustawienia')) . '#wytyczne-ai', 303);
			} elseif ($do === 'ai_test') {
				if (! $isAdmin) {
					Router::render('brainstormer.message', ['title' => 'Brak uprawnień', 'message' => 'Test połączenia AI może uruchomić tylko administrator aplikacji.'], 403);
				}

				$contract = ContractCheck::run();
				Activity::log($userId, 'ai.contract', 'settings', 'ai', null, ['status' => $contract['status']]);
			}
		}

		$renderer = null;

		if ($isAdmin) {
			try {
				$r = Renderer::locate();
				$missing = ExportHtml::missingFonts();
				$renderer = ['ok' => $missing === [], 'chrome' => $r['version'], 'message' => $missing ? 'Brak fontów: ' . implode(', ', $missing) : 'Renderer i fonty dostępne.'];
			} catch (\Throwable $e) {
				$renderer = ['ok' => false, 'chrome' => null, 'message' => $e->getMessage()];
			}
		}

		$key = isset($_GET['komunikat']) ? sanitize_key(wp_unslash($_GET['komunikat'])) : '';

		Router::render('brainstormer.settings', [
			'activeNav' => 'ustawienia',
			'prefs' => UiPreferences::get($userId),
			'themes' => UiPreferences::THEMES,
			'accents' => UiPreferences::ACCENTS,
			'scales' => UiPreferences::SCALES,
			'isAdmin' => $isAdmin,
			'canDownloadPlugin' => user_can($userId, Roles::EDIT_PROJECT),
			'ai' => AiConfig::status(),
			'contract' => $contract,
			'aiForm' => $isAdmin ? array_merge(AiSettings::form(), $aiOld ? array_diff_key($aiOld, ['remove_key' => 1]) + ['data_scope_ack' => $aiOld['data_scope_ack'] !== ''] : []) : null,
			'aiLocked' => $isAdmin ? AiSettings::locked() : [],
			'aiProviders' => AiSettings::PROVIDERS,
			'aiErrors' => $aiErrors,
			'renderer' => $renderer,
			'summaryDefaults' => $isAdmin ? SummaryDefaults::get() : null,
			'summaryError' => $summaryError,
			'summaryPrompt' => $isAdmin ? Prompts::get('discovery_summary') + ['extra' => Prompts::extra('discovery_summary')] : null,
			'nonce' => wp_create_nonce(self::NONCE),
			'flash' => self::MESSAGES[$key] ?? null,
			'formError' => $error,
		], $status);
	}

	/** Paczka pluginu FigJam (manifest + kod + UI) do importu w Figma desktop; bez danych projektów. */
	private static function pluginZip(int $userId): never
	{
		if (! user_can($userId, Roles::EDIT_PROJECT)) {
			Router::render('brainstormer.message', ['title' => 'Brak uprawnień', 'message' => 'Pobranie pluginu wymaga roli edytora.'], 403);
		}

		$dir = get_theme_file_path('connectors/figjam');
		$tmp = (string) tempnam(get_temp_dir(), 'bsfj');
		$zip = new \ZipArchive();

		if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
			Router::render('brainstormer.message', ['title' => 'Nie udało się przygotować pliku', 'message' => 'Spróbuj ponownie.'], 500);
		}

		foreach (['manifest.json', 'code.js', 'ui.html'] as $file) {
			$zip->addFile($dir . '/' . $file, 'brainstormer-figjam/' . $file);
		}

		$zip->close();

		status_header(200);
		header('Content-Type: application/zip');
		header('Content-Length: ' . filesize($tmp));
		header('Content-Disposition: attachment; filename="brainstormer-figjam-plugin.zip"');
		header('Cache-Control: private, no-store');
		header('X-Content-Type-Options: nosniff');
		readfile($tmp);
		@unlink($tmp);
		exit;
	}
}
