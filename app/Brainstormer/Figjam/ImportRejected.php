<?php

namespace App\Brainstormer\Figjam;

use App\Brainstormer\Support\ValidationException;

/** Plik importu odrzucony w całości (rozmiar, JSON, schemat, wersja schematu, zakres projektu/sesji, pytania spoza sesji). */
class ImportRejected extends ValidationException
{
	/** @param string[] $details */
	public function __construct(public readonly string $reason, public readonly array $details, int $status = 422)
	{
		$labels = [
			'size' => 'Nieprawidłowy rozmiar pliku.',
			'json' => 'Plik nie jest poprawnym JSON.',
			'schema' => 'Plik nie spełnia schematu wymiany v1.',
			'schema_version' => 'Nieobsługiwana wersja schematu wymiany.',
			'direction' => 'To nie jest plik zebrany pluginem z FigJam.',
			'scope' => 'Plik dotyczy innego projektu lub innej sesji.',
			'unknown_question' => 'Plik zawiera pytania spoza tej sesji.',
			'duplicate' => 'Plik zawiera powtórzone pytania lub node.',
			'batch_mismatch' => 'Ten batch_id został już użyty z inną treścią.',
		];

		parent::__construct('import_' . $reason, $labels[$reason] ?? 'Import odrzucony.', 'file', $status);
	}
}
