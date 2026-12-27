<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ocr_skip_probe.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Helper\{OcrCache, PDFOcrHelper};
use PDFToolkit\Readers\OcrMyPDFReader;
use PDFToolkit\Registries\PDFReaderRegistry;

// Aufruf: ocr_skip_probe.php <helper|reader|registry> <pdf> <ausgabe> [seiten]
[, $mode, $pdf, $output] = $_SERVER['argv'];
$pages = isset($_SERVER['argv'][4]) ? array_map('intval', explode(',', $_SERVER['argv'][4])) : null;
$options = ['language' => 'eng', 'qualityCheck' => false];
OcrCache::configure(enabled: false);

echo json_encode(match ($mode) {
    'helper' => (static function () use ($pdf, $output, $pages): array {
        $ok = PDFOcrHelper::makeSearchable($pdf, $output, $pages !== null, 'eng', null, null, $messages, $pages, $skipped);

        return ['ok' => $ok, 'skipped' => $skipped, 'messages' => $messages, 'rest' => glob(sys_get_temp_dir() . '/ocrmypdf_text_*') ?: []];
    })(),
    'reader' => (new OcrMyPDFReader)->extractText($pdf, $options),
    'registry' => (static function () use ($pdf, $options): array {
        $document = PDFReaderRegistry::getInstance()->extractText($pdf, $options);

        return ['text' => $document->text, 'ocrFailed' => $document->ocrFailed(), 'metadata' => $document->metadata];
    })(),
    default => throw new InvalidArgumentException("Unbekannter Modus: {$mode}"),
}, JSON_THROW_ON_ERROR), "\n";
