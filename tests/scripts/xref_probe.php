<?php
/**
 * Subprozess-Probe: PDFXrefHelper::rebuild() mit Zeitgrenze und gemessenem Speicher.
 *
 * Im PHPUnit-Prozess hielte eine Endlosschleife den Testlauf auf, und ein
 * Speicherüberlauf bräche ihn ab.
 *
 * Aufruf: php -d memory_limit=64M xref_probe.php <pdf>
 * Ausgabe: eine JSON-Zeile mit class/message der Ausnahme, Sekunden und Spitzenspeicher.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Helper\PDFXrefHelper;

set_time_limit(10);

$pdf = (string) file_get_contents($argv[1] ?? '');
$output = ['class' => null, 'message' => null];
$start = microtime(true);

try {
    PDFXrefHelper::rebuild($pdf);
} catch (Throwable $e) {
    $output = ['class' => $e::class, 'message' => $e->getMessage()];
}

echo json_encode($output + ['seconds' => microtime(true) - $start, 'peak' => memory_get_peak_usage()], JSON_THROW_ON_ERROR), "\n";
