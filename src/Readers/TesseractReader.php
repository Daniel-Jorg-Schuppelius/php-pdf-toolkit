<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TesseractReader.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Readers;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\Shell;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use PDFToolkit\Config\Config;
use PDFToolkit\Contracts\PDFReaderInterface;
use PDFToolkit\Enums\PDFReaderType;
use PDFToolkit\Helper\{OcrCache, PDFHelper, ParallelShell, RasterLimit, TempPath, TesseractDataHelper, TesseractPageOcr, TextQualityAnalyzer, ToolTimeout};
use Throwable;

/**
 * PDF-Reader basierend auf Tesseract OCR.
 *
 * Für gescannte PDFs die keinen eingebetteten Text haben.
 * Konvertiert PDF-Seiten zu Bildern und führt OCR durch.
 *
 * Zusätzlich direkte Bild-OCR über {@see extractTextFromImage()}: Handy-Fotos
 * und Einzelbild-Scans (JPG/PNG/TIFF) laufen ohne PDF-Umweg durch dieselbe
 * Qualitäts-Kaskade (Deskew, PSM-Fallback, adaptive DPI entfällt — das Bild
 * hat seine Auflösung bereits).
 */
final class TesseractReader implements PDFReaderInterface {
    use ErrorLog;

    /**
     * Env-Präfix, das Tesseracts OpenMP-Parallelisierung auf einen Thread begrenzt.
     *
     * Pro Seite ist das deutlich schneller: der Thread-Overhead übersteigt den
     * Nutzen, und mit mehreren Sprachmodellen entgleist er (gemessen 2026-07-30
     * auf 16 Kernen, A4-Seite, TSV-Ausgabe: "deu+eng" 151s ohne, 7s mit Limit).
     * Parallelität gehört auf die Seitenebene, nicht in die Einzelseiten-OCR.
     */
    public const OMP_SINGLE_THREAD = 'OMP_THREAD_LIMIT=1';

    /** Steht zwischen je zwei Seiten; seit 0.44.0 behält auch eine leere Seite ihren Abschnitt. */
    public const string PAGE_SEPARATOR = "\n\n--- Seite ---\n\n";

    /**
     * Bilder (JPG/PNG/TIFF) erst ab dieser Schräglage in Grad gerade richten.
     * Das Drehen eines schon geraden Bildes tastet es neu ab und verwischt
     * dünne Zeichen: an drei flach gescannten JPEG-Abrechnungen (Schräglage 0
     * bis 0,03 Grad) blieben so 113 statt 124 Beträge lesbar (Kommas fehlten),
     * künstlich um 1,5 Grad gedrehte Handyfotos gewinnen dagegen (157 statt
     * 126 von 192 Beträgen; Messung 14.10.2026). PDF-Seiten bleiben beim
     * bisherigen Deskew ohne Schwelle.
     */
    public const IMAGE_DESKEW_MIN_ANGLE = 0.5;

    /**
     * Seiten unter dieser mittleren Helligkeit (0 bis 1) bekommen beim Geraderichten
     * Ecken in ihrem eigenen Grauton statt in Weiß. Neben Weiß hält Tesseract das
     * graue Papier eines Fotos für schwarz: ein um 3 Grad schiefes Blatt blieb bis
     * 65 % Helligkeit fast immer ohne ein einziges Zeichen, mit Ecken im Grauton
     * wurde es bei jeder Helligkeit gelesen (Messung 26.12.2026). Scans liegen
     * darüber und werden behandelt wie bisher.
     */
    public const WHITE_CORNER_MIN_BRIGHTNESS = 0.75;

    /** Ordner der mitgelieferten ImageMagick-Policy (config/imagemagick/policy.xml). */
    public const IMAGEMAGICK_POLICY_DIR = __DIR__ . '/../../config/imagemagick';

    private ?bool $available = null;
    private Config $config;
    private string $defaultLanguage;
    /** @var array<string, ?string> TESSDATA_PREFIX je Sprachangabe ({@see TesseractDataHelper::dataPathFor()}) */
    private array $tessDataPaths = [];
    private int $defaultPsm;
    private int $defaultDpi;
    /**
     * Jede konfigurierte Sprache EINZELN ocr'en und die beste per Qualitäts-Score
     * wählen. Standardmäßig AUS: der Lauf kostet ein Vielfaches (bei "deu+eng"
     * drei komplette Durchgänge statt einem), während der kombinierte Modus
     * praktisch dasselbe liefert — gemessen 2026-07-30 an einem 7-seitigen
     * Kontoauszug-Scan: 21656 (deu) / 21610 (eng) / 21637 (deu+eng) Zeichen,
     * also 0,2 % Unterschied für die dreifache Laufzeit.
     */
    private bool $autoSelectBestLanguage;
    /** Wörterbuch-Deaktivierung (dawg off) – wichtig für zahlenlastige Bankdaten (IBAN/Beträge). */
    private bool $noDict;
    /** Deskew (Schräglagen-Korrektur) des Rasterbilds vor der OCR bei schiefen Scans. */
    private bool $preprocessImages;
    /**
     * Zusätzliche Entrauschung: Graustufen + Despeckle vor der OCR. Bewusst OPT-IN und
     * standardmäßig AUS, weil ImageMagick-Despeckle feine Bank-Schrift verwaschen kann
     * (deshalb wurde es im Deskew-Default absichtlich weggelassen). Für körnige Fax-/Kopie-
     * Scans aktivierbar über `tesseract_denoise`.
     */
    private bool $denoise;
    /**
     * Optionale Zeichen-Whitelist (tessedit_char_whitelist), leer = deaktiviert.
     * Opt-in (v1-Parität, no-dict.cfg): begrenzt die OCR bei bekannten Zeichensätzen auf
     * z.B. Ziffern/Buchstaben/Bank-Sonderzeichen. Bewusst standardmäßig AUS, da eine zu enge
     * Whitelist legitime Zeichen (%, &, Klammern …) in Auszügen verschlucken kann.
     */
    private string $charWhitelist;

    public function __construct() {
        $this->loadConfig();
    }

    private function loadConfig(): void {
        $this->config = Config::getInstance();

        $this->defaultLanguage = $this->config->getConfig('PDFSettings', 'tesseract_lang') ?? 'deu+eng';
        $this->defaultPsm = (int) ($this->config->getConfig('PDFSettings', 'tesseract_psm') ?? 3);
        $this->defaultDpi = (int) ($this->config->getConfig('PDFSettings', 'pdftoppm_dpi') ?? 300);
        $this->autoSelectBestLanguage = (bool) ($this->config->getConfig('PDFSettings', 'tesseract_auto_select_language') ?? false);
        $this->noDict = (bool) ($this->config->getConfig('PDFSettings', 'tesseract_no_dict') ?? true);
        $this->preprocessImages = (bool) ($this->config->getConfig('PDFSettings', 'tesseract_preprocess') ?? true);
        $this->denoise = (bool) ($this->config->getConfig('PDFSettings', 'tesseract_denoise') ?? false);
        $this->charWhitelist = trim((string) ($this->config->getConfig('PDFSettings', 'tesseract_char_whitelist') ?? ''));
    }

    public static function getType(): PDFReaderType {
        return PDFReaderType::Tesseract;
    }

    public static function getPriority(): int {
        return PDFReaderType::Tesseract->getPriority();
    }

    public static function supportsScannedPdfs(): bool {
        return PDFReaderType::Tesseract->supportsScannedPdfs();
    }

    public static function supportsTextPdfs(): bool {
        return PDFReaderType::Tesseract->supportsTextPdfs();
    }

    public function isAvailable(): bool {
        if ($this->available !== null) {
            return $this->available;
        }

        // ConfigToolkit prüft bereits Pfad und PATH-Verfügbarkeit
        $this->available = $this->config->getShellExecutable('tesseract') !== null
            && $this->config->getShellExecutable('pdftoppm') !== null;
        return $this->available;
    }

    public function canHandle(string $pdfPath): bool {
        return $this->isAvailable();
    }

    /**
     * @param array<string, mixed> $options
     * @return string|null Text, die Seiten einer PDF durch {@see PAGE_SEPARATOR} getrennt;
     *                     '' = gelesen, aber keine Schrift; null = gescheitert
     */
    public function extractText(string $pdfPath, array $options = []): ?string {
        if (!$this->isAvailable()) {
            return null;
        }

        $language = $options['language'] ?? $this->defaultLanguage;
        $autoSelect = $options['auto_select_language'] ?? $this->autoSelectBestLanguage;

        // Start-PSM nach Seitengröße wählen (v1: Nicht-A4 -> PSM 12); eine explizit übergebene
        // psm-Option hat Vorrang. Wirkt sich vor allem im Erkennungspfad (qualityCheck aus) aus,
        // wo nur der Start-PSM genutzt wird.
        $options['psm'] ??= PDFHelper::suggestScanPsm($pdfPath, $this->defaultPsm);

        // Sprache aus PDF-Metadaten als Hinweis verwenden
        $detectedLang = PDFHelper::detectLanguage($pdfPath);
        if ($detectedLang !== null && !str_contains($language, $detectedLang)) {
            $language = $detectedLang . '+' . $language;
            $this->logDebug("Added detected language '$detectedLang' from PDF metadata: $language");
        }

        // Prüfe ob automatische Sprachauswahl aktiviert ist und mehrere Sprachen konfiguriert sind
        if ($autoSelect && str_contains($language, '+')) {
            return $this->extractTextWithBestLanguage($pdfPath, $language, $options);
        }

        return $this->extractTextWithLanguage($pdfPath, $language, $options);
    }

    /**
     * OCR direkt auf einem Bild (JPG/PNG/TIFF) — ohne PDF-Rasterisierung.
     *
     * Braucht nur das tesseract-Binary (pdftoppm ist hier irrelevant). Die
     * PDF-spezifischen Schritte (Metadaten-Spracherkennung, Seitengrößen-PSM,
     * adaptive DPI) entfallen; Qualitäts-Kaskade und Sprachauswahl sind
     * dieselben wie beim PDF-Weg.
     *
     * @param array<string, mixed> $options language, psm, qualityCheck,
     *                                      qualityThreshold, auto_select_language
     * @return string|null Text; null = gescheitert oder keine Schrift
     */
    public function extractTextFromImage(string $imagePath, array $options = []): ?string {
        if ($this->config->getShellExecutable('tesseract') === null) {
            return null;
        }

        $language = $options['language'] ?? $this->defaultLanguage;
        $autoSelect = $options['auto_select_language'] ?? $this->autoSelectBestLanguage;
        $options['psm'] ??= $this->defaultPsm;

        $text = $autoSelect && str_contains($language, '+')
            ? $this->extractTextWithBestLanguage($imagePath, $language, $options)
            : $this->extractTextWithLanguage($imagePath, $language, $options);

        return $text === '' ? null : $text;
    }

    /**
     * Extrahiert Text mit automatischer Auswahl der besten Sprache.
     *
     * Testet jede konfigurierte Sprache separat und wählt das Ergebnis
     * mit der höchsten Qualität basierend auf TextQualityAnalyzer.
     *
     * @param array<string, mixed> $options
     */
    private function extractTextWithBestLanguage(string $pdfPath, string $languages, array $options): ?string {
        $languageList = array_map('trim', explode('+', $languages));

        if (count($languageList) < 2) {
            return $this->extractTextWithLanguage($pdfPath, $languages, $options);
        }

        $this->logInfo("Auto-selecting best language from: " . implode(', ', $languageList));

        // Sammle Ergebnisse für jede Sprache
        $results = [];
        $completed = false;
        foreach ($languageList as $lang) {
            $text = $this->extractTextWithLanguage($pdfPath, $lang, $options);
            $completed = $completed || $text !== null;
            if ($text !== null && trim($text) !== '') {
                $results[$lang] = $text;
            }
        }

        // Auch kombinierte Sprache testen (kann manchmal besser sein)
        $combinedText = $this->extractTextWithLanguage($pdfPath, $languages, $options);
        if ($combinedText !== null && trim($combinedText) !== '') {
            $results[$languages] = $combinedText;
        }

        if (empty($results)) {
            $this->logDebug("No text extracted with any language from: $pdfPath");
            return $completed || $combinedText !== null ? '' : null;
        }

        // Beste Ergebnis auswählen
        $best = TextQualityAnalyzer::selectBestResult($results);

        if (empty($best['text'])) {
            return '';
        }

        $this->logInfo("Selected language '{$best['language']}' with quality score " . round($best['score'], 2));

        return $best['text'];
    }

    /**
     * Extrahiert Text mit einer spezifischen Sprache.
     *
     * Bei aktivierter Qualitätsprüfung wird bei niedrigem Score:
     * - Erst mit einem anderen PSM-Modus versucht (PSM-Fallback)
     * - Dann mit höherer DPI versucht (Adaptive DPI)
     *
     * @param array<string, mixed> $options
     */
    private function extractTextWithLanguage(string $pdfPath, string $language, array $options = []): ?string {
        $psm = self::intOption($options, 'psm', $this->defaultPsm);
        $dpi = self::intOption($options, 'dpi', $this->defaultDpi);
        $qualityCheck = $options['qualityCheck'] ?? true;
        $qualityThreshold = (float) ($options['qualityThreshold'] ?? Config::getInstance()->getConfig('PDFSettings', 'quality_threshold') ?? 60.0);

        $text = $this->extractTextWithSettings($pdfPath, $language, $psm, $dpi);

        if ($text === null || $text === '' || !$qualityCheck) {
            return $text;
        }

        $score = TextQualityAnalyzer::calculateQualityScore($text, $language);
        $this->logDebug("Tesseract ($language, PSM=$psm, DPI=$dpi): quality score " . round($score, 2));

        if ($score >= $qualityThreshold) {
            return $text;
        }

        // PSM-Fallback: Verschiedene PSM-Modi probieren
        $psmFallbacks = $this->getPsmFallbacks($psm);
        foreach ($psmFallbacks as $altPsm) {
            $altText = $this->extractTextWithSettings($pdfPath, $language, $altPsm, $dpi);
            if ($altText !== null) {
                $altScore = TextQualityAnalyzer::calculateQualityScore($altText, $language);
                $this->logDebug("Tesseract PSM fallback ($language, PSM=$altPsm, DPI=$dpi): score " . round($altScore, 2));

                if ($altScore > $score) {
                    $text = $altText;
                    $score = $altScore;
                    if ($score >= $qualityThreshold) {
                        return $text;
                    }
                }
            }
        }

        // Adaptive DPI: Bei immer noch niedrigem Score mit höherer DPI versuchen.
        // Nur für PDFs sinnvoll — ein Bild hat seine Auflösung bereits, die DPI
        // wirkt ausschließlich auf die pdftoppm-Rasterisierung.
        if ($score < $qualityThreshold && $dpi < 600 && $this->isPdfFile($pdfPath)) {
            $higherDpi = min($dpi + 150, 600);
            $this->logDebug("Adaptive DPI: retrying with DPI=$higherDpi (current score: " . round($score, 2) . ")");

            $altText = $this->extractTextWithSettings($pdfPath, $language, $psm, $higherDpi);
            if ($altText !== null) {
                $altScore = TextQualityAnalyzer::calculateQualityScore($altText, $language);
                $this->logDebug("Tesseract adaptive DPI ($language, PSM=$psm, DPI=$higherDpi): score " . round($altScore, 2));

                if ($altScore > $score) {
                    $text = $altText;
                }
            }
        }

        return $text;
    }

    /**
     * PDF-Erkennung über die Magic-Bytes (%PDF) statt der Dateiendung — die
     * Kaskade läuft für PDFs und Bilder identisch, nur die Rasterisierung
     * unterscheidet sich.
     */
    private function isPdfFile(string $path): bool {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return str_ends_with(strtolower($path), '.pdf');
        }
        $head = (string) fread($handle, 4);
        fclose($handle);

        return $head === '%PDF';
    }

    /**
     * Gibt alternative PSM-Modi zurück, sortiert nach Wahrscheinlichkeit für bessere Ergebnisse.
     *
     * @param int $currentPsm Aktueller PSM-Modus
     * @return int[] Alternative PSM-Modi
     */
    private function getPsmFallbacks(int $currentPsm): array {
        return self::psmFallbacksFor($currentPsm);
    }

    /**
     * Reihenfolge der PSM-Alternativen, wenn der erste Durchlauf unter der
     * Qualitätsschwelle bleibt. PSM 6 (einheitlicher Block) zuerst: auf
     * tabellarischen Vorlagen (Kontoauszüge) hält er Zeilen zusammen, die die
     * automatische Seitenanalyse (PSM 3) in Spaltenblöcke zerlegt – gemessen an
     * Kontoauszügen mit Saldo-Prüfsumme: PSM 6 12 von 13 Auszügen konsistent,
     * PSM 3 4 von 13. PSM 11/12 (Sparse Text) bleiben nur als letzte Reserve;
     * für die zeilenausgerichtete Reassembly sind sie unbrauchbar.
     *
     * @return int[]
     */
    public static function psmFallbacksFor(int $currentPsm): array {
        // PSM 3 = Auto, PSM 6 = Uniform Block, PSM 4 = Single Column, PSM 1 = Auto + OSD,
        // PSM 11 = Sparse Text, PSM 12 = Sparse Text + OSD.
        $all = [6, 3, 4, 1, 11, 12];
        return array_values(array_filter($all, fn (int $psm) => $psm !== $currentPsm));
    }

    /**
     * Ganzzahlige Option (psm, dpi) oder ihr Vorgabewert. Ein anderer Typ ist
     * ein Aufruffehler und wird hier benannt, statt tief im Lesen als TypeError
     * aufzuschlagen.
     *
     * @param array<string, mixed> $options
     * @throws InvalidArgumentException
     */
    private static function intOption(array $options, string $name, int $default): int {
        $value = $options[$name] ?? $default;
        if (!is_int($value)) {
            throw new InvalidArgumentException("Option {$name}: ganze Zahl erwartet, " . get_debug_type($value) . ' gegeben');
        }

        return $value;
    }

    /**
     * Tesseract-Zusatzargumente für zahlenlastige Vorlagen: Wörterbuch aus
     * (dawg off), damit das Sprachmodell Ziffernketten (IBAN, Beträge) nicht zu
     * Wörtern "korrigiert"; optional eine Zeichen-Whitelist.
     *
     * @return list<string>
     */
    public static function recognitionArgs(bool $noDict, string $charWhitelist = ''): array {
        $args = $noDict
            ? ['-c', 'load_system_dawg=0', '-c', 'load_freq_dawg=0',
                '-c', 'language_model_penalty_non_dict_word=0',
                '-c', 'language_model_penalty_non_freq_dict_word=0']
            : [];

        if (trim($charWhitelist) !== '') {
            $args[] = '-c';
            $args[] = 'tessedit_char_whitelist=' . trim($charWhitelist);
        }

        return $args;
    }

    /**
     * Die OCR-Einstellungen aus PDFSettings, wie sie dieser Reader nutzt – damit
     * der zeilenausgerichtete OCR-Pfad ({@see PDFBboxLayoutHelper::ocrRowAlignedText()})
     * dieselbe Vorverarbeitung und dieselben Erkennungsparameter fährt.
     *
     * Zwei PSM-Standards mit Absicht: `tesseract_psm` (3, automatische Seitenanalyse)
     * für den Textpfad – er dient der Format-ERKENNUNG und muss Überschriften und
     * Kopfmarker ("Kontoauszüge") mitnehmen, die PSM 6 auf Seiten mit großen Titeln
     * verschluckt; `tesseract_rows_psm` (6, einheitlicher Block) für den
     * zeilenausgerichteten Pfad, der Buchungstabellen für die KONVERTIERUNG liest.
     *
     * @return array{psm: int, rowsPsm: int, dpi: int, noDict: bool, preprocess: bool, denoise: bool, whitelist: string}
     */
    public static function ocrSettings(): array {
        $config = Config::getInstance();

        return [
            'psm' => (int) ($config->getConfig('PDFSettings', 'tesseract_psm') ?? 3),
            'rowsPsm' => (int) ($config->getConfig('PDFSettings', 'tesseract_rows_psm') ?? 6),
            'dpi' => (int) ($config->getConfig('PDFSettings', 'pdftoppm_dpi') ?? 300),
            'noDict' => (bool) ($config->getConfig('PDFSettings', 'tesseract_no_dict') ?? true),
            'preprocess' => (bool) ($config->getConfig('PDFSettings', 'tesseract_preprocess') ?? true),
            'denoise' => (bool) ($config->getConfig('PDFSettings', 'tesseract_denoise') ?? false),
            'whitelist' => trim((string) ($config->getConfig('PDFSettings', 'tesseract_char_whitelist') ?? '')),
        ];
    }

    /**
     * Korrigiert die Schräglage (Deskew) der gerasterten PNG-Seiten IN PLACE via
     * ImageMagick mogrify. Ist `tesseract_denoise` aktiv, wird zusätzlich in Graustufen
     * gewandelt und despeckelt (Kommando `mogrify-deskew-denoise`). Fehlertolerant: ist
     * mogrify nicht konfiguriert/verfügbar oder schlägt der Aufruf fehl, bleibt das
     * Originalbild unangetastet.
     *
     * @param string[] $pages Pfade der PNG-Seiten.
     */
    private function deskewPages(array $pages): bool {
        return self::deskewPageImages($this->config, $pages, $this->denoise);
    }

    /**
     * Deskew (optional + Denoise) für gerasterte Seiten IN PLACE – gemeinsam für
     * den Text- und den zeilenausgerichteten OCR-Pfad.
     *
     * @param string[] $pages
     * @return bool false, wenn ein mogrify-Lauf die Zeitgrenze überschritt oder
     *              durch ein Signal endete (Exit über 128, z. B. Speichermangel): das
     *              Bild wurde dann womöglich nur halb geschrieben und taugt nicht
     *              mehr für die OCR. Fehlt mogrify oder scheitert es sonst, bleibt
     *              das Original und das Ergebnis ist true.
     */
    public static function deskewPageImages(Config $config, array $pages, bool $denoise = false): bool {
        $configKey = $denoise ? 'mogrify-deskew-denoise' : 'mogrify-deskew';

        $colors = self::cornerColors($config, $pages);
        $commands = [];
        foreach ($pages as $page) {
            $command = $config->buildCommand($configKey, ['[IMAGE]' => $page, '[BACKGROUND]' => $colors[$page] ?? 'white']);
            if ($command === null) {
                return true; // mogrify nicht verfügbar -> Vorverarbeitung überspringen
            }
            // Unter der mitgelieferten Policy (keine Delegates, keine Datei- und
            // Netz-Coder) wie die convert-Aufrufe des Core (Scan 13.10.2026 S4-06)
            $commands[$page] = self::imageMagickPolicyPrefix() . $command . ' 2>/dev/null';
        }

        // Seiten sind unabhängig voneinander – nebenläufig verarbeiten.
        $usable = true;
        foreach (ParallelShell::run($commands, null, ToolTimeout::PAGE) as $page => $returnCode) {
            if ($returnCode === Shell::EXIT_TIMEOUT || $returnCode > 128) {
                self::logWarning("$configKey abgebrochen (Code $returnCode) für: $page");
                $usable = false;
            } elseif ($returnCode !== 0) {
                self::logDebug("$configKey fehlgeschlagen (Code $returnCode) für: $page");
            }
        }

        return $usable;
    }

    /**
     * Eckfarbe je dunkler Seite ({@see WHITE_CORNER_MIN_BRIGHTNESS}): ihr mittlerer
     * Grauton. Seiten ohne Eintrag - helle und solche, deren Helligkeit nicht
     * messbar war - bekommen weiße Ecken.
     *
     * @param string[] $pages
     * @return array<string, string> Seite => Farbe
     */
    private static function cornerColors(Config $config, array $pages): array {
        $commands = [];
        foreach ($pages as $page) {
            $command = $config->buildCommand('imagemagick-brightness', [
                '[IMAGE]' => $page,
                '[FORMAT]' => '%[fx:mean]',
                '[OUTPUT]' => $page . '.mean',
            ]);
            if ($command === null) {
                return [];
            }
            $commands[$page] = self::imageMagickPolicyPrefix() . $command . ' 2>/dev/null';
        }

        $returnCodes = ParallelShell::run($commands, null, ToolTimeout::PAGE);
        $colors = [];
        foreach ($pages as $page) {
            $file = $page . '.mean';
            $brightness = ($returnCodes[$page] ?? -1) === 0 ? trim(File::tryRead($file) ?? '') : '';
            if (File::exists($file)) {
                File::delete($file);
            }
            if (is_numeric($brightness) && (float) $brightness < self::WHITE_CORNER_MIN_BRIGHTNESS) {
                $colors[$page] = sprintf('#%1$02x%1$02x%1$02x', (int) round((float) $brightness * 255));
            }
        }

        return $colors;
    }

    /**
     * Extrahiert Text mit spezifischen Tesseract-Einstellungen (Sprache, PSM, DPI).
     */
    private function extractTextWithSettings(string $pdfPath, string $language, int $psm, int $dpi): ?string {
        if (!TesseractDataHelper::isReadableLanguage($language)) {
            $this->logError("OCR-Sprache weder unterstützt noch installiert: $language");
            return null;
        }
        // Sprachcode -> Modell (tesseract_models): ab hier steht das Modell in
        // Kommando und Cache-Schluessel, ein Modellwechsel trifft keinen alten Text.
        $language = TesseractDataHelper::resolveModels($language);
        // Prozessübergreifender Cache: OCR ist der teuerste Schritt, und die
        // Qualitäts-Kaskade ruft diese Methode mehrfach mit unterschiedlichen
        // Einstellungen auf — jede Kombination wird einzeln zwischengespeichert.
        $isPdf = $this->isPdfFile($pdfPath);
        $cacheParameters = [
            'language' => $language,
            'psm' => $psm,
            'dpi' => $dpi,
            'noDict' => $this->noDict,
            'whitelist' => $this->charWhitelist,
            'deskew' => $this->preprocessImages,
            'denoise' => $this->denoise,
        ];
        if ($isPdf) {
            // Texte aus der Zeit vor 0.44.0 ließen leere Seiten aus
            $cacheParameters['blankPages'] = true;
        } else {
            $cacheParameters['deskewMinAngle'] = self::IMAGE_DESKEW_MIN_ANGLE;
        }
        $cached = OcrCache::get($pdfPath, 'tesseract', $cacheParameters);
        if ($cached !== null) {
            return $cached;
        }

        // Privates Arbeitsverzeichnis: Seitenbilder und OCR-Text sind Dokumentinhalt
        try {
            $tempDir = TempPath::directory('tesseract');
        } catch (Throwable $e) {
            $this->logError('Temp-Verzeichnis fuer die OCR nicht anlegbar: ' . $e->getMessage());
            return null;
        }

        try {
            $deskew = $this->preprocessImages;
            if ($isPdf) {
                // 1. PDF zu PNG konvertieren - unter der Pixelgrenze: eine übergroße
                // MediaBox senkt die Auflösung, statt Gigabytes je Seite zu belegen
                $rasterDpi = RasterLimit::dpiFor($pdfPath, $dpi, error: $reason);
                if ($rasterDpi === null) {
                    $this->logWarning("$reason, keine OCR: $pdfPath");
                    return null;
                }
                $command = $this->config->buildCommand('pdftoppm', [
                    '[DPI]' => RasterLimit::format($rasterDpi),
                    '[PDF-FILE]' => $pdfPath,
                    '[OUTPUT-PREFIX]' => $tempDir . '/page',
                ]);
                if ($command === null) {
                    $this->logDebug("pdftoppm nicht verfügbar für: $pdfPath");
                    return null;
                }

                $output = [];
                $returnCode = 0;
                Shell::executeShellCommand($command, $output, $returnCode, timeout: ToolTimeout::forRendering($pdfPath));

                if ($returnCode !== 0) {
                    $this->logDebug("pdftoppm failed with code $returnCode for: $pdfPath");
                    return null;
                }

                // 2. Alle Seiten mit Tesseract verarbeiten
                $pages = TesseractPageOcr::renderedPages($pdfPath, $tempDir);
                if ($pages === null) {
                    $this->logWarning("Nicht alle Seiten gerendert, keine OCR: $pdfPath");
                    return null;
                }
            } else {
                // Bild-Direktpfad: Tesseract liest JPG/PNG/TIFF selbst — nur eine
                // Kopie ins Temp-Verzeichnis, weil der Deskew IN PLACE mutiert.
                $extension = strtolower(File::extension($pdfPath) ?: 'png');
                $target = $tempDir . '/page-1.' . $extension;
                try {
                    File::copy($pdfPath, $target);
                } catch (Throwable $e) {
                    $this->logError("Failed to copy image for OCR: $pdfPath: " . $e->getMessage());
                    return null;
                }
                $pages = [1 => $target];
                // Gerade Bilder nicht neu abtasten (IMAGE_DESKEW_MIN_ANGLE)
                $deskew = $deskew && self::needsDeskew($this->config, $target);
            }

            // Bildvorverarbeitung: Deskew (Schräglagen-Korrektur) vor der OCR – deutlich
            // robustere Erkennung bei schief eingescannten Kontoauszügen. Fehlertolerant
            // (fehlt mogrify/ImageMagick, wird mit dem Originalbild weitergemacht).
            if ($deskew && !$this->deskewPages($pages)) {
                $this->logWarning("Deskew abgebrochen, keine OCR mit halb geschriebenen Seiten: $pdfPath");
                return null;
            }

            // Wörterbuch-Deaktivierung (dawg off): verhindert, dass das LSTM-Sprachmodell
            // Ziffernketten (IBAN/Kontonummern/Beträge) in Richtung echter Wörter
            // "korrigiert" – auf zahlenlastigen Bankauszügen schädlich.
            // Optionale Zeichen-Whitelist (opt-in, v1-Parität no-dict.cfg) siehe recognitionArgs().
            $extraArgs = self::recognitionArgs($this->noDict, $this->charWhitelist);

            // Ein Prozess je Seite, mehrere gleichzeitig: die Seiten sind
            // voneinander unabhängig und jeder Prozess läuft einthreadig.
            $commands = [];
            $dataPath = $this->tessDataPaths[$language] ??= TesseractDataHelper::dataPathFor($language);
            foreach ($pages as $pagePath) {
                $command = $this->config->buildCommand('tesseract', [
                    '[INPUT]' => $pagePath,
                    '[OUTPUT]' => $pagePath . '_text',
                    '[LANG]' => $language,
                    '[PSM]' => (string) $psm,
                ], $extraArgs);
                if ($command === null) {
                    $this->logDebug("tesseract nicht verfügbar für: $pdfPath");
                    return null;
                }

                if ($dataPath !== null) {
                    $command = 'TESSDATA_PREFIX=' . escapeshellarg($dataPath) . ' ' . $command;
                }

                // stderr unterdrücken (OSD "Weak margin" Warnungen sind harmlos)
                $commands[$pagePath] = self::OMP_SINGLE_THREAD . ' ' . $command . ' 2>/dev/null';
            }

            $exitCodes = ParallelShell::run($commands, null, ToolTimeout::PAGE);

            // Einlesen in Seitenreihenfolge – die Prozesse enden in beliebiger Folge.
            $allText = [];
            foreach ($pages as $page => $pagePath) {
                $exitCode = $exitCodes[$pagePath] ?? -1;
                $textFile = $pagePath . '_text.txt';
                if ($exitCode !== 0 || !File::exists($textFile)) {
                    // Eine gescheiterte Seite fehlte sonst still im Text (und einen Tag lang im
                    // Cache) - kein Teilergebnis. Eine leere Seite endet mit 0 und leerer Datei.
                    $this->logWarning("Tesseract auf Seite $page " . TesseractPageOcr::exitReason($exitCode) . ", kein Teilergebnis für: $pdfPath");
                    return null;
                }
                // Auch eine leere Seite behält ihren Abschnitt: Die Trenner zählen die Seiten.
                $pageText = File::read($textFile);
                $allText[] = trim($pageText, " \n\r\t\v\0\f") === '' ? '' : $pageText;
            }

            if (implode('', $allText) === '') {
                $this->logDebug("Tesseract ($language, PSM=$psm, DPI=$dpi) extracted no text from: $pdfPath");
                return '';
            }

            $text = implode(self::PAGE_SEPARATOR, $allText);

            $this->logDebug("Tesseract ($language, PSM=$psm, DPI=$dpi) extracted " . strlen($text) . " chars from " . count($pages) . " pages");

            OcrCache::put($pdfPath, 'tesseract', $text, $cacheParameters);

            return $text;
        } finally {
            // Aufräumen - rekursiv löschen
            Folder::delete($tempDir, true);
        }
    }

    /**
     * Ob ein Bild schief genug liegt, um es vor der OCR gerade zu richten
     * ({@see IMAGE_DESKEW_MIN_ANGLE}). Lässt sich die Schräglage nicht messen
     * (ImageMagick fehlt, Zeitgrenze), bleibt es beim bisherigen Deskew.
     */
    public static function needsDeskew(Config $config, string $image): bool {
        $command = $config->buildCommand('imagemagick-deskew-angle', [
            '[IMAGE]' => $image,
            '[FORMAT]' => '%[deskew:angle]',
        ]);
        if ($command === null) {
            return true;
        }

        $output = [];
        $returnCode = 0;
        Shell::executeShellCommand(self::imageMagickPolicyPrefix() . $command . ' 2>/dev/null', $output, $returnCode, captureStderr: false, timeout: ToolTimeout::PAGE);
        $angle = trim(implode('', $output));
        if ($returnCode !== 0 || !is_numeric($angle)) {
            return true;
        }

        return abs((float) $angle) >= self::IMAGE_DESKEW_MIN_ANGLE;
    }

    /**
     * MAGICK_CONFIGURE_PATH vor einem ImageMagick-Aufruf: ImageMagick liest
     * dann die mitgelieferte Policy zusaetzlich zur Policy des Servers.
     */
    public static function imageMagickPolicyPrefix(): string {
        return Folder::exists(self::IMAGEMAGICK_POLICY_DIR)
            ? 'MAGICK_CONFIGURE_PATH=' . escapeshellarg(self::IMAGEMAGICK_POLICY_DIR) . ' '
            : '';
    }
}
