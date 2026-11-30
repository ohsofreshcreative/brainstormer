<?php

namespace App\Brainstormer\Strategy;

use App\Brainstormer\Support\ValidationException;

/**
 * Prosty formularz poprawki sekcji (do czasu edytora plansz w etapie 11): pola per typ bloku, listy „jedna pozycja
 * w linii”, tabela „komórka | komórka”, drzewo IA z wcięciem (2 spacje = poziom). Odwołania bloków zostają bez zmian,
 * a podstawa i pewność są przeliczane z typów wpisów snapshotu. Persona z hipotez nie może udawać wyniku badań.
 * KPI: „metryka | jednostka | okres | baseline | cel | założenie | wartość rzeczywista | źródło wartości” — baseline tylko
 * przy istniejącym odwołaniu do faktu (ta sama metryka), puste = brak danych; wartość rzeczywista tylko ze źródłem.
 * Budżet: „scenariusz | kwota | założenie; założenie | pozycja = kwota; pozycja = kwota”.
 */
class SectionForm
{
	/** @param array<string, string> $refTypes token → typ wpisu wiedzy */
	public static function apply(array $current, array $input, array $refTypes): array
	{
		$section = $current;
		$section['title'] = self::line($input['title'] ?? $current['title'], 190) ?: $current['title'];
		$section['hidden'] = ! empty($input['hidden']);
		$section['assumptions'] = array_slice(self::lines($input['assumptions'] ?? '', 300), 0, 20);
		$section['gaps'] = self::gaps($current['gaps'], self::lines($input['gaps'] ?? '', 300));

		$blocks = [];
		$posted = is_array($input['blocks'] ?? null) ? $input['blocks'] : [];

		foreach (Blocks::flatten($current) as $i => $block) {
			$fields = is_array($posted[$i] ?? null) ? $posted[$i] : [];

			if (($fields['id'] ?? '') !== $block['id']) {
				throw new ValidationException('form_stale', 'Formularz nie odpowiada bieżącej treści sekcji — odśwież stronę.', null, 409);
			}

			if (! empty($fields['delete'])) {
				continue;
			}

			$blocks[] = self::block($block, $fields, $refTypes, $i);
		}

		$newText = self::text($input['new_text'] ?? '', 4000);

		if ($newText !== '') {
			$blocks[] = Blocks::applyAssessment(['id' => wp_generate_uuid4(), 'type' => 'text', 'title' => self::line($input['new_title'] ?? '', 190), 'text' => $newText, 'refs' => []], [])[0];
		}

		if (count($blocks) > 40) {
			throw new ValidationException('too_many_blocks', 'Sekcja może mieć najwyżej 40 bloków.', 'new_text', 422);
		}

		$section['origin'] = 'manual';
		$section['edited'] = true;
		$section['confidence'] = Blocks::sectionConfidence($blocks);
		$section['pages'] = Blocks::paginate($section['title'], $blocks, array_column($current['pages'] ?? [], 'id'));

		return $section;
	}

	private static function block(array $block, array $f, array $refTypes, int $i): array
	{
		$out = ['id' => $block['id'], 'type' => $block['type']];
		$title = self::line($f['title'] ?? '', 190);

		if ($title !== '' || in_array($block['type'], ['card', 'recommendation', 'campaign', 'channel'], true)) {
			$out['title'] = $title;
		}

		switch ($block['type']) {
			case 'text':
			case 'card':
				$out['text'] = self::text($f['text'] ?? '', 4000);
				break;
			case 'list':
				$out['items'] = array_slice(self::lines($f['items'] ?? '', 500), 0, 20);
				break;
			case 'flow':
				$out['steps'] = array_slice(self::lines($f['steps'] ?? '', 200), 0, 12);
				break;
			case 'table':
				$out['columns'] = array_slice(self::cells($f['columns'] ?? '', 120), 0, 8);
				$out['rows'] = array_slice(array_map(fn ($l) => array_slice(self::cells($l, 500), 0, 8), self::lines($f['rows'] ?? '', 4000)), 0, 20);
				break;
			case 'persona':
				$out['persona'] = [
					'name' => self::line($f['name'] ?? '', 120),
					'role' => self::line($f['role'] ?? '', 190),
					'goals' => array_slice(self::lines($f['goals'] ?? '', 300), 0, 8),
					'needs' => array_slice(self::lines($f['needs'] ?? '', 300), 0, 8),
					'pains' => array_slice(self::lines($f['pains'] ?? '', 300), 0, 8),
					'basis' => ($f['basis'] ?? '') === 'research' ? 'research' : 'hypothesis',
				];
				break;
			case 'swot':
				foreach (['strengths', 'weaknesses', 'opportunities', 'threats'] as $q) {
					$out['quadrants'][$q] = array_slice(self::lines($f[$q] ?? '', 300), 0, 8);
				}
				break;
			case 'journey':
				$out['stages'] = [];

				foreach (array_slice(is_array($f['stages'] ?? null) ? $f['stages'] : [], 0, 8) as $stage) {
					$name = self::line($stage['name'] ?? '', 120);

					if ($name === '') {
						continue;
					}

					$row = ['name' => $name];

					foreach (['actions', 'barriers', 'opportunities'] as $field) {
						$row[$field] = array_slice(self::lines($stage[$field] ?? '', 300), 0, 6);
					}

					if (isset(Blocks::EMOTIONS[$stage['emotion'] ?? ''])) {
						$row['emotion'] = $stage['emotion'];
					}

					$out['stages'][] = $row;
				}
				break;
			case 'ia':
				$out['tree'] = self::tree((string) ($f['tree'] ?? ''));
				break;
			case 'recommendation':
				$out['rationale'] = self::text($f['rationale'] ?? '', 1000);
				$out['priority'] = isset(Blocks::PRIORITIES[$f['priority'] ?? '']) ? $f['priority'] : '';
				$out['metric'] = self::line($f['metric'] ?? '', 300);
				break;
			case 'kpi':
				$out['kpis'] = self::kpis((string) ($f['kpis'] ?? ''), $block['kpis'] ?? [], $i);
				break;
			case 'budget':
				$out['currency'] = isset(Blocks::CURRENCIES[$f['currency'] ?? '']) ? $f['currency'] : '';
				$out['period'] = isset(Blocks::PERIODS[$f['period'] ?? '']) ? $f['period'] : '';
				$out['scenarios'] = self::scenarios((string) ($f['scenarios'] ?? ''));
				break;
			case 'funnel':
				foreach (array_keys(Blocks::FUNNEL) as $stage) {
					$sf = is_array($f['funnel'][$stage] ?? null) ? $f['funnel'][$stage] : [];
					$out['funnel'][$stage] = [
						'goal' => self::line($sf['goal'] ?? '', 300),
						'channels' => array_slice(self::lines($sf['channels'] ?? '', 120), 0, 8),
						'content' => array_slice(self::lines($sf['content'] ?? '', 200), 0, 8),
						'kpis' => array_slice(self::lines($sf['kpis'] ?? '', 200), 0, 6),
					];
				}
				break;
			case 'campaign':
			case 'channel':
				$campaign = $block['type'] === 'campaign';
				$fields = $campaign ? ['objective' => 300, 'audience' => 300, 'timing' => 120, 'message' => 500] : ['role' => 300, 'cadence' => 120];

				foreach ($fields as $field => $max) {
					$out[$field] = self::line($f[$field] ?? '', $max);
				}

				$list = $campaign ? 'channels' : 'content';
				$out[$list] = array_slice(self::lines($f[$list] ?? '', 200), 0, 8);
				$out['assumptions'] = array_slice(self::lines($f['assumptions'] ?? '', 300), 0, 8);
				break;
			default:
				return $block; // obraz itp. — bez edycji w prostym formularzu
		}

		$out['refs'] = $block['refs'];
		[$out] = Blocks::applyAssessment($out, array_map(fn ($t) => $refTypes[$t] ?? 'hypothesis', $block['refs']));

		if ($block['type'] === 'persona' && ($f['basis'] ?? '') === 'research' && $out['persona']['basis'] !== 'research') {
			throw new ValidationException('persona_basis', 'Persona opiera się na hipotezach albo nie ma źródeł — nie można jej oznaczyć jako wyniku badań. Zostaw „proto-persona (hipoteza)”.', 'block-' . $i, 422);
		}

		if ($missing = Blocks::missing($out)) {
			$label = Blocks::TYPES[$block['type']] ?? $block['type'];

			throw new ValidationException('block_incomplete', sprintf('Blok %d (%s): uzupełnij wymagane pola albo zaznacz „Usuń blok”.', $i + 1, $label), 'block-' . $i, 422);
		}

		return $out;
	}

	/** Linie KPI; baseline_ref zachowany z istniejącego wiersza o tej samej metryce (odwołanie do faktu). */
	private static function kpis(string $raw, array $existing, int $i): array
	{
		$refs = [];

		foreach ($existing as $row) {
			if (($row['baseline_ref'] ?? '') !== '') {
				$refs[mb_strtolower($row['metric'])] = $row['baseline_ref'];
			}
		}

		$periods = array_flip(Blocks::PERIODS) + array_combine(array_keys(Blocks::PERIODS), array_keys(Blocks::PERIODS));
		$rows = [];

		foreach (array_slice(self::lines($raw, 1500), 0, 8) as $line) {
			$c = array_pad(self::cells($line, 300), 8, '');
			$baseline = self::num($c[3]);
			$actual = self::num($c[6]);
			$ref = $refs[mb_strtolower($c[0])] ?? '';

			if ($baseline !== null && $ref === '') {
				throw new ValidationException('baseline_unverified', sprintf('KPI „%s”: baseline wymaga odwołania do faktu w bazie wiedzy — zostaw puste (brak danych, nie zero) albo dodaj źródło w edytorze (etap 11).', $c[0]), 'block-' . $i, 422);
			}

			if ($actual !== null && $c[7] === '') {
				throw new ValidationException('actual_source', sprintf('KPI „%s”: wartość rzeczywista wymaga opisu źródła pomiaru (np. raport z analityki, data).', $c[0]), 'block-' . $i, 422);
			}

			$rows[] = [
				'metric' => mb_substr($c[0], 0, 190), 'unit' => mb_substr($c[1], 0, 60), 'period' => $periods[$c[2]] ?? '',
				'baseline' => $baseline, 'baseline_ref' => $baseline !== null ? $ref : '', 'target' => self::num($c[4]),
				'actual' => $actual, 'actual_source' => $actual !== null ? $c[7] : '', 'assumption' => $c[5],
			];
		}

		return $rows;
	}

	private static function scenarios(string $raw): array
	{
		$out = [];

		foreach (array_slice(self::lines($raw, 2000), 0, 4) as $line) {
			$c = array_pad(self::cells($line, 1000), 4, '');
			$items = [];

			foreach (array_filter(array_map('trim', explode(';', $c[3])), 'strlen') as $item) {
				[$label, $amount] = array_pad(array_map('trim', explode('=', $item, 2)), 2, '');

				if ($label !== '' && ($value = self::num($amount)) !== null) {
					$items[] = ['label' => mb_substr($label, 0, 190), 'amount' => $value];
				}
			}

			$out[] = [
				'name' => mb_substr($c[0], 0, 120),
				'amount' => self::num($c[1]),
				'items' => array_slice($items, 0, 10),
				'assumptions' => array_slice(array_values(array_filter(array_map(fn ($a) => mb_substr(trim($a), 0, 300), explode(';', $c[2])), 'strlen')), 0, 8),
			];
		}

		return $out;
	}

	/** Liczba z zapisu polskiego („1 200,5”); pusta lub niepoprawna → null (brak danych, nie zero). */
	private static function num(string $value): int|float|null
	{
		$v = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim($value));

		if ($v === '' || ! is_numeric($v)) {
			return null;
		}

		return str_contains($v, '.') ? (float) $v : (int) $v;
	}

	/** Braki: istniejące (z odwołaniami) zostają, jeśli ich tekst pozostał; nowe linie = braki ręczne. */
	private static function gaps(array $existing, array $lines): array
	{
		$byText = [];

		foreach ($existing as $gap) {
			$byText[$gap['text']] ??= $gap;
		}

		return array_slice(array_map(fn ($line) => $byText[$line] ?? ['text' => $line, 'refs' => [], 'origin' => 'manual'], array_values(array_unique($lines))), 0, 30);
	}

	private static function tree(string $raw): array
	{
		$tree = [];

		foreach (preg_split('/\R/u', $raw) as $line) {
			if (trim($line) === '') {
				continue;
			}

			preg_match('/^( *)/', str_replace("\t", '  ', $line), $m);
			$depth = min(2, intdiv(strlen($m[1]), 2));
			$label = self::line(ltrim(trim($line), '-•* '), 120);

			if ($label === '') {
				continue;
			}

			if ($depth === 0 || $tree === []) {
				$tree[] = ['label' => $label, 'children' => []];
			} elseif ($depth === 1 || $tree[array_key_last($tree)]['children'] === []) {
				$tree[array_key_last($tree)]['children'][] = ['label' => $label, 'children' => []];
			} else {
				$top = array_key_last($tree);
				$mid = array_key_last($tree[$top]['children']);
				$tree[$top]['children'][$mid]['children'][] = ['label' => $label];
			}
		}

		$tree = array_slice($tree, 0, 12);

		foreach ($tree as &$top) {
			$top['children'] = array_slice($top['children'], 0, 12);

			foreach ($top['children'] as &$mid) {
				$mid['children'] = array_slice($mid['children'], 0, 12);
			}
		}

		return $tree;
	}

	private static function line(mixed $value, int $max): string
	{
		return mb_substr(trim(sanitize_text_field((string) $value)), 0, $max);
	}

	private static function text(mixed $value, int $max): string
	{
		return mb_substr(trim(sanitize_textarea_field(wp_strip_all_tags((string) $value))), 0, $max);
	}

	private static function lines(mixed $value, int $max): array
	{
		return array_values(array_filter(array_map(fn ($l) => self::line($l, $max), preg_split('/\R/u', (string) $value)), 'strlen'));
	}

	private static function cells(string $line, int $max): array
	{
		return array_map(fn ($c) => self::line($c, $max), explode('|', $line));
	}
}
