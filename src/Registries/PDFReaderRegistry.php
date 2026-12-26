<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFReaderRegistry.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Registries;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use ERRORToolkit\Traits\ErrorLog;
use Generator;
use InvalidArgumentException;
use PDFToolkit\Config\Config;
use PDFToolkit\Contracts\PDFReaderInterface;
use PDFToolkit\Entities\PDFDocument;
use PDFToolkit\Enums\PDFReaderType;
use PDFToolkit\Helper\{PDFHelper, PDFPageHelper, PDFRedactHelper, PDFSplitHelper, RasterLimit, TempPath, TextQualityAnalyzer};
use PDFToolkit\Readers\TesseractReader;

/**
 * Registry für PDF-Reader (Singleton).
 *
 * Lädt automatisch alle Reader aus dem Readers-Verzeichnis
 * und stellt sie nach Priorität sortiert zur Verfügung.
 *
 * Verwendung:
 * ```php
 * $registry = PDFReaderRegistry::getInstance();
 * $document = $registry->extractText('/path/to/file.pdf');
 * ```
 */
final class PDFReaderRegistry {
    use ErrorLog;

    /**
     * So viele gescheiterte OCR-Läufe je Dokument, dann gelten die übrigen Seiten als
     * nicht lesbar. Reicht, um eine einzelne Seite unter 1000 einzukreisen; scheitert
     * jede (Sprachdaten fehlen), bliebe es sonst bei zwei Läufen je Seite.
     */
    private const int MAX_FAILED_OCR_RUNS = 12;

    private static ?self $instance = null;

    /** @var class-string<PDFReaderInterface>[] Entdeckte Reader-Klassen (sortiert nach Priorität) */
    private array $readerClasses = [];

    /** @var array<string, PDFReaderInterface|null> Lazy-geladene Reader-Instanzen (null = nicht verfügbar) */
    private array $readerInstances = [];

    private bool $loaded = false;

    /**
     * Privater Konstruktor für Singleton-Pattern.
     */
    private function __construct() {
        $this->discoverReaders();
    }

    /**
     * Gibt die Singleton-Instanz zurück.
     */
    public static function getInstance(): self {
        if (self::$instance === null) {
            self::$instance = new self;
        }
        return self::$instance;
    }

    /**
     * Setzt die Singleton-Instanz zurück (nur für Tests).
     */
    public static function resetInstance(): void {
        self::$instance = null;
    }

    /**
     * Entdeckt alle Reader-Klassen (ohne Instanziierung).
     *
     * Nur die Klassennamen werden gesammelt und nach Priorität sortiert.
     * Die eigentliche Instanziierung und Verfügbarkeitsprüfung erfolgt
     * lazy beim ersten Zugriff auf einen Reader.
     */
    private function discoverReaders(): void {
        if ($this->loaded) {
            return;
        }

        $readersDir = dirname(__DIR__) . '/Readers';

        if (!Folder::exists($readersDir)) {
            $this->logWarning("Readers directory not found: $readersDir");
            $this->loaded = true;
            return;
        }

        foreach (Folder::findByPattern($readersDir, '*.php') as $file) {
            $className = $this->getClassFromFile($file);
            if ($className && is_subclass_of($className, PDFReaderInterface::class)) {
                $this->readerClasses[] = $className;
            }
        }

        // Nach Priorität sortieren (statische Methode, keine Instanziierung nötig)
        usort($this->readerClasses, fn ($a, $b) => $a::getPriority() <=> $b::getPriority());

        $this->loaded = true;
        $this->logInfo("Discovered " . count($this->readerClasses) . " PDF reader classes");
    }

    /**
     * Gibt eine Reader-Instanz zurück (lazy-loaded mit Verfügbarkeitsprüfung).
     *
     * @param class-string<PDFReaderInterface> $className
     * @return PDFReaderInterface|null null wenn nicht verfügbar
     */
    private function getReaderInstance(string $className): ?PDFReaderInterface {
        if (array_key_exists($className, $this->readerInstances)) {
            return $this->readerInstances[$className];
        }

        try {
            $reader = new $className;
            if ($reader->isAvailable()) {
                $this->readerInstances[$className] = $reader;
                $this->logDebug("Loaded PDF reader: " . $className::getType()->value);
                return $reader;
            } else {
                $this->readerInstances[$className] = null;
                $this->logDebug("PDF reader not available: " . $className::getType()->value);
                return null;
            }
        } catch (\Throwable $e) {
            $this->readerInstances[$className] = null;
            $this->logWarning("Failed to load PDF reader $className: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Ermittelt den Klassennamen aus einer PHP-Datei.
     */
    private function getClassFromFile(string $file): ?string {
        $basename = basename($file, '.php');
        $className = "PDFToolkit\\Readers\\$basename";

        if (class_exists($className)) {
            return $className;
        }

        return null;
    }

    /**
     * Gibt alle verfügbaren Reader als Generator zurück (nach Priorität sortiert, lazy-loaded).
     *
     * @return Generator<PDFReaderInterface>
     */
    public function getReaders(): Generator {
        foreach ($this->readerClasses as $className) {
            $reader = $this->getReaderInstance($className);
            if ($reader !== null) {
                yield $reader;
            }
        }
    }

    /**
     * Gibt alle verfügbaren Reader als Array zurück (indiziert nach Typ).
     *
     * @return array<string, PDFReaderInterface>
     */
    public function getAvailableReaders(): array {
        $result = [];
        foreach ($this->readerClasses as $className) {
            $reader = $this->getReaderInstance($className);
            if ($reader !== null) {
                $result[$reader::getType()->value] = $reader;
            }
        }
        return $result;
    }

    /**
     * Gibt nur Reader zurück, die für Text-PDFs geeignet sind.
     *
     * Filtert zuerst nach statischer Typ-Information (keine Instanziierung nötig),
     * dann lazy-loaded die passenden Reader-Instanzen.
     *
     * @return Generator<PDFReaderInterface>
     */
    public function getTextPdfReaders(): Generator {
        foreach ($this->readerClasses as $className) {
            if (!$className::supportsTextPdfs()) {
                continue;
            }
            $reader = $this->getReaderInstance($className);
            if ($reader !== null) {
                yield $reader;
            }
        }
    }

    /**
     * Gibt nur Reader zurück, die für gescannte PDFs (OCR) geeignet sind.
     *
     * Filtert zuerst nach statischer Typ-Information (keine Instanziierung nötig),
     * dann lazy-loaded die passenden Reader-Instanzen.
     *
     * @return Generator<PDFReaderInterface>
     */
    public function getScannedPdfReaders(): Generator {
        foreach ($this->readerClasses as $className) {
            if (!$className::supportsScannedPdfs()) {
                continue;
            }
            $reader = $this->getReaderInstance($className);
            if ($reader !== null) {
                yield $reader;
            }
        }
    }

    /**
     * Gibt einen Reader nach Typ zurück (lazy-loaded).
     */
    public function getByType(PDFReaderType $type): ?PDFReaderInterface {
        foreach ($this->readerClasses as $className) {
            if ($className::getType() === $type) {
                return $this->getReaderInstance($className);
            }
        }
        return null;
    }

    /**
     * Versucht, Text aus einer PDF zu extrahieren.
     * Probiert alle Reader der Reihe nach durch.
     * OCR wird nur verwendet, wenn kein eingebetteter Text vorhanden ist
     * oder wenn die Textqualität unter einem Schwellwert liegt.
     *
     * Trägt nur ein Teil der Seiten Text (Anschreiben vor einem Scan), liest die OCR
     * seit 0.44.0 die übrigen nach: Der Text enthält alle Seiten in ihrer Reihenfolge,
     * je mit Seitenvorschub beendet, isScanned ist dann true und der Reader bleibt
     * pdftotext. Das gilt nicht mit 'preferredReader' und wenn PDFBox den Text liefert.
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @param array<string, mixed> $options Optionen:
     *   - 'language': Sprache für OCR (z.B. 'deu+eng')
     *   - 'forceOcr': OCR erzwingen auch bei Text-PDFs (Standard: false)
     *   - 'qualityCheck': Qualitätsprüfung aktivieren (Standard: Config)
     *   - 'qualityThreshold': Schwellwert für OCR-Fallback (Standard: 60)
     *   - 'layout': Layout-Modus für pdftotext (Standard: true)
     *   - 'preferredReader': PDFReaderType – diesen Reader bevorzugt verwenden.
     *                        Bei Erfolg wird sofort das Ergebnis zurückgegeben.
     *                        Bei Fehler/nicht verfügbar: normaler Ablauf als Fallback.
     * @return PDFDocument Ohne Text sagt {@see PDFDocument::ocrFailed()}, ob die Texterkennung
     *                     scheiterte oder das Dokument keine Schrift trägt; mit Text nennt
     *                     {@see PDFDocument::unreadPages()} Seiten, die sich nicht nachlesen ließen
     * @throws InvalidArgumentException wenn die Datei nicht existiert
     */
    public function extractText(string $pdfPath, array $options = []): PDFDocument {
        if (!File::exists($pdfPath)) {
            self::logErrorAndThrow(InvalidArgumentException::class, "PDF-Datei existiert nicht: $pdfPath");
        }

        // Bevorzugten Reader zuerst versuchen
        $preferredResult = $this->tryPreferredReader($pdfPath, $options);
        if ($preferredResult !== null) {
            return $preferredResult;
        }

        $forceOcr = $options['forceOcr'] ?? false;
        $qualityCheck = $options['qualityCheck'] ?? $this->getQualityCheckSetting();
        $qualityThreshold = $options['qualityThreshold'] ?? $this->getQualityThresholdSetting();

        $ocrFailed = false;

        // Prüfen ob das PDF eingebetteten Text hat
        $hasEmbeddedText = PDFHelper::hasEmbeddedText($pdfPath);

        if ($hasEmbeddedText && !$forceOcr) {
            // PDF hat eingebetteten Text -> nur Text-Reader verwenden (kein OCR)
            $this->logDebug("PDF has embedded text, using text readers only");

            $textResult = $this->extractWithTextReaders($pdfPath, $options);

            if ($textResult !== null) {
                $withoutText = $this->pagesWithoutText($textResult);
                // Qualitätsprüfung durchführen wenn aktiviert
                if ($qualityCheck && $textResult->hasText()) {
                    $language = $options['language'] ?? Config::getInstance()->getConfig('PDFSettings', 'tesseract_lang') ?? 'deu+eng';
                    $qualityScore = TextQualityAnalyzer::calculateQualityScore($textResult->text, $language);

                    $this->logDebug("Text quality score: " . round($qualityScore, 2) . " (threshold: $qualityThreshold)");

                    if ($qualityScore < $qualityThreshold) {
                        $this->logInfo("Text quality below threshold ($qualityScore < $qualityThreshold), trying OCR fallback");

                        // Ohne forceOcr läse OCRmyPDF nur die Scans, die Seiten mit Text fehlten
                        $ocrResult = $this->extractWithOcrReaders($pdfPath, $withoutText === [] ? $options : ['forceOcr' => true] + $options);

                        if ($ocrResult !== null && $ocrResult->hasText()) {
                            $ocrScore = TextQualityAnalyzer::calculateQualityScore($ocrResult->text, $language);
                            $this->logDebug("OCR quality score: " . round($ocrScore, 2));

                            if ($ocrScore > $qualityScore) {
                                $this->logInfo("OCR result better ($ocrScore > $qualityScore), using OCR");
                                return $ocrResult;
                            } else {
                                $this->logDebug("Original text result still better, keeping it");
                            }
                        }
                    }
                }

                return $withoutText === [] ? $textResult : $this->completeByOcr($textResult, $withoutText, $options);
            }
        } else {
            // Kein eingebetteter Text oder OCR erzwungen -> OCR verwenden
            $this->logDebug($forceOcr ? "OCR forced by option" : "PDF likely scanned, using OCR readers");

            $ocrResult = $this->extractWithOcrReaders($pdfPath, $options, $ocrFailed);
            if ($ocrResult !== null) {
                return $ocrResult;
            }
        }

        $this->logWarning(($ocrFailed ? 'OCR failed, no text from: ' : 'No reader could extract text from: ') . $pdfPath);
        return new PDFDocument(
            text: null,
            reader: null,
            isScanned: false,
            sourcePath: $pdfPath,
            metadata: $ocrFailed ? [PDFDocument::META_OCR_FAILED => true] : []
        );
    }

    /**
     * Extrahiert Text mit Text-Readern (pdftotext, pdfbox, etc.).
     *
     * @param array<string, mixed> $options
     */
    private function extractWithTextReaders(string $pdfPath, array $options): ?PDFDocument {
        foreach ($this->getTextPdfReaders() as $reader) {
            // OCR-Reader überspringen wenn Text vorhanden
            if ($reader::supportsScannedPdfs() && !$reader::supportsTextPdfs()) {
                continue;
            }

            // Reine OCR-Reader überspringen (z.B. tesseract, ocrmypdf)
            if ($reader::getType()->isOcrOnly()) {
                continue;
            }

            if (!$reader->canHandle($pdfPath)) {
                continue;
            }

            $text = $reader->extractText($pdfPath, $options);
            if ($text !== null && trim($text) !== '') {
                $this->logDebug("Text extracted with " . $reader::getType()->value);
                return new PDFDocument(
                    text: $text,
                    reader: $reader::getType(),
                    isScanned: false,
                    sourcePath: $pdfPath
                );
            }
        }

        return null;
    }

    /**
     * Extrahiert Text mit OCR-Readern (tesseract, ocrmypdf).
     *
     * Bei aktivierter Qualitätsprüfung werden OCR-Ergebnisse verglichen:
     * - Wenn der erste Reader einen ausreichenden Score liefert (>= Schwellwert),
     *   wird das Ergebnis sofort zurückgegeben (Performance).
     * - Liegt der Score unter dem Schwellwert, werden weitere Reader getestet
     *   und das beste Ergebnis zurückgegeben.
     *
     * @param array<string, mixed> $options
     * @param bool $failed Referenz: true, wenn kein OCR-Reader durchlief - ein Reader, der
     *                     nur keine Schrift fand, liefert '' und gilt als durchgelaufen
     * @param-out bool $failed
     */
    private function extractWithOcrReaders(string $pdfPath, array $options, bool &$failed = false): ?PDFDocument {
        $failed = true;
        $qualityCheck = $options['qualityCheck'] ?? $this->getQualityCheckSetting();
        $qualityThreshold = $options['qualityThreshold'] ?? $this->getQualityThresholdSetting();

        $bestResult = null;
        $bestScore = -1.0;

        foreach ($this->getScannedPdfReaders() as $reader) {
            if (!$reader->canHandle($pdfPath)) {
                continue;
            }

            $text = $reader->extractText($pdfPath, $options);
            $failed = $failed && $text === null;
            if ($text === null || trim($text) === '') {
                continue;
            }

            $result = new PDFDocument(
                text: $text,
                reader: $reader::getType(),
                isScanned: true,
                sourcePath: $pdfPath
            );

            // Ohne Qualitätsprüfung: erstes erfolgreiches Ergebnis zurückgeben (Originalverhalten)
            if (!$qualityCheck) {
                $this->logDebug("Text extracted via OCR with " . $reader::getType()->value);
                return $result;
            }

            // Mit Qualitätsprüfung: OCR-Reader vergleichen
            $language = $options['language'] ?? Config::getInstance()->getConfig('PDFSettings', 'tesseract_lang') ?? 'deu+eng';
            $score = TextQualityAnalyzer::calculateQualityScore($text, $language);
            $this->logDebug("OCR reader {$reader::getType()->value}: quality score " . round($score, 2) . ", " . strlen($text) . " bytes");

            if ($score > $bestScore) {
                $bestResult = $result;
                $bestScore = $score;
            }

            // Bei ausreichender Qualität sofort zurückgeben (kein unnötiges OCR)
            if ($score >= $qualityThreshold) {
                $this->logDebug("OCR quality above threshold ($score >= $qualityThreshold), using {$reader::getType()->value}");
                return $result;
            }
        }

        if ($bestResult !== null) {
            $this->logInfo("Best OCR result: {$bestResult->reader?->value} with score " . round($bestScore, 2));
        }

        return $bestResult;
    }

    /**
     * Seiten ohne brauchbare Textebene: ohne jedes Zeichen oder mit so wenigen, dass
     * sie zu einem Stempel auf einem Bild gehören können. "Anlage 1" auf einer Seite
     * ohne Bild ist deren ganzer Text.
     *
     * @return list<int> Seitennummern (1-basiert), leer auch, wenn sich der Text keinen Seiten zuordnen lässt
     */
    private function pagesWithoutText(PDFDocument $document): array {
        if ($document->reader !== PDFReaderType::Pdftotext || $document->text === null) {
            return [];
        }

        $pages = PDFHelper::textPages($document->text);
        $empty = [];
        $sparse = [];
        foreach ($pages as $index => $text) {
            $chars = PDFHelper::countEmbeddedChars($text);
            if ($chars === 0) {
                $empty[] = $index + 1;
            } elseif ($chars < PDFHelper::MIN_EMBEDDED_CHARS) {
                $sparse[] = $index + 1;
            }
        }
        if ($sparse !== [] && PDFRedactHelper::hasImages($document->sourcePath, $sparse)) {
            $sparse = array_filter($sparse, static fn (int $page): bool => PDFRedactHelper::hasImages($document->sourcePath, [$page]));
        } else {
            $sparse = [];
        }

        $wanted = [...$empty, ...$sparse];
        sort($wanted);
        if ($wanted !== [] && PDFHelper::getPageCount($document->sourcePath) !== count($pages)) {
            return $this->logWarningAndReturn([], "Seiten des Texts passen nicht zur Seitenzahl, keine OCR einzelner Seiten: {$document->sourcePath}");
        }

        return $wanted;
    }

    /**
     * Ergänzt den Text um Seiten, die nur ein Bild tragen.
     *
     * @param non-empty-list<int> $pages {@see pagesWithoutText()}
     * @param array<string, mixed> $options
     */
    private function completeByOcr(PDFDocument $document, array $pages, array $options): PDFDocument {
        $this->logInfo('Seiten ohne Textebene werden per OCR gelesen: ' . implode(', ', $pages) . " in {$document->sourcePath}");

        $recognized = $this->ocrPages($document->sourcePath, $pages, $options);
        $textPages = PDFHelper::textPages((string) $document->text);
        $ocrPages = [];
        foreach ($recognized as $page => $text) {
            if ($text !== null && $text !== '' && PDFHelper::countEmbeddedChars($text) >= PDFHelper::countEmbeddedChars($textPages[$page - 1])) {
                $textPages[$page - 1] = $text;
                $ocrPages[] = $page;
            }
        }
        $unread = array_keys($recognized, null, true);
        if ($unread !== []) {
            $this->logWarning('Seiten ohne Textebene nicht lesbar: ' . implode(', ', $unread) . " in {$document->sourcePath}");
        }

        return new PDFDocument(
            text: implode("\f", $textPages) . "\f",
            reader: $document->reader,
            isScanned: $ocrPages !== [],
            sourcePath: $document->sourcePath,
            metadata: array_filter([PDFDocument::META_OCR_PAGES => $ocrPages, PDFDocument::META_UNREAD_PAGES => $unread]),
        );
    }

    /**
     * Texterkennung für einzelne Seiten eines Dokuments. Für leere Seiten läuft sie nicht
     * an: Ohne Text versuchen die Reader alle Einstellungen, das dauert Sekunden je Seite.
     *
     * @param non-empty-list<int> $pages
     * @param array<string, mixed> $options
     * @return array<int, string|null> Seite -> Text, '' = keine Schrift, null = nicht lesbar
     */
    private function ocrPages(string $pdfPath, array $pages, array $options): array {
        $recognized = array_fill_keys($pages, null);
        if (RasterLimit::pageLimitError($pdfPath, count($pages)) !== null) {
            return $recognized;
        }

        $blank = $this->blankPagesOf($pdfPath, $pages);
        $printed = array_values(array_diff($pages, $blank));
        $failedRuns = 0;

        return array_replace(
            $recognized,
            array_fill_keys($blank, ''),
            $printed === [] ? [] : $this->recognizePages($pdfPath, $printed, $options, $failedRuns),
        );
    }

    /**
     * @param non-empty-list<int> $pages
     * @return list<int> die leeren unter $pages ({@see PDFPageHelper::blankPages()})
     */
    private function blankPagesOf(string $pdfPath, array $pages): array {
        $tempDir = TempPath::directory('ocr_pages');
        try {
            $pageSet = $tempDir . '/pages.pdf';
            if (!PDFSplitHelper::extractPageSet($pdfPath, $pageSet, $pages)) {
                return [];
            }

            return array_map(static fn (int $position): int => $pages[$position - 1], PDFPageHelper::blankPages($pageSet) ?? []);
        } finally {
            Folder::delete($tempDir, true);
        }
    }

    /**
     * Alle Seiten in einem Lauf: Die OCR-Reader verteilen sie auf die Kerne. Scheitert eine
     * Seite, liefern sie kein Teilergebnis; dann laufen beide Hälften für sich, bis die Seite
     * allein dasteht.
     *
     * @param non-empty-list<int> $pages
     * @param array<string, mixed> $options
     * @param int $failedRuns Referenz: gescheiterte Läufe, höchstens {@see MAX_FAILED_OCR_RUNS}
     * @return array<int, string|null> wie {@see ocrPages()}
     */
    private function recognizePages(string $pdfPath, array $pages, array $options, int &$failedRuns): array {
        if ($failedRuns < self::MAX_FAILED_OCR_RUNS) {
            $texts = $this->recognizePageSet($pdfPath, $pages, $options);
            if ($texts !== null) {
                return array_combine($pages, $texts);
            }
            $failedRuns++;
        }
        if (count($pages) === 1 || $failedRuns >= self::MAX_FAILED_OCR_RUNS) {
            return array_fill_keys($pages, null);
        }

        $recognized = [];
        foreach (array_chunk($pages, intdiv(count($pages) + 1, 2)) as $half) {
            $recognized += $this->recognizePages($pdfPath, $half, $options, $failedRuns);
        }

        return $recognized;
    }

    /**
     * @param non-empty-list<int> $pages
     * @param array<string, mixed> $options
     * @return list<string>|null Text je Seite in der Reihenfolge von $pages; null, wenn eine scheiterte
     */
    private function recognizePageSet(string $pdfPath, array $pages, array $options): ?array {
        // Privates Arbeitsverzeichnis: die Einzelseiten sind Dokumentinhalt
        $tempDir = TempPath::directory('ocr_pages');
        try {
            $pageSet = $tempDir . '/pages.pdf';
            if (!PDFSplitHelper::extractPageSet($pdfPath, $pageSet, $pages)) {
                return null;
            }

            // forceOcr: OCRmyPDF überginge sonst Seiten mit einem Stempel als Textebene
            $failed = false;
            $result = $this->extractWithOcrReaders($pageSet, ['forceOcr' => true] + $options, $failed);
            if ($result === null || $result->text === null) {
                return $failed ? null : array_fill(0, count($pages), '');
            }

            $texts = count($pages) === 1 ? [$result->text] : explode($result->reader === PDFReaderType::Tesseract ? TesseractReader::PAGE_SEPARATOR : "\f", $result->text);
            if (count($texts) === count($pages) + 1 && trim((string) end($texts)) === '') {
                // pdftotext beendet auch die letzte Seite mit einem Seitenvorschub, die Beilage von OCRmyPDF nicht
                array_pop($texts);
            }
            if (count($texts) !== count($pages)) {
                return $this->logWarningAndReturn(null, 'OCR-Text lässt sich den Seiten nicht zuordnen: ' . implode(', ', $pages) . " in {$pdfPath}");
            }

            return array_map(static fn (string $text): string => trim($text, " \n\r\t\v\0\f"), $texts);
        } finally {
            Folder::delete($tempDir, true);
        }
    }

    /**
     * Extrahiert Text mit selektivem seitenweisen OCR-Fallback.
     *
     * Kombiniert Text-Reader und OCR-Reader auf Seitenebene:
     * 1. Text-Extraktion für das gesamte Dokument
     * 2. Seitenweise Qualitätsbewertung
     * 3. Nur für Seiten mit niedriger Qualität: OCR-Fallback
     * 4. Merge der besten Ergebnisse pro Seite
     *
     * Ist mehr als die Hälfte der Seiten schlecht oder lassen sich keine Seiten
     * herauslösen ({@see PDFSplitHelper::isPageExtractionAvailable()}), liest die OCR das
     * ganze Dokument. Findet sie nichts, bleibt es beim Ergebnis von {@see extractText()}.
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @param array<string, mixed> $options Optionen (wie bei extractText)
     * @throws InvalidArgumentException wenn die Datei nicht existiert
     */
    public function extractWithSelectiveOcr(string $pdfPath, array $options = []): PDFDocument {
        if (!File::exists($pdfPath)) {
            self::logErrorAndThrow(InvalidArgumentException::class, "PDF-Datei existiert nicht: $pdfPath");
        }

        // Zuerst Text mit normalen Readern extrahieren
        $textResult = $this->extractWithTextReaders($pdfPath, $options);
        if ($textResult === null || !$textResult->hasText()) {
            // Kein Text gefunden, Fallback auf Standard-OCR
            return $this->extractText($pdfPath, array_merge($options, ['forceOcr' => true]));
        }

        $language = $options['language'] ?? Config::getInstance()->getConfig('PDFSettings', 'tesseract_lang') ?? 'deu+eng';
        $qualityThreshold = $options['qualityThreshold'] ?? $this->getQualityThresholdSetting();

        // Text in Seiten aufteilen; PDFBox liefert keine Seitenvorschübe
        $textPages = PDFHelper::textPages((string) $textResult->text);
        if (count($textPages) !== PDFHelper::getPageCount($pdfPath)) {
            $this->logDebug('Text pages do not match the page count, no selective OCR');
            return $this->extractText($pdfPath, $options);
        }

        // Seitenweise Qualitätsbewertung
        $pageScores = TextQualityAnalyzer::calculatePageQualityScores($textResult->text, $language);
        $lowQualityPages = $pageScores['lowQualityPages'];

        if (empty($lowQualityPages)) {
            $this->logDebug("All pages above quality threshold, no selective OCR needed");
            return $textResult;
        }

        if (!PDFSplitHelper::isPageExtractionAvailable()) {
            $this->logDebug("No tool to extract pages, falling back to full OCR");
            return $this->extractByFullOcr($pdfPath, $options);
        }

        $totalPages = count($pageScores['scores']);

        // Wenn mehr als 50% der Seiten schlecht sind, lohnt sich selektives OCR nicht
        if (count($lowQualityPages) > $totalPages * 0.5) {
            $this->logDebug(sprintf(
                "Too many low-quality pages (%d/%d), falling back to full OCR",
                count($lowQualityPages),
                $totalPages
            ));
            return $this->extractByFullOcr($pdfPath, $options);
        }

        $this->logInfo(sprintf(
            "Selective OCR: %d/%d pages need OCR (pages: %s)",
            count($lowQualityPages),
            $totalPages,
            implode(', ', $lowQualityPages)
        ));

        $ocrPages = [];
        $unread = [];
        $withoutText = $this->pagesWithoutText($textResult);
        foreach ($this->ocrPages($pdfPath, $lowQualityPages, $options) as $pageNum => $ocrText) {
            if ($ocrText === null && in_array($pageNum, $withoutText, true)) {
                $unread[] = $pageNum;
            }
            if ($ocrText === null || $ocrText === '') {
                continue;
            }

            $ocrScore = TextQualityAnalyzer::calculateQualityScore($ocrText, $language);
            $originalScore = $pageScores['scores'][$pageNum - 1];
            if ($ocrScore > $originalScore) {
                $this->logDebug(sprintf("Page %d: OCR better (%.2f > %.2f), replacing", $pageNum, $ocrScore, $originalScore));
                $textPages[$pageNum - 1] = $ocrText;
                $ocrPages[] = $pageNum;
            } else {
                $this->logDebug(sprintf("Page %d: Original text still better (%.2f >= %.2f)", $pageNum, $originalScore, $ocrScore));
            }
        }

        return new PDFDocument(
            text: implode("\f", $textPages) . "\f",
            reader: $ocrPages !== [] ? null : $textResult->reader,
            isScanned: $ocrPages !== [],
            sourcePath: $pdfPath,
            metadata: ['selectiveOcr' => $ocrPages !== [], 'lowQualityPages' => $lowQualityPages]
                + array_filter([PDFDocument::META_OCR_PAGES => $ocrPages, PDFDocument::META_UNREAD_PAGES => $unread])
        );
    }

    /**
     * OCR für das ganze Dokument. Findet sie nichts, bleibt die Textebene: Sonst gingen
     * mit einer gescheiterten Seite auch die lesbaren verloren.
     *
     * @param array<string, mixed> $options
     */
    private function extractByFullOcr(string $pdfPath, array $options): PDFDocument {
        $ocrResult = $this->extractText($pdfPath, ['forceOcr' => true] + $options);

        return $ocrResult->hasText() ? $ocrResult : $this->extractText($pdfPath, $options);
    }

    /**
     * Holt die Einstellung für automatische Qualitätsprüfung aus der Config.
     */
    private function getQualityCheckSetting(): bool {
        return (bool) (Config::getInstance()->getConfig('PDFSettings', 'quality_check_enabled') ?? true);
    }

    /**
     * Holt den Qualitätsschwellwert aus der Config.
     */
    private function getQualityThresholdSetting(): float {
        return (float) (Config::getInstance()->getConfig('PDFSettings', 'quality_threshold') ?? 60.0);
    }

    /**
     * Versucht den bevorzugten Reader aus den Optionen zu verwenden.
     *
     * Wenn 'preferredReader' in $options gesetzt ist, wird dieser Reader
     * zuerst versucht. Bei Erfolg wird das Ergebnis sofort zurückgegeben.
     * Bei Fehler, nicht verfügbar, oder leerem Ergebnis wird null zurückgegeben
     * und der normale Ablauf greift als Fallback.
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @param array<string, mixed> $options Optionen (inkl. 'preferredReader')
     * @param bool $textOnly Wenn true, werden OCR-Reader abgelehnt
     * @return PDFDocument|null Ergebnis oder null wenn Fallback nötig
     */
    private function tryPreferredReader(string $pdfPath, array $options, bool $textOnly = false): ?PDFDocument {
        $preferredType = $options['preferredReader'] ?? null;

        if (!$preferredType instanceof PDFReaderType) {
            return null;
        }

        // Bei textOnly dürfen keine reinen OCR-Reader verwendet werden
        if ($textOnly && $preferredType->isOcrOnly()) {
            $this->logDebug("Preferred reader {$preferredType->value} is OCR-only, skipped in textOnly mode");
            return null;
        }

        $reader = $this->getByType($preferredType);
        if ($reader === null) {
            $this->logDebug("Preferred reader {$preferredType->value} not available, falling back to default");
            return null;
        }

        if (!$reader->canHandle($pdfPath)) {
            $this->logDebug("Preferred reader {$preferredType->value} cannot handle file, falling back to default");
            return null;
        }

        $text = $reader->extractText($pdfPath, $options);
        if ($text === null || trim($text) === '') {
            $this->logDebug("Preferred reader {$preferredType->value} returned empty result, falling back to default");
            return null;
        }

        $isScanned = $reader::supportsScannedPdfs() && !$reader::supportsTextPdfs();
        $this->logDebug("Text extracted with preferred reader: {$preferredType->value}");

        return new PDFDocument(
            text: $text,
            reader: $preferredType,
            isScanned: $isScanned,
            sourcePath: $pdfPath
        );
    }

    /**
     * Gibt die Anzahl verfügbarer Reader zurück.
     *
     * Hinweis: Instanziiert alle Reader um Verfügbarkeit zu prüfen.
     */
    public function count(): int {
        $count = 0;
        foreach ($this->readerClasses as $className) {
            if ($this->getReaderInstance($className) !== null) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Extrahiert Text nur mit Text-Readern (kein OCR).
     *
     * Ideal für PDFs mit eingebettetem Text wie z.B. Bank-Kontoauszüge.
     * Schneller als extractText(), da kein OCR-Fallback versucht wird.
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @param array<string, mixed> $options Optionen:
     *   - 'layout': Layout-Modus für pdftotext (Standard: true)
     *              Bei false wird der Text ohne Layout-Formatierung extrahiert,
     *              was für Regex-basierte Transaktions-Extraktion besser geeignet ist.
     *   - 'preferredReader': PDFReaderType – diesen Reader bevorzugt verwenden.
     *                        Bei Erfolg wird sofort das Ergebnis zurückgegeben.
     *                        Bei Fehler/nicht verfügbar: normaler Text-Reader-Ablauf als Fallback.
     * @throws InvalidArgumentException wenn die Datei nicht existiert
     */
    public function extractTextOnly(string $pdfPath, array $options = []): PDFDocument {
        if (!File::exists($pdfPath)) {
            self::logErrorAndThrow(InvalidArgumentException::class, "PDF-Datei existiert nicht: $pdfPath");
        }

        // Bevorzugten Reader zuerst versuchen (nur wenn es ein Text-Reader ist)
        $preferredResult = $this->tryPreferredReader($pdfPath, $options, textOnly: true);
        if ($preferredResult !== null) {
            return $preferredResult;
        }

        $result = $this->extractWithTextReaders($pdfPath, $options);

        if ($result !== null) {
            return $result;
        }

        $this->logDebug("No text reader could extract text from: $pdfPath");
        return new PDFDocument(
            text: null,
            reader: null,
            isScanned: false,
            sourcePath: $pdfPath
        );
    }

    /**
     * Extrahiert Text mit ALLEN verfügbaren Readern.
     * Nützlich um verschiedene OCR-Ergebnisse zu vergleichen.
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @param array<string, mixed> $options Optionen (z.B. 'language' => 'deu+eng')
     * @param bool $ocrOnly Nur OCR-Reader verwenden (Standard: false)
     * @return PDFDocument Mit allen Ergebnissen in alternatives
     */
    public function extractAllText(string $pdfPath, array $options = [], bool $ocrOnly = false): PDFDocument {
        $primaryText = null;
        $primaryReader = null;
        $primaryIsScanned = false;
        $alternatives = [];

        $readers = $ocrOnly ? $this->getScannedPdfReaders() : $this->getReaders();

        foreach ($readers as $reader) {
            if (!$reader->canHandle($pdfPath)) {
                continue;
            }

            $text = $reader->extractText($pdfPath, $options);
            if ($text !== null && trim($text) !== '') {
                $readerType = $reader::getType();
                $isScanned = $reader::supportsScannedPdfs();

                if ($primaryText === null) {
                    // Erstes erfolgreiches Ergebnis wird primär
                    $primaryText = $text;
                    $primaryReader = $readerType;
                    $primaryIsScanned = $isScanned;
                    $this->logDebug("Primary text extracted with " . $readerType->value);
                } else {
                    // Weitere Ergebnisse werden als Alternativen gespeichert
                    $alternatives[$readerType->value] = [
                        'text' => $text,
                        'isScanned' => $isScanned,
                    ];
                    $this->logDebug("Alternative text extracted with " . $readerType->value);
                }
            }
        }

        if ($primaryText === null) {
            $this->logWarning("No reader could extract text from: $pdfPath");
        } else {
            $this->logInfo(sprintf(
                "Extracted text with %d reader(s) from: %s",
                1 + count($alternatives),
                $pdfPath
            ));
        }

        return new PDFDocument(
            text: $primaryText,
            reader: $primaryReader,
            isScanned: $primaryIsScanned,
            sourcePath: $pdfPath,
            alternatives: $alternatives
        );
    }

    /**
     * Gibt Informationen über alle Reader zurück, auch über die, deren Werkzeug fehlt.
     *
     * @return list<array{type: PDFReaderType, name: string, priority: int, available: bool, supportsTextPdfs: bool, supportsScannedPdfs: bool}>
     */
    public function getReaderInfo(): array {
        $info = [];

        foreach ($this->readerClasses as $className) {
            $info[] = [
                'type' => $className::getType(),
                'name' => $className::getType()->value,
                'priority' => $className::getPriority(),
                'available' => $this->getReaderInstance($className) !== null,
                'supportsTextPdfs' => $className::supportsTextPdfs(),
                'supportsScannedPdfs' => $className::supportsScannedPdfs(),
            ];
        }

        return $info;
    }

    /**
     * Gibt die Typen aller verfügbaren Reader zurück.
     *
     * @return PDFReaderType[]
     */
    public function getAvailableReaderTypes(): array {
        return array_map(static fn (PDFReaderInterface $reader): PDFReaderType => $reader::getType(), array_values($this->getAvailableReaders()));
    }
}
