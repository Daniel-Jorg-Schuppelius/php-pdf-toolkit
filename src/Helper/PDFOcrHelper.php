<?php
/*
 * Created on   : Wed Oct 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFOcrHelper.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\Shell;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use PDFToolkit\Config\Config;
use PDFToolkit\Readers\TesseractReader;

/**
 * Durchsuchbares PDF über OCRmyPDF: eine unsichtbare Textebene über den
 * Seitenbildern - der eine ocrmypdf-Weg des Pakets. Der Reader
 * ({@see \PDFToolkit\Readers\OcrMyPDFReader}) nimmt dazu die Textausgabe
 * (--sidecar), Anwendungen die PDF selbst (v1-Ziel "pdf_ocr").
 *
 * Die Schalter stehen in config/executables.json (`ocrmypdf`, `ocrmypdf-force`
 * und je eine Sidecar-Variante) und sind für alle Aufrufer dieselben:
 * --rotate-pages dreht quer oder kopfüber gescannte Seiten vor der Erkennung,
 * --deskew richtet schiefe Seiten gerade (auch im Ausgabebild), --clean
 * entrauscht nur das Bild für Tesseract (unpaper), die Ausgabe bleibt das
 * Original. Messung und Begründung: README, Abschnitt OCRmyPDF.
 *
 * Standard ist --skip-text (Seiten mit Text bleiben, wie sie sind); mit
 * $forceOcr wird eine vorhandene, unbrauchbare Textebene verworfen und neu
 * erkannt. Die Seitensegmentierung folgt v1: `ocrmypdf_psm` (11, dünner Text),
 * bei Nicht-A4-Seiten 12 ({@see PDFHelper::suggestScanPsm()}).
 *
 * Seit 0.32.1 startet ocrmypdf nur, wenn jede zu erkennende Seite mit
 * {@see RasterLimit::OCRMYPDF_DPI} unter der Pixelgrenze bleibt
 * ({@see RasterLimit::fits()}); die Auflösung lässt sich OCRmyPDF nicht vorgeben.
 */
final class PDFOcrHelper {
    use ErrorLog;

    public const DEFAULT_LANGUAGE = 'deu+eng';

    public const DEFAULT_PSM = 11;

    /** ocrmypdf: alle Seiten hatten schon Text (PriorOcrFoundError) */
    public const EXIT_PRIOR_OCR = 6;

    /**
     * ocrmypdf und Tesseract stehen bereit.
     */
    public static function isAvailable(bool $forceOcr = false): bool {
        return Config::getInstance()->isExecutableAvailable($forceOcr ? 'ocrmypdf-force' : 'ocrmypdf');
    }

    /**
     * Legt per ocrmypdf eine Textebene über die Seiten von $inputPath und
     * schreibt das Ergebnis nach $outputPath.
     *
     * @param bool $forceOcr Vorhandene Textebene verwerfen und neu erkennen (--force-ocr)
     * @param string $language Tesseract-Sprachen, z.B. "deu+eng"
     * @param int|null $psm Seitensegmentierung; null = nach Seitengröße (v1)
     * @param string|null $sidecarPath Zusätzlich den erkannten Text in diese Datei schreiben
     * @param list<string>|null $messages Referenz: Meldungen von ocrmypdf, wenn der Lauf scheiterte
     * @param-out list<string> $messages
     * @param list<int>|null $pages Nur diese Seiten (1-basiert) erkennen, alle anderen
     *                              bleiben unverändert (--pages); nur mit $forceOcr und
     *                              ohne Sidecar. Nötig für Seiten, deren Inhalt aus
     *                              Vektorpfaden besteht: ohne Rasterbild übergeht
     *                              --skip-text sie ("page has no images - skipping").
     * @return bool true, wenn $outputPath geschrieben wurde. Hatten alle Seiten
     *              schon Text, ist die Ausgabe eine Kopie der Eingabe.
     * @throws InvalidArgumentException wenn die Sprache nicht unterstützt wird
     */
    public static function makeSearchable(string $inputPath, string $outputPath, bool $forceOcr = false, string $language = self::DEFAULT_LANGUAGE, ?int $psm = null, ?string $sidecarPath = null, ?array &$messages = null, ?array $pages = null): bool {
        $messages = [];
        if (!TesseractDataHelper::isSupportedLanguage($language)) {
            self::logErrorAndThrow(InvalidArgumentException::class, 'OCR-Sprache wird nicht unterstützt: ' . $language);
        }
        if ($pages !== null && (!$forceOcr || $sidecarPath !== null || $pages === [])) {
            self::logErrorAndThrow(InvalidArgumentException::class, 'Eine Seitenliste geht nur mit erzwungener Texterkennung, ohne Sidecar und nicht leer');
        }
        // Sprachcode -> Modell (tesseract_models) fuer -l und die Sprachdatenpruefung
        $language = TesseractDataHelper::resolveModels($language);
        if (!File::exists($inputPath)) {
            $messages[] = 'Eingabe fehlt: ' . basename($inputPath);
            return false;
        }
        // OCRmyPDF wählt die Auflösung selbst (Seiten mit Text oder Vektorinhalt
        // mindestens 400 dpi) und rastert die MediaBox: zu große Seiten vorher abweisen
        if (!RasterLimit::fits($inputPath, RasterLimit::OCRMYPDF_DPI, $pages)) {
            $messages[] = 'Seite zu groß für die Texterkennung oder Seitenmaße nicht lesbar';
            return self::logWarningAndReturn(false, "ocrmypdf nicht gestartet, Pixelgrenze ({$inputPath})");
        }

        $psm ??= PDFHelper::suggestScanPsm($inputPath, self::configuredPsm());
        $configKey = ($forceOcr ? 'ocrmypdf-force' : 'ocrmypdf') . ($pages !== null ? '-pages' : '') . ($sidecarPath !== null ? '-sidecar' : '');
        $replacements = [
            '[PSM]' => (string) $psm,
            '[LANG]' => $language,
            '[INPUT]' => $inputPath,
            '[OUTPUT]' => $outputPath,
        ];
        if ($sidecarPath !== null) {
            $replacements['[SIDECAR]'] = $sidecarPath;
        }
        if ($pages !== null) {
            $replacements['[PAGES]'] = self::pageList($pages);
        }

        // Sprachdaten: liegen sie nicht im System-tessdata, zeigt TESSDATA_PREFIX
        // auf das (nachgeladene) Verzeichnis samt configs/, die ocrmypdf beim
        // Namen ruft ("pdf txt", "hocr txt"). Ein Thread je Tesseract-Aufruf:
        // ocrmypdf verteilt die Seiten selbst.
        [$threadVariable, $threadValue] = explode('=', TesseractReader::OMP_SINGLE_THREAD, 2);
        $environment = [$threadVariable => $threadValue];
        $dataPath = self::dataPath($language);
        if ($dataPath !== null) {
            $environment = ['TESSDATA_PREFIX' => $dataPath] + $environment;
        }

        $output = [];
        $returnCode = 0;
        // Frist nach Seitenzahl: ein Haenger endet, grosse Scans laufen durch.
        // ocrmypdf ruft Ghostscript mit Dateien aus seinem TMPDIR auf (ConfinedTool)
        $ok = ConfinedTool::execute($configKey, $replacements, $output, $returnCode, ToolTimeout::forOcr($inputPath), outputs: ['[OUTPUT]', '[SIDECAR]'], environment: $environment);
        if ($ok === null) {
            $messages[] = "ocrmypdf ist nicht verfügbar ({$configKey})";
            return self::logDebugAndReturn(false, "ocrmypdf ({$configKey}) nicht verfügbar für: {$inputPath}");
        }

        if ($returnCode === self::EXIT_PRIOR_OCR && !File::exists($outputPath)) {
            // Alle Seiten hatten schon Text: das Original ist bereits durchsuchbar
            File::copy($inputPath, $outputPath);
        }
        if (($returnCode !== 0 && $returnCode !== self::EXIT_PRIOR_OCR) || !File::exists($outputPath)) {
            $messages = $returnCode === Shell::EXIT_TIMEOUT ? ['Zeitgrenze überschritten'] : $output;
            // Kein halbes Ergebnis liegen lassen
            if (File::exists($outputPath)) {
                File::delete($outputPath);
            }

            return self::logDebugAndReturn(false, "ocrmypdf ({$configKey}, PSM {$psm}) fehlgeschlagen (Code {$returnCode}) für: {$inputPath}");
        }

        return self::logDebugAndReturn(true, "ocrmypdf ({$configKey}, PSM {$psm}): " . basename($inputPath) . ' -> durchsuchbares PDF');
    }

    /** PSM-Standard aus PDFSettings (`ocrmypdf_psm`). */
    private static function configuredPsm(): int {
        return (int) (Config::getInstance()->getConfig('PDFSettings', 'ocrmypdf_psm') ?? self::DEFAULT_PSM);
    }

    /**
     * Seitenliste für ocrmypdf --pages: aufsteigend, Nachbarn zu Bereichen
     * ("1,3-5,8").
     *
     * @param list<int> $pages 1-basiert
     */
    public static function pageList(array $pages): string {
        $pages = array_values(array_unique(array_filter(array_map('intval', $pages), static fn (int $p): bool => $p >= 1)));
        sort($pages);
        $ranges = [];
        $start = null;
        $previous = null;
        foreach ($pages as $page) {
            if ($start === null) {
                $start = $previous = $page;
                continue;
            }
            if ($page === $previous + 1) {
                $previous = $page;
                continue;
            }
            $ranges[] = $start === $previous ? (string) $start : $start . '-' . $previous;
            $start = $previous = $page;
        }
        if ($start !== null) {
            $ranges[] = $start === $previous ? (string) $start : $start . '-' . $previous;
        }

        return implode(',', $ranges);
    }

    /**
     * TESSDATA_PREFIX für die Sprachen: ein konfiguriertes Verzeichnis
     * (`tesseract_data_path`) samt configs/, sonst das nachgeladene des Pakets;
     * null = System-tessdata.
     */
    private static function dataPath(string $language): ?string {
        $usable = TesseractDataHelper::getUsableDataPath($language);
        if ($usable !== null && Folder::exists($usable)) {
            return $usable;
        }

        // Konfiguriertes Verzeichnis wird auch unvollstaendig TESSDATA_PREFIX (wie bisher)
        $configured = TesseractDataHelper::configuredDataPath();
        if ($configured !== null && Folder::exists($configured)) {
            TesseractDataHelper::ensureConfigs($configured);

            return $configured;
        }

        return null;
    }
}
