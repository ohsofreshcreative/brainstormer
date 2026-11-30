<?php

namespace App\Brainstormer\Ai;

use App\Brainstormer\Support\Tables;

/**
 * Budżet live (doba UTC): globalny i per projekt, liczony z `ai_calls` (mikro-USD).
 * Przed wywołaniem rezerwujemy koszt najgorszego przypadku (szacowane wejście + maks. wyjście);
 * przekroczenie → `budget_exhausted` bez wywołania dostawcy. Limit 0 = bez limitu. Fixture kosztuje 0.
 */
class Budget
{
	/** Koszt w mikro-USD: tokeny × cena USD/Mtok = mikro-USD. */
	public static function cost(array $config, int $inputTokens, int $outputTokens): int
	{
		return (int) ceil($inputTokens * $config['price_in'] + $outputTokens * $config['price_out']);
	}

	public static function spentToday(?int $projectId = null): int
	{
		global $wpdb;

		$sql = 'SELECT COALESCE(SUM(cost_micros), 0) FROM ' . Tables::name('ai_calls') . " WHERE mode = 'live' AND created_at >= %s";
		$args = [gmdate('Y-m-d 00:00:00')];

		if ($projectId !== null) {
			$sql .= ' AND project_id = %d';
			$args[] = $projectId;
		}

		return (int) $wpdb->get_var($wpdb->prepare($sql, ...$args));
	}

	/** @throws ProviderError budget_exhausted */
	public static function reserve(array $config, int $projectId, int $estimatedInputTokens): int
	{
		$estimate = self::cost($config, $estimatedInputTokens, (int) $config['max_output_tokens']);
		$global = (int) round($config['daily_budget'] * 1_000_000);
		$project = (int) round($config['project_daily_budget'] * 1_000_000);

		// Limit 0 = bez limitu.
		if (($global > 0 && self::spentToday() + $estimate > $global) || ($project > 0 && self::spentToday($projectId) + $estimate > $project)) {
			throw new ProviderError('budget_exhausted', 'Wyczerpany dzienny budżet AI — generowanie wstrzymane do kolejnej doby lub zmiany limitu przez właściciela.', false);
		}

		return $estimate;
	}

	public static function summary(array $config, ?int $projectId): array
	{
		return [
			'spent_usd' => self::spentToday() / 1_000_000,
			'project_spent_usd' => $projectId ? self::spentToday($projectId) / 1_000_000 : null,
			'daily_usd' => $config['daily_budget'],
			'project_daily_usd' => $config['project_daily_budget'],
		];
	}
}
