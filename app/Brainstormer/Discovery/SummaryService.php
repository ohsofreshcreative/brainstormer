<?php

namespace App\Brainstormer\Discovery;

use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Export\ExportHtml;
use App\Brainstormer\Strategy\AssetService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\ValidationException;

/**
 * Podsumowanie warsztatu Discovery dla klienta: wklejone notatki → AI układa treść w strony A4 → edycja → PDF z tłem.
 * Jeden dokument na projekt (opcja `bstorm_summary_{id}`, bez autoload). Tło = obraz z biblioteki teł projektu.
 */
final class SummaryService
{
	public const NOTES_MAX = 60_000;
	public const PAGES_MAX = 12;
	public const SECTIONS_MAX = 4;
	public const BODY_MAX = 10_000;

	/** Znaczniki dozwolone w treści sekcji (to, co daje edytor WYSIWYG). */
	private const TAGS = ['p' => [], 'br' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [], 'ul' => [], 'ol' => [], 'li' => [], 'h3' => [], 'h4' => [], 'hr' => []];

	public static function get(int $projectId): array
	{
		$s = get_option(self::key($projectId), []);

		return (is_array($s) ? $s : []) + ['notes' => '', 'doc' => null, 'background' => '', 'cover' => '', 'colors' => [], 'run' => '', 'updated_at' => null, 'updated_by' => 0];
	}

	public static function generate(int $userId, array $project, string $notes, string $token): array
	{
		self::authorize($userId, $project);
		$notes = self::cleanNotes($notes);

		if ($notes === '') {
			throw new ValidationException('notes_required', 'Wklej notatki z warsztatu.', 'notes', 422);
		}

		self::put((int) $project['id'], $userId, ['notes' => $notes]);
		$run = GenerationService::request($userId, $project, 'discovery_summary', ['notes' => $notes], $token);
		self::put((int) $project['id'], $userId, ['run' => $run['uuid']]);

		return $run;
	}

	/** Wynik AI (wywoływane z GenerationJobHandler) zastępuje treść roboczą; zespół poprawia ją przed wysłaniem. */
	public static function fromRun(array $run, array $payload): void
	{
		$current = self::get((int) $run['project_id']);

		if ($current['run'] !== $run['uuid']) {
			return; // zlecono nowsze generowanie — starszy wynik nie nadpisuje
		}

		// Dane okładki (klient, data) wpisuje zespół — nowy wynik AI ich nie kasuje.
		$doc = self::normalize($payload);
		$doc['client'] = $current['doc']['client'] ?? '';
		$doc['date'] = $current['doc']['date'] ?? '';
		self::put((int) $run['project_id'], (int) $run['created_by'], ['doc' => $doc]);
	}

	public static function save(int $userId, array $project, array $in): void
	{
		self::authorize($userId, $project);
		$current = self::get((int) $project['id']);
		$doc = self::normalize([
			'title' => (string) ($in['title'] ?? ''),
			'subtitle' => (string) ($in['subtitle'] ?? ''),
			// Formularze teł nie wysyłają pól okładki — zostają dotychczasowe.
			'client' => (string) ($in['client'] ?? ($current['doc']['client'] ?? '')),
			'date' => (string) ($in['date'] ?? ($current['doc']['date'] ?? '')),
			'pages' => is_array($in['pages'] ?? null) ? array_values($in['pages']) : [],
		], true);

		if (! empty($in['add_page'])) {
			$doc['pages'][] = ['sections' => [['heading' => 'Nowa sekcja', 'body' => '']]];
		}

		$doc['pages'] = array_slice($doc['pages'], 0, self::PAGES_MAX);
		$fields = ['doc' => $doc];

		foreach (['background', 'cover'] as $slot) {
			if (array_key_exists($slot, $in)) {
				$uuid = (string) $in[$slot];
				$fields[$slot] = $uuid !== '' && in_array($uuid, AssetService::allowed((int) $project['id']), true) ? $uuid : '';
			}
		}

		// Kolory czcionek osobno dla okładki i stron z treścią; bez „własnych kolorów” obowiązują domyślne z Ustawień.
		if (is_array($in['colors'] ?? null)) {
			$colors = $current['colors'];

			foreach (array_keys(SummaryDefaults::SLOTS) as $slot) {
				if (! isset($in['colors'][$slot])) {
					continue;
				}

				foreach (['text', 'heading'] as $part) {
					$colors[$slot][$part] = empty($in['colors'][$slot]['custom']) ? '' : (sanitize_hex_color((string) ($in['colors'][$slot][$part] ?? '')) ?: '');
				}
			}

			$fields['colors'] = $colors;
		}

		self::put((int) $project['id'], $userId, $fields);
		Activity::log($userId, 'discovery.summary_saved', 'project', $project['uuid'], (int) $project['id'], ['pages' => count($doc['pages'])]);
	}

	public static function uploadBackground(int $userId, array $project, array $file, string $slot): void
	{
		self::authorize($userId, $project);

		if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
			throw new ValidationException('upload_missing', 'Wybierz obraz tła.', 'file');
		}

		$asset = AssetService::upload($userId, $project, (string) $file['tmp_name'], (string) ($file['name'] ?? ''), 'Tło podsumowania');
		self::put((int) $project['id'], $userId, [$slot === 'cover' ? 'cover' : 'background' => $asset['uuid']]);
	}

	/**
	 * HTML stron A4: okładka + strony z treścią. $only: null = całość, -1 = sama okładka, n = strona n (podgląd).
	 * $img: uuid zasobu projektu → URL (podgląd) albo data: URI (PDF); $inline dotyczy teł domyślnych z Ustawień.
	 */
	public static function sheets(array $summary, string $projectName, callable $img, ?int $only = null, bool $inline = false): string
	{
		$doc = $summary['doc'];
		$e = fn ($s) => esc_html((string) $s);
		$style = function (string $slot) use ($summary, $img, $inline) {
			$look = self::look($summary, $slot);
			$url = match ($look['image'][0] ?? null) {
				'asset' => $img($look['image'][1]),
				'media' => SummaryDefaults::image($look['image'][1], $inline),
				default => '',
			};
			$css = $url !== '' ? "background-image:url('" . $url . "');" : '';

			foreach ($look['colors'] as $part => $hex) {
				$css .= $hex !== '' ? '--bs-a4-' . $part . ':' . $hex . ';' : '';
			}

			return $css !== '' ? ' style="' . esc_attr($css) . '"' : '';
		};
		$out = '';

		if ($only === null || $only === -1) {
			$date = ($doc['date'] ?? '') !== '' ? $doc['date'] : current_time('Y-m-d');
			$out .= '<section class="bs-slide bs-a4 bs-a4-cover"' . $style('cover') . ' data-slide="cover"><div class="bs-slide-body bs-a4-body">'
				. '<h1>' . $e($doc['title']) . '</h1>' . ($doc['subtitle'] !== '' ? '<p class="bs-a4-sub">' . $e($doc['subtitle']) . '</p>' : '')
				. '</div><dl class="bs-a4-meta"><div><dt>Dla</dt><dd>' . $e(($doc['client'] ?? '') !== '' ? $doc['client'] : $projectName) . '</dd></div>'
				. '<div><dt>Data</dt><dd>' . $e(date_i18n('j F Y', strtotime($date))) . '</dd></div></dl></section>';
		}

		foreach ($doc['pages'] as $i => $page) {
			if ($only !== null && $only !== $i) {
				continue;
			}

			$out .= '<section class="bs-slide bs-a4"' . $style('background') . ' data-slide="' . ($i + 1) . '"><div class="bs-slide-body bs-a4-body">';

			foreach ($page['sections'] as $section) {
				$out .= '<div class="bs-a4-section">' . ($section['heading'] !== '' ? '<h2>' . $e($section['heading']) . '</h2>' : '') . self::html($section['body']) . '</div>';
			}

			$out .= '</div><footer class="bs-a4-foot"><span>' . $e($doc['title']) . '</span><span>' . ($i + 1) . ' / ' . count($doc['pages']) . '</span></footer></section>';
		}

		return $out;
	}

	/**
	 * Tło i kolory strony: ustawienia projektu → domyślne z Ustawień. Okładka bez żadnego tła wygląda jak strony z treścią.
	 * @return array{image: array{0: string, 1: string|int}|null, colors: array{text: string, heading: string}}
	 */
	public static function look(array $summary, string $slot): array
	{
		$defaults = SummaryDefaults::get();
		$image = match (true) {
			($summary[$slot] ?? '') !== '' => ['asset', $summary[$slot]],
			(int) $defaults[$slot] > 0 => ['media', (int) $defaults[$slot]],
			default => null,
		};

		if ($image === null && $slot === 'cover') {
			return self::look($summary, 'background');
		}

		$colors = [];

		foreach (['text', 'heading'] as $part) {
			$colors[$part] = (string) (($summary['colors'][$slot][$part] ?? '') ?: ($defaults['colors'][$slot][$part] ?? ''));
		}

		return ['image' => $image, 'colors' => $colors];
	}

	/**
	 * Samodzielny dokument stron A4. PDF powstaje w przeglądarce (JS na stronie podsumowania, $print = false)
	 * albo przez „Zapisz jako PDF” w oknie drukowania (wejście bez JS) — serwer nie uruchamia Chrome, bo na
	 * hostingu współdzielonym limit pamięci wirtualnej procesu PHP nie pozwala go wystartować.
	 */
	public static function printHtml(array $project, array $summary, bool $print = true): string
	{
		$img = function (string $uuid) use ($project) {
			$file = AssetService::file((int) $project['id'], $uuid);

			return $file ? 'data:' . $file['mime'] . ';base64,' . base64_encode((string) file_get_contents($file['path'])) : '';
		};

		// Tytuł karty = domyślna nazwa pliku w oknie „Zapisz jako PDF”.
		$title = esc_html(($summary['doc']['title'] ?? '') !== '' ? $summary['doc']['title'] : 'Podsumowanie warsztatu – ' . $project['name']);
		$screen = '@media screen{body{background:#2b2b33;padding:72px 0 32px}.bs-a4{margin:0 auto 24px;box-shadow:0 8px 32px rgba(0,0,0,.35)}'
			. '.bs-print-bar{position:fixed;inset:0 0 auto;z-index:10;display:flex;gap:16px;align-items:center;justify-content:center;padding:12px;background:#15151b;color:#e8e8ee;font:14px/1.4 system-ui,sans-serif}'
			. '.bs-print-bar button{padding:8px 16px;border:0;border-radius:8px;background:#7c5cff;color:#fff;font:inherit;font-weight:600;cursor:pointer}}'
			. '@media print{.bs-print-bar{display:none}}';

		return '<!doctype html><html lang="pl"><head><meta charset="utf-8"><title>' . $title . '</title><style>' . ExportHtml::fontFaces()
			. '@page{size:A4;margin:0}html,body{margin:0;padding:0;-webkit-print-color-adjust:exact;print-color-adjust:exact}' . self::css() . $screen . '</style></head><body>'
			. ($print ? '<div class="bs-print-bar"><span>W oknie drukowania wybierz „Zapisz jako PDF”, marginesy: brak.</span><button type="button" onclick="window.print()">Zapisz PDF</button></div>' : '')
			. self::sheets($summary, (string) $project['name'], $img, null, true)
			. ($print ? '<script>addEventListener("load",function(){document.fonts.ready.then(function(){setTimeout(function(){window.print()},200)})})</script>' : '')
			. '</body></html>';
	}

	public static function css(): string
	{
		return (string) file_get_contents(get_theme_file_path('resources/css/bstorm-a4.css'));
	}

	/**
	 * Treść sekcji jako bezpieczny HTML. Edytor WYSIWYG wysyła HTML (czyszczony do listy dozwolonych znaczników);
	 * wynik AI i starsze dokumenty to zwykły tekst — zamieniany na akapity i listy.
	 */
	public static function html(string $body): string
	{
		if (! preg_match('/<(p|ul|ol|li|h[1-6]|hr|br|strong|b|em|i|u|s)[\s>\/]/i', $body)) {
			return self::fromText($body);
		}

		$html = wp_kses($body, self::TAGS);

		if (mb_strlen($html) > self::BODY_MAX) {
			$html = wp_kses(force_balance_tags(mb_substr($html, 0, self::BODY_MAX)), self::TAGS);
		}

		return trim($html);
	}

	/** Zwykły tekst → HTML: linie „- ”/„• ” to lista punktowana, „1. ” numerowana, pusta linia kończy akapit. */
	private static function fromText(string $text): string
	{
		$html = '';
		$block = null;
		$items = [];
		$flush = function () use (&$html, &$block, &$items) {
			if ($items) {
				$html .= $block === 'p'
					? '<p>' . implode('<br>', $items) . '</p>'
					: '<' . $block . '>' . implode('', array_map(fn ($i) => '<li>' . $i . '</li>', $items)) . '</' . $block . '>';
			}

			$block = null;
			$items = [];
		};

		foreach (explode("\n", str_replace("\r", '', trim(mb_substr($text, 0, self::BODY_MAX)))) as $line) {
			$line = trim($line);

			if ($line === '') {
				$flush();
				continue;
			}

			if (preg_match('/^[-•*]\s+(.*)$/u', $line, $m)) {
				[$type, $line] = ['ul', $m[1]];
			} elseif (preg_match('/^\d+[.)]\s+(.*)$/u', $line, $m)) {
				[$type, $line] = ['ol', $m[1]];
			} else {
				$type = 'p';
			}

			if ($type !== $block) {
				$flush();
				$block = $type;
			}

			$items[] = esc_html($line);
		}

		$flush();

		return $html;
	}

	private static function normalize(array $raw, bool $keepEmpty = false): array
	{
		$t = fn ($s, $max) => mb_substr(trim(sanitize_textarea_field((string) $s)), 0, $max);
		$pages = [];

		foreach (array_slice((array) ($raw['pages'] ?? []), 0, self::PAGES_MAX) as $page) {
			$sections = [];

			foreach (array_slice((array) ($page['sections'] ?? []), 0, self::SECTIONS_MAX) as $s) {
				$section = ['heading' => $t($s['heading'] ?? '', 120), 'body' => self::html((string) ($s['body'] ?? ''))];
				$empty = trim(wp_strip_all_tags($section['body'])) === '' && ! str_contains($section['body'], '<hr');

				if ($empty) {
					$section['body'] = '';
				}

				if (! empty($s['delete']) || ($section['heading'] === '' && $empty)) {
					continue;
				}

				$sections[] = $section;
			}

			if (! empty($page['add_section']) && count($sections) < self::SECTIONS_MAX) {
				$sections[] = ['heading' => 'Nowa sekcja', 'body' => ''];
			}

			if ($sections && empty($page['delete'])) {
				$pages[] = ['sections' => $sections];
			}
		}

		$date = (string) ($raw['date'] ?? '');

		return [
			'title' => $t($raw['title'] ?? '', 120) ?: 'Podsumowanie warsztatu Discovery',
			'subtitle' => $t($raw['subtitle'] ?? '', 200),
			'client' => $t($raw['client'] ?? '', 120),
			'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : '',
			'pages' => $pages,
		];
	}

	private static function cleanNotes(string $notes): string
	{
		return mb_substr(trim(sanitize_textarea_field($notes)), 0, self::NOTES_MAX);
	}

	private static function put(int $projectId, int $userId, array $fields): void
	{
		update_option(self::key($projectId), array_merge(self::get($projectId), $fields, ['updated_at' => gmdate('Y-m-d H:i:s'), 'updated_by' => $userId]), false);
	}

	private static function authorize(int $userId, array $project): void
	{
		if (! ProjectPolicy::canEdit($userId, (int) $project['id']) || $project['status'] === 'archived') {
			throw new ValidationException('forbidden', 'Nie masz uprawnień do edycji podsumowania.', null, 403);
		}
	}

	private static function key(int $projectId): string
	{
		return 'bstorm_summary_' . $projectId;
	}
}
