<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFHelper.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\Helper\{Platform, Shell};
use ERRORToolkit\Traits\ErrorLog;
use PDFToolkit\Config\Config;
use PDFToolkit\Entities\{PageBoxes, PageSize};
use PDFToolkit\Enums\PaperFormat;
use Throwable;

/**
 * Helper-Klasse für PDF-Operationen.
 */
final class PDFHelper {
    use ErrorLog;

    /** Letzte Seite für `pdfinfo -l`, wenn der Bereich bis zum Ende reicht: pdfinfo kürzt sie auf die Seitenzahl. */
    private const PDFINFO_LAST_PAGE = 2147483647;

    /** Katalogschlüssel: pdftotext -raw ({@see contentOrderText()}). */
    public const CONTENT_ORDER_COMMAND = 'pdftotext-content-order';

    /** Katalogschlüssel: mutool trace <pdf> <seite> ({@see hasInvisibleTextOverImage()}). */
    public const TRACE_PAGE_COMMAND = 'mutool-trace-page';

    /** Weniger Zeichen (ohne Leerraum) gelten nicht als Textebene, im Dokument wie auf einer Seite. */
    public const int MIN_EMBEDDED_CHARS = 20;

    /** Höchstens so viele Dateien merkt sich hasEmbeddedText() in einem Prozess. */
    private const EMBEDDED_TEXT_CACHE_FILES = 64;

    /**
     * Ergebnisse von hasEmbeddedText(), je Datei ({@see fileIdentity()}) minChars => bool:
     * liegt unter demselben Pfad eine andere Datei, gilt die alte Antwort nicht mehr.
     *
     * @var array<string, array<int, bool>>
     */
    private static array $embeddedTextCache = [];

    /**
     * Text des zuletzt per hasEmbeddedText() geprüften Dokuments ({@see fileIdentity()} => string).
     * Nur ein Eintrag: der Cache wuchs sonst in langlebigen Prozessen (Worker,
     * ZIP-Jobs) mit dem vollen Text jedes geprüften Dokuments.
     *
     * @var array<string, string>
     */
    private static array $extractedTextCache = [];

    /**
     * Löscht den Cache für hasEmbeddedText() und den Text-Cache.
     */
    public static function clearCache(): void {
        self::$embeddedTextCache = [];
        self::$extractedTextCache = [];
    }

    /**
     * Gibt den gecacheten Text vom hasEmbeddedText()-Check zurück.
     *
     * Der Text wurde bereits beim Check extrahiert. Statt ihn nochmal
     * zu extrahieren, kann er direkt wiederverwendet werden.
     *
     * @deprecated seit 0.25.0, ohne Aufrufer (Scan 13.10.2026 K3-03): Der Text
     *             ist je nach Prüfstufe nur Seite 1, der ganze Rohtext oder die
     *             PDFBox-Ausgabe, und es bleibt nur das zuletzt geprüfte
     *             Dokument im Cache. Ersatz: {@see PDFTextProvider} (cacht je
     *             Textvariante).
     *
     * @param string $filePath Pfad zur PDF-Datei
     * @return string|null Der gecachte Text oder null wenn nicht verfügbar
     */
    public static function getCachedExtractedText(string $filePath): ?string {
        return self::$extractedTextCache[(string) self::fileIdentity($filePath)] ?? null;
    }

    /**
     * Prüft ob eine Datei ein gültiges PDF ist — am Kopf, nicht an der Endung:
     * Ein Upload liegt ohne Endung (`/tmp/phpXXXXXX`) und galt sonst als Scan.
     */
    public static function isValidPdf(string $filePath): bool {
        if (!File::exists($filePath) || !File::isReadable($filePath)) {
            return false;
        }

        // PDF-Signatur prüfen (%PDF-)
        // Manche PDFs haben führende Whitespace-Bytes vor der Signatur.
        // Laut PDF-Spec sollte %PDF- innerhalb der ersten 1024 Bytes stehen.
        $header = File::readPartial($filePath, 1024);
        if ($header === false) {
            return false;
        }

        return str_contains($header, '%PDF-');
    }

    /**
     * Extrahiert Metadaten aus einer PDF-Datei via pdfinfo.
     *
     * @return array<string, string> Assoziatives Array mit Metadaten
     */
    public static function getMetadata(string $filePath): array {
        if (!self::isValidPdf($filePath)) {
            return [];
        }

        $config = Config::getInstance();
        // buildCommand() liefert null, wenn pdfinfo nicht verfügbar ist — der
        // Config-Eintrag existiert auch dann noch (path = null), ein reiner
        // Eintrags-Check reicht daher nicht.
        $command = $config->buildCommand('pdfinfo', [
            '[PDF-FILE]' => $filePath,
        ]);
        if ($command === null) {
            return [];
        }

        $output = [];
        $returnCode = 0;
        Shell::executeShellCommand($command, $output, $returnCode, timeout: ToolTimeout::PROBE);

        if ($returnCode !== 0) {
            return [];
        }

        $metadata = [];
        foreach ($output as $line) {
            if (preg_match('/^([^:]+):\s*(.*)$/', $line, $matches)) {
                $key = trim($matches[1]);
                $value = trim($matches[2]);
                $metadata[$key] = $value;
            }
        }

        return $metadata;
    }

    /**
     * Gibt die Seitenanzahl einer PDF zurück.
     */
    public static function getPageCount(string $filePath): int {
        $metadata = self::getMetadata($filePath);
        return isset($metadata['Pages']) ? (int) $metadata['Pages'] : 0;
    }

    /**
     * Prüft ob das PDF Text enthält (nicht nur Bilder).
     * Nutzt pdftotext für einen schnellen Check der ersten Seite.
     * Ergebnis wird gecacht um redundante Shell-Aufrufe zu vermeiden.
     */
    public static function hasEmbeddedText(string $filePath, int $minChars = self::MIN_EMBEDDED_CHARS): bool {
        $identity = self::fileIdentity($filePath);
        if ($identity === null) {
            return self::checkEmbeddedText($filePath, $minChars);
        }

        // Mehr verlangte Zeichen schon gefunden: dann reicht es auch für weniger
        foreach (self::$embeddedTextCache[$identity] ?? [] as $checked => $found) {
            if ($checked === $minChars || ($found && $checked > $minChars)) {
                return $found;
            }
        }

        $result = self::checkEmbeddedText($filePath, $minChars);
        self::$embeddedTextCache[$identity][$minChars] = $result;
        if (count(self::$embeddedTextCache) > self::EMBEDDED_TEXT_CACHE_FILES) {
            unset(self::$embeddedTextCache[array_key_first(self::$embeddedTextCache)]);
        }

        return $result;
    }

    /**
     * Kennung des Dateistands: Pfad, Inode, Größe und Zeitstempel; null, wenn die
     * Datei fehlt. Am Statcache von PHP vorbei, er hielte einen alten Stand.
     */
    private static function fileIdentity(string $filePath): ?string {
        clearstatcache(true, $filePath);
        $stat = @stat($filePath);

        return $stat === false ? null : implode(':', [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime'], $filePath]);
    }

    /**
     * Tatsächliche Prüfung ob das PDF eingebetteten Text enthält (ohne Cache).
     *
     * Mehrstufig (v1-Parität, file_converter::pdf_handling): ein PDF gilt erst dann als
     * "gescannt", wenn KEIN Extraktor über das GESAMTE Dokument genug Text findet. v1 hat
     * pdfbox UND pdftotext (mit/ohne Cleanup) über das ganze Dokument geprüft und nur bei
     * Fehlschlag aller Extraktoren ge-OCR't – deutlich robuster als ein Seite-1-Probe mit
     * einem einzigen Extraktor:
     *   - Bild-Deckblatt + Text-Folgeseiten würde ein Seite-1-Check fälschlich als Scan werten.
     *   - Layouts, an denen pdftotext scheitert, liest pdfbox oft problemlos.
     *
     * Reihenfolge (schnell -> gründlich, damit der Normalfall den billigen Pfad nimmt):
     *   1. Schneller Probe-Check auf Seite 1 (häufigster Fall: digitales PDF mit Text ab S.1)
     *   2. Erst wenn Seite 1 leer wirkt: Ganzdokument-pdftotext
     *   3. Zuletzt: pdfbox als zweiter Extraktor (anderes Engine, andere Stärken)
     */
    private static function checkEmbeddedText(string $filePath, int $minChars): bool {
        if (!self::isValidPdf($filePath)) {
            return false;
        }

        // 1. Schneller Probe-Check auf Seite 1
        $text = self::runTextProbe($filePath, true);
        if ($text !== null && self::countEmbeddedChars($text) >= $minChars) {
            self::cacheExtractedText($filePath, $text);
            return true;
        }

        // 2. Gegen-Probe über das gesamte Dokument (Seite 1 kann Bild/leer sein, Text folgt später)
        $fullText = self::runTextProbe($filePath, false);
        if ($fullText !== null && self::countEmbeddedChars($fullText) >= $minChars) {
            self::cacheExtractedText($filePath, $fullText);
            return true;
        }

        // 3. Zweiter Extraktor (pdfbox): liest Layouts, an denen pdftotext scheitert
        $pdfBoxText = self::runPdfBoxProbe($filePath);
        if ($pdfBoxText !== null && self::countEmbeddedChars($pdfBoxText) >= $minChars) {
            self::cacheExtractedText($filePath, $pdfBoxText);
            return true;
        }

        // Kein Extraktor fand über das gesamte Dokument genug Text -> echter Scan (OCR nötig)
        return false;
    }

    /**
     * Führt eine pdftotext-Textextraktion aus (Seite 1 oder ganzes Dokument).
     *
     * @param bool $firstPageOnly true = nur Seite 1 (schneller Probe-Check), false = ganzes Dokument
     * @return string|null Extrahierter Rohtext oder null bei Fehler/kein Extraktor verfügbar
     */
    private static function runTextProbe(string $filePath, bool $firstPageOnly): ?string {
        $config = Config::getInstance();

        // Seite-1-Probe bevorzugt pdftotext-check; Ganzdokument bevorzugt den layout-losen
        // pdftotext-raw und fällt sonst auf pdftotext (mit Layout) zurück.
        $replacements = ['[PDF-FILE]' => $filePath];
        if ($firstPageOnly && $config->isExecutableAvailable('pdftotext-check')) {
            $configKey = 'pdftotext-check';
            $replacements['[LAST-PAGE]'] = '1';
        } elseif ($config->isExecutableAvailable('pdftotext-raw')) {
            $configKey = 'pdftotext-raw';
        } elseif ($config->isExecutableAvailable('pdftotext')) {
            $configKey = 'pdftotext';
        } else {
            return null;
        }

        // Vorab exklusiv angelegt (0600): pdftotext schreibt den Dokumenttext hinein
        $tempFile = TempPath::file('pdf_check', 'txt');
        $command = $config->buildCommand($configKey, $replacements + ['[TEXT-FILE]' => $tempFile]);
        if ($command === null) {
            File::delete($tempFile);
            return null;
        }

        return self::runIntoTempFile($command, $tempFile, $firstPageOnly ? ToolTimeout::PAGE : ToolTimeout::forSize($filePath));
    }

    /**
     * Fuehrt ein Kommando aus, das in die vorab angelegte Temp-Datei schreibt,
     * liest sie und loescht sie - auch bei Fehlschlag.
     *
     * @return string|null Inhalt der Datei oder null bei Fehler
     */
    private static function runIntoTempFile(string $command, string $tempFile, float $timeout): ?string {
        try {
            $output = [];
            $returnCode = 0;
            Shell::executeShellCommand($command, $output, $returnCode, timeout: $timeout);

            return $returnCode === 0 ? File::read($tempFile) : null;
        } finally {
            File::delete($tempFile);
        }
    }

    /**
     * Führt eine pdfbox-Textextraktion (Java) als zweiten Extraktor aus.
     *
     * Fehlertolerant: ist Java/pdfbox nicht verfügbar, wird null zurückgegeben und der
     * Aufrufer verlässt sich auf die pdftotext-Ergebnisse.
     *
     * @return string|null Extrahierter Rohtext oder null bei Fehler/nicht verfügbar
     */
    private static function runPdfBoxProbe(string $filePath): ?string {
        $config = Config::getInstance();
        // Der Config-Eintrag existiert auch dann, wenn die JAR nicht auffindbar war –
        // dann ist 'path' null. Deshalb den aufgelösten Pfad prüfen, nicht nur den Eintrag.
        if ($config->getShellExecutable('java') === null || $config->getJavaExecutablePath('pdfbox') === '') {
            return null;
        }

        $tempFile = TempPath::file('pdf_check_box', 'txt');
        $command = $config->buildJavaCommand('pdfbox', [
            '[INPUT]' => $filePath,
            '[OUTPUT]' => $tempFile,
        ]);

        if ($command === null) {
            File::delete($tempFile);
            return null;
        }

        return self::runIntoTempFile($command, $tempFile, ToolTimeout::forSize($filePath));
    }

    /**
     * Text je Seite aus der Ausgabe von pdftotext. Jede Seite endet mit einem
     * Seitenvorschub, auch die letzte: der abschließende ist keine weitere Seite.
     *
     * @return list<string> in Seitenreihenfolge, ohne die Seitenvorschübe
     */
    public static function textPages(string $text): array {
        return explode("\f", str_ends_with($text, "\f") ? substr($text, 0, -1) : $text);
    }

    /**
     * Zählt die Nicht-Whitespace-Zeichen eines extrahierten Textes.
     */
    public static function countEmbeddedChars(string $text): int {
        return strlen(preg_replace('/\s+/', '', $text) ?? '');
    }

    /**
     * Merkt sich den beim Check extrahierten Text - nur für das zuletzt
     * geprüfte Dokument.
     */
    private static function cacheExtractedText(string $filePath, string $text): void {
        $identity = self::fileIdentity($filePath);
        self::$extractedTextCache = trim($text) !== '' && $identity !== null ? [$identity => $text] : [];
    }

    /**
     * Schätzt ob das PDF gescannt ist (nur Bilder, kein Text).
     *
     * @deprecated seit 0.25.0, ohne Aufrufer (Scan 13.10.2026 K3-03): nur die
     *             Verneinung von {@see hasEmbeddedText()}. Ersatz:
     *             `PDFHelper::isValidPdf($f) && !PDFHelper::hasEmbeddedText($f)`.
     */
    public static function isLikelyScanned(string $filePath): bool {
        return self::isValidPdf($filePath) && !self::hasEmbeddedText($filePath);
    }

    /**
     * Text in der Reihenfolge des Content-Streams (`pdftotext -raw`), ohne
     * Nachbau der Zeilen: für Layouts, deren Wasserzeichen oder Spaltensatz
     * den Layout- und den Standardtext zerreißt. Der Schlüssel `pdftotext-raw`
     * des Katalogs meint den Standardmodus (ohne `-layout`), nicht `-raw`.
     *
     * Die Arbeitsdatei trägt Dokumenttext; sie wird auch nach einem
     * Fehlschlag gelöscht.
     *
     * @return string|null null, wenn die Datei fehlt, pdftotext fehlt oder
     *                     scheitert oder kein Text herauskommt (seit 0.34.0)
     */
    public static function contentOrderText(string $filePath): ?string {
        if ($filePath === '' || !File::exists($filePath)) {
            return null;
        }

        try {
            $textFile = TempPath::file('pdftotext', 'txt');
        } catch (Throwable $e) {
            self::logError('Arbeitsdatei für pdftotext nicht anlegbar: ' . $e->getMessage());
            return null;
        }

        try {
            $command = Config::getInstance()->buildCommand(self::CONTENT_ORDER_COMMAND, ['[PDF-FILE]' => $filePath, '[TEXT-FILE]' => $textFile]);
            if ($command === null) {
                self::logDebug(self::CONTENT_ORDER_COMMAND . ' ist nicht konfiguriert');
                return null;
            }

            $output = [];
            $returnCode = 0;
            if (!Shell::executeShellCommand($command . ' 2>/dev/null', $output, $returnCode, timeout: ToolTimeout::forSize($filePath)) || $returnCode !== 0) {
                return null;
            }

            $text = File::read($textFile);

            return trim($text) !== '' ? $text : null;
        } finally {
            if (File::exists($textFile)) {
                File::delete($textFile);
            }
        }
    }

    /**
     * Unsichtbarer Text über einem Seitenbild - die Bauform jeder
     * OCR-Textebene (Rendermodus 3 über dem Scan), unabhängig vom Erzeuger.
     * Ein digitales PDF zeichnet sichtbaren Text (fill_text), auch wenn es ein
     * Hintergrundbild trägt. Liest die Zeichenoperationen der Seite
     * (`mutool trace`).
     *
     * @return bool false auch, wenn mutool fehlt oder scheitert (seit 0.34.0)
     */
    public static function hasInvisibleTextOverImage(string $filePath, int $page = 1): bool {
        $command = Config::getInstance()->buildCommand(self::TRACE_PAGE_COMMAND, ['[PDF-FILE]' => $filePath, '[PAGE]' => (string) $page]);
        if ($command === null) {
            return false;
        }

        $output = [];
        $returnCode = 0;
        if (!Shell::executeShellCommand($command . ' 2>/dev/null', $output, $returnCode, timeout: ToolTimeout::PROBE) || $returnCode !== 0) {
            return false;
        }
        $trace = implode("\n", $output);

        return str_contains($trace, '<fill_image') && str_contains($trace, '<ignore_text')
            && preg_match('/<(?:fill|stroke|clip|clip_stroke)_text\b/', $trace) !== 1;
    }

    /**
     * Versucht die Sprache aus den PDF-Metadaten zu erkennen.
     *
     * Prüft das "Language"-Tag aus pdfinfo. Gibt ein Tesseract-kompatibles
     * Sprachkürzel zurück (z.B. 'deu', 'eng', 'fra') oder null.
     *
     * @return string|null Tesseract-Sprachkürzel oder null
     */
    public static function detectLanguage(string $filePath): ?string {
        $metadata = self::getMetadata($filePath);
        $language = $metadata['Language'] ?? null;

        if ($language === null || trim($language) === '') {
            return null;
        }

        // ISO 639-1 (2-stellig) oder ISO 639-2 (3-stellig) zu Tesseract-Kürzel
        $language = strtolower(trim($language));
        $map = [
            'de' => 'deu',
            'deu' => 'deu',
            'ger' => 'deu',
            'german' => 'deu',
            'deutsch' => 'deu',
            'en' => 'eng',
            'eng' => 'eng',
            'english' => 'eng',
            'fr' => 'fra',
            'fra' => 'fra',
            'fre' => 'fra',
            'french' => 'fra',
            'es' => 'spa',
            'spa' => 'spa',
            'spanish' => 'spa',
            'it' => 'ita',
            'ita' => 'ita',
            'italian' => 'ita',
            'nl' => 'nld',
            'nld' => 'nld',
            'dut' => 'nld',
            'dutch' => 'nld',
            'pt' => 'por',
            'por' => 'por',
            'portuguese' => 'por',
            'pl' => 'pol',
            'pol' => 'pol',
            'polish' => 'pol',
            'ru' => 'rus',
            'rus' => 'rus',
            'russian' => 'rus',
            'tr' => 'tur',
            'tur' => 'tur',
            'turkish' => 'tur',
        ];

        return $map[$language] ?? null;
    }

    /**
     * Gibt die PDF-Version zurück (z.B. "1.4", "1.7").
     */
    public static function getPdfVersion(string $filePath): ?string {
        if (!self::isValidPdf($filePath)) {
            return null;
        }

        $header = File::readPartial($filePath, 8);
        if ($header === false) {
            return null;
        }

        if (preg_match('/%PDF-(\d+\.\d+)/', $header, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Gibt die Seitengröße einer bestimmten Seite zurück (CropBox, mit der
     * Anzeigedrehung der Seite).
     *
     * @param string $filePath Pfad zur PDF-Datei
     * @param int $pageNumber Seitennummer (1-basiert, Standard: 1)
     * @return PageSize|null Die Seitengröße oder null bei Fehler, auch wenn es die Seite nicht gibt
     */
    public static function getPageSize(string $filePath, int $pageNumber = 1): ?PageSize {
        if (!self::isValidPdf($filePath)) {
            return null;
        }

        // Ohne -f/-l nennt pdfinfo nur die erste Seite
        $command = Config::getInstance()->buildCommand('pdfinfo', [
            '[PDF-FILE]' => $filePath,
        ], ['-f', (string) $pageNumber, '-l', (string) $pageNumber]);
        if ($command === null) {
            return null;
        }

        $output = [];
        $returnCode = 0;
        Shell::executeShellCommand($command, $output, $returnCode, timeout: ToolTimeout::PROBE);

        return $returnCode === 0 ? self::parsePageSizes($output)[$pageNumber] ?? null : null;
    }

    /**
     * Seitengrößen aus `pdfinfo -f <Seite> -l <Seite>`: "Page    1 size:  595 x 842 pts (A4)"
     * und "Page    1 rot:   90"; die Drehung kommt erst nach der Größe, deshalb zwei Durchgänge.
     *
     * @param array<int, string> $lines
     * @return array<int, PageSize> nach Seitennummer (1-basiert)
     */
    private static function parsePageSizes(array $lines): array {
        $dimensions = [];
        $rotations = [];
        foreach ($lines as $line) {
            if (preg_match('/^Page\s+(\d+)\s+size:\s*([0-9.]+)\s*x\s*([0-9.]+)\s*pts/i', $line, $matches)) {
                $dimensions[(int) $matches[1]] = [(float) $matches[2], (float) $matches[3]];
            } elseif (preg_match('/^Page\s+(\d+)\s+rot:\s*(\d+)/i', $line, $matches)) {
                $rotations[(int) $matches[1]] = (int) $matches[2];
            }
        }

        $sizes = [];
        foreach ($dimensions as $pageNum => [$widthPt, $heightPt]) {
            $sizes[$pageNum] = new PageSize(
                widthPt: $widthPt,
                heightPt: $heightPt,
                pageNumber: $pageNum,
                rotation: $rotations[$pageNum] ?? 0,
            );
        }

        return $sizes;
    }

    /**
     * Gibt die Seitengrößen aller Seiten zurück.
     *
     * Nutzt pdfinfo -l für seitenweise Metadaten (nur wenn pdfinfo verfügbar).
     * Das ist die CropBox, die sichtbare Seite. Gerastert wird ohne -cropbox
     * die MediaBox, die beliebig größer sein kann: Für Prüfungen vor dem
     * Rastern {@see getAllPageBoxes()} und {@see PageBoxes::largest()} nehmen.
     *
     * @return array<int, PageSize> Array mit PageSize-Objekten, indiziert nach Seitennummer (1-basiert)
     */
    public static function getAllPageSizes(string $filePath): array {
        if (!self::isValidPdf($filePath)) {
            return [];
        }

        $config = Config::getInstance();

        $pageCount = self::getPageCount($filePath);
        if ($pageCount === 0) {
            return [];
        }

        // pdfinfo -l N gibt detaillierte Info pro Seite
        $command = $config->buildCommand('pdfinfo', [
            '[PDF-FILE]' => $filePath,
        ], ['-l', (string) $pageCount]);
        if ($command === null) {
            return [];
        }

        $output = [];
        $returnCode = 0;
        Shell::executeShellCommand($command, $output, $returnCode, timeout: ToolTimeout::PROBE);

        if ($returnCode !== 0) {
            return [];
        }

        $sizes = self::parsePageSizes($output);

        // Fallback auf Standard-Seitengröße wenn keine seitenweisen Daten
        if (empty($sizes)) {
            $defaultSize = PageSize::fromPdfInfoString(self::getMetadata($filePath)['Page size'] ?? '');
            if ($defaultSize !== null) {
                for ($i = 1; $i <= $pageCount; $i++) {
                    $sizes[$i] = new PageSize(
                        widthPt: $defaultSize->widthPt,
                        heightPt: $defaultSize->heightPt,
                        pageNumber: $i
                    );
                }
            }
        }

        return $sizes;
    }

    /**
     * MediaBox und CropBox je Seite (`pdfinfo -box`), seit 0.32.1.
     *
     * {@see getAllPageSizes()} liefert die CropBox; pdftoppm rastert ohne
     * -cropbox aber die MediaBox. Für Seitenmaß-Prüfungen vor dem Rastern
     * {@see PageBoxes::largest()} nehmen - die Rasterwege des Pakets tun das
     * über {@see RasterLimit}. Liest jede Datei, die pdfinfo öffnet, auch ohne
     * Endung .pdf (der Tesseract-Reader nimmt PDFs am Dateikopf an).
     *
     * @param int $firstPage Erste Seite (1-basiert)
     * @param int $lastPage Letzte Seite; 0 oder hinter dem Ende = bis zur letzten
     * @return array<int, PageBoxes> jede Seite des Bereichs, nach Seitennummer (1-basiert);
     *         leer, wenn pdfinfo scheitert oder für eine Seite des Bereichs keine
     *         lesbaren Boxen nennt - dann ist nichts über die Seitenmaße bekannt
     */
    public static function getAllPageBoxes(string $filePath, int $firstPage = 1, int $lastPage = 0): array {
        if ($firstPage < 1 || ($lastPage > 0 && $lastPage < $firstPage) || !File::exists($filePath) || !File::isReadable($filePath)) {
            return [];
        }

        $command = Config::getInstance()->buildCommand('pdfinfo', [
            '[PDF-FILE]' => $filePath,
        ], ['-box', '-f', (string) $firstPage, '-l', (string) ($lastPage > 0 ? $lastPage : self::PDFINFO_LAST_PAGE)]);
        if ($command === null) {
            return [];
        }

        $output = [];
        $returnCode = 0;
        Shell::executeShellCommand($command, $output, $returnCode, timeout: ToolTimeout::PROBE);
        if ($returnCode !== 0) {
            return [];
        }

        // "Pages: 3", "Page    1 rot:   90" und
        // "Page    1 MediaBox:      0.00     0.00  9000.00  9000.00" (%8.2f, nie Exponent);
        // pdfinfo schreibt erst Größe und Drehung aller Seiten, danach die Boxen.
        $pageCount = 0;
        $rotations = [];
        $boxes = [];
        foreach ($output as $line) {
            if (preg_match('/^Pages:\s*(\d+)\s*$/', $line, $matches)) {
                $pageCount = (int) $matches[1];
            } elseif (preg_match('/^Page\s+(\d+)\s+rot:\s*(\d+)\s*$/', $line, $matches)) {
                $rotations[(int) $matches[1]] = (int) $matches[2];
            } elseif (preg_match('/^Page\s+(\d+)\s+(MediaBox|CropBox):\s*(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s*$/', $line, $matches)) {
                $boxes[(int) $matches[1]][$matches[2]] = [
                    min((float) $matches[3], (float) $matches[5]),
                    min((float) $matches[4], (float) $matches[6]),
                    max((float) $matches[3], (float) $matches[5]),
                    max((float) $matches[4], (float) $matches[6]),
                ];
            }
        }

        $lastPage = $lastPage > 0 ? min($lastPage, $pageCount) : $pageCount;
        if ($lastPage < $firstPage) {
            return [];
        }

        $result = [];
        for ($page = $firstPage; $page <= $lastPage; $page++) {
            // Unlesbare Maße (inf, nan) oder eine fehlende Box: lieber nichts als eine Lücke
            if (!isset($boxes[$page]['MediaBox'], $boxes[$page]['CropBox'])) {
                self::logWarning('pdfinfo nennt keine lesbaren Seitenboxen', ['path' => $filePath, 'page' => $page]);
                return [];
            }
            $rotation = $rotations[$page] ?? 0;
            $media = $boxes[$page]['MediaBox'];
            $crop = $boxes[$page]['CropBox'];
            // Raender der CropBox in der MediaBox: links, unten, rechts, oben
            $gaps = [$crop[0] - $media[0], $crop[1] - $media[1], $media[2] - $crop[2], $media[3] - $crop[3]];
            [$cropLeft, $cropTop] = match ($rotation) {
                90 => [$gaps[1], $gaps[0]],
                180 => [$gaps[2], $gaps[1]],
                270 => [$gaps[3], $gaps[2]],
                default => [$gaps[0], $gaps[3]],
            };
            $result[$page] = new PageBoxes(
                pageNumber: $page,
                mediaBox: new PageSize($media[2] - $media[0], $media[3] - $media[1], $page, $rotation),
                cropBox: new PageSize($crop[2] - $crop[0], $crop[3] - $crop[1], $page, $rotation),
                rotation: $rotation,
                cropLeftPt: $cropLeft,
                cropTopPt: $cropTop,
            );
        }

        return $result;
    }

    /**
     * Prüft ob das PDF ein bestimmtes Format hat.
     *
     * @param string $filePath Pfad zur PDF-Datei
     * @param PaperFormat|string $format Format-Enum oder String (z.B. "A4", "letter")
     * @param int $pageNumber Seitennummer (1-basiert, Standard: 1)
     * @param float $tolerancePt Toleranz in Points (Standard: 5.0 ≈ 1.8mm)
     */
    public static function isFormat(string $filePath, PaperFormat|string $format, int $pageNumber = 1, float $tolerancePt = 5.0): bool {
        $pageSize = self::getPageSize($filePath, $pageNumber);
        if ($pageSize === null) {
            return false;
        }
        return $pageSize->isFormat($format, $tolerancePt);
    }

    /**
     * Erkennt automatisch das Papierformat einer Seite.
     *
     * @param string $filePath Pfad zur PDF-Datei
     * @param int $pageNumber Seitennummer (1-basiert, Standard: 1)
     * @param float $tolerancePt Toleranz in Points
     * @return PaperFormat|null Das erkannte Format oder null
     */
    public static function detectFormat(string $filePath, int $pageNumber = 1, float $tolerancePt = 5.0): ?PaperFormat {
        $pageSize = self::getPageSize($filePath, $pageNumber);
        if ($pageSize === null) {
            return null;
        }
        return $pageSize->detectFormat($tolerancePt);
    }

    /**
     * Wählt einen Start-PSM (Page Segmentation Mode) für die OCR gescannter Seiten anhand
     * der Seitengröße (v1-Parität, file_converter: A4 -> Standard-PSM, abweichende Größen -> 12).
     *
     * Nicht-A4-Scans (Endlospapier, Quer-/Sonderformate) sind häufiger mehrspaltig oder
     * gedreht; PSM 12 (Sparse Text + OSD) trifft solche Layouts besser als der Block-Auto-Modus.
     * A4 und unbekannte Seitengrößen behalten bewusst den konfigurierten Default, damit der
     * häufigste Fall unverändert bleibt.
     *
     * @param int $defaultPsm Konfigurierter Standard-PSM (für A4/unbekannt)
     */
    public static function suggestScanPsm(string $filePath, int $defaultPsm): int {
        $pageSize = self::getPageSize($filePath, 1);
        if ($pageSize === null) {
            return $defaultPsm;
        }
        return $pageSize->isFormat(PaperFormat::A4) ? $defaultPsm : 12;
    }

    /**
     * Prüft ob das PDF im Landscape-Format ist.
     *
     * @param string $filePath Pfad zur PDF-Datei
     * @param int $pageNumber Seitennummer (1-basiert, Standard: 1)
     */
    public static function isLandscape(string $filePath, int $pageNumber = 1): bool {
        $pageSize = self::getPageSize($filePath, $pageNumber);
        return $pageSize?->isLandscape() ?? false;
    }

    /**
     * Prüft ob das PDF im Portrait-Format ist.
     *
     * @param string $filePath Pfad zur PDF-Datei
     * @param int $pageNumber Seitennummer (1-basiert, Standard: 1)
     */
    public static function isPortrait(string $filePath, int $pageNumber = 1): bool {
        $pageSize = self::getPageSize($filePath, $pageNumber);
        return $pageSize?->isPortrait() ?? false;
    }

    /**
     * Prüft ob alle Seiten das gleiche Format haben.
     *
     * @param float $tolerancePt Toleranz in Points
     */
    public static function hasUniformPageSize(string $filePath, float $tolerancePt = 5.0): bool {
        $sizes = self::getAllPageSizes($filePath);
        if (count($sizes) <= 1) {
            return true;
        }

        $firstSize = reset($sizes);
        foreach ($sizes as $size) {
            if (
                abs($size->widthPt - $firstSize->widthPt) > $tolerancePt ||
                abs($size->heightPt - $firstSize->heightPt) > $tolerancePt
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Gibt eine lesbare Beschreibung des PDF-Formats zurück.
     *
     * @deprecated seit 0.25.0, ohne Aufrufer (Scan 13.10.2026 K3-03). Ersatz:
     *             `PDFHelper::getPageSize($f, $page)?->description()`.
     *
     * @param string $filePath Pfad zur PDF-Datei
     * @param int $pageNumber Seitennummer (1-basiert, Standard: 1)
     */
    public static function getFormatDescription(string $filePath, int $pageNumber = 1): string {
        $pageSize = self::getPageSize($filePath, $pageNumber);
        return $pageSize?->description() ?? 'Unbekannt';
    }

    /**
     * Rendert eine einzelne PDF-Seite als PNG-Bild.
     *
     * Nutzt pdftoppm für die Konvertierung. Die Ausgabedatei wird automatisch
     * generiert wenn kein outputPath angegeben wird.
     *
     * Seit 0.32.1 bekommt das Bild höchstens {@see RasterLimit::maxPixels()}
     * Pixel: Wäre die Seite mit $dpi größer (gemessen an der größeren von
     * MediaBox und CropBox), wird sie mit entsprechend geringerer Auflösung
     * gerastert; sind ihre Maße nicht lesbar, gar nicht.
     *
     * @param string $filePath Pfad zur PDF-Datei
     * @param int $pageNumber Seitennummer (1-basiert, Standard: 1)
     * @param int $dpi Auflösung in DPI (Standard: 72 für Vorschau, 150 für bessere Qualität)
     * @param string|null $outputPath Optionaler Ausgabepfad (ohne Extension)
     * @param bool $cropBox Nur die sichtbare Seite (CropBox, wie ein Betrachter sie zeigt) statt
     *                      der MediaBox rastern (seit 0.32.1; Vorgabe wie bisher die MediaBox,
     *                      deren Koordinaten auch pdftotext -bbox nutzt)
     * @return string|null Pfad zur PNG-Datei oder null bei Fehler
     */
    public static function renderPageToImage(
        string $filePath,
        int $pageNumber = 1,
        int $dpi = 72,
        ?string $outputPath = null,
        bool $cropBox = false
    ): ?string {
        if (!self::isValidPdf($filePath)) {
            self::logError('Ungültige PDF-Datei', ['path' => $filePath]);
            return null;
        }

        $config = Config::getInstance();
        if (
            $config->getShellExecutable('pdftoppm-page') === null
            && $config->getShellExecutable('pdftoppm') === null
        ) {
            self::logError('pdftoppm ist nicht konfiguriert oder nicht verfügbar');
            return null;
        }

        // Seitenzahl prüfen
        $pageCount = self::getPageCount($filePath);
        if ($pageNumber < 1 || $pageNumber > $pageCount) {
            self::logError('Ungültige Seitennummer', [
                'page' => $pageNumber,
                'totalPages' => $pageCount,
            ]);
            return null;
        }

        // Pixelgrenze: eine übergroße MediaBox hinter einer A4-CropBox kostete sonst Gigabytes
        $rasterDpi = RasterLimit::dpiFor($filePath, $dpi, $pageNumber, $pageNumber);
        if ($rasterDpi === null) {
            self::logError('Seite wird nicht gerastert (Seitenmaße nicht lesbar oder zu groß)', ['path' => $filePath, 'page' => $pageNumber]);
            return null;
        }

        // Ausgabepfad generieren: ohne Vorgabe eine vorab exklusiv angelegte
        // Datei (0600), in die pdftoppm -singlefile das Seitenbild schreibt
        $outputPrefix = $outputPath ?? substr(TempPath::file('pdf_preview', 'png'), 0, -4);

        // Versuche zuerst pdftoppm-page (Einzelseiten-Modus)
        $command = $config->buildCommand('pdftoppm-page', [
            '[DPI]' => RasterLimit::format($rasterDpi),
            '[PAGE]' => (string) $pageNumber,
            '[PDF-FILE]' => $filePath,
            '[OUTPUT-PREFIX]' => $outputPrefix,
        ], $cropBox ? ['-cropbox'] : []);

        if ($command === null) {
            self::logError('Konnte pdftoppm-page Befehl nicht erstellen');
            if ($outputPath === null) {
                File::delete($outputPrefix . '.png');
            }
            return null;
        }

        $output = [];
        $returnCode = 0;
        if (!Shell::executeShellCommand($command, $output, $returnCode, timeout: ToolTimeout::PAGE) || $returnCode !== 0) {
            self::logError('pdftoppm fehlgeschlagen', [
                'returnCode' => $returnCode,
                'output' => implode("\n", $output),
            ]);
            // Nach einem Abbruch kein halbes Bild liegen lassen (bei eigenem
            // Ausgabepfad entsteht es unter Umständen gar nicht erst)
            if (File::exists($outputPrefix . '.png')) {
                File::delete($outputPrefix . '.png');
            }
            return null;
        }

        // pdftoppm mit -singlefile erzeugt: {prefix}.png
        $outputFile = $outputPrefix . '.png';
        if (!File::exists($outputFile)) {
            self::logError('Vorschau-Bild wurde nicht erstellt', ['path' => $outputFile]);
            return null;
        }

        self::logDebug('PDF-Seite gerendert', [
            'input' => $filePath,
            'page' => $pageNumber,
            'output' => $outputFile,
            'dpi' => $rasterDpi,
        ]);

        return $outputFile;
    }

    /**
     * Rendert eine PDF-Seite als Base64-kodiertes PNG.
     *
     * Praktisch für API-Responses ohne temporäre Dateien. Pixelgrenze wie
     * {@see renderPageToImage()}.
     *
     * @param string $filePath Pfad zur PDF-Datei
     * @param int $pageNumber Seitennummer (1-basiert, Standard: 1)
     * @param int $dpi Auflösung in DPI (Standard: 72)
     * @param bool $cropBox Nur die sichtbare Seite (CropBox) rastern, seit 0.32.1
     * @return string|null Base64-kodierter PNG-String oder null bei Fehler
     */
    public static function renderPageToBase64(
        string $filePath,
        int $pageNumber = 1,
        int $dpi = 72,
        bool $cropBox = false
    ): ?string {
        $imagePath = self::renderPageToImage($filePath, $pageNumber, $dpi, null, $cropBox);
        if ($imagePath === null) {
            return null;
        }

        try {
            $imageData = File::read($imagePath);
            return base64_encode($imageData);
        } finally {
            // Temporäre Datei aufräumen
            if (str_starts_with($imagePath, Platform::getTempDirectory())) {
                File::delete($imagePath);
            }
        }
    }
}
