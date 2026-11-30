<?php

namespace App\Brainstormer\Strategy;

/**
 * Serwerowy render planszy 16:9 do HTML — ta sama struktura klas co `slide()` w resources/js/bstorm-editor.js
 * i ten sam arkusz resources/css/bstorm-slide.css (podgląd w edytorze = PDF). Cały tekst przez esc_html; style
 * wyłącznie ze zwalidowanych wartości motywu (Theme::paint). Używany przez eksport PDF i podgląd zakresu szablonu.
 */
class SlideRenderer
{
	public const TYPE_LABELS = ['ux' => 'UX Strategy', 'marketing' => 'Marketing Strategy'];

	/**
	 * Widoczne plansze w kolejności eksportu (okładka, potem sekcje; ukryte sekcje i plansze pominięte).
	 * @return array<int, array{page: array, section: ?array, sectionNo: ?int, index: int}>
	 */
	public static function sequence(array $content): array
	{
		$out = [['page' => $content['cover'], 'section' => null, 'sectionNo' => null, 'index' => 0]];
		$sectionNo = 0;

		foreach ($content['sections'] as $section) {
			if (! empty($section['hidden'])) {
				continue;
			}

			$sectionNo++;

			foreach ($section['pages'] as $page) {
				if (empty($page['hidden'])) {
					$out[] = ['page' => $page, 'section' => $section, 'sectionNo' => $sectionNo, 'index' => count($out)];
				}
			}
		}

		return $out;
	}

	/**
	 * @param array $ctx {type, title, theme (Theme::resolve), luma, bgUrl: callable, imgUrl: callable}
	 */
	public static function slide(array $item, int $total, array $ctx): string
	{
		$page = $item['page'];
		[$bg] = Theme::pageBackground($ctx['theme'], $page);
		$paint = Theme::paint($bg, $ctx['theme']['preset'], $ctx['luma'], $ctx['bgUrl']);
		$cols = ['single' => 1, 'two_col' => 2, 'three_col' => 3][$page['layout']] ?? 1;
		$class = 'bs-slide' . ($page['type'] === 'cover' ? ' is-cover' : '') . ($page['type'] === 'section' ? ' is-section' : '');
		$title = $page['title'] !== '' ? $page['title'] : ($item['section']['title'] ?? $ctx['title']);
		$head = '<div class="bs-slide-head"><span class="bs-slide-no">' . ($item['sectionNo'] === null ? '—' : sprintf('%02d', $item['sectionNo'])) . '</span>'
			. ($page['type'] === 'cover' ? '<span class="bs-slide-kicker">' . esc_html(self::TYPE_LABELS[$ctx['type']] ?? '') . '</span>' : '')
			. '<span class="bs-slide-title">' . esc_html($title) . '</span></div>';
		$blocks = implode('', array_map(fn ($b) => self::block($b, $cols, $ctx), $page['blocks']));

		return sprintf(
			'<div class="%s" data-slide="%s" style="%s"><div class="bs-slide-body">%s<div class="bs-slide-grid" style="--cols:%d">%s</div>%s</div></div>',
			$class, esc_attr($page['id']), esc_attr($paint['style']), $head, $cols, $blocks, self::foot($item, $total, $ctx['theme']['brand'])
		);
	}

	public static function foot(array $item, ?int $total, array $brand): string
	{
		$left = trim(implode(' · ', array_filter([(string) $brand['name'], (string) $brand['footer']], 'strlen')));
		$right = $brand['numbering'] && $item['page']['type'] !== 'cover' && $total !== null ? ($item['index'] + 1) . ' / ' . $total : '';

		return '<div class="bs-slide-foot">' . ($left !== '' || $right !== '' ? '<span>' . esc_html($left) . '</span><span>' . esc_html($right) . '</span>' : '') . '</div>';
	}

	private static function block(array $b, int $cols, array $ctx): string
	{
		$lay = $b['layout'] ?? ['span' => 1, 'size' => 'auto', 'align' => 'start'];
		$proposal = in_array($b['type'], Blocks::PROPOSAL, true) || $b['basis'] !== 'evidence';
		$meta = '<p class="bs-b-meta"><span>' . esc_html(Blocks::TYPES[$b['type']] ?? $b['type']) . '</span>'
			. '<span class="' . ($proposal ? 'is-proposal' : 'is-base') . '">' . ($proposal ? 'Propozycja strategii (moduł)' : 'Baza wiedzy') . '</span>'
			. '<span>' . esc_html((Blocks::BASIS[$b['basis']] ?? $b['basis']) . ' · pewność: ' . (Blocks::CONFIDENCE[$b['confidence']] ?? $b['confidence'])) . '</span></p>';

		return sprintf(
			'<article class="bs-b size-%s align-%s" style="--span:%d" data-block="%s">%s%s%s</article>',
			esc_attr($lay['size']), esc_attr($lay['align']), min((int) $lay['span'], $cols), esc_attr($b['id']), $meta,
			($b['title'] ?? '') !== '' ? '<h4 class="bs-b-title">' . esc_html($b['title']) . '</h4>' : '',
			self::body($b, $ctx)
		);
	}

	private static function body(array $b, array $ctx): string
	{
		$label = fn (string $k) => EditorService::LABELS[$k] ?? $k;
		$enum = fn (string $k, $v) => (EditorService::ENUM_LABELS[$k] ?? [])[$v] ?? (string) $v;
		$text = fn ($v, $class = 'bs-b-text') => '<p class="' . $class . '">' . esc_html((string) $v) . '</p>';

		return match ($b['type']) {
			'text', 'card' => $text($b['text'] ?? ''),
			'list' => self::lines($b['items'] ?? []),
			'flow' => '<ol class="bs-b-list is-steps">' . implode('', array_map(fn ($s) => '<li>' . esc_html($s) . '</li>', $b['steps'] ?? [])) . '</ol>',
			'table' => self::table($b['columns'] ?? [], $b['rows'] ?? []),
			'persona' => '<div>' . $text(($b['persona']['name'] ?? '') . (($b['persona']['role'] ?? '') !== '' ? ' — ' . $b['persona']['role'] : ''), 'bs-b-strong')
				. $text(($b['persona']['basis'] ?? '') === 'research' ? 'Persona z badań' : 'Proto-persona (hipoteza)', 'bs-b-note')
				. implode('', array_map(fn ($k) => ($b['persona'][$k] ?? []) !== [] ? '<div>' . $text($label($k), 'bs-b-strong') . self::lines($b['persona'][$k]) . '</div>' : '', ['goals', 'needs', 'pains'])) . '</div>',
			'swot' => '<div class="bs-b-swot">' . implode('', array_map(fn ($k) => '<div>' . $text($label($k), 'bs-b-strong') . self::lines($b['quadrants'][$k] ?? []) . '</div>', ['strengths', 'weaknesses', 'opportunities', 'threats'])) . '</div>',
			'journey' => '<div class="bs-b-cols">' . implode('', array_map(fn ($s) => '<div>' . $text($s['name'] ?? '', 'bs-b-strong') . self::lines($s['actions'] ?? []) . (($s['emotion'] ?? '') !== '' ? $text($enum('emotion', $s['emotion']), 'bs-b-note') : '') . '</div>', $b['stages'] ?? [])) . '</div>',
			'ia' => self::tree($b['tree'] ?? []),
			'recommendation' => '<div>' . $text($b['rationale'] ?? '') . $text('Priorytet: ' . (($b['priority'] ?? '') !== '' ? $enum('priority', $b['priority']) : '—') . ' · Miernik: ' . (($b['metric'] ?? '') !== '' ? $b['metric'] : '—'), 'bs-b-note') . '</div>',
			'kpi' => self::table(['Metryka', 'Okres', 'Baseline', 'Cel', 'Wynik'], array_map(fn ($k) => [
				($k['metric'] ?? '') . ' (' . ($k['unit'] ?? '') . ')', $enum('period', $k['period'] ?? ''),
				($k['baseline'] ?? null) === null ? 'brak danych' : self::money($k['baseline']), self::money($k['target'] ?? null),
				($k['actual'] ?? null) === null ? '—' : self::money($k['actual']),
			], $b['kpis'] ?? [])),
			'budget' => '<div>' . $text(($b['currency'] ?? '' ?: '—') . ' · ' . (($b['period'] ?? '') !== '' ? $enum('period', $b['period']) : '—') . ' · prognoza, nie gwarancja wyniku', 'bs-b-note')
				. '<ul class="bs-b-list">' . implode('', array_map(fn ($s) => '<li>' . esc_html(($s['name'] ?? '') . ': ' . self::money($s['amount'] ?? null) . ' ' . ($b['currency'] ?? '')) . '</li>', $b['scenarios'] ?? [])) . '</ul></div>',
			'funnel' => '<div class="bs-b-cols">' . implode('', array_map(fn ($k) => '<div>' . $text($label($k), 'bs-b-strong') . $text($b['funnel'][$k]['goal'] ?? '') . self::lines($b['funnel'][$k]['channels'] ?? []) . '</div>', ['tofu', 'mofu', 'bofu'])) . '</div>',
			'campaign', 'channel' => self::dl($b, $label),
			'image' => ($b['asset_id'] ?? '') !== '' ? '<img class="bs-b-img" src="' . esc_attr(($ctx['imgUrl'])($b['asset_id'])) . '" alt="' . esc_attr($b['alt'] ?? '') . '">' : $text('Wybierz obraz z materiałów projektu w inspektorze.', 'bs-b-note'),
			default => '',
		};
	}

	private static function dl(array $b, callable $label): string
	{
		$out = '';

		foreach (['objective', 'role', 'audience', 'timing', 'message', 'cadence'] as $k) {
			if (($b[$k] ?? '') !== '') {
				$out .= '<div><dt>' . esc_html($label($k)) . '</dt><dd>' . esc_html($b[$k]) . '</dd></div>';
			}
		}

		$list = $b['channels'] ?? $b['content'] ?? [];

		if ($list !== []) {
			$out .= '<div><dt>' . esc_html($label(isset($b['channels']) ? 'channels' : 'content')) . '</dt><dd>' . esc_html(implode(', ', $list)) . '</dd></div>';
		}

		if (($b['assumptions'] ?? []) !== []) {
			$out .= '<div><dt>Założenia</dt><dd>' . esc_html(implode('; ', $b['assumptions'])) . '</dd></div>';
		}

		return '<dl class="bs-b-dl">' . $out . '</dl>';
	}

	private static function lines(array $items): string
	{
		$items = array_filter($items, fn ($x) => trim((string) $x) !== '');

		return '<ul class="bs-b-list">' . implode('', array_map(fn ($x) => '<li>' . esc_html((string) $x) . '</li>', $items)) . '</ul>';
	}

	private static function tree(array $nodes): string
	{
		return '<ul class="bs-b-list">' . implode('', array_map(fn ($n) => '<li>' . esc_html($n['label'] ?? '') . (($n['children'] ?? []) !== [] ? self::tree($n['children']) : '') . '</li>', $nodes)) . '</ul>';
	}

	private static function table(array $columns, array $rows): string
	{
		return '<table class="bs-b-table"><thead><tr>' . implode('', array_map(fn ($c) => '<th scope="col">' . esc_html((string) $c) . '</th>', $columns)) . '</tr></thead><tbody>'
			. implode('', array_map(fn ($r) => '<tr>' . implode('', array_map(fn ($c) => '<td>' . esc_html((string) $c) . '</td>', (array) $r)) . '</tr>', $rows)) . '</tbody></table>';
	}

	/** Liczby po polsku (jak `money()` w edytorze): przecinek dziesiętny, spacja nierozdzielająca od 10 000. */
	public static function money(mixed $n): string
	{
		if ($n === null || $n === '') {
			return 'brak';
		}

		$n = (float) $n;
		$fixed = rtrim(rtrim(number_format(abs($n), 2, '.', ''), '0'), '.');
		[$int, $frac] = array_pad(explode('.', $fixed), 2, '');

		if (strlen($int) > 4) {
			// Grupy po 3 cyfry od prawej; strrev tylko na cyfrach ASCII (NBSP jest wielobajtowy).
			$int = implode("\u{00A0}", array_reverse(array_map('strrev', str_split(strrev($int), 3))));
		}

		return ($n < 0 ? '-' : '') . $int . ($frac !== '' ? ',' . $frac : '');
	}
}
