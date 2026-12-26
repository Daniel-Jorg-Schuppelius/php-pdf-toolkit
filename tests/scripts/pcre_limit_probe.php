<?php
/**
 * Subprozess-Probe: eine Stelle des Toolkits unter erschoepfter PCRE-Grenze.
 *
 * Der Aufrufer startet PHP mit pcre.jit=0, pcre.backtrack_limit=1 und
 * pcre.recursion_limit=1; dann scheitert jedes Muster mit Wiederholung oder
 * Alternative (preg_* liefert false bzw. null). Im PHPUnit-Prozess selbst
 * ginge das nicht verlaesslich: bereits uebersetzte Muster laufen per JIT
 * an der Grenze vorbei.
 *
 * Aufruf: php -d ... pcre_limit_probe.php <fall>
 * Ausgabe: eine JSON-Zeile mit result oder class/message der Ausnahme.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Entities\PDFDocument;
use PDFToolkit\Helper\{PDFXrefHelper, TextQualityAnalyzer};

// Eine Endlosschleife soll als Abbruch enden, nicht den Testlauf aufhalten.
set_time_limit(10);

$case = $argv[1] ?? '';
$output = ['result' => null, 'class' => null, 'message' => null];

try {
    $output['result'] = match ($case) {
        'line-count' => (new PDFDocument("a\r\nb\rc\nd", null, false, '/pfad/beleg.pdf'))->getLineCount(),
        'word-match' => (new ReflectionMethod(TextQualityAnalyzer::class, 'calculateWordMatchScore'))->invoke(null, 'Kontostand am Monatsende', 'deu'),
        'word-length' => (new ReflectionMethod(TextQualityAnalyzer::class, 'calculateWordLengthScore'))->invoke(null, 'Kontostand am Monatsende'),
        'missing-chars' => (new ReflectionMethod(TextQualityAnalyzer::class, 'calculateMissingCharsScore'))->invoke(null, 'Kontostand am Monatsende'),
        'xref-name' => (new ReflectionMethod(PDFXrefHelper::class, 'skipObject'))->invoke(null, "1 0 obj\n<< /Type /Catalog >>\nendobj\n", 7, 36, 1),
        default => throw new InvalidArgumentException("Unbekannter Fall: {$case}"),
    };
} catch (Throwable $e) {
    $output['class'] = $e::class;
    $output['message'] = $e->getMessage();
}

echo json_encode($output, JSON_THROW_ON_ERROR), "\n";
