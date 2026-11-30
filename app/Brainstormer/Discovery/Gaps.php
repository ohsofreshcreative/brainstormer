<?php

namespace App\Brainstormer\Discovery;

use App\Brainstormer\Knowledge\Catalog as KnowledgeCatalog;
use App\Brainstormer\Support\Tables;

/**
 * Braki i sugerowane pytania uzupełniające (informacyjnie — niczego nie wymuszają).
 * Źródła sugestii: obszary bez zatwierdzonej wiedzy i bez pytań w sesji, wpisy wiedzy typu „brak wiedzy”
 * oraz odpowiedzi „nie wiadomo”. Sugestia ma stabilny klucz; treść dodawanego pytania serwer wylicza z klucza
 * (formularz nie przesyła tekstu sugestii).
 */
class Gaps
{
	public const MAX_SUGGESTIONS = 10;

	/** @return array{areas: array<string, array>, suggestions: array<string, array{category: string, text: string, reason: string}>, unanswered: int, unknown: int, not_applicable: int} */
	public static function analyze(int $projectId, array $questions): array
	{
		global $wpdb;

		$approved = array_map('intval', array_column($wpdb->get_results($wpdb->prepare(
			'SELECT r.category, COUNT(*) AS n FROM ' . Tables::name('knowledge_items') . ' i JOIN ' . Tables::name('knowledge_revisions') . ' r ON r.id = i.approved_revision_id
			WHERE i.project_id = %d GROUP BY r.category',
			$projectId
		), ARRAY_A) ?: [], 'n', 'category'));

		$gapItems = $wpdb->get_results($wpdb->prepare(
			'SELECT i.uuid, r.category, r.title FROM ' . Tables::name('knowledge_items') . ' i JOIN ' . Tables::name('knowledge_revisions') . " r ON r.id = i.current_revision_id
			WHERE i.project_id = %d AND r.type = 'gap' AND r.status <> 'rejected' ORDER BY i.id LIMIT 20",
			$projectId
		), ARRAY_A) ?: [];

		$areas = [];
		$texts = array_map(fn ($q) => mb_strtolower(trim($q['text'])), $questions);

		foreach (KnowledgeCatalog::CATEGORIES as $key => $label) {
			$inArea = array_filter($questions, fn ($q) => $q['category'] === $key && (int) $q['selected'] === 1);
			$answered = array_filter($inArea, fn ($q) => $q['answer_state'] === 'answered');
			$areas[$key] = [
				'label' => $label,
				'knowledge' => $approved[$key] ?? 0,
				'questions' => count($inArea),
				'answered' => count($answered),
				'missing' => ($approved[$key] ?? 0) === 0 && count($inArea) === 0,
			];
		}

		$suggestions = [];

		foreach ($areas as $key => $area) {
			if (! $area['missing']) {
				continue;
			}

			foreach (Catalog::SUGGESTIONS[$key] ?? [] as $i => $text) {
				if (! in_array(mb_strtolower($text), $texts, true)) {
					$suggestions['area:' . $key . ':' . $i] = ['category' => $key, 'text' => $text, 'reason' => 'Brak zatwierdzonej wiedzy i pytań w obszarze „' . $area['label'] . '”.'];
				}
			}
		}

		foreach ($gapItems as $gap) {
			$text = sprintf('Co wiemy na temat: „%s”?', mb_substr($gap['title'], 0, 160));

			if (! in_array(mb_strtolower($text), $texts, true)) {
				$suggestions['gap:' . $gap['uuid']] = ['category' => $gap['category'], 'text' => $text, 'reason' => 'Wpis wiedzy typu „Brak wiedzy”.'];
			}
		}

		foreach ($questions as $q) {
			if ($q['answer_state'] === 'unknown') {
				$text = sprintf('Kto lub jakie źródło może odpowiedzieć na pytanie: „%s”?', mb_substr($q['text'], 0, 160));

				if (! in_array(mb_strtolower($text), $texts, true)) {
					$suggestions['unknown:' . $q['uuid']] = ['category' => $q['category'], 'text' => $text, 'reason' => 'Odpowiedź „Nie wiadomo”.'];
				}
			}
		}

		$selected = array_filter($questions, fn ($q) => (int) $q['selected'] === 1);

		return [
			'areas' => $areas,
			'suggestions' => array_slice(self::prioritize($suggestions), 0, self::MAX_SUGGESTIONS, true),
			'unanswered' => count(array_filter($selected, fn ($q) => $q['answer_state'] === 'empty')),
			'unknown' => count(array_filter($selected, fn ($q) => $q['answer_state'] === 'unknown')),
			'not_applicable' => count(array_filter($selected, fn ($q) => $q['answer_state'] === 'not_applicable')),
		];
	}

	/** Pytania uzupełniające do konkretnych odpowiedzi i braków wiedzy mają pierwszeństwo przed ogólnymi sugestiami obszarów. */
	private static function prioritize(array $suggestions): array
	{
		$rank = fn (string $key) => str_starts_with($key, 'unknown:') ? 0 : (str_starts_with($key, 'gap:') ? 1 : 2);
		$keys = array_keys($suggestions);
		$order = array_flip($keys);
		usort($keys, fn ($a, $b) => [$rank($a), $order[$a]] <=> [$rank($b), $order[$b]]);

		return array_combine($keys, array_map(fn ($k) => $suggestions[$k], $keys));
	}
}
