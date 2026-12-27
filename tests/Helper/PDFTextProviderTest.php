<?php
/*
 * Created on   : Sat Apr 12 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFTextProviderTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use ERRORToolkit\Factories\ConsoleLoggerFactory;
use ERRORToolkit\LoggerRegistry;
use InvalidArgumentException;
use PDFToolkit\Config\Config;
use PDFToolkit\Entities\{PDFDocument, PDFReadings, WordBox};
use PDFToolkit\Enums\{PDFReaderType, PDFTextVariant};
use PDFToolkit\Exceptions\MissingReadingException;
use PDFToolkit\Helper\PDFTextProvider;
use Psr\Log\AbstractLogger;
use Stringable;
use Tests\Contracts\BaseTestCase;

final class PDFTextProviderTest extends BaseTestCase {
    private const SAMPLE_PDF = __DIR__ . '/../../.samples/PDF/test-text.pdf';

    private const SCANNED_PDF = __DIR__ . '/../../.samples/PDF/test-scanned.pdf';

    // ========================================================================
    // Konstruktor & Initialisierung
    // ========================================================================

    /** Bild-PDF ohne Textlayer: kein bbox-Text ist der Regelfall - Info, keine Warnung. */
    public function test_row_aligned_text_without_text_layer_is_null_and_logs_info_only(): void {
        if (Config::getInstance()->getShellExecutable('pdftotext-bbox') === null) {
            $this->markTestSkipped('pdftotext-bbox nicht verfügbar.');
        }

        $logger = new class extends AbstractLogger {
            /** @var list<array{0: string, 1: string}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
        LoggerRegistry::setLogger($logger);
        try {
            $provider = new PDFTextProvider(self::SCANNED_PDF);
            $this->assertNull($provider->rowAlignedText());
            $this->assertNull($provider->rowAlignedText(), 'zweiter Aufruf kommt aus dem Cache');
        } finally {
            LoggerRegistry::setLogger(ConsoleLoggerFactory::getLogger());
        }

        $levels = array_column(array_values(array_filter($logger->records, static fn (array $r): bool => str_contains($r[1], 'Row-aligned-Extraktion lieferte keinen Text'))), 0);
        $this->assertSame(['info'], $levels, print_r($logger->records, true));
        $this->assertSame([], array_values(array_filter($logger->records, static fn (array $r): bool => in_array($r[0], ['warning', 'error'], true))));
    }

    public function test_initial_text_is_cached_as_default(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Initialer Text');

        $this->assertEquals('Initialer Text', $provider->text());
        $this->assertTrue($provider->isCached(PDFTextVariant::Default));
    }

    public function test_empty_string_initial_text_is_normalized(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, '');

        $this->assertFalse($provider->isCached(PDFTextVariant::Default));
    }

    public function test_whitespace_only_initial_text_is_normalized(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, '   ');

        $this->assertFalse($provider->isCached(PDFTextVariant::Default));
    }

    public function test_null_initial_result_has_no_cached_default(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF);

        $this->assertFalse($provider->isCached(PDFTextVariant::Default));
    }

    public function test_pdf_document_initial_result_caches_text_and_document(): void {
        $doc = new PDFDocument(
            text: 'Text aus PDFDocument',
            reader: PDFReaderType::Pdftotext,
            isScanned: false,
            sourcePath: self::SAMPLE_PDF,
        );

        $provider = new PDFTextProvider(self::SAMPLE_PDF, $doc);

        $this->assertTrue($provider->isCached(PDFTextVariant::Default));
        $this->assertEquals('Text aus PDFDocument', $provider->text());
        // usedReader() sollte NICHT neu extrahieren, sondern das gecachte Document verwenden
        $this->assertEquals(PDFReaderType::Pdftotext, $provider->usedReader());
        $this->assertFalse($provider->isScanned());
    }

    public function test_pdf_document_with_empty_text_is_not_cached(): void {
        $doc = new PDFDocument(
            text: null,
            reader: null,
            isScanned: false,
            sourcePath: self::SAMPLE_PDF,
        );

        $provider = new PDFTextProvider(self::SAMPLE_PDF, $doc);

        $this->assertFalse($provider->isCached(PDFTextVariant::Default));
    }

    public function test_pdf_document_with_best_result_uses_it(): void {
        $doc = new PDFDocument(
            text: 'Kurzer Text',
            reader: PDFReaderType::Pdftotext,
            isScanned: false,
            sourcePath: self::SAMPLE_PDF,
            alternatives: [
                PDFReaderType::Pdfbox->value => [
                    'text' => 'Ein viel längerer und besserer Text mit mehr Inhalt',
                    'isScanned' => false,
                ],
            ],
        );

        $provider = new PDFTextProvider(self::SAMPLE_PDF, $doc);

        // getBestResult() liefert den längeren Text (Pdfbox-Alternative)
        $this->assertEquals(
            'Ein viel längerer und besserer Text mit mehr Inhalt',
            $provider->text()
        );
    }

    // ========================================================================
    // Pfad & Grundfunktionen
    // ========================================================================

    public function test_get_path_returns_constructor_path(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF);
        $this->assertEquals(self::SAMPLE_PDF, $provider->getPath());
    }

    // ========================================================================
    // Cache-Verwaltung
    // ========================================================================

    public function test_clear_cache_resets_all(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Cached Text');

        $this->assertTrue($provider->isCached(PDFTextVariant::Default));

        $provider->clearCache();

        $this->assertFalse($provider->isCached(PDFTextVariant::Default));
    }

    public function test_is_cached_with_variant_enum(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Text');

        $this->assertTrue($provider->isCached(PDFTextVariant::Default));
        $this->assertFalse($provider->isCached(PDFTextVariant::Layout));
        $this->assertFalse($provider->isCached(PDFTextVariant::Raw));
        $this->assertFalse($provider->isCached(PDFTextVariant::TextOnly));
    }

    public function test_is_cached_accepts_string_fallback(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Text');

        // String-Keys für dynamische Varianten (OCR, Quality) weiterhin möglich
        $this->assertFalse($provider->isCached('ocr:deu+eng'));
        $this->assertTrue($provider->isCached('default'));
    }

    // ========================================================================
    // Varianten-Konstanten
    // ========================================================================

    public function test_variant_enum_has_expected_values(): void {
        $this->assertEquals('default', PDFTextVariant::Default->value);
        $this->assertEquals('layout', PDFTextVariant::Layout->value);
        $this->assertEquals('raw', PDFTextVariant::Raw->value);
        $this->assertEquals('textonly', PDFTextVariant::TextOnly->value);
    }

    // ========================================================================
    // hasText()
    // ========================================================================

    public function test_has_text_returns_true_with_initial_text(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Vorhandener Text');
        $this->assertTrue($provider->hasText());
    }

    public function test_has_text_returns_false_without_initial_text(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF);
        $this->assertFalse($provider->hasText());
    }

    public function test_has_text_returns_false_after_clear_cache(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Text');
        $this->assertTrue($provider->hasText());

        $provider->clearCache();
        $this->assertFalse($provider->hasText());
    }

    // ========================================================================
    // textWithFallback()
    // ========================================================================

    public function test_text_with_fallback_returns_first_non_null(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Default Text');

        $result = $provider->textWithFallback(
            fn (PDFTextProvider $p) => null,             // erste Variante liefert null
            fn (PDFTextProvider $p) => $p->text(),       // zweite liefert Default-Text
            fn (PDFTextProvider $p) => 'Dritte Variante', // wird nicht aufgerufen
        );

        $this->assertEquals('Default Text', $result);
    }

    public function test_text_with_fallback_returns_null_when_all_empty(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF);

        $result = $provider->textWithFallback(
            fn (PDFTextProvider $p) => null,
            fn (PDFTextProvider $p) => '',
            fn (PDFTextProvider $p) => '   ',
        );

        $this->assertNull($result);
    }

    public function test_text_with_fallback_skips_empty_strings(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF);

        $result = $provider->textWithFallback(
            fn (PDFTextProvider $p) => '',               // leer
            fn (PDFTextProvider $p) => 'Treffer',        // nicht-leer
        );

        $this->assertEquals('Treffer', $result);
    }

    // ========================================================================
    // cachedVariants()
    // ========================================================================

    public function test_cached_variants_empty_without_initial_text(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF);
        $this->assertEmpty($provider->cachedVariants());
    }

    public function test_cached_variants_contains_default_with_initial_text(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Text');
        $this->assertEquals(['default'], $provider->cachedVariants());
    }

    public function test_cached_variants_empty_after_clear_cache(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Text');
        $provider->clearCache();
        $this->assertEmpty($provider->cachedVariants());
    }

    public function test_cached_texts_return_what_was_read_in_order(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Erste Lesung');
        $provider->rawText();

        $texts = $provider->cachedTexts();

        $this->assertSame('default', array_key_first($texts));
        $this->assertSame('Erste Lesung', $texts['default']);
        $this->assertSame(array_keys($texts), array_values(array_filter($provider->cachedVariants(), static fn (string $key): bool => $provider->textLength($key) !== null)));
    }

    public function test_cached_texts_empty_without_reading(): void {
        $this->assertSame([], (new PDFTextProvider(self::SAMPLE_PDF))->cachedTexts());
    }

    // ========================================================================
    // textLength() / lineCount()
    // ========================================================================

    public function test_text_length_returns_correct_byte_count(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Hallo Welt');
        $this->assertEquals(10, $provider->textLength());
    }

    public function test_text_length_returns_null_for_uncached_variant(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Text');
        $this->assertNull($provider->textLength(PDFTextVariant::Layout));
    }

    public function test_text_length_returns_null_without_initial_text(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF);
        $this->assertNull($provider->textLength());
    }

    public function test_line_count_returns_single_line_for_no_newlines(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Eine Zeile');
        $this->assertEquals(1, $provider->lineCount());
    }

    public function test_line_count_returns_correct_count_for_multiple_lines(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, "Zeile 1\nZeile 2\nZeile 3");
        $this->assertEquals(3, $provider->lineCount());
    }

    public function test_line_count_returns_null_for_uncached_variant(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Text');
        $this->assertNull($provider->lineCount(PDFTextVariant::Raw));
    }

    public function test_text_length_with_umlauts_counts_characters(): void {
        $provider = new PDFTextProvider(self::SAMPLE_PDF, 'Ü');
        // mb_strlen: Ü = 1 Zeichen (nicht 2 Bytes)
        $this->assertEquals(1, $provider->textLength());
    }

    public function test_text_length_consistent_with_pdf_document(): void {
        $text = 'Ärger mit Ü und ö';
        $doc = new PDFDocument(
            text: $text,
            reader: PDFReaderType::Pdftotext,
            isScanned: false,
            sourcePath: self::SAMPLE_PDF,
        );

        $provider = new PDFTextProvider(self::SAMPLE_PDF, $doc);

        // Konsistent mit PDFDocument::getTextLength() (beide mb_strlen)
        $this->assertEquals($doc->getTextLength(), $provider->textLength());
    }

    // ========================================================================
    // Konstruktor-Validierung
    // ========================================================================

    public function test_constructor_throws_for_non_existent_file(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('existiert nicht');

        new PDFTextProvider('/tmp/this-file-does-not-exist-12345.pdf');
    }

    public function test_constructor_throws_for_non_pdf_file(): void {
        $tmpFile = tempnam(sys_get_temp_dir(), 'test_');
        file_put_contents($tmpFile, 'Das ist kein PDF');

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Keine gültige PDF-Datei');

            new PDFTextProvider($tmpFile);
        } finally {
            @unlink($tmpFile);
        }
    }

    public function test_word_boxes_come_from_the_text_layer_and_are_cached_per_provider(): void {
        if (Config::getInstance()->getShellExecutable('pdftotext-bbox-layout') === null) {
            $this->markTestSkipped('pdftotext-bbox-layout nicht verfügbar.');
        }
        $provider = new PDFTextProvider(self::SAMPLE_PDF);

        $boxes = $provider->wordBoxes();

        $this->assertNotSame([], $boxes);
        foreach ($boxes as $box) {
            $this->assertSame(1, $box->page);
            $this->assertNotSame('', $box->text);
            $this->assertGreaterThanOrEqual(0.0, min($box->x, $box->y));
            $this->assertLessThanOrEqual(1.0, max($box->x + $box->w, $box->y + $box->h));
        }
        $this->assertSame($boxes, $provider->wordBoxes(), 'zweiter Aufruf kommt aus dem Cache');
    }

    // ========================================================================
    // Mitschnitt und Wiedergabe (seit 0.38.0)
    // ========================================================================

    public function test_aus_lesungen_gebaut_liefert_genau_den_mitschnitt(): void {
        $provider = PDFTextProvider::fromReadings(self::SAMPLE_PDF, new PDFReadings(
            texts: [PDFTextVariant::Raw->value => 'Rohtext', PDFTextVariant::RowAligned->value => null, 'reader:pdftotext:exclusive' => null],
            documents: ['doc' => new PDFDocument('Rohtext', PDFReaderType::Pdftotext, true, '/original.pdf')],
            wordBoxes: [new WordBox(1, 0.1, 0.2, 0.3, 0.04, 'Saldo')],
            cipherMapStats: ['glyphsSeen' => 3, 'glyphsMapped' => 3, 'consistency' => 1.0, 'learnCoverage' => 0.9, 'spaceChar' => null],
        ));

        $this->assertTrue($provider->isReplay());
        $this->assertSame('Rohtext', $provider->rawText());
        $this->assertNull($provider->rowAlignedText(), 'ein leeres Ergebnis ist eine Lesung, keine Lücke');
        $this->assertNull($provider->textByReader(PDFReaderType::Pdftotext, true));
        $this->assertTrue($provider->isScanned());
        $this->assertSame(PDFReaderType::Pdftotext, $provider->usedReader());
        $this->assertSame(self::SAMPLE_PDF, $provider->document()->sourcePath, 'Dokumente zeigen auf den Platzhalter');
        $this->assertSame('Saldo', $provider->wordBoxes()[0]->text);
        $this->assertSame(3, $provider->cipherMapStats()['glyphsSeen'] ?? null);
    }

    /** @return array<string, array{0: callable(PDFTextProvider): mixed, 1: string}> */
    public static function fehlendeLesungen(): array {
        return [
            'Layout' => [static fn (PDFTextProvider $p): mixed => $p->layoutText(), 'layout'],
            'Standard' => [static fn (PDFTextProvider $p): mixed => $p->text(), 'default'],
            'OCR' => [static fn (PDFTextProvider $p): mixed => $p->ocrText('deu'), 'ocr:deu'],
            'OCR zeilentreu' => [static fn (PDFTextProvider $p): mixed => $p->ocrRowAlignedText('deu', 6), 'ocr-rowaligned:deu:psm6'],
            'Glyphennamen' => [static fn (PDFTextProvider $p): mixed => $p->glyphNameText(), 'glyph-names'],
            'Entziffert' => [static fn (PDFTextProvider $p): mixed => $p->decodedLayerText('deu'), 'decoded-layer:deu'],
            'Reader' => [static fn (PDFTextProvider $p): mixed => $p->textByReader(PDFReaderType::Pdftotext), 'reader:pdftotext'],
            'Dokument' => [static fn (PDFTextProvider $p): mixed => $p->isScanned(), 'doc'],
            'Wortboxen' => [static fn (PDFTextProvider $p): mixed => $p->wordBoxes(), 'word-boxes'],
            'Alles' => [static fn (PDFTextProvider $p): mixed => $p->extractAll(), 'extract-all'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fehlendeLesungen')]
    public function test_fehlende_lesung_bricht_ab_statt_zu_lesen(callable $read, string $reading): void {
        $provider = PDFTextProvider::fromReadings(self::SAMPLE_PDF, new PDFReadings(texts: [PDFTextVariant::Raw->value => 'Rohtext']));

        try {
            $read($provider);
            $this->fail("Lesung '{$reading}' hätte abbrechen müssen");
        } catch (MissingReadingException $e) {
            $this->assertSame($reading, $e->reading);
        }
    }

    public function test_lesungen_ueberstehen_json_ohne_pfad(): void {
        $readings = new PDFReadings(
            texts: ['raw' => "Zeile 1\nZeile 2", 'rowaligned' => null],
            documents: ['doc:textonly' => new PDFDocument('Zeile 1', PDFReaderType::Pdftotext, false, '/kunde/auszug.pdf', ['selectiveOcr' => false])],
            wordBoxes: [new WordBox(2, 0.5, 0.5, 0.1, 0.02, 'Betrag', 91.5)],
            glyphLayerStats: ['glyphs' => 10, 'unnamed' => 0, 'unnamedShare' => 0.0, 'pages' => 3, 'unreliablePages' => [2, 3]],
        );

        // JSON_PRESERVE_ZERO_FRACTION: ein Anteil 0.0 bleibt eine Kommazahl
        $json = json_encode($readings->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $this->assertStringNotContainsString('kunde', $json);
        $back = PDFReadings::fromArray(json_decode($json, true), '/platzhalter.pdf');

        $this->assertSame($readings->texts, $back->texts, 'null bleibt null');
        $this->assertSame('/platzhalter.pdf', $back->documents['doc:textonly']->sourcePath);
        $this->assertSame('Zeile 1', $back->documents['doc:textonly']->text);
        $this->assertEquals($readings->wordBoxes, $back->wordBoxes);
        $this->assertSame($readings->glyphLayerStats, $back->glyphLayerStats);
        $this->assertNull($back->cipherMapStats);
        $old = ['glyphs' => 10, 'unnamed' => 0, 'unnamedShare' => 0.0];
        $this->assertSame($old, PDFReadings::fromArray(['glyphLayerStats' => $old], '/p.pdf')->glyphLayerStats, 'älterer Mitschnitt ohne Seitenangaben');
        $this->assertNull(PDFReadings::fromArray(['glyphLayerStats' => ['glyphs' => 1]], '/p.pdf')->glyphLayerStats, 'unvollständige Statistik gilt nicht');
        $this->assertFalse($back->isEmpty());
        $this->assertTrue((new PDFReadings)->isEmpty());
    }

    public function test_mitschnitt_einer_echten_pdf_wird_ohne_lesen_wiedergegeben(): void {
        if (Config::getInstance()->getShellExecutable('pdftotext') === null) {
            $this->markTestSkipped('pdftotext nicht verfügbar.');
        }
        $original = new PDFTextProvider(self::SAMPLE_PDF);
        $raw = $original->rawText();
        $layout = $original->layoutText();
        $this->assertNotNull($raw);

        $json = json_encode($original->readings()->toArray(), JSON_THROW_ON_ERROR);
        $replay = PDFTextProvider::fromReadings(self::SAMPLE_PDF, PDFReadings::fromArray(json_decode($json, true), self::SAMPLE_PDF));

        $this->assertSame($raw, $replay->rawText());
        $this->assertSame($layout, $replay->layoutText());
        $this->expectException(MissingReadingException::class);
        $replay->rowAlignedText();
    }

    /** Lesungen, die sich nur in Seitensegmentierung, Auflösung oder Sprachwahl unterscheiden, sind verschiedene (T2-13). */
    public function test_psm_und_sprachwahl_gehoeren_in_den_schluessel(): void {
        $document = new PDFDocument(text: 'Standard', reader: PDFReaderType::Tesseract, isScanned: true, sourcePath: self::SAMPLE_PDF);
        $provider = PDFTextProvider::fromReadings(self::SAMPLE_PDF, new PDFReadings(
            texts: ['reader:tesseract:lang=deu' => 'Standard'],
            documents: ['doc:ocr:lang=deu' => $document],
        ));

        // Ohne die Optionen bleiben die Schlüssel mitgeschnittener Lesungen
        $this->assertSame('Standard', $provider->document(['forceOcr' => true, 'language' => 'deu'])->text);
        $this->assertSame('Standard', $provider->textByReader(PDFReaderType::Tesseract, options: ['language' => 'deu']));

        foreach ([['psm' => 6], ['dpi' => 400], ['auto_select_language' => true], ['auto_select_language' => false]] as $option) {
            foreach ([
                static fn (): PDFDocument => $provider->document(['forceOcr' => true, 'language' => 'deu'] + $option),
                static fn (): ?string => $provider->textByReader(PDFReaderType::Tesseract, options: ['language' => 'deu'] + $option),
            ] as $read) {
                try {
                    $read();
                    $this->fail('Text einer anderen Lesung: ' . json_encode($option));
                } catch (MissingReadingException $e) {
                    $this->assertStringContainsString(array_key_first($option) === 'auto_select_language' ? 'autolang=' : array_key_first($option) . '=', $e->getMessage());
                }
            }
        }
    }
}
