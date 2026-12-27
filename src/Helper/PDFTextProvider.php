<?php
/*
 * Created on   : Sat Apr 12 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFTextProvider.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\Data\JsonHelper;
use CommonToolkit\Helper\FileSystem\File;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use PDFToolkit\Entities\{CipherMap, GlyphLayerResult, PDFDocument, PDFReadings, WordBox};
use PDFToolkit\Enums\{PDFReaderType, PDFTextVariant};
use PDFToolkit\Exceptions\MissingReadingException;
use PDFToolkit\Readers\TesseractReader;
use PDFToolkit\Registries\PDFReaderRegistry;

/**
 * Lazy-Loading Provider für PDF-Text-Extraktion in verschiedenen Varianten.
 *
 * Stellt eine einfache API bereit, um unterschiedliche Reader-Ergebnisse
 * auf Abruf nachzuladen – ohne manuelles Options-Array-Handling.
 *
 * Jede Variante wird beim ersten Aufruf lazy extrahiert und danach gecacht.
 *
 * Verwendung:
 *
 *     $provider = new PDFTextProvider($pdfPath);
 *     $text     = $provider->rawText();        // pdftotext ohne Layout (Regex)
 *     $layout   = $provider->layoutText();     // pdftotext mit Layout (Tabellen)
 *     $ocr      = $provider->ocrText('deu');   // OCR erzwingen
 *
 *     // Mit PDFDocument vom Detector (vermeidet redundante Extraktion):
 *     $provider = new PDFTextProvider($pdfPath, $pdfDocument);
 *     $reader   = $provider->usedReader();      // Kein Re-Extract nötig
 *
 * Mitschnitt und Wiedergabe (seit 0.38.0): {@see readings()} gibt heraus, was
 * gelesen wurde; {@see fromReadings()} baut daraus einen Provider, der die
 * Datei nie liest und bei einer fehlenden Lesung abbricht
 * ({@see MissingReadingException}).
 */
final class PDFTextProvider {
    use ErrorLog;

    /** @var array<string, ?string> Cache: key => extrahierter Text */
    private array $textCache = [];

    /** @var array<string, PDFDocument> Cache: key => PDFDocument */
    private array $documentCache = [];

    /** Zuletzt gelernte Cipher-Map ({@see decodedLayerText()}), für Statistiken. */
    private ?CipherMap $cipherMap = null;

    /** @var GlyphLayerResult|null Zuletzt gebaute Glyphennamen-Ebene (für die Statistik). */
    private ?GlyphLayerResult $glyphLayer = null;

    /** @var list<WordBox>|null Wortboxen (seit 0.27.0), einmal je Provider ermittelt */
    private ?array $wordBoxCache = null;

    /** Aus Lesungen gebaut ({@see fromReadings()}): liest nie, eine fehlende Lesung wirft. */
    private bool $replay = false;

    /** @var array{glyphsSeen: int, glyphsMapped: int, consistency: float, learnCoverage: float, spaceChar: ?string}|null Statistik der Cipher-Map aus dem Mitschnitt */
    private ?array $replayCipherMapStats = null;

    /** @var array{glyphs: int, unnamed: int, unnamedShare: float, pages?: int, unreliablePages?: list<int>}|null Statistik der Glyphennamen-Ebene aus dem Mitschnitt */
    private ?array $replayGlyphLayerStats = null;

    /**
     * @param string $pdfPath Pfad zur PDF-Datei
     * @param PDFDocument|string|null $initialResult Bereits extrahierter Text oder PDFDocument (z.B. vom Detector)
     */
    public function __construct(
        private readonly string $pdfPath,
        PDFDocument|string|null $initialResult = null,
    ) {
        if (!File::exists($pdfPath)) {
            $this->logErrorAndThrow(InvalidArgumentException::class, "PDF-Datei existiert nicht: {$pdfPath}");
        }

        if (!PDFHelper::isValidPdf($pdfPath)) {
            $this->logErrorAndThrow(InvalidArgumentException::class, "Keine gültige PDF-Datei: {$pdfPath}");
        }

        if ($initialResult instanceof PDFDocument) {
            // Vollständiges Document cachen (für usedReader(), isScanned())
            $this->documentCache[$this->buildCacheKey([])] = $initialResult;
            $best = $initialResult->getBestResult();
            $text = $best !== null ? $best['text'] : $initialResult->text;
            if ($text !== null && trim($text) !== '') {
                $this->textCache[PDFTextVariant::Default->value] = $text;
                $this->logDebug("PDFTextProvider initialisiert mit PDFDocument für: {$this->pdfPath}");
            } else {
                $this->logDebug("PDFTextProvider initialisiert mit leerem PDFDocument für: {$this->pdfPath}");
            }
        } elseif (is_string($initialResult) && trim($initialResult) !== '') {
            $this->textCache[PDFTextVariant::Default->value] = $initialResult;
            $this->logDebug("PDFTextProvider initialisiert mit Text (" . strlen($initialResult) . " Bytes) für: {$this->pdfPath}");
        } else {
            $this->logDebug("PDFTextProvider initialisiert ohne Initialtext für: {$this->pdfPath}");
        }
    }

    /**
     * Ein Provider aus mitgeschnittenen Lesungen ({@see readings()}). Er liest
     * die Datei nie: Jede Lesung, die nicht im Mitschnitt steht, wirft eine
     * {@see MissingReadingException}. Die Datei muss trotzdem eine gültige PDF
     * sein (ein Platzhalter genügt), damit Aufrufer, die den Pfad prüfen,
     * denselben Weg gehen wie mit dem Original.
     */
    public static function fromReadings(string $pdfPath, PDFReadings $readings): self {
        $provider = new self($pdfPath);
        $provider->replay = true;
        $provider->textCache = $readings->texts;
        foreach ($readings->documents as $key => $document) {
            $provider->documentCache[$key] = PDFDocument::fromArray($document->toArray(), $pdfPath);
        }
        $provider->wordBoxCache = $readings->wordBoxes;
        $provider->replayCipherMapStats = $readings->cipherMapStats;
        $provider->replayGlyphLayerStats = $readings->glyphLayerStats;

        return $provider;
    }

    /**
     * Alles, was dieser Provider von der Datei gelesen hat, ohne neue
     * Extraktion: Texte samt leerer Ergebnisse, Dokumente, Wortboxen und die
     * Statistik der Glyphen-Ebenen.
     */
    public function readings(): PDFReadings {
        return new PDFReadings(
            texts: $this->textCache,
            documents: $this->documentCache,
            wordBoxes: $this->wordBoxCache,
            cipherMapStats: $this->cipherMapStats(),
            glyphLayerStats: $this->glyphLayerStats(),
        );
    }

    /** Aus Lesungen gebaut ({@see fromReadings()})? */
    public function isReplay(): bool {
        return $this->replay;
    }

    /**
     * Pfad zur PDF-Datei.
     */
    public function getPath(): string {
        return $this->pdfPath;
    }

    // ========================================================================
    // Convenience-Methoden: Häufige Extraktionsmodi
    // ========================================================================

    /**
     * Prüft ob für die Standard-Variante Text vorhanden ist.
     *
     * Triggert KEINE neue Extraktion – prüft nur den Cache.
     * Nützlich um schnell zu entscheiden ob eine andere Variante versucht werden soll.
     */
    public function hasText(): bool {
        return isset($this->textCache[PDFTextVariant::Default->value]);
    }

    /**
     * Standard-Text (schnellster verfügbarer Reader, mit OCR-Fallback).
     *
     * Entspricht dem Text, der bei der Erkennung extrahiert wurde.
     * Falls der initiale Text vorhanden ist, wird er direkt zurückgegeben.
     */
    public function text(): ?string {
        return $this->getCachedOrExtract(PDFTextVariant::Default, []);
    }

    /**
     * Text mit Layout-Erhaltung (pdftotext -layout).
     *
     * Ideal für PDFs mit tabellarischen Daten, bei denen die Spaltenausrichtung
     * durch Whitespace erhalten bleiben muss.
     *
     * Nur Text-Reader, kein OCR-Fallback.
     * Dual-Strategy ist deaktiviert, damit garantiert der Layout-Text zurückkommt.
     *
     * Ligaturen, die pdftotext aus dem Wort genommen hat (iOS-/Quartz-PDFs),
     * werden aus der Glyphennamen-Ebene wieder eingesetzt.
     */
    public function layoutText(): ?string {
        $fresh = !array_key_exists(PDFTextVariant::Layout->value, $this->textCache);
        $text = $this->getCachedOrExtract(PDFTextVariant::Layout, [
            'layout' => true,
            'textOnly' => true,
            'dualStrategy' => false,
        ]);
        if (!$fresh || $text === null || !LigatureRepair::isNeeded($text)) {
            return $text;
        }

        // pdftotext hat Ligaturen mit ActualText ans Seitenende gestellt; die
        // Glyphennamen-Ebene kennt den vollstaendigen Text ({@see LigatureRepair}).
        $complete = $this->glyphNameText();
        if ($complete === null) {
            $this->logInfo("Layouttext verliert Ligaturen, Glyphennamen-Ebene nicht verfuegbar: {$this->pdfPath}");

            return $text;
        }
        $this->logInfo("Layouttext verliert Ligaturen, aus der Glyphennamen-Ebene eingesetzt: {$this->pdfPath}");

        return $this->textCache[PDFTextVariant::Layout->value] = LigatureRepair::repair($text, $complete);
    }

    /**
     * Text ohne Layout (pdftotext ohne -layout, Fließtext).
     *
     * Ideal für Regex-basierte Extraktion, da keine Whitespace-Spalten stören.
     * Nur Text-Reader, kein OCR-Fallback.
     * Dual-Strategy ist deaktiviert, damit garantiert der Raw-Text zurückkommt.
     */
    public function rawText(): ?string {
        return $this->getCachedOrExtract(PDFTextVariant::Raw, [
            'layout' => false,
            'textOnly' => true,
            'dualStrategy' => false,
        ]);
    }

    /**
     * Koordinaten-basierte Zeilen-Reassembly (pdftotext -bbox).
     *
     * Für gescannte/columnar PDFs, deren zusammengehöriger Text von pdftotext in
     * getrennte Zeilen zerlegt wird: Wörter mit (annähernd) gleicher y-Position
     * werden pro Seite zu EINER Zeile zusammengefügt (nach x sortiert).
     *
     * Kein Registry-Reader, kein OCR-Fallback – nutzt {@see PDFBboxLayoutHelper}
     * direkt und cacht das Ergebnis wie die übrigen Varianten. Ein leeres
     * Ergebnis ist bei Bild-PDFs ohne Textlayer der Regelfall (Info, keine Warnung).
     */
    public function rowAlignedText(): ?string {
        $key = PDFTextVariant::RowAligned->value;
        if (array_key_exists($key, $this->textCache)) {
            $this->logDebug("Cache-Hit für Variante '{$key}': {$this->pdfPath}");
            return $this->textCache[$key];
        }

        $this->assertNotReplay($key);
        $text = PDFBboxLayoutHelper::rowAlignedText($this->pdfPath);
        $this->textCache[$key] = trim($text) !== '' ? $text : null;

        if ($this->textCache[$key] === null) {
            $this->logInfo("Row-aligned-Extraktion lieferte keinen Text: {$this->pdfPath}");
        }

        return $this->textCache[$key];
    }

    /**
     * Spaltentreu zeilen-reassemblierter OCR-Text für reine Bild-PDFs.
     *
     * Wie {@see rowAlignedText()}, aber via Tesseract-TSV statt pdftotext -bbox –
     * für gescannte Tabellen ohne Textlayer, die OCR sonst spaltenweise zerreißt.
     *
     * @param string $language Tesseract-Sprache(n), Standard "deu+eng".
     * @param int|null $psm Seitensegmentierung, Standard die konfigurierte Zeilen-PSM.
     * @param int|null $dpi Rasterauflösung, Standard 300. Kleine Schriftgrade
     *                      (Kreditkartenabrechnungen, Gebührenzeilen) verlieren bei
     *                      300 dpi Ziffern, die 400 oder 600 dpi noch tragen – der
     *                      Aufrufer kann die Auflösung als Variante durchprobieren.
     */
    public function ocrRowAlignedText(string $language = 'deu+eng', ?int $psm = null, ?int $dpi = null): ?string {
        $psm ??= TesseractReader::ocrSettings()['rowsPsm'];
        $dpi ??= 300;
        $key = PDFTextVariant::OcrRowAligned->value . ':' . $language . ':psm' . $psm . ($dpi !== 300 ? ':dpi' . $dpi : '');
        if (array_key_exists($key, $this->textCache)) {
            $this->logDebug("Cache-Hit für Variante '{$key}': {$this->pdfPath}");
            return $this->textCache[$key];
        }

        $this->assertNotReplay($key);
        $text = PDFBboxLayoutHelper::ocrRowAlignedText($this->pdfPath, $language, $dpi, $psm);
        $this->textCache[$key] = trim($text) !== '' ? $text : null;

        if ($this->textCache[$key] === null) {
            $this->logInfo("OCR-Row-aligned-Extraktion lieferte keinen Text: {$this->pdfPath}");
        }

        return $this->textCache[$key];
    }

    /**
     * Wortboxen (seit 0.27.0): aus dem Textlayer (pdftotext -bbox-layout), bei
     * gescannten PDFs oder leerem Textlayer per OCR. Tragen nur einzelne Seiten
     * keinen Text ({@see PDFDocument::ocrPages()}), liest die OCR nur diese (seit
     * 0.45.0), die übrigen behalten die Wörter ihres Textlayers. Koordinaten relativ
     * zur Seitengröße (0–1). Im Prozess gecacht; der OCR-Weg zusätzlich im OcrCache.
     *
     * @return list<WordBox> nach Seiten geordnet; `confidence` ist nur bei OCR gesetzt
     */
    public function wordBoxes(string $language = 'deu+eng'): array {
        if ($this->wordBoxCache !== null) {
            return $this->wordBoxCache;
        }
        $this->assertNotReplay('word-boxes');
        $ocrPages = $this->document()->ocrPages();
        $boxes = $this->isScanned() && $ocrPages === [] ? [] : PDFWordBoxHelper::fromTextLayer($this->pdfPath);
        if ($boxes === []) {
            $boxes = $this->ocrWordBoxes($language);
        } elseif ($ocrPages !== []) {
            $recognized = $this->ocrWordBoxes($language, $ocrPages);
            // Ohne OCR-Wörter behält eine Seite, was ihr Textlayer trägt (einen Stempel)
            $replaced = array_flip(array_map(static fn (WordBox $box): int => $box->page, $recognized));
            $boxes = [...array_filter($boxes, static fn (WordBox $box): bool => !isset($replaced[$box->page])), ...$recognized];
            usort($boxes, static fn (WordBox $a, WordBox $b): int => $a->page <=> $b->page);
        }
        $this->logDebug('Wortboxen: ' . count($boxes) . " für: {$this->pdfPath}");

        return $this->wordBoxCache = $boxes;
    }

    /**
     * @param list<int>|null $pages nur diese Seiten, null = alle
     * @return list<WordBox>
     */
    private function ocrWordBoxes(string $language, ?array $pages = null): array {
        $settings = TesseractReader::ocrSettings();
        $parameters = [
            'language' => TesseractDataHelper::resolveModels($language), // Modell statt Sprachcode im Schluessel
            'dpi' => $settings['dpi'],
            'psm' => $settings['psm'],
            'noDict' => $settings['noDict'],
            'whitelist' => $settings['whitelist'],
            'deskew' => $settings['preprocess'],
            'denoise' => $settings['denoise'],
            'boxes' => 1,
        ];
        if ($pages !== null) {
            $parameters['pages'] = implode(',', $pages);
        }
        $cached = OcrCache::get($this->pdfPath, 'word-boxes', $parameters);
        if ($cached !== null) {
            $decoded = JsonHelper::decode($cached);

            return is_array($decoded) ? array_values(array_map(static fn (array $box): WordBox => WordBox::fromArray($box), array_filter($decoded, 'is_array'))) : [];
        }
        $boxes = PDFWordBoxHelper::fromOcr($this->pdfPath, $language, pages: $pages);
        if ($boxes !== []) {
            OcrCache::put($this->pdfPath, 'word-boxes', JsonHelper::encode(array_map(static fn (WordBox $box): array => $box->toArray(), $boxes)), $parameters);
        }

        return $boxes;
    }

    /**
     * Entzifferter Original-Textlayer für Reprint-PDFs mit defekter
     * ToUnicode-Map (Cipher-Layer-Rebuild).
     *
     * Lernt die Glyphen->Zeichen-Zuordnung aus dem OCR-Text derselben Seiten
     * ({@see CipherLayerSolver}) und dekodiert damit den ORIGINAL-Textlayer.
     * Dekodiert wird {@see rowAlignedText()}: die pdftotext-bbox-Wörter stehen
     * in korrekter Reihenfolge, während der raw-/layout-Text an den
     * degenerierten Quads der Space-Glyphe die Zeichenfolge verwürfelt.
     *
     * null, wenn eine der Quellen fehlt oder das Qualitäts-Gate des Solvers
     * (Abdeckung/Konsistenz) nicht erreicht wird — die fachliche Abnahme des
     * Dekodats bleibt Sache des Aufrufers (z.B. Saldo-Prüfsumme). Auch null
     * wird gecacht: die Eingaben sind je Datei deterministisch, das Lernen
     * läuft höchstens einmal.
     *
     * Der Schlüssel ist fest {@see ocrText()} — NICHT die zufällig schon
     * gecachte OCR-Variante. Das kostet bei Aufrufern, die mit
     * {@see ocrRowAlignedText()} arbeiten, einen zweiten OCR-Lauf, hält das
     * Dekodat aber unabhängig von der Aufrufreihenfolge reproduzierbar.
     *
     * @param string $language Tesseract-Sprache(n) für den OCR-Schlüssel.
     */
    public function decodedLayerText(string $language = 'deu+eng'): ?string {
        $key = PDFTextVariant::DecodedLayer->value . ':' . $language;
        if (array_key_exists($key, $this->textCache)) {
            $this->logDebug("Cache-Hit für Variante '{$key}': {$this->pdfPath}");
            return $this->textCache[$key];
        }

        $this->assertNotReplay($key);
        $text = null;
        // Gelernt UND dekodiert wird auf dem bbox-Text: Nur dort stehen die
        // Zeichen in korrekter Reihenfolge. Der raw-/layout-Text vertauscht an
        // den degenerierten Quads der Space-Glyphe Zeichen über die
        // Wortgrenzen ("24A ug" statt "24 Aug") — daran verrutscht das
        // Alignment genau bei den Wortanfangs-Großbuchstaben.
        $target = $this->rowAlignedText();
        if ($target !== null) {
            $ocr = $this->ocrText($language);
            if ($ocr !== null) {
                $text = CipherLayerSolver::solveAndDecode($target, $ocr, $target, $this->cipherMap, $this->pdfPath);
            }
        }

        return $this->textCache[$key] = ($text !== null && trim($text) !== '') ? $text : null;
    }

    /**
     * Statistik der zuletzt gelernten Cipher-Map ({@see decodedLayerText()}) —
     * für Hinweise des Aufrufers. null, solange keine Map gelernt wurde.
     *
     * @return array{glyphsSeen: int, glyphsMapped: int, consistency: float, learnCoverage: float, spaceChar: ?string}|null
     */
    public function cipherMapStats(): ?array {
        return $this->cipherMap?->stats() ?? $this->replayCipherMapStats;
    }

    /**
     * Textebene aus den GLYPHENNAMEN des Fonts - die exakte Antwort auf eine
     * defekte ToUnicode-Tabelle ({@see GlyphNameLayer}).
     *
     * Anders als {@see decodedLayerText()} wird hier nichts gelernt und nichts
     * geraten: Der Name der Glyphe im Font sagt, welches Zeichen gesetzt wurde.
     * Deshalb steht diese Quelle VOR dem Cipher-Solver und vor OCR - sie
     * scheitert nur, wenn der Font seine Glyphen nicht benennt (reine Subsets
     * mit "g17"/"cid42"), und liefert dann null.
     *
     * Ob der rekonstruierte Text fachlich stimmt, entscheidet weiterhin der
     * Aufrufer (z.B. ueber die Saldo-Pruefsumme). Auch null wird gecacht.
     */
    public function glyphNameText(): ?string {
        $key = PDFTextVariant::GlyphNames->value;
        if (array_key_exists($key, $this->textCache)) {
            $this->logDebug("Cache-Hit für Variante '{$key}': {$this->pdfPath}");

            return $this->textCache[$key];
        }

        $this->assertNotReplay($key);
        $this->glyphLayer = GlyphNameLayer::build($this->pdfPath);

        return $this->textCache[$key] = $this->glyphLayer?->text;
    }

    /**
     * Statistik der zuletzt gebauten Glyphennamen-Ebene ({@see glyphNameText()}).
     *
     * @return array{glyphs: int, unnamed: int, unnamedShare: float, pages?: int, unreliablePages?: list<int>}|null
     */
    public function glyphLayerStats(): ?array {
        return $this->glyphLayer?->stats() ?? $this->replayGlyphLayerStats;
    }

    /**
     * Nur Text-Reader (kein OCR), mit automatischer Layout-Auswahl.
     *
     * Wie text(), aber ohne OCR-Fallback – für digitale PDFs wo OCR
     * die Ergebnisse verschlechtert (z.B. Beträge).
     */
    public function textOnly(): ?string {
        return $this->getCachedOrExtract(PDFTextVariant::TextOnly, [
            'textOnly' => true,
        ]);
    }

    /**
     * OCR-Text erzwingen – auch wenn ein Textlayer vorhanden ist.
     *
     * Nützlich wenn der eingebettete Text fehlerhaft oder unvollständig ist,
     * oder wenn die visuelle Darstellung vom Textlayer abweicht.
     *
     * @param string $language Tesseract-Sprache (z.B. 'deu', 'eng', 'deu+eng')
     */
    public function ocrText(string $language = 'deu+eng'): ?string {
        $key = 'ocr:' . $language;
        return $this->getCachedOrExtract($key, [
            'forceOcr' => true,
            'language' => $language,
        ]);
    }

    /**
     * Text mit Qualitätsprüfung und automatischem OCR-Fallback.
     *
     * Extrahiert zunächst mit Text-Readern. Wenn der Qualitäts-Score
     * unter dem Schwellwert liegt, wird OCR als Fallback versucht
     * und das bessere Ergebnis verwendet.
     *
     * @deprecated seit 0.25.0, ohne Aufrufer (Scan 13.10.2026 K3-03): {@see text()}
     *             prüft bereits nach PDFSettings (`quality_check_enabled`,
     *             `quality_threshold`). Ersatz für eine eigene Schwelle:
     *             `document(['qualityCheck' => true, 'qualityThreshold' => $n, 'language' => $l])`.
     *
     * @param int $threshold Score-Schwelle (0-100). Standard: 60
     * @param string $language OCR-Sprache für den Fallback
     */
    public function qualityCheckedText(int $threshold = 60, string $language = 'deu+eng'): ?string {
        $key = "quality:{$threshold}:{$language}";
        return $this->getCachedOrExtract($key, [
            'qualityCheck' => true,
            'qualityThreshold' => $threshold,
            'language' => $language,
        ]);
    }

    /**
     * Versucht mehrere Extraktionsvarianten der Reihe nach und gibt den
     * ersten nicht-leeren Text zurück.
     *
     * Nützlich wenn unklar ist, welche Variante die besten Ergebnisse liefert:
     *
     *     $text = $provider->textWithFallback(
     *         fn($p) => $p->rawText(),
     *         fn($p) => $p->layoutText(),
     *         fn($p) => $p->ocrText('deu'),
     *     );
     *
     * @param callable(self): ?string ...$extractors Extraktions-Callables, werden nacheinander ausgeführt
     * @return string|null Erster nicht-leerer Text oder null
     */
    public function textWithFallback(callable ...$extractors): ?string {
        foreach ($extractors as $extractor) {
            $text = $extractor($this);
            if ($text !== null && trim($text) !== '') {
                return $text;
            }
        }

        $this->logDebug("textWithFallback: Keine Variante lieferte Text für: {$this->pdfPath}");
        return null;
    }

    /**
     * Text von einem bestimmten Reader.
     *
     * Versucht den angegebenen Reader zuerst, fällt bei Fehler
     * auf den normalen Ablauf zurück.
     *
     * @param PDFReaderType $reader Der bevorzugte Reader
     * @param bool $exclusive Wenn true, NUR diesen Reader verwenden (kein Fallback)
     * @param array<string, mixed> $options Zusätzliche Optionen (z.B. 'language' für OCR-Reader)
     */
    public function textByReader(PDFReaderType $reader, bool $exclusive = false, array $options = []): ?string {
        $key = implode(':', ['reader', $reader->value, ...($exclusive ? ['exclusive'] : []), ...self::optionParts($options)]);

        // Ein leeres Ergebnis liest der Provider sonst erneut; im Mitschnitt
        // ist es eine Lesung wie jede andere.
        if (isset($this->textCache[$key]) || ($this->replay && array_key_exists($key, $this->textCache))) {
            return $this->textCache[$key];
        }

        if ($exclusive) {
            $this->assertNotReplay($key);
            // Direkt den Reader ansprechen ohne Fallback
            $registry = PDFReaderRegistry::getInstance();
            $readerInstance = $registry->getByType($reader);

            if ($readerInstance === null || !$readerInstance->canHandle($this->pdfPath)) {
                $this->logDebug("Reader {$reader->value} nicht verfügbar für: {$this->pdfPath}");
                $this->textCache[$key] = null;
                return null;
            }

            $text = $readerInstance->extractText($this->pdfPath, $options);
            $this->textCache[$key] = ($text !== null && trim($text) !== '') ? $text : null;
            return $this->textCache[$key];
        }

        return $this->getCachedOrExtract($key, array_merge($options, [
            'preferredReader' => $reader,
        ]));
    }

    // ========================================================================
    // PDFDocument-Zugriff (für erweiterte Kontrolle)
    // ========================================================================

    /**
     * Gibt das PDFDocument für bestimmte Optionen zurück.
     *
     * Für Zugriff auf Metadaten, Reader-Typ, Alternativen etc.
     *
     * @param array<string, mixed> $options
     */
    public function document(array $options = []): PDFDocument {
        $key = $this->buildCacheKey($options);

        if (isset($this->documentCache[$key])) {
            $this->logDebug("Document Cache-Hit ({$key}): {$this->pdfPath}");
            return $this->documentCache[$key];
        }

        $this->assertNotReplay($key);
        $registry = PDFReaderRegistry::getInstance();
        $textOnly = $options['textOnly'] ?? false;

        $this->logDebug("Lade PDFDocument ({$key}, textOnly: " . ($textOnly ? 'ja' : 'nein') . "): {$this->pdfPath}");

        $doc = $textOnly
            ? $registry->extractTextOnly($this->pdfPath, $options)
            : $registry->extractText($this->pdfPath, $options);

        $this->documentCache[$key] = $doc;
        return $doc;
    }

    /**
     * Welcher Reader wurde für die Standard-Extraktion verwendet?
     */
    public function usedReader(): ?PDFReaderType {
        return $this->document()->reader;
    }

    /**
     * Ist das PDF ein Scan (OCR war nötig)?
     */
    public function isScanned(): bool {
        return $this->document()->isScanned;
    }

    /**
     * Alle verfügbaren Reader-Ergebnisse extrahieren (für Debugging/Analyse).
     *
     * Befüllt den Cache mit allen Reader-Ergebnissen, sodass nachfolgende
     * textByReader()-Aufrufe sofort aus dem Cache bedient werden.
     */
    public function extractAll(): PDFDocument {
        $this->assertNotReplay('extract-all');
        $this->logInfo("Extrahiere mit allen Readern: {$this->pdfPath}");
        $registry = PDFReaderRegistry::getInstance();
        $doc = $registry->extractAllText($this->pdfPath);

        // Primäres Ergebnis cachen
        if ($doc->reader !== null && $doc->text !== null && trim($doc->text) !== '') {
            $key = 'reader:' . $doc->reader->value . ':exclusive';
            $this->textCache[$key] = $doc->text;
        }

        // Alternative Ergebnisse cachen
        foreach ($doc->alternatives as $readerValue => $data) {
            $text = $data['text'] ?? null;
            if ($text !== null && trim($text) !== '') {
                $key = 'reader:' . $readerValue . ':exclusive';
                $this->textCache[$key] = $text;
            }
        }

        // Default-Variante mit bestem Ergebnis befüllen (falls noch leer)
        if (!isset($this->textCache[PDFTextVariant::Default->value])) {
            $best = $doc->getBestResult();
            if ($best !== null) {
                $this->textCache[PDFTextVariant::Default->value] = $best['text'];
            }
        }

        return $doc;
    }

    // ========================================================================
    // Cache-Verwaltung & Introspection
    // ========================================================================

    /**
     * Cache leeren (alle Varianten).
     */
    public function clearCache(): void {
        $this->wordBoxCache = null;
        $variants = count($this->textCache);
        $documents = count($this->documentCache);
        $this->textCache = [];
        $this->documentCache = [];
        $this->cipherMap = null;
        $this->glyphLayer = null;
        $this->replayCipherMapStats = null;
        $this->replayGlyphLayerStats = null;
        $this->logDebug("Cache geleert ({$variants} Text-Varianten, {$documents} Dokumente): {$this->pdfPath}");
    }

    /**
     * Prüft ob eine bestimmte Variante bereits gecacht ist.
     */
    public function isCached(PDFTextVariant|string $variant): bool {
        $key = $variant instanceof PDFTextVariant ? $variant->value : $variant;
        return array_key_exists($key, $this->textCache);
    }

    /**
     * Gibt die Namen aller bereits gecachten Varianten zurück.
     *
     * Nützlich für Debugging und um zu sehen, welche Extraktionen bereits durchgeführt wurden.
     *
     * @return string[] Liste der Cache-Keys (z.B. ['default', 'layout', 'ocr:deu+eng'])
     */
    public function cachedVariants(): array {
        return array_keys($this->textCache);
    }

    /**
     * Alle schon gelesenen Texte in der Reihenfolge ihrer Extraktion, ohne
     * leere Ergebnisse. Triggert KEINE neue Extraktion: Wer nach einem
     * gescheiterten Lesen wissen will, was gelesen wurde (Fehlerauszug),
     * bekommt genau das, ohne die Texterkennung erneut laufen zu lassen.
     *
     * @return array<string, string> Cache-Key => Text
     */
    public function cachedTexts(): array {
        return array_filter($this->textCache, static fn (?string $text): bool => $text !== null);
    }

    /**
     * Textlänge (Zeichen) für eine bestimmte Variante.
     *
     * Gibt null zurück wenn die Variante nicht gecacht oder leer ist.
     * Triggert KEINE neue Extraktion.
     */
    public function textLength(PDFTextVariant|string $variant = PDFTextVariant::Default): ?int {
        $key = $variant instanceof PDFTextVariant ? $variant->value : $variant;
        if (!isset($this->textCache[$key])) {
            return null;
        }
        return mb_strlen($this->textCache[$key]);
    }

    /**
     * Zeilenanzahl für eine bestimmte Variante.
     *
     * Gibt null zurück wenn die Variante nicht gecacht oder leer ist.
     * Triggert KEINE neue Extraktion.
     */
    public function lineCount(PDFTextVariant|string $variant = PDFTextVariant::Default): ?int {
        $key = $variant instanceof PDFTextVariant ? $variant->value : $variant;
        if (!isset($this->textCache[$key])) {
            return null;
        }
        return substr_count($this->textCache[$key], "\n") + 1;
    }

    // ========================================================================
    // Interne Methoden
    // ========================================================================

    /**
     * Extrahiert Text mit den gegebenen Optionen oder gibt gecachten Text zurück.
     *
     * @param array<string, mixed> $options
     */
    private function getCachedOrExtract(PDFTextVariant|string $cacheKey, array $options): ?string {
        $key = $cacheKey instanceof PDFTextVariant ? $cacheKey->value : $cacheKey;

        if (array_key_exists($key, $this->textCache)) {
            $this->logDebug("Cache-Hit für Variante '{$key}': {$this->pdfPath}");
            return $this->textCache[$key];
        }

        $this->assertNotReplay($key);
        $this->logInfo("Extrahiere Text (Variante '{$key}') für: {$this->pdfPath}");
        $doc = $this->document($options);

        // Bestes Ergebnis verwenden wenn Alternativen vorhanden
        $best = $doc->getBestResult();
        $text = $best !== null ? $best['text'] : $doc->text;

        $this->textCache[$key] = ($text !== null && trim($text) !== '') ? $text : null;

        if ($this->textCache[$key] !== null) {
            // Der tatsächlich verwendete Reader kann null sein (text vorhanden, aber Reader unbekannt).
            $usedReader = $best !== null ? $best['reader'] : $doc->reader;
            $reader = $usedReader !== null ? $usedReader->value : 'unbekannt';
            $this->logDebug("Extraktion erfolgreich (Variante '{$key}', Reader: {$reader}, " . strlen($this->textCache[$key]) . " Bytes): {$this->pdfPath}");
        } else {
            $this->logWarning("Extraktion lieferte keinen Text (Variante '{$key}'): {$this->pdfPath}");
        }

        return $this->textCache[$key];
    }

    /**
     * Ein Provider aus Lesungen liest nie: Was nicht mitgeschnitten ist, fehlt.
     *
     * @throws MissingReadingException
     */
    private function assertNotReplay(string $reading): void {
        if ($this->replay) {
            throw new MissingReadingException($reading, $this->pdfPath);
        }
    }

    /**
     * Baut einen eindeutigen Cache-Key aus den Optionen.
     *
     * @param array<string, mixed> $options
     */
    private function buildCacheKey(array $options): string {
        $parts = ['doc', ...self::optionParts($options)];
        if (isset($options['preferredReader']) && $options['preferredReader'] instanceof PDFReaderType) {
            $parts[] = 'reader=' . $options['preferredReader']->value;
        }

        return implode(':', $parts);
    }

    /**
     * Schlüsselteile der gesetzten Optionen, die den Text bestimmen. Ohne die
     * Option fehlt der Teil: mitgeschnittene Lesungen ({@see fromReadings()})
     * behalten ihre Schlüssel.
     *
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private static function optionParts(array $options): array {
        $parts = [];

        if (!empty($options['forceOcr'])) {
            $parts[] = 'ocr';
        }
        if (!empty($options['textOnly'])) {
            $parts[] = 'textonly';
        }
        if (isset($options['layout'])) {
            $parts[] = 'layout=' . ($options['layout'] ? '1' : '0');
        }
        if (isset($options['dualStrategy']) && !$options['dualStrategy']) {
            $parts[] = 'nodual';
        }
        if (isset($options['qualityCheck'])) {
            $parts[] = 'qc=' . ($options['qualityCheck'] ? '1' : '0');
        }
        if (isset($options['qualityThreshold'])) {
            $parts[] = 'qt=' . $options['qualityThreshold'];
        }
        if (isset($options['language'])) {
            $parts[] = 'lang=' . $options['language'];
        }
        foreach (['psm', 'dpi'] as $name) {
            if (isset($options[$name]) && is_scalar($options[$name])) {
                $parts[] = $name . '=' . $options[$name];
            }
        }
        if (isset($options['auto_select_language'])) {
            $parts[] = 'autolang=' . ($options['auto_select_language'] ? '1' : '0');
        }

        return $parts;
    }
}
