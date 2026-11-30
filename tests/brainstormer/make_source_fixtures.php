<?php

/**
 * Generator syntetycznych plików testowych etapu 03 (bez danych klientów).
 * Użycie: php tests/brainstormer/make_source_fixtures.php <katalog_wyjściowy_poza_repo>
 *
 * canvas.pdf to syntetyczny odpowiednik ogromnej strony eksportu Figma (jak Vakpol):
 * jedna strona 20000×12000 pt ≈ 1,04 GP przy 150 DPI — nigdy nie rasteryzowana w całości.
 */

$out = rtrim($argv[1] ?? '', '/');

if ($out === '' || ! is_dir($out)) {
	fwrite(STDERR, "Podaj istniejący katalog wyjściowy.\n");
	exit(1);
}

/** Minimalny PDF 1.4 z Helvetica; $pages = [[w, h, content-stream], ...]. */
function pdf(array $pages): string
{
	$objects = [];
	$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
	$objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
	$kids = [];
	$next = 4;

	foreach ($pages as [$w, $h, $stream]) {
		$pageId = $next++;
		$contentId = $next++;
		$kids[] = "{$pageId} 0 R";
		$objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$w} {$h}] /Resources << /Font << /F1 3 0 R >> >> /Contents {$contentId} 0 R >>";
		$objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n{$stream}\nendstream";
	}

	$objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
	ksort($objects);

	$pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
	$offsets = [];

	foreach ($objects as $id => $body) {
		$offsets[$id] = strlen($pdf);
		$pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
	}

	$xref = strlen($pdf);
	$count = max(array_keys($objects)) + 1;
	$pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";

	for ($i = 1; $i < $count; $i++) {
		$pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
	}

	return $pdf . "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
}

function text(float $x, float $y, string $s, int $size = 14): string
{
	$s = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);

	return "BT /F1 {$size} Tf 1 0 0 1 {$x} {$y} Tm ({$s}) Tj ET";
}

$files = [];

// Poprawny PDF: 3 strony A4 z tekstem
$files['valid.pdf'] = pdf([
	[595, 842, text(72, 770, 'Fundament biznesowy - strona 1') . "\n" . text(72, 740, 'Cel: wzrost liczby zapytan B2B (dane syntetyczne).')],
	[595, 842, text(72, 770, 'Obecna sytuacja - strona 2') . "\n" . text(72, 740, 'Konkurencja: trzy firmy regionalne (dane syntetyczne).')],
	[595, 842, text(72, 770, 'Grupa docelowa - strona 3')],
]);

// "Skan": strony bez warstwy tekstowej (sama grafika wektorowa)
$files['scan.pdf'] = pdf([
	[595, 842, "0.2 0.2 0.2 rg 50 50 495 742 re f"],
	[595, 842, "0 0 1 RG 4 w 60 60 m 535 780 l S"],
]);

// Mieszany: strona z tekstem + strona bez tekstu
$files['mixed.pdf'] = pdf([
	[595, 842, text(72, 770, 'Strona z tekstem')],
	[595, 842, "0.5 g 50 50 200 200 re f"],
]);

// Ogromny canvas 20000×12000 pt z tekstem rozrzuconym po planszach
$canvas = [];
$sections = ['Fundament biznesowy', 'Obecna sytuacja', 'Analiza konkurencji', 'SWOT', 'Pozycjonowanie marki',
	'Propozycja wartosci', 'Grupa docelowa', 'Lejek marketingowy', 'Architektura informacji', 'Customer Journey'];

foreach ($sections as $i => $section) {
	$x = 500 + ($i % 5) * 3900;
	$y = 11000 - intdiv($i, 5) * 6000;
	$canvas[] = text($x, $y, 'Plansza ' . ($i + 1) . ': ' . $section, 120);
	$canvas[] = text($x, $y - 400, 'Tresc syntetyczna planszy ' . ($i + 1) . ' - punkt A', 60);
	$canvas[] = text($x, $y - 600, 'Tresc syntetyczna planszy ' . ($i + 1) . ' - punkt B', 60);
}

$files['canvas.pdf'] = pdf([[20000, 12000, implode("\n", $canvas)]]);

// 105 stron (limit 100)
$many = [];

for ($p = 1; $p <= 105; $p++) {
	$many[] = [595, 842, text(72, 770, 'Strona numer ' . $p)];
}

$files['pages105.pdf'] = pdf($many);

// Uszkodzony PDF (poprawna sygnatura, brak struktury)
$files['corrupt.pdf'] = "%PDF-1.4\n" . str_repeat("to nie jest poprawna struktura pdf\n", 20);

// Tekst UTF-8 z polskimi znakami
$files['notes.txt'] = "Notatka ze spotkania (dane syntetyczne)\n\nZażółć gęślą jaźń — klient chce skrócić ofertowanie.\n\n" . str_repeat("Kolejny akapit testowy z wieloma słowami. ", 120) . "\n";

// PNG 1×1 (poprawny)
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$files['pixel.png'] = $png;

// PNG z nagłówkiem 30000×30000 (sam nagłówek — test limitu bez dekodowania bitmapy)
$ihdr = pack('N', 30000) . pack('N', 30000) . "\x08\x02\x00\x00\x00";
$chunk = fn ($type, $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
$files['huge.png'] = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', $ihdr) . $chunk('IDAT', gzcompress("\x00\x00\x00\x00")) . $chunk('IEND', '');

// Podszywanie się: PNG z rozszerzeniem .pdf, PDF z rozszerzeniem .png
$files['spoof-png-as.pdf'] = $png;
$files['spoof-pdf-as.png'] = $files['valid.pdf'];

// HTML i SVG (niedozwolone), także pod niewinnymi rozszerzeniami
$html = "<!DOCTYPE html><html><body><script>alert(1)</script></body></html>\n";
$svg = "<?xml version=\"1.0\"?><svg xmlns=\"http://www.w3.org/2000/svg\" onload=\"alert(1)\"><rect width=\"10\" height=\"10\"/></svg>\n";
$files['page.html'] = $html;
$files['html-as.txt'] = $html;
$files['image.svg'] = $svg;
$files['svg-as.png'] = $svg;
$files['svg-as.md'] = $svg;

// Za duży plik: 26 MiB tekstu
$files['big.txt'] = str_repeat(str_repeat('a', 1023) . "\n", 26 * 1024);

foreach ($files as $name => $content) {
	file_put_contents($out . '/' . $name, $content);
}

echo 'Zapisano ' . count($files) . ' plików: ' . implode(', ', array_keys($files)) . "\n";
