<?php

namespace App\Brainstormer\Support;

/**
 * Dane demonstracyjne widoków wzorcowych — w całości syntetyczne (fikcyjna firma „Przykład sp. z o.o.”),
 * bez danych klientów i bez treści referencji Vakpol.
 */
class DemoData
{
	public const PROJECT = 'Przykład sp. z o.o. — strategia relaunchu serwisu i komunikacji na rynek B2B w regionie Europy Środkowo-Wschodniej (projekt demonstracyjny)';

	public static function discoveryQuestions(): array
	{
		return [
			['id' => 'Q1', 'category' => 'Fundament biznesowy', 'text' => 'Jaki wynik biznesowy ma przynieść projekt w ciągu 12 miesięcy?', 'answers' => 3, 'status' => 'done'],
			['id' => 'Q2', 'category' => 'Grupa docelowa', 'text' => 'Kto podejmuje decyzję o zakupie, a kto z produktu korzysta?', 'answers' => 2, 'status' => 'running'],
			['id' => 'Q3', 'category' => 'Konkurencja', 'text' => 'Z kim klienci porównują ofertę i dlaczego wybierają inną firmę?', 'answers' => 0, 'status' => 'pending'],
			['id' => 'Q4', 'category' => 'Propozycja wartości', 'text' => 'Jakie trzy korzyści klienci wymieniają najczęściej?', 'answers' => 1, 'status' => 'stale'],
		];
	}

	public static function uxSections(): array
	{
		return ['Podsumowanie', 'Cele, metoda i źródła', 'Odbiorcy i persony', 'Insighty i SWOT', 'Customer Journey', 'Architektura informacji', 'User flows', 'Rekomendacje i priorytety', 'Pomiar i kolejne kroki'];
	}

	public static function marketingSections(): array
	{
		return ['Podsumowanie', 'Cele i baseline', 'Rynek i SWOT', 'Segmentacja', 'Pozycjonowanie i wartość', 'Komunikacja', 'Kanały i content', 'Lejek i kampanie', 'Budżet i harmonogram', 'KPI i pomiar'];
	}

	public static function slides(): array
	{
		return [
			['n' => 1, 'type' => 'cover', 'title' => 'UX Strategy — projekt demonstracyjny'],
			['n' => 2, 'type' => 'section', 'title' => 'Odbiorcy i persony'],
			['n' => 3, 'type' => 'content', 'title' => 'Persona: kierowniczka zakupów'],
			['n' => 4, 'type' => 'content', 'title' => 'Customer Journey — etap porównania ofert'],
			['n' => 5, 'type' => 'content', 'title' => 'Architektura informacji'],
		];
	}
}
