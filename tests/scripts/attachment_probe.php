<?php
/**
 * Subprozess-Probe fuer die Entnahme von PDF-Anhaengen.
 *
 * Der Aufrufer stellt ein Verzeichnis mit einem pdfdetach-Stellvertreter in PATH
 * voran; die Konfiguration loest den Namen in diesem frischen Prozess auf.
 *
 * Aufruf: php attachment_probe.php <pdf> <zielordner>
 * Ausgabe: eine JSON-Zeile mit zugferd, invoice, failure, names und files.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Helper\PDFAttachmentHelper;
use PDFToolkit\Readers\ZugferdReader;

[, $pdf, $target] = $_SERVER['argv'];
$reader = new ZugferdReader;

echo json_encode([
    'zugferd' => $reader->isZugferdPdf($pdf),
    'invoice' => $reader->extractInvoice($pdf, $failure),
    'failure' => $failure?->value,
    'names' => $reader->listAttachments($pdf),
    'files' => PDFAttachmentHelper::extractAll($pdf, $target),
], JSON_THROW_ON_ERROR), "\n";
