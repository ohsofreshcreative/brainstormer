<?php

/**
 * Strona PHP testu kontraktu (figjam_contract.py): dla każdego pliku *.json w katalogu wypisuje, czy
 * Exchange::parseImport go przyjmuje (bez zakresu projektu/sesji — to sprawdza ImportService).
 * Uruchomienie: wp eval-file tests/brainstormer/figjam_contract.php <katalog>
 */

use App\Brainstormer\Figjam\Exchange;
use App\Brainstormer\Figjam\ImportRejected;

$out = [];

foreach (glob(rtrim($args[0] ?? '', '/') . '/*.json') as $file) {
	try {
		Exchange::parseImport((string) file_get_contents($file));
		$out[basename($file)] = ['valid' => true];
	} catch (ImportRejected $e) {
		$out[basename($file)] = ['valid' => false, 'reason' => $e->reason, 'details' => array_slice($e->details, 0, 2)];
	}
}

WP_CLI::line(wp_json_encode($out, JSON_UNESCAPED_UNICODE));
