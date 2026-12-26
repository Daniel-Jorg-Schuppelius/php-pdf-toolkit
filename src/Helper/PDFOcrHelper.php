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
 * Über {@see RasterLimit::maxPages()} Seiten startet es ebenfalls nicht.
 *
 * Scheitert Tesseract an einer Seite (Zeitgrenze je Seite, Bild zu groß),
 * übernimmt ocrmypdf sie ohne Text und endet trotzdem mit 0. Nur die
 * Textausgabe nennt die Seite; deshalb läuft jeder Aufruf mit Sidecar, und
 * makeSearchable() meldet die Nummern über $skippedPages.
 *
 * Das Begradigen dreht auch eine gerade Seite, wenn Tesseract ihren Winkel
 * falsch misst, und füllt die Ecken weiß auf. Neben Weiß gilt ein dunkles Foto
 * als durchgehend schwarz, und kein Wort wird mehr gelesen. Bleibt ein Lauf
 * fast ohne Wörter, folgt deshalb ein zweiter ohne --deskew (seit 0.43.0).
 */
final class PDFOcrHelper {
    use ErrorLog;

    public const DEFAULT_LANGUAGE = 'deu+eng';

    public const DEFAULT_PSM = 11;

    /** ocrmypdf: alle Seiten hatten schon Text (PriorOcrFoundError) */
    public const EXIT_PRIOR_OCR = 6;

    /** ocrmypdf: Platzhalter in der Textausgabe für eine Seite, an der Tesseract scheiterte */
    private const SKIPPED_PAGE = '[skipped page]';

    /** Weniger Wörter auf jeder erkannten Seite: Verdacht, dass das Begradigen sie unlesbar gemacht hat */
    private const MIN_WORDS = 5;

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
     *                              bleiben unverändert (--pages); nur mit $forceOcr.
     *                              Nötig für Seiten, deren Inhalt aus Vektorpfaden
     *                              besteht: ohne Rasterbild übergeht --skip-text sie
     *                              ("page has no images - skipping").
     * @param list<int>|null $skippedPages Referenz: Seiten von $inputPath (1-basiert,
     *                              aufsteigend), an denen die Erkennung scheiterte; sie
     *                              stehen ohne Text in $outputPath. Leer = jede
     *                              verlangte Seite wurde gelesen (auch eine ohne Schrift);
     *                              null = nicht festgestellt (Lauf gescheitert oder
     *                              keine Textausgabe)
     * @param-out list<int>|null $skippedPages
     * @return bool true, wenn $outputPath geschrieben wurde. Hatten alle Seiten
     *              schon Text, ist die Ausgabe eine Kopie der Eingabe.
     * @throws InvalidArgumentException wenn die Sprache nicht unterstützt wird
     */
    public static function makeSearchable(string $inputPath, string $outputPath, bool $forceOcr = false, string $language = self::DEFAULT_LANGUAGE, ?int $psm = null, ?string $sidecarPath = null, ?array &$messages = null, ?array $pages = null, ?array &$skippedPages = null): bool {
        $messages = [];
        $skippedPages = null;
        $done = false;
        $written = StagedOutput::write($outputPath, static function (string $work) use ($inputPath, $forceOcr, $language, $psm, $sidecarPath, &$messages, $pages, &$skippedPages, &$done): bool {
            return $done = self::recognize($inputPath, $work, $forceOcr, $language, $psm, $sidecarPath, $messages, $pages, $skippedPages);
        });
        if ($done && !$written) {
            $messages = ['Ausgabe ließ sich nicht schreiben'];
            $skippedPages = null;
        }

        return $written;
    }

    /**
     * {@see makeSearchable()} mit einer Arbeitsdatei als Ausgabe
     *
     * @param list<string> $messages
     * @param list<int>|null $pages
     * @param list<int>|null $skippedPages
     */
    private static function recognize(string $inputPath, string $outputPath, bool $forceOcr, string $language, ?int $psm, ?string $sidecarPath, array &$messages, ?array $pages, ?array &$skippedPages): bool {
        if (!TesseractDataHelper::isSupportedLanguage($language)) {
            self::logErrorAndThrow(InvalidArgumentException::class, 'OCR-Sprache wird nicht unterstützt: ' . $language);
        }
        if ($pages !== null && (!$forceOcr || $pages === [])) {
            self::logErrorAndThrow(InvalidArgumentException::class, 'Eine Seitenliste geht nur mit erzwungener Texterkennung und nicht leer');
        }
        // Sprachcode -> Modell (tesseract_models) fuer -l und die Sprachdatenpruefung
        $language = TesseractDataHelper::resolveModels($language);
        if (!File::exists($inputPath)) {
            $messages[] = 'Eingabe fehlt: ' . basename($inputPath);
            return false;
        }
        $tooManyPages = RasterLimit::pageLimitError($inputPath, $pages !== null ? count($pages) : PDFHelper::getPageCount($inputPath));
        if ($tooManyPages !== null) {
            $messages[] = $tooManyPages;
            return false;
        }
        // OCRmyPDF wählt die Auflösung selbst (Seiten mit Text oder Vektorinhalt
        // mindestens 400 dpi) und rastert die MediaBox: zu große Seiten vorher abweisen
        if (!RasterLimit::fits($inputPath, RasterLimit::OCRMYPDF_DPI, $pages)) {
            $messages[] = 'Seite zu groß für die Texterkennung oder Seitenmaße nicht lesbar';
            return self::logWarningAndReturn(false, "ocrmypdf nicht gestartet, Pixelgrenze ({$inputPath})");
        }

        $psm ??= PDFHelper::suggestScanPsm($inputPath, self::configuredPsm());
        $configKey = ($forceOcr ? 'ocrmypdf-force' : 'ocrmypdf') . ($pages !== null ? '-pages' : '');
        // Die Textausgabe braucht es auch ohne Wunsch des Aufrufers: nur sie nennt übersprungene Seiten
        $textDirectory = null;
        if ($sidecarPath === null && Config::getInstance()->isExecutableAvailable($configKey . '-sidecar')) {
            $textDirectory = TempPath::directory('ocrmypdf_text');
            $sidecarPath = $textDirectory . '/ocr.txt';
        }
        $configKey .= $sidecarPath !== null ? '-sidecar' : '';
        $replacements = [
            '[PSM]' => (string) $psm,
            '[LANG]' => $language,
            '[DESKEW]' => ['--deskew'],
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
        $dataPath = TesseractDataHelper::dataPathFor($language);
        if ($dataPath !== null) {
            $environment = ['TESSDATA_PREFIX' => $dataPath] + $environment;
        }

        $output = [];
        $returnCode = 0;
        $recognized = null;
        try {
            // Frist nach Seitenzahl: ein Haenger endet, grosse Scans laufen durch.
            // ocrmypdf ruft Ghostscript mit Dateien aus seinem TMPDIR auf (ConfinedTool)
            $ok = ConfinedTool::execute($configKey, $replacements, $output, $returnCode, ToolTimeout::forOcr($inputPath), outputs: ['[OUTPUT]', '[SIDECAR]'], environment: $environment);
            if ($returnCode === 0 && $sidecarPath !== null && File::exists($sidecarPath)) {
                $recognized = File::read($sidecarPath);
            }
        } finally {
            if ($textDirectory !== null) {
                Folder::delete($textDirectory, true);
            }
        }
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

            return self::logDebugAndReturn(false, "ocrmypdf ({$configKey}, PSM {$psm}) fehlgeschlagen (Code {$returnCode}) für: {$inputPath}");
        }

        if ($returnCode === self::EXIT_PRIOR_OCR) {
            $skippedPages = [];
        } elseif ($recognized !== null) {
            $skippedPages = self::skippedPages($recognized);
            $words = $skippedPages === [] ? self::mostWordsOnPage($recognized) : null;
            if ($words !== null && $words < self::MIN_WORDS) {
                self::retryWithoutDeskew($inputPath, $outputPath, $configKey, $replacements, $environment, $words, $textDirectory === null ? $sidecarPath : null);
            }
        }
        if ($skippedPages === null || $skippedPages !== []) {
            self::logWarning($skippedPages === null
                ? "ocrmypdf ohne Textausgabe, übersprungene Seiten nicht feststellbar: {$inputPath}"
                : 'Texterkennung an Seite ' . self::pageList($skippedPages) . " gescheitert, ohne Text übernommen: {$inputPath}");
        }

        return self::logDebugAndReturn(true, "ocrmypdf ({$configKey}, PSM {$psm}): " . basename($inputPath) . ' -> durchsuchbares PDF');
    }

    /**
     * Zweiter Lauf ohne Begradigen; ersetzt die Ausgabe nur, wenn er mehr Wörter
     * liest als der erste. Scheitert er, bleibt das erste Ergebnis.
     *
     * @param array<string, string|list<string>> $replacements Platzhalter des ersten Laufs
     * @param array<string, string> $environment
     * @param int $words Wörter des ersten Laufs auf seiner besten Seite
     * @param string|null $sidecarPath Textdatei des Aufrufers, null = keine verlangt
     */
    private static function retryWithoutDeskew(string $inputPath, string $outputPath, string $configKey, array $replacements, array $environment, int $words, ?string $sidecarPath): void {
        $directory = TempPath::directory('ocrmypdf_straight');
        $pdf = $directory . '/ocr.pdf';
        $text = $directory . '/ocr.txt';
        try {
            $replacements = ['[DESKEW]' => [], '[OUTPUT]' => $pdf, '[SIDECAR]' => $text] + $replacements;
            $output = [];
            $returnCode = 0;
            ConfinedTool::execute($configKey, $replacements, $output, $returnCode, ToolTimeout::forOcr($inputPath), outputs: ['[OUTPUT]', '[SIDECAR]'], environment: $environment);
            if ($returnCode !== 0 || !File::exists($pdf) || !File::exists($text)) {
                self::logDebug("ocrmypdf ohne Begradigen fehlgeschlagen (Code {$returnCode}): {$inputPath}");
                return;
            }
            $recognized = File::read($text);
            if (self::skippedPages($recognized) !== [] || (self::mostWordsOnPage($recognized) ?? 0) <= $words) {
                return;
            }
            File::copy($pdf, $outputPath);
            if ($sidecarPath !== null) {
                File::copy($text, $sidecarPath);
            }
            self::logInfo("Texterkennung erst ohne Begradigen lesbar: {$inputPath}");
        } finally {
            Folder::delete($directory, true);
        }
    }

    /**
     * Wörter (ab drei Buchstaben oder Ziffern) auf der Seite, auf der die
     * Textausgabe (--sidecar) die meisten hat.
     *
     * @return int|null null, wenn keine Seite erkannt wurde (alle hatten schon Text)
     */
    private static function mostWordsOnPage(string $sidecarText): ?int {
        $most = null;
        foreach (explode("\f", (string) preg_replace('/\f$/', '', $sidecarText)) as $part) {
            if (str_starts_with(trim($part), '[OCR skipped on page')) {
                continue;
            }
            $most = max($most ?? 0, (int) preg_match_all('/[\p{L}\p{N}]{3,}/u', $part));
        }

        return $most;
    }

    /**
     * Seiten, die ocrmypdf in seiner Textausgabe (--sidecar) als gescheitert
     * führt. Je Seite steht ein Abschnitt, dazwischen ein Seitenvorschub; nicht
     * verlangte oder schon lesbare Seiten stehen als "[OCR skipped on page(s) 4-6]"
     * zusammen in einem (ältere Versionen einzeln: "[OCR skipped on page 4]").
     *
     * @return list<int> 1-basiert, aufsteigend
     */
    public static function skippedPages(string $sidecarText): array {
        $skipped = [];
        $page = 1;
        foreach (explode("\f", $sidecarText) as $part) {
            $part = trim($part);
            if (preg_match('/^\[OCR skipped on page(?:\(s\))? (\d+)(?:-(\d+))?\]$/', $part, $range) === 1) {
                $page = (int) ($range[2] ?? $range[1]) + 1;
                continue;
            }
            if ($part === self::SKIPPED_PAGE) {
                $skipped[] = $page;
            }
            $page++;
        }

        return $skipped;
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
}
