<?php
/*
 * Created on   : Thu Mar 06 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFMergeHelper.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\Shell;
use ERRORToolkit\Traits\ErrorLog;
use PDFToolkit\Config\Config;
use PDFToolkit\Enums\PdfToolNote;

/**
 * Helper-Klasse für das Zusammenführen von PDF-Dateien.
 *
 * qpdf vor pdfunite (poppler) vor pdftk: pdfunite meldet Erfolg, auch wenn
 * Anmerkungen fehlen - über 105 Paare aus Muster-PDFs mit Anmerkungen bei 18,
 * weitere 6 lehnte es ab; qpdf verlor nichts, pdftk einmal, braucht aber zwei
 * Sekunden je Aufruf. Seiten, Anmerkungen und ausgeblendete Ebenen des
 * Ergebnisses werden nachgezählt, bei einem Verlust übernimmt das nächste
 * Werkzeug (Nachscan 25.12.2026 N6-12).
 *
 * Eigenschaften des Dokuments (Ebenen, Anhänge) kommen aus der ersten Datei.
 * Was in einer späteren ausgeblendet ist, würde sichtbar und fällt deshalb
 * vorher weg (N6-11).
 */
final class PDFMergeHelper {
    use ErrorLog;

    /** Einträge aus config/executables.json in der Reihenfolge, in der sie versucht werden */
    private const TOOLS = ['qpdf-merge', 'pdfunite', 'pdftk-cat'];

    /**
     * Führt mehrere PDF-Dateien zu einer zusammen.
     *
     * @param string[] $inputPaths Pfade zu den Quell-PDFs (mindestens 2)
     * @param string $outputPath Pfad zur Ziel-PDF
     * @param list<PdfToolNote>|null $notes Hinweise zum Ergebnis
     * @param-out list<PdfToolNote> $notes
     * @return bool true bei Erfolg; false auch, wenn das Ergebnis weniger Seiten hat als die Quellen
     */
    public static function merge(array $inputPaths, string $outputPath, ?array &$notes = null): bool {
        $notes = [];
        if (count($inputPaths) < 2) {
            self::logError('Mindestens 2 PDF-Dateien zum Zusammenführen erforderlich');
            return false;
        }

        // Alle Eingabedateien validieren
        foreach ($inputPaths as $path) {
            if (!File::exists($path)) {
                self::logError('PDF-Datei nicht gefunden', ['path' => $path]);
                return false;
            }

            if (!PDFHelper::isValidPdf($path)) {
                self::logError('Ungültige PDF-Datei', ['path' => $path]);
                return false;
            }
        }

        if (!self::isAvailable()) {
            self::logError('Weder qpdf noch pdfunite oder pdftk verfügbar');
            return false;
        }

        $inputs = array_values($inputPaths);
        $pages = array_map(PDFHelper::getPageCount(...), $inputs);
        $expectedPages = in_array(0, $pages, true) ? 1 : (int) array_sum($pages);
        $directory = TempPath::directory('pdf_merge');

        try {
            $expectedAnnotations = 0;
            $hiddenLayers = 0;
            foreach ($inputs as $index => $input) {
                $extras = PDFPageExtrasHelper::inspect($input);
                if ($index === 0) {
                    $hiddenLayers = $extras['hiddenLayers'] ?? 0;
                }
                if ($index > 0 && ($extras['hiddenLayers'] ?? 0) > 0) {
                    $inputs[$index] = "{$directory}/ebenen-{$index}.pdf";
                    if (PDFPageExtrasHelper::withoutHiddenLayers($input, $inputs[$index], $notes) !== true) {
                        self::logError('Ausgeblendete Ebenen ließen sich nicht entfernen, sie würden sichtbar', ['path' => $input]);
                        return false;
                    }
                    $extras = PDFPageExtrasHelper::inspect($inputs[$index]);
                }
                $expectedAnnotations += $extras['annotations'] ?? 0;
            }

            $tool = null;
            $incomplete = null;
            foreach (array_filter(self::TOOLS, self::isToolAvailable(...)) as $candidate) {
                $result = "{$directory}/{$candidate}.pdf";
                if (!self::unite($candidate, $inputs, $result)) {
                    continue;
                }
                if (PDFHelper::getPageCount($result) < $expectedPages) {
                    self::logError('Zusammengeführte PDF hat zu wenige Seiten', ['tool' => $candidate, 'expected' => $expectedPages]);
                    continue;
                }
                $found = $expectedAnnotations + $hiddenLayers === 0 ? null : PDFPageExtrasHelper::inspect($result);
                if ($found !== null && $found['hiddenLayers'] < $hiddenLayers) {
                    self::logWarning('Beim Zusammenführen ginge verloren, welche Ebenen ausgeblendet sind', ['tool' => $candidate]);
                    continue;
                }
                $annotations = $found['annotations'] ?? $expectedAnnotations;
                if ($annotations >= $expectedAnnotations) {
                    $tool = $candidate;
                    break;
                }
                self::logWarning('Beim Zusammenführen gingen Anmerkungen verloren', ['tool' => $candidate, 'expected' => $expectedAnnotations, 'found' => $annotations]);
                $incomplete ??= $candidate;
            }
            $tool ??= $incomplete;
            if ($tool === null || !StagedOutput::deliver("{$directory}/{$tool}.pdf", $outputPath)) {
                self::logError('PDFs ließen sich mit keinem Werkzeug zusammenführen', ['inputCount' => count($inputs), 'output' => $outputPath]);
                return false;
            }
            if ($tool === $incomplete) {
                $notes[] = PdfToolNote::AnnotationsLost;
            }
        } finally {
            Folder::delete($directory, true);
        }

        self::logInfo('PDFs erfolgreich zusammengeführt', [
            'inputCount' => count($inputPaths),
            'output' => $outputPath,
            'size' => File::size($outputPath),
            'tool' => $tool,
        ]);

        return true;
    }

    /**
     * @param list<string> $inputs
     */
    private static function unite(string $tool, array $inputs, string $outputPath): bool {
        $command = Config::getInstance()->buildCommand($tool, match ($tool) {
            // Je Datei ein Seitenbereich: ohne ihn rät qpdf, ob das nächste Argument einer ist
            'qpdf-merge' => ['[FIRST]' => Config::pathArgument($inputs[0]), '[FILES]' => array_merge(...array_map(static fn (string $path): array => [$path, '1-z'], array_slice($inputs, 1))), '[OUTPUT]' => $outputPath],
            'pdftk-cat' => ['[INPUT]' => $inputs, '[PAGE-RANGE]' => '', '[OUTPUT]' => $outputPath],
            default => ['[INPUT-FILES]' => $inputs, '[OUTPUT]' => $outputPath],
        });
        if ($command === null) {
            return false;
        }

        $output = [];
        $returnCode = 0;
        // qpdf endet mit 3, wenn es unterwegs etwas reparieren musste
        $accepted = $tool === 'qpdf-merge' ? [0, 3] : [0];
        if (!Shell::executeShellCommand($command, $output, $returnCode, expectedResultCode: null, timeout: ToolTimeout::forSize(...$inputs)) || !in_array($returnCode, $accepted, true) || !File::exists($outputPath)) {
            self::logError('PDF-Zusammenführung fehlgeschlagen', [
                'tool' => $tool,
                'returnCode' => $returnCode,
                'output' => implode("\n", $output),
            ]);

            return false;
        }

        return true;
    }

    private static function isToolAvailable(string $tool): bool {
        return Config::getInstance()->isExecutableAvailable($tool);
    }

    /**
     * Prüft ob ein Werkzeug zum Zusammenführen verfügbar ist.
     */
    public static function isAvailable(): bool {
        return array_filter(self::TOOLS, self::isToolAvailable(...)) !== [];
    }
}
