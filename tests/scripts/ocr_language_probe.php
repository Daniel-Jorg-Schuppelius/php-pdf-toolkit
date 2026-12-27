<?php
/**
 * Subprozess-Probe fuer das Sprachdatenverzeichnis der Texterkennung.
 *
 * Der Aufrufer stellt eine tesseract-Attrappe in PATH voran, die ihr
 * TESSDATA_PREFIX als Text zurueckgibt; das System-tessdata nennt er ueber
 * TESSDATA_PREFIX.
 *
 * Aufruf: php ocr_language_probe.php <bild> <datenverzeichnis> <sprache>...
 * Ausgabe: eine JSON-Zeile Sprache => gelesener Text (null = abgelehnt).
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Helper\{OcrCache, TesseractDataHelper};
use PDFToolkit\Readers\TesseractReader;

OcrCache::configure(enabled: false);
TesseractDataHelper::configure($_SERVER['argv'][2], false);
$reader = new TesseractReader;
$texts = [];
foreach (array_slice($_SERVER['argv'], 3) as $language) {
    $text = $reader->extractTextFromImage($_SERVER['argv'][1], ['language' => $language, 'qualityCheck' => false]);
    $texts[$language] = $text === null ? null : trim($text);
}

echo json_encode($texts, JSON_THROW_ON_ERROR), "\n";
