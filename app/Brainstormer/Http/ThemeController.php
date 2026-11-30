<?php

namespace App\Brainstormer\Http;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Strategy\AssetService;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Strategy\EditorService;
use App\Brainstormer\Strategy\ProjectThemeService;
use App\Brainstormer\Strategy\SlideRenderer;
use App\Brainstormer\Strategy\Theme;
use App\Brainstormer\Support\ValidationException;

/**
 * Szablony i tła projektu (etap 12): /projekty/{p}/szablony (ustawienia per typ raportu z podglądem zakresu przed
 * zapisem) oraz prywatna biblioteka teł /projekty/{p}/zasoby (upload, kopia z materiałów, archiwizacja, podgląd pliku).
 * Odczyt: członkowie projektu. Zmiany: uprawnienie edycji + nonce projektu (formularz albo nagłówek X-Bstorm-Nonce).
 */
class ThemeController
{
	public static function picker(int $userId): never
	{
		Router::render('brainstormer.strategy.themes-picker', ['activeNav' => 'szablony', 'projects' => ProjectRepository::visibleTo($userId, ['status' => 'all'])]);
	}

	public static function handle(int $userId, array $project): never
	{
		$type = in_array($_GET['typ'] ?? '', ['ux', 'marketing'], true) ? $_GET['typ'] : 'ux';
		$pid = (int) $project['id'];
		$current = ProjectThemeService::get($pid, $type);
		$errors = [];
		$preview = null;
		$status = 200;
		$form = $current['settings'];

		if (ProjectsController::isPost()) {
			ProjectsController::verifyProjectNonce($project);

			try {
				if (! ProjectPolicy::canEdit($userId, $pid)) {
					throw new ValidationException('forbidden', 'Masz dostęp tylko do odczytu — nie możesz zmieniać szablonów.', null, 403);
				}

				$raw = ($_POST['action'] ?? '') === 'apply' ? json_decode((string) wp_unslash($_POST['settings_json'] ?? ''), true) : self::formSettings($_POST);
				$form = ProjectThemeService::normalize($pid, $type, is_array($raw) ? $raw : []);

				if (($_POST['action'] ?? '') === 'apply') {
					ProjectThemeService::save($userId, $project, $type, $form, (int) ($_POST['lock_version'] ?? -1));
					Router::redirect(ProjectsController::projectUrl($project, 'szablony?typ=' . $type, 'szablon-zapisany'), 303);
				}

				$preview = [
					'scope' => ProjectThemeService::scope($pid, $type, $current['settings'], $form),
					'slides' => self::samples($project, $type, $form),
					'json' => wp_json_encode($form, JSON_UNESCAPED_UNICODE),
				];
			} catch (ValidationException $e) {
				if ($e->status === 403) {
					ProjectsController::fromException($e);
				}

				$errors = [$e->field ?? 'form' => $e->getMessage()];
				$status = $e->status;
				$current = ProjectThemeService::get($pid, $type);
			}
		}

		$effective = Theme::resolve($type, $form, []);

		ProjectsController::renderProject('brainstormer.strategy.themes', $userId, $project, 'szablony', [
			'activeNav' => 'szablony',
			'type' => $type,
			'typeLabel' => SlideRenderer::TYPE_LABELS[$type],
			'presets' => Theme::presets($type),
			'current' => $current,
			'form' => $form,
			'effective' => $effective,
			'contrast' => array_map(fn ($slot) => Theme::paint($effective[$slot], $effective['preset'], AssetService::luma($pid, array_column(AssetService::library($pid), 'uuid')), fn ($id) => ''), array_combine(array_keys(Theme::SLOTS), array_keys(Theme::SLOTS))),
			'library' => AssetService::library($pid),
			'images' => EditorService::images($pid),
			'assetBase' => ProjectsController::projectUrl($project, 'zasoby'),
			'preview' => $preview,
			'formErrors' => $errors,
			'flash' => ProjectsController::flash(),
			'documents' => DocumentService::forProject($pid, $type),
		], $status);
	}

	/** /zasoby: POST upload (JSON przy nagłówku X-Bstorm-Nonce, inaczej formularz), /zasoby/{uuid} GET, /zasoby/{uuid}/archiwizuj, /zasoby/z-materialu. */
	public static function assets(int $userId, array $project, array $rest): never
	{
		$pid = (int) $project['id'];
		$json = isset($_SERVER['HTTP_X_BSTORM_NONCE']);
		$back = ProjectsController::projectUrl($project, 'szablony' . (in_array($_POST['typ'] ?? '', ['ux', 'marketing'], true) ? '?typ=' . $_POST['typ'] : ''));

		if (count($rest) === 1 && wp_is_uuid($rest[0])) {
			self::serve($pid, $rest[0]);
		}

		ProjectsController::requirePost();

		if ($json) {
			if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_SERVER['HTTP_X_BSTORM_NONCE'])), ProjectsController::nonceAction($project))) {
				EditorApi::json(403, ['code' => 'nonce', 'message' => 'Sesja wygasła — odśwież stronę.']);
			}
		} else {
			ProjectsController::verifyProjectNonce($project);
		}

		try {
			$asset = match (true) {
				$rest === [] => AssetService::upload($userId, $project, (string) ($_FILES['file']['tmp_name'] ?? ''), (string) ($_FILES['file']['name'] ?? ''), sanitize_text_field(wp_unslash($_POST['label'] ?? ''))),
				$rest === ['z-materialu'] => AssetService::fromSource($userId, $project, sanitize_text_field(wp_unslash($_POST['version'] ?? ''))),
				count($rest) === 2 && $rest[1] === 'archiwizuj' => (function () use ($userId, $project, $rest) { AssetService::archive($userId, $project, $rest[0]); return null; })(),
				default => ProjectsController::notFound(),
			};
		} catch (ValidationException $e) {
			if ($json) {
				EditorApi::json($e->status, ['code' => $e->errorCode, 'message' => $e->getMessage()]);
			}

			ProjectsController::fromException($e);
		}

		if ($json && $asset) {
			EditorApi::json(201, ['asset' => ['id' => $asset['uuid'], 'label' => $asset['label'] ?: 'Obraz', 'width' => (int) $asset['width'], 'height' => (int) $asset['height']], 'luma' => AssetService::luma($pid, [$asset['uuid']])[$asset['uuid']] ?? [0, 0.5, 1]]);
		}

		Router::redirect(add_query_arg('komunikat', $asset ? 'tlo-dodane' : 'tlo-zarchiwizowane', $back) . '#biblioteka', 303);
	}

	/** Plik assetu tego projektu (inline, CSP sandbox, nosniff, bez cache publicznego). */
	private static function serve(int $projectId, string $uuid): never
	{
		$file = AssetService::file($projectId, $uuid) ?? ProjectsController::notFound();

		while (ob_get_level() > 0) {
			ob_end_clean();
		}

		status_header(200);
		header('Content-Type: ' . $file['mime']);
		header('Content-Length: ' . filesize($file['path']));
		header("Content-Security-Policy: default-src 'none'; sandbox");
		header('Cache-Control: private, max-age=300');
		header('X-Content-Type-Options: nosniff');
		readfile($file['path']);
		exit;
	}

	/** Formularz → surowe nadpisania (walidacja w Theme::overrides). Tryb „dziedzicz” = brak klucza (reset). */
	public static function formSettings(array $post): array
	{
		$post = wp_unslash($post);
		$out = [];

		if (($post['preset'] ?? '') !== '') {
			$out['preset'] = (string) $post['preset'];
		}

		foreach (array_keys(Theme::SLOTS) as $slot) {
			$f = is_array($post[$slot] ?? null) ? $post[$slot] : [];

			if (($f['mode'] ?? 'inherit') !== 'own') {
				continue;
			}

			$stops = [];

			foreach ((array) ($f['stop_color'] ?? []) as $i => $color) {
				if ($color !== '' && ($f['stop_at'][$i] ?? '') !== '') {
					$stops[] = ['color' => $color, 'at' => $f['stop_at'][$i]];
				}
			}

			$out[$slot] = [
				'kind' => $f['kind'] ?? '', 'color' => $f['color'] ?? '', 'text' => $f['text'] ?? 'auto',
				'gradient' => ['angle' => $f['angle'] ?? 180, 'stops' => $stops],
				'image' => ['asset' => $f['asset'] ?? '', 'fit' => $f['fit'] ?? 'cover', 'x' => $f['x'] ?? 50, 'y' => $f['y'] ?? 50],
				'overlay' => ['color' => $f['overlay_color'] ?? '#000000', 'opacity' => $f['overlay_opacity'] ?? 0],
			];
		}

		$brand = is_array($post['brand'] ?? null) ? $post['brand'] : [];
		$out['brand'] = array_filter([
			'name' => empty($brand['name_inherit']) ? (string) ($brand['name'] ?? '') : null,
			'footer' => empty($brand['footer_inherit']) ? (string) ($brand['footer'] ?? '') : null,
			'numbering' => in_array($brand['numbering'] ?? '', ['1', '0'], true) ? $brand['numbering'] === '1' : null,
		], fn ($v) => $v !== null);

		return $out;
	}

	/** Przykładowe plansze w nowym motywie (okładka, otwarcie sekcji, plansza treści) — serwerowy render jak w PDF. */
	private static function samples(array $project, string $type, array $settings): array
	{
		$pid = (int) $project['id'];
		$docRow = DocumentService::forProject($pid, $type)[0] ?? null;
		$doc = $docRow ? DocumentService::find($pid, $docRow['uuid']) : null;
		$content = $doc['content'] ?? null;
		$theme = Theme::resolve($type, $settings, $content['theme'] ?? []);
		$luma = AssetService::luma($pid, array_column(AssetService::library($pid), 'uuid'));
		$url = fn ($id) => ProjectsController::projectUrl($project, 'zasoby/' . $id);
		$ctx = ['type' => $type, 'title' => $content['title'] ?? 'Raport', 'theme' => $theme, 'luma' => $luma, 'bgUrl' => $url, 'imgUrl' => fn ($id) => ProjectsController::projectUrl($project, $type . '/' . ($doc['uuid'] ?? '') . '/obraz/' . $id)];
		$pages = $content ? SlideRenderer::sequence($content) : [];
		$pick = array_values(array_filter([
			$pages[0] ?? ['page' => ['id' => wp_generate_uuid4(), 'type' => 'cover', 'title' => 'Przykładowy raport', 'layout' => 'single', 'blocks' => []], 'section' => null, 'sectionNo' => null, 'index' => 0],
			current(array_filter($pages, fn ($p) => $p['page']['type'] === 'section')) ?: ['page' => ['id' => wp_generate_uuid4(), 'type' => 'section', 'title' => 'Otwarcie sekcji', 'layout' => 'single', 'blocks' => []], 'section' => null, 'sectionNo' => 1, 'index' => 1],
			current(array_filter($pages, fn ($p) => $p['page']['type'] === 'content' && ! isset($p['page']['background']))) ?: ['page' => ['id' => wp_generate_uuid4(), 'type' => 'content', 'title' => 'Plansza treści', 'layout' => 'single', 'blocks' => []], 'section' => null, 'sectionNo' => 1, 'index' => 2],
		]));
		$total = max(count($pages), 3);

		return array_map(fn ($item) => ['html' => SlideRenderer::slide($item, $total, $ctx), 'paint' => Theme::paint(Theme::pageBackground($theme, $item['page'])[0], $theme['preset'], $luma, $url), 'slot' => Theme::slotFor($item['page'])], $pick);
	}
}
