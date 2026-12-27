<?php
/**
 * Subprozess-Probe fuer die OCR-Wege (Text, zeilentreu, Wortboxen).
 *
 * Der Aufrufer stellt ein Verzeichnis mit Stellvertretern (tesseract, pdftoppm,
 * mogrify) in PATH voran; die Konfiguration loest die Namen in diesem frischen
 * Prozess auf.
 *
 * Aufruf: php ocr_probe.php <pdf> <cache-ordner>
 * Ausgabe: eine JSON-Zeile mit text, rows, boxPages und cacheFiles.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Entities\WordBox;
use PDFToolkit\Helper\{OcrCache, PDFTextProvider};
use PDFToolkit\Readers\TesseractReader;

[, $pdf, $cache] = $_SERVER['argv'];
OcrCache::configure(directory: $cache);
$provider = new PDFTextProvider($pdf);

echo json_encode([
    'text' => (new TesseractReader)->extractText($pdf, ['language' => 'deu', 'qualityCheck' => false]),
    'rows' => $provider->ocrRowAlignedText('deu'),
    'boxPages' => array_values(array_unique(array_map(static fn (WordBox $box): int => $box->page, $provider->wordBoxes('deu')))),
    'cacheFiles' => count(glob($cache . '/*.txt') ?: []),
], JSON_THROW_ON_ERROR), "\n";
