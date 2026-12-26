<?php
/*
 * Created on   : Thu Mar 06 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFSplitHelper.php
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
 * Helper-Klasse für das Aufteilen von PDF-Dateien.
 *
 * Seiten werden zuerst mit `mutool merge` herausgelöst: Es baut eine neue PDF
 * nur aus den Objekten der gewählten Seiten. Danach pdftk (cat), zuletzt
 * poppler (pdfseparate + pdfunite) - poppler zieht bei Word-PDFs mit
 * seitenübergreifenden Verweisen das ganze Dokument mit (16 Seiten aus einer
 * 13,5-MB-Datei: 44,5 MB statt 434 KB mit mutool).
 *
 * `mutool merge` übernimmt nur den Seiteninhalt. Trägt die Datei Anmerkungen
 * (Formularfelder, Stempel, Kommentare, Verknüpfungen) oder ausgeblendete
 * Ebenen, löst deshalb {@see PDFPageHelper::extract()} die Seiten heraus;
 * mutool merge ist dann der letzte Weg, mit {@see PdfToolNote::AnnotationsLost}.
 */
final class PDFSplitHelper {
    use ErrorLog;

    /**
     * Extrahiert einen Seitenbereich aus einer PDF.
     *
     * @param string $inputPath Pfad zur Quell-PDF
     * @param string $outputPath Pfad zur Ziel-PDF
     * @param int $firstPage Erste Seite (1-basiert)
     * @param int $lastPage Letzte Seite (1-basiert)
     * @param list<PdfToolNote>|null $notes Hinweise zum Ergebnis
     * @param-out list<PdfToolNote> $notes
     * @return bool true bei Erfolg; false auch, wenn es eine der Seiten nicht gibt
     */
    public static function extractPages(
        string $inputPath,
        string $outputPath,
        int $firstPage,
        int $lastPage,
        ?array &$notes = null
    ): bool {
        $notes = [];
        if (!self::isUsable($inputPath)) {
            return false;
        }
        if ($firstPage > $lastPage || !self::hasPages($inputPath, $firstPage, $lastPage)) {
            self::logError('Seitenbereich gibt es nicht', ['path' => $inputPath, 'firstPage' => $firstPage, 'lastPage' => $lastPage]);
            return false;
        }

        return self::extract($inputPath, $outputPath, range($firstPage, $lastPage), ["{$firstPage}-{$lastPage}"], $notes);
    }

    /**
     * Teilt eine PDF in einzelne Seiten auf.
     *
     * @param string $inputPath Pfad zur Quell-PDF
     * @param string $outputDir Verzeichnis für die einzelnen Seiten
     * @param string $filenamePattern Dateiname-Pattern mit %d Platzhalter für Seitennummer
     * @param list<PdfToolNote>|null $notes Hinweise zu den Teilen, jeder einmal
     * @param-out list<PdfToolNote> $notes
     * @return string[] Pfade der erzeugten Dateien; leer bei Fehler, auch wenn nur ein Teil scheitert
     */
    public static function splitToPages(
        string $inputPath,
        string $outputDir,
        string $filenamePattern = 'page_%03d.pdf',
        ?array &$notes = null
    ): array {
        return self::splitByPageCount($inputPath, $outputDir, 1, $filenamePattern, $notes);
    }

    /**
     * Teilt eine PDF in Blöcke mit einer bestimmten Seitenzahl auf.
     *
     * @param string $inputPath Pfad zur Quell-PDF
     * @param string $outputDir Verzeichnis für die Teile
     * @param int $pagesPerFile Seiten pro Datei
     * @param string $filenamePattern Dateiname-Pattern mit %d Platzhalter für Teilnummer
     * @param list<PdfToolNote>|null $notes Hinweise zu den Teilen, jeder einmal
     * @param-out list<PdfToolNote> $notes
     * @return string[] Pfade der erzeugten Dateien; leer bei Fehler, auch wenn nur ein Teil scheitert
     */
    public static function splitByPageCount(
        string $inputPath,
        string $outputDir,
        int $pagesPerFile,
        string $filenamePattern = 'part_%03d.pdf',
        ?array &$notes = null
    ): array {
        $notes = [];
        $pageCount = self::getPageCount($inputPath);
        if ($pageCount === null || $pageCount === 0) {
            return [];
        }

        $pagesPerFile = max(1, $pagesPerFile);
        Folder::create($outputDir);
        $outputFiles = [];

        for ($startPage = 1; $startPage <= $pageCount; $startPage += $pagesPerFile) {
            $endPage = min($startPage + $pagesPerFile - 1, $pageCount);
            $outputPath = $outputDir . '/' . sprintf($filenamePattern, count($outputFiles) + 1);

            if (!self::extractPages($inputPath, $outputPath, $startPage, $endPage, $partNotes)) {
                self::logError('Aufteilen abgebrochen, ein Teil fehlt', ['startPage' => $startPage, 'endPage' => $endPage]);
                // Kein lückenhafter Satz: Er sähe aus wie das ganze Dokument
                foreach ($outputFiles as $file) {
                    File::delete($file);
                }
                $notes = [];

                return [];
            }
            $outputFiles[] = $outputPath;
            foreach ($partNotes as $note) {
                if (!in_array($note, $notes, true)) {
                    $notes[] = $note;
                }
            }
        }

        return $outputFiles;
    }

    /**
     * Ermittelt die Seitenanzahl einer PDF.
     */
    public static function getPageCount(string $inputPath): ?int {
        $metadata = PDFHelper::getMetadata($inputPath);
        if (empty($metadata['Pages'])) {
            self::logError('Konnte Seitenanzahl nicht ermitteln', ['path' => $inputPath]);
            return null;
        }

        return (int) $metadata['Pages'];
    }

    /**
     * Vereinzelt eine Seite mit pdfseparate nach <tempDir>/p-<seite>.pdf.
     */
    private static function separatePage(string $inputPath, string $tempDir, int $page): bool {
        $command = Config::getInstance()->buildCommand('pdfseparate', [
            '[FIRST]' => (string) $page,
            '[LAST]' => (string) $page,
            '[INPUT]' => $inputPath,
            // pdfseparate setzt %d im Muster durch die Seitennummer
            '[OUTPUT-PATTERN]' => $tempDir . '/p-%d.pdf',
        ]);
        $output = [];
        $returnCode = 0;
        if ($command === null || !Shell::executeShellCommand($command, $output, $returnCode, timeout: ToolTimeout::forSize($inputPath)) || $returnCode !== 0) {
            self::logError('PDF-Seite konnte nicht vereinzelt werden (pdfseparate)', [
                'page' => $page,
                'returnCode' => $returnCode,
                'output' => implode("\n", $output),
            ]);
            return false;
        }
        if (!File::exists($tempDir . '/p-' . $page . '.pdf')) {
            self::logError('pdfseparate hat keine Seitendatei erzeugt', ['page' => $page]);
            return false;
        }

        return true;
    }

    /**
     * Prüft ob pdftk verfügbar ist.
     */
    public static function isAvailable(): bool {
        $config = Config::getInstance();
        return $config->isExecutableAvailable('pdftk-cat');
    }

    /**
     * Extrahiert eine beliebige Seitenmenge in der angegebenen Reihenfolge,
     * etwa alle Querformatseiten einer Datei. Seiten dürfen sich wiederholen.
     *
     * @param string $inputPath Pfad zur Quell-PDF
     * @param string $outputPath Pfad zur Ziel-PDF
     * @param list<int> $pages 1-basierte Seitennummern in Zielreihenfolge
     * @param list<PdfToolNote>|null $notes Hinweise zum Ergebnis
     * @param-out list<PdfToolNote> $notes
     * @return bool true bei Erfolg; false auch, wenn es eine der Seiten nicht gibt
     */
    public static function extractPageSet(string $inputPath, string $outputPath, array $pages, ?array &$notes = null): bool {
        $notes = [];
        $pages = array_values(array_filter(array_map('intval', $pages), static fn (int $page): bool => $page >= 1));
        if ($pages === []) {
            self::logError('Keine Seiten zum Extrahieren angegeben', ['path' => $inputPath]);
            return false;
        }
        if (!self::isUsable($inputPath)) {
            return false;
        }
        if (!self::hasPages($inputPath, min($pages), max($pages))) {
            self::logError('Seite gibt es nicht', ['path' => $inputPath, 'pages' => $pages]);
            return false;
        }

        return self::extract($inputPath, $outputPath, $pages, array_map('strval', $pages), $notes);
    }

    private static function isUsable(string $inputPath): bool {
        if (!File::exists($inputPath)) {
            self::logError('PDF-Datei nicht gefunden', ['path' => $inputPath]);
            return false;
        }
        if (!PDFHelper::isValidPdf($inputPath)) {
            self::logError('Ungültige PDF-Datei', ['path' => $inputPath]);
            return false;
        }

        return true;
    }

    /**
     * mutool merge kappt Seitenbereiche stillschweigend auf das Dokument:
     * Seite 5 einer dreiseitigen Datei ergäbe Seite 3.
     */
    private static function hasPages(string $inputPath, int $lowest, int $highest): bool {
        $count = PDFPageExtrasHelper::inspect($inputPath)['pages'] ?? self::getPageCount($inputPath);

        return $lowest >= 1 && $count !== null && $highest <= $count;
    }

    /**
     * @param list<int> $pages
     * @param list<string> $ranges dieselben Seiten in der Schreibweise von mutool und pdftk ("2-5" oder "1", "3")
     * @param list<PdfToolNote> $notes
     */
    private static function extract(string $inputPath, string $outputPath, array $pages, array $ranges, array &$notes): bool {
        return StagedOutput::write($outputPath, static function (string $work) use ($inputPath, $pages, $ranges, &$notes): bool {
            return self::extractWithFirstTool($inputPath, $work, $pages, $ranges, $notes);
        });
    }

    /**
     * Ein Werkzeug nach dem anderen; ein gescheitertes hinterlässt nichts.
     *
     * @param list<int> $pages
     * @param list<string> $ranges
     * @param list<PdfToolNote> $notes
     */
    private static function extractWithFirstTool(string $inputPath, string $outputPath, array $pages, array $ranges, array &$notes): bool {
        $expected = count($pages);
        $extras = PDFPageExtrasHelper::inspect($inputPath);
        $hasExtras = $extras !== null && $extras['annotations'] + $extras['hiddenLayers'] > 0;
        if ($hasExtras && PDFPageHelper::extract($inputPath, $outputPath, $pages, $notes) === $expected) {
            return true;
        }
        $notes = [];
        if ($hasExtras && $extras['hiddenLayers'] > 0) {
            // Die übrigen Werkzeuge vergessen, was ausgeblendet ist: Es würde sichtbar
            self::logError('PDF-Seiten ließen sich nicht herauslösen, ausgeblendete Ebenen würden sichtbar', ['input' => $inputPath, 'pages' => $ranges]);

            return false;
        }
        if (!$hasExtras && self::extractWithMutool($inputPath, $outputPath, implode(',', $ranges), $expected)) {
            return true;
        }
        if (self::isAvailable() && self::extractWithPdftk($inputPath, $outputPath, $ranges)) {
            return true;
        }
        if (self::isPopplerAvailable() && self::extractPagesWithPoppler($inputPath, $outputPath, $pages)) {
            return true;
        }
        if ($hasExtras && self::extractWithMutool($inputPath, $outputPath, implode(',', $ranges), $expected)) {
            $notes = [PdfToolNote::AnnotationsLost];

            return true;
        }
        self::logError('PDF-Seiten ließen sich mit keinem Werkzeug herauslösen', ['input' => $inputPath, 'pages' => $ranges]);

        return false;
    }

    /**
     * MuPDF-Weg: `mutool merge -o OUT IN 1-3,5` übernimmt nur die Objekte der
     * gewählten Seiten in eine frische Datei. Scheitert mutool (fehlt, alte
     * Version, beschädigte oder verschlüsselte Datei) oder stimmt die
     * Seitenzahl des Ergebnisses nicht, übernehmen pdftk bzw. poppler.
     *
     * @param string $pages Seitenliste für mutool, z. B. "2-5" oder "1,3,3"
     * @param int $expectedPages Seitenzahl, die das Ergebnis haben muss
     */
    private static function extractWithMutool(string $inputPath, string $outputPath, string $pages, int $expectedPages): bool {
        if (!self::isMutoolMergeAvailable()) {
            return false;
        }

        $command = Config::getInstance()->buildCommand('mutool-merge', [
            '[INPUT]' => $inputPath,
            '[OUTPUT]' => $outputPath,
            '[PAGES]' => $pages,
        ]);
        if ($command === null) {
            return false;
        }

        $output = [];
        $returnCode = 0;
        $ok = Shell::executeShellCommand($command, $output, $returnCode, timeout: ToolTimeout::forSize($inputPath))
            && $returnCode === 0
            && File::exists($outputPath)
            && self::getPageCount($outputPath) === $expectedPages;
        if (!$ok) {
            self::logWarning('mutool merge fehlgeschlagen, Rückfall auf pdftk/poppler', [
                'returnCode' => $returnCode,
                'output' => implode("\n", $output),
                'pages' => $pages,
            ]);
            if (File::exists($outputPath)) {
                File::delete($outputPath);
            }
        }

        return $ok;
    }

    /**
     * pdftk kennt Bereiche und beliebige Seitenlisten: `cat 1 3-5`.
     *
     * @param list<string> $ranges
     */
    private static function extractWithPdftk(string $inputPath, string $outputPath, array $ranges): bool {
        $command = Config::getInstance()->buildCommand('pdftk-cat', [
            '[INPUT]' => $inputPath,
            '[PAGE-RANGE]' => $ranges,
            '[OUTPUT]' => $outputPath,
        ]);
        if ($command === null) {
            self::logError('Konnte pdftk-cat Befehl nicht erstellen');
            return false;
        }

        $output = [];
        $returnCode = 0;
        if (Shell::executeShellCommand($command, $output, $returnCode, timeout: ToolTimeout::forSize($inputPath)) && $returnCode === 0 && File::exists($outputPath)) {
            return true;
        }
        self::logError('PDF-Seitenauswahl (pdftk) fehlgeschlagen', [
            'returnCode' => $returnCode,
            'output' => implode("\n", $output),
            'pages' => $ranges,
        ]);
        if (File::exists($outputPath)) {
            File::delete($outputPath);
        }

        return false;
    }

    /**
     * poppler-Weg: jede gewünschte Seite mit pdfseparate vereinzeln, dann in
     * Zielreihenfolge mit pdfunite zusammenfügen (eine Seite: nur kopieren).
     *
     * @param list<int> $pages
     */
    private static function extractPagesWithPoppler(string $inputPath, string $outputPath, array $pages): bool {
        $tempDir = TempPath::directory('pdf-split-poppler');

        try {
            $singles = [];
            foreach ($pages as $page) {
                $single = $tempDir . '/p-' . $page . '.pdf';
                // Eine Seite, die mehrfach gewünscht ist, wird nur einmal vereinzelt
                if (!File::exists($single) && !self::separatePage($inputPath, $tempDir, $page)) {
                    return false;
                }
                $singles[] = $single;
            }

            if (count($singles) === 1) {
                return File::copyStream($singles[0], $outputPath);
            }

            $command = Config::getInstance()->buildCommand('pdfunite', ['[INPUT-FILES]' => $singles, '[OUTPUT]' => $outputPath]);
            $output = [];
            $returnCode = 0;
            if ($command === null || !Shell::executeShellCommand($command, $output, $returnCode, timeout: ToolTimeout::forSize(...$singles)) || $returnCode !== 0) {
                self::logError('PDF-Seiten konnten nicht zusammengefügt werden (pdfunite)', [
                    'returnCode' => $returnCode,
                    'output' => implode("\n", $output),
                ]);
                return false;
            }

            return File::exists($outputPath);
        } finally {
            Folder::delete($tempDir, recursive: true);
        }
    }

    /**
     * Prüft ob poppler (pdfseparate + pdfunite) als Ersatz für pdftk verfügbar ist.
     */
    public static function isPopplerAvailable(): bool {
        $config = Config::getInstance();
        return $config->isExecutableAvailable('pdfseparate') && $config->isExecutableAvailable('pdfunite');
    }

    /**
     * Prüft ob mutool (MuPDF) zum Herauslösen von Seiten verfügbar ist.
     */
    public static function isMutoolMergeAvailable(): bool {
        return Config::getInstance()->isExecutableAvailable('mutool-merge');
    }

    /**
     * Prüft ob Seiten extrahiert werden können, egal mit welchem Werkzeug.
     */
    public static function isPageExtractionAvailable(): bool {
        return self::isMutoolMergeAvailable() || self::isAvailable() || self::isPopplerAvailable();
    }
}
