<?php

namespace App\Brainstormer\Support;

use App\Brainstormer\Auth\Roles;

/**
 * Nawigacja aplikacji. Moduł niegotowy ma status `planned` i etap realizacji —
 * jego widok wyjaśnia brak funkcji zamiast udawać działanie.
 */
class Navigation
{
	/**
	 * Moduły aplikacji. `nav` = pozycja w sidebarze (kolejność jak w dashboard.png), `icon` = x-bstorm.icon,
	 * `project` = ścieżka w kontekście otwartego projektu (sidebar prowadzi wtedy prosto do tej części projektu).
	 *
	 * @return array<string, array{label: string, route: string, cap: string, status: string, stage: ?string, demo: ?string, description: string, nav: bool, icon: string, project: ?string}>
	 */
	public static function modules(): array
	{
		return [
			'projekty' => ['label' => 'Projekty', 'route' => 'projekty', 'cap' => Roles::ACCESS, 'status' => 'available', 'stage' => '03', 'demo' => null, 'nav' => false, 'icon' => 'folder', 'project' => null,
				'description' => 'Lista projektów klientów.'],
			// Bez wybranego projektu link prowadzi do listy projektów (materiały są zawsze w kontekście projektu).
			'materialy' => ['label' => 'Materiały', 'route' => 'projekty', 'cap' => Roles::ACCESS, 'status' => 'available', 'stage' => '04', 'demo' => null, 'nav' => true, 'icon' => 'folder', 'project' => 'materialy',
				'description' => 'Brief, notatki i pliki klienta — wszystko, z czego korzysta AI.'],
			'koncepcja' => ['label' => 'Warsztat koncepcyjny', 'route' => 'projekty', 'cap' => Roles::ACCESS, 'status' => 'available', 'stage' => null, 'demo' => null, 'nav' => true, 'icon' => 'sparkles', 'project' => 'koncepcja',
				'description' => 'Warsztat przed umową: zakres projektu, pytania do wyceny i przykłady realizacji.'],
			'discovery' => ['label' => 'Discovery', 'route' => 'discovery', 'cap' => Roles::ACCESS, 'status' => 'available', 'stage' => '06', 'demo' => null, 'nav' => true, 'icon' => 'discovery', 'project' => 'discovery',
				'description' => 'Warsztat Discovery: pytania wygenerowane przez AI, odpowiedzi w aplikacji lub w FigJam.'],
			'ux' => ['label' => 'UX Strategy', 'route' => 'ux', 'cap' => Roles::ACCESS, 'status' => 'available', 'stage' => '09', 'demo' => null, 'nav' => true, 'icon' => 'ux', 'project' => 'ux',
				'description' => 'Raport UX Strategy z wiedzy projektu.'],
			'marketing' => ['label' => 'Marketing Strategy', 'route' => 'marketing', 'cap' => Roles::ACCESS, 'status' => 'available', 'stage' => '10', 'demo' => null, 'nav' => true, 'icon' => 'target', 'project' => 'marketing',
				'description' => 'Raport Marketing Strategy z tej samej wiedzy co UX.'],
			'szablony' => ['label' => 'Szablony', 'route' => 'szablony', 'cap' => Roles::EDIT_PROJECT, 'status' => 'available', 'stage' => '12', 'demo' => null, 'nav' => true, 'icon' => 'template', 'project' => 'szablony',
				'description' => 'Szablony raportów i tła plansz.'],
			'wiedza' => ['label' => 'Baza wiedzy', 'route' => 'wiedza', 'cap' => Roles::ACCESS, 'status' => 'available', 'stage' => '04', 'demo' => null, 'nav' => true, 'icon' => 'book', 'project' => 'wiedza',
				'description' => 'Wiedza projektu: wnioski, materiały klienta i notatki.'],
			'realizacje' => ['label' => 'Realizacje', 'route' => 'realizacje', 'cap' => Roles::ACCESS, 'status' => 'available', 'stage' => null, 'demo' => null, 'nav' => true, 'icon' => 'book', 'project' => null,
				'description' => 'Biblioteka realizacji agencji do pokazywania na warsztatach koncepcyjnych.'],
			'ustawienia' => ['label' => 'Ustawienia', 'route' => 'ustawienia', 'cap' => Roles::ACCESS, 'status' => 'available', 'stage' => null, 'demo' => null, 'nav' => true, 'icon' => 'settings', 'project' => null,
				'description' => 'Wygląd aplikacji (tryb jasny/ciemny, akcent) i stan integracji: AI, FigJam, eksport PDF.'],
			'postep' => ['label' => 'Postęp', 'route' => 'postep', 'cap' => Roles::ACCESS, 'status' => 'available', 'stage' => '01', 'demo' => null, 'nav' => false, 'icon' => 'check', 'project' => null,
				'description' => 'Stan realizacji etapów 00–13 z raportów.'],
			'wzorce' => ['label' => 'Widoki wzorcowe', 'route' => 'wzorce', 'cap' => Roles::ACCESS, 'status' => 'available', 'stage' => '02', 'demo' => null, 'nav' => false, 'icon' => 'template', 'project' => null,
				'description' => 'Biblioteka komponentów i układów na danych demonstracyjnych.'],
		];
	}

	/** Pozycje sidebara widoczne dla bieżącego użytkownika; w otwartym projekcie linki prowadzą do jego części. */
	public static function forCurrentUser(?string $active, ?string $projectBase = null): array
	{
		$items = [];

		foreach (self::modules() as $key => $module) {
			if (! $module['nav'] || ! current_user_can($module['cap'])) {
				continue;
			}

			$url = $projectBase && $module['project'] ? $projectBase . '/' . $module['project'] : Config::url($module['route']);
			$items[] = $module + ['key' => $key, 'url' => $url, 'active' => $key === $active];
		}

		return $items;
	}

	public static function roleLabel(\WP_User $user): string
	{
		if (user_can($user, 'administrator')) {
			return 'Administrator';
		}

		foreach (Roles::definitions() as $slug => $definition) {
			if (in_array($slug, $user->roles, true)) {
				return trim(str_replace('Brainstormer —', '', $definition['label']));
			}
		}

		return 'Brak roli';
	}
}
