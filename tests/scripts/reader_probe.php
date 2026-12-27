<?php
/**
 * Subprozess-Probe fuer die PDFReaderRegistry.
 *
 * Der Aufrufer stellt ein Verzeichnis mit Stellvertretern (tesseract, ocrmypdf)
 * in PATH voran; die Konfiguration loest die Namen in diesem frischen Prozess auf.
 *
 * Aufruf: php reader_probe.php <extractText|extractWithSelectiveOcr> <pdf>
 * Ausgabe: eine JSON-Zeile mit text, isScanned, ocrFailed und unreadPages.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Helper\OcrCache;
use PDFToolkit\Registries\PDFReaderRegistry;

[, $method, $pdf] = $_SERVER['argv'];
OcrCache::configure(enabled: false);
$registry = PDFReaderRegistry::getInstance();
$document = $method === 'extractText'
    ? $registry->extractText($pdf, ['language' => 'eng', 'qualityCheck' => false, 'dpi' => 150])
    : $registry->extractWithSelectiveOcr($pdf, ['language' => 'eng', 'qualityCheck' => false, 'dpi' => 150]);

echo json_encode([
    'text' => $document->text,
    'isScanned' => $document->isScanned,
    'ocrFailed' => $document->ocrFailed(),
    'unreadPages' => $document->unreadPages(),
], JSON_THROW_ON_ERROR), "\n";
