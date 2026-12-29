<?php
/*
 * Created on   : Mon Oct 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TesseractPageOcr.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\Shell;
use ERRORToolkit\Traits\ErrorLog;
use PDFToolkit\Config\Config;
use PDFToolkit\Readers\TesseractReader;
use Throwable;

/**
 * OCR je Seite mit Wortkoordinaten (seit 0.27.0): rendert die Seiten eines
 * PDF (pdftoppm), entzerrt sie wie der Textpfad und lässt Tesseract je Seite
 * eine TSV-Ausgabe schreiben. Gemeinsame Pipeline für die zeilentreue
 * Rekonstruktion ({@see PDFBboxLayoutHelper::ocrRowAlignedText()}) und die
 * Wortboxen ({@see PDFWordBoxHelper::fromOcr()}). Unter der Pixel- und der
 * Seitengrenze von {@see RasterLimit}.
 */
final class TesseractPageOcr {
    use ErrorLog;

    /**
     * Alle Seiten oder keine: Scheitert das Rastern oder die Texterkennung auch
     * nur einer Seite, bleibt `pages` leer und `error` nennt den Grund. Eine
     * leere Seite ist kein Fehler, sie steht mit einer TSV ohne Wörter darin.
     *
     * @return array{pages: array<int, string>, error: ?string} Seitennummer (1-basiert) -> TSV
     */
    public static function tsvPerPage(string $pdfPath, string $language, int $dpi, int $psm): array {
        if (!TesseractDataHelper::isReadableLanguage($language)) {
            return ['pages' => [], 'error' => "OCR-Sprache weder unterstützt noch installiert ({$language}) für: {$pdfPath}"];
        }
        // Sprachcode -> Modell (tesseract_models), idempotent fuer Aufrufer, die schon aufgeloest haben
        $language = TesseractDataHelper::resolveModels($language);
        $settings = TesseractReader::ocrSettings();
        $config = Config::getInstance();
        if ($config->getShellExecutable('tesseract') === null || $config->getShellExecutable('pdftoppm') === null) {
            return ['pages' => [], 'error' => "tesseract/pdftoppm nicht verfügbar für: {$pdfPath}"];
        }
        // Privates Arbeitsverzeichnis: Seitenbilder und OCR-Ausgaben sind Dokumentinhalt
        try {
            $tempDir = TempPath::directory('pdfocrtsv');
        } catch (Throwable $e) {
            return ['pages' => [], 'error' => 'Temp-Verzeichnis nicht erstellbar für OCR: ' . $e->getMessage()];
        }
        try {
            $pages = self::rasterize($pdfPath, $tempDir, $dpi, $reason);
            if ($pages === null) {
                return ['pages' => [], 'error' => "{$reason}: {$pdfPath}"];
            }
            // Gleiche Vorverarbeitung und Erkennungsparameter wie der Textpfad (TesseractReader).
            if ($settings['preprocess'] && !TesseractReader::deskewPageImages($config, $pages, $settings['denoise'])) {
                return ['pages' => [], 'error' => "Deskew abgebrochen für: {$pdfPath}"];
            }
            $recognitionArgs = TesseractReader::recognitionArgs($settings['noDict'], $settings['whitelist']);
            $tessData = TesseractDataHelper::dataPathFor($language);
            // Ein Tesseract-Prozess je Seite, mehrere gleichzeitig: die Seiten sind
            // voneinander unabhängig, jeder Prozess läuft einthreadig.
            $commands = [];
            foreach ($pages as $png) {
                // TSV per Parameter erzwingen (nicht per "tsv"-Configfile: das liegt im
                // System-tessdata und fehlt, sobald TESSDATA_PREFIX aufs Toolkit zeigt).
                $tessCmd = $config->buildCommand('tesseract', [
                    '[INPUT]' => $png,
                    '[OUTPUT]' => $png . '_ocr',
                    '[LANG]' => $language,
                    '[PSM]' => (string) $psm,
                ], [...$recognitionArgs, '-c', 'tessedit_create_tsv=1']);
                if ($tessCmd === null) {
                    return ['pages' => [], 'error' => "Kein tesseract-Kommando erzeugbar für: {$pdfPath}"];
                }
                if ($tessData !== null) {
                    $tessCmd = 'TESSDATA_PREFIX=' . escapeshellarg($tessData) . ' ' . $tessCmd;
                }
                $commands[$png] = TesseractReader::OMP_SINGLE_THREAD . ' ' . $tessCmd . ' 2>/dev/null';
            }
            $exitCodes = ParallelShell::run($commands, null, ToolTimeout::PAGE);
            // Einlesen in Seitenreihenfolge – die Prozesse enden in beliebiger Folge.
            $result = [];
            foreach ($pages as $page => $png) {
                $rc = $exitCodes[$png] ?? -1;
                $tsvFile = $png . '_ocr.tsv';
                if ($rc !== 0 || !File::exists($tsvFile)) {
                    // Eine gescheiterte Seite fehlte sonst still
                    return ['pages' => [], 'error' => "Tesseract auf Seite {$page} " . self::exitReason($rc) . " für: {$pdfPath}"];
                }
                $result[$page] = File::read($tsvFile);
            }

            return ['pages' => $result, 'error' => null];
        } finally {
            Folder::delete($tempDir, true);
        }
    }

    /**
     * Rastert alle Seiten für die Texterkennung als PNG, mehrere gleichzeitig
     * ({@see PageRasterizer}) und unter der Pixelgrenze: Eine übergroße MediaBox senkt
     * die Auflösung, statt Gigabytes je Seite zu belegen. Gerastert wird die MediaBox -
     * in ihren Koordinaten liegen auch die Wortboxen aus pdftotext.
     *
     * @internal
     * @param string|null $error Referenz: Grund, wenn nicht alle Seiten entstanden, sonst null
     * @param-out string|null $error
     * @return non-empty-array<int, string>|null Bilder nach Seitennummer; kein Teilergebnis
     */
    public static function rasterize(string $pdfPath, string $directory, int $dpi, ?string &$error = null): ?array {
        $rasterDpi = RasterLimit::dpiFor($pdfPath, $dpi, error: $error);
        if ($rasterDpi === null) {
            return null;
        }

        $exitCode = PageRasterizer::run(
            $pdfPath,
            $rasterDpi,
            1,
            max(1, PDFHelper::getPageCount($pdfPath)),
            static fn (int $first, int $last): ?string => Config::getInstance()->buildCommand('pdftoppm', [
                '[DPI]' => RasterLimit::format($rasterDpi),
                '[PDF-FILE]' => $pdfPath,
                '[OUTPUT-PREFIX]' => $directory . '/page',
            ], ['-f', (string) $first, '-l', (string) $last]),
            $messages
        );
        if ($exitCode !== 0) {
            $error = $exitCode === null
                ? 'pdftoppm nicht verfügbar'
                : 'pdftoppm ' . self::exitReason($exitCode) . ($messages === '' ? '' : " [{$messages}]");

            return null;
        }

        $pages = self::renderedPages($pdfPath, $directory);
        $error = $pages === null ? 'Nicht alle Seiten gerendert' : null;

        return $pages;
    }

    /**
     * Seitenbilder eines pdftoppm-Laufs über das ganze Dokument ("page-07.png")
     * unter ihrer Seitennummer; null, wenn weniger entstanden, als die PDF Seiten hat.
     *
     * @return non-empty-array<int, string>|null
     */
    private static function renderedPages(string $pdfPath, string $directory): ?array {
        $pages = [];
        foreach (Folder::findByPattern($directory, 'page-*.png') as $png) {
            if (preg_match('/-(\d+)\.png$/', $png, $m) === 1) {
                $pages[(int) $m[1]] = $png;
            }
        }
        ksort($pages);

        return $pages !== [] && count($pages) >= PDFHelper::getPageCount($pdfPath) ? $pages : null;
    }

    /** @internal Exit-Code eines Werkzeuglaufs für die Meldung */
    public static function exitReason(int $exitCode): string {
        return match ($exitCode) {
            Shell::EXIT_TIMEOUT => 'abgebrochen (Zeitgrenze)',
            0 => 'ohne Ausgabe',
            default => "gescheitert (Exit {$exitCode})",
        };
    }
}
