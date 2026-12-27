<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFHelperTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Entities\PageSize;
use PDFToolkit\Enums\PaperFormat;
use PDFToolkit\Helper\PDFHelper;
use Tests\Contracts\BaseTestCase;

final class PDFHelperTest extends BaseTestCase {
    private const SAMPLE_PDF = __DIR__ . '/../../.samples/PDF/test-text.pdf';

    public function test_is_valid_pdf_with_valid_file(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $this->assertTrue(PDFHelper::isValidPdf(self::SAMPLE_PDF));
    }

    public function test_is_valid_pdf_with_non_existent_file(): void {
        $this->assertFalse(PDFHelper::isValidPdf('/nonexistent/file.pdf'));
    }

    public function test_is_valid_pdf_with_non_pdf_file(): void {
        $tempFile = sys_get_temp_dir() . '/test.txt';
        file_put_contents($tempFile, 'This is not a PDF');

        $this->assertFalse(PDFHelper::isValidPdf($tempFile));

        unlink($tempFile);
    }

    public function test_pdf_without_extension_is_valid_and_has_text(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }
        // Wie ein Upload: Temp-Datei ohne Endung.
        $tempFile = tempnam(sys_get_temp_dir(), 'php');
        copy(self::SAMPLE_PDF, $tempFile);

        try {
            $this->assertTrue(PDFHelper::isValidPdf($tempFile));
            $this->assertTrue(PDFHelper::hasEmbeddedText($tempFile));
        } finally {
            unlink($tempFile);
        }
    }

    public function test_get_pdf_version_returns_version(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $version = PDFHelper::getPdfVersion(self::SAMPLE_PDF);
        $this->assertNotNull($version);
        $this->assertMatchesRegularExpression('/^\d+\.\d+$/', $version);
    }

    public function test_get_page_count_returns_positive_number(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $count = PDFHelper::getPageCount(self::SAMPLE_PDF);
        $this->assertGreaterThan(0, $count);
    }

    public function test_has_embedded_text_returns_true_for_text_pdf(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $this->assertTrue(PDFHelper::hasEmbeddedText(self::SAMPLE_PDF));
    }

    /** Unter demselben Pfad liegt eine andere Datei: die Antwort gilt der Datei, nicht dem Pfad (T2-12). */
    public function test_has_embedded_text_follows_the_file_not_the_path(): void {
        $scanned = __DIR__ . '/../../.samples/PDF/test-scanned.pdf';
        if (!file_exists(self::SAMPLE_PDF) || !file_exists($scanned)) {
            $this->markTestSkipped('Sample PDFs nicht vorhanden');
        }

        $path = sys_get_temp_dir() . '/pdftk-eingang-' . bin2hex(random_bytes(6)) . '.pdf';
        try {
            copy(self::SAMPLE_PDF, $path);
            $this->assertTrue(PDFHelper::hasEmbeddedText($path));
            $this->assertTrue(PDFHelper::hasEmbeddedText($path, 5), 'Weniger verlangte Zeichen folgen aus der ersten Antwort');
            $this->assertNotNull(PDFHelper::getCachedExtractedText($path));

            copy($scanned, $path);
            $this->assertNull(PDFHelper::getCachedExtractedText($path));
            $this->assertFalse(PDFHelper::hasEmbeddedText($path));
            $this->assertFalse(PDFHelper::hasEmbeddedText($path, 5));

            copy(self::SAMPLE_PDF, $path);
            $this->assertTrue(PDFHelper::hasEmbeddedText($path));
        } finally {
            unlink($path);
        }
        $this->assertFalse(PDFHelper::hasEmbeddedText($path), 'Eine gelöschte Datei hat keinen Text');
    }

    public function test_embedded_text_cache_is_bounded(): void {
        PDFHelper::clearCache();
        $paths = [];
        try {
            for ($i = 0; $i < 70; $i++) {
                // Kein PDF: die Prüfung endet am Kopf, ohne Werkzeugaufruf
                $paths[] = $path = sys_get_temp_dir() . '/pdftk-kein-pdf-' . bin2hex(random_bytes(6));
                file_put_contents($path, 'x');
                $this->assertFalse(PDFHelper::hasEmbeddedText($path));
            }
            $this->assertCount(64, (array) (new \ReflectionProperty(PDFHelper::class, 'embeddedTextCache'))->getValue());
        } finally {
            array_map(unlink(...), $paths);
            PDFHelper::clearCache();
        }
    }

    public function test_is_likely_scanned_returns_false_for_text_pdf(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $this->assertFalse(PDFHelper::isLikelyScanned(self::SAMPLE_PDF));
    }

    public function test_get_metadata_returns_array(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $metadata = PDFHelper::getMetadata(self::SAMPLE_PDF);
        $this->assertArrayHasKey('Pages', $metadata);
    }

    public function test_is_likely_scanned_returns_true_for_image_pdf(): void {
        $scannedPdf = __DIR__ . '/../../.samples/PDF/test-scanned.pdf';
        if (!file_exists($scannedPdf)) {
            $this->markTestSkipped('Scanned PDF nicht vorhanden');
        }

        $this->assertTrue(PDFHelper::isLikelyScanned($scannedPdf));
    }

    public function test_has_embedded_text_returns_false_for_image_pdf(): void {
        $scannedPdf = __DIR__ . '/../../.samples/PDF/test-scanned.pdf';
        if (!file_exists($scannedPdf)) {
            $this->markTestSkipped('Scanned PDF nicht vorhanden');
        }

        $this->assertFalse(PDFHelper::hasEmbeddedText($scannedPdf));
    }

    // === Format-Tests ===

    public function test_get_page_size_returns_page_size(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $size = PDFHelper::getPageSize(self::SAMPLE_PDF);
        $this->assertInstanceOf(PageSize::class, $size);
        $this->assertGreaterThan(0, $size->widthPt);
        $this->assertGreaterThan(0, $size->heightPt);
    }

    public function test_get_page_size_returns_null_for_invalid_file(): void {
        $size = PDFHelper::getPageSize('/nonexistent/file.pdf');
        $this->assertNull($size);
    }

    public function test_is_format_with_enum(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        // Die Beispieldatei hat 612 x 792 pt
        $this->assertTrue(PDFHelper::isFormat(self::SAMPLE_PDF, PaperFormat::LETTER));
        $this->assertFalse(PDFHelper::isFormat(self::SAMPLE_PDF, PaperFormat::A4));
    }

    public function test_is_format_with_string(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $this->assertTrue(PDFHelper::isFormat(self::SAMPLE_PDF, 'letter'));
        $this->assertFalse(PDFHelper::isFormat(self::SAMPLE_PDF, 'A4'));
    }

    public function test_is_format_returns_false_for_invalid_file(): void {
        $result = PDFHelper::isFormat('/nonexistent/file.pdf', 'A4');
        $this->assertFalse($result);
    }

    public function test_detect_format_returns_format(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $this->assertSame(PaperFormat::LETTER, PDFHelper::detectFormat(self::SAMPLE_PDF));
    }

    public function test_detect_format_returns_null_for_invalid_file(): void {
        $format = PDFHelper::detectFormat('/nonexistent/file.pdf');
        $this->assertNull($format);
    }

    public function test_is_landscape_returns_bool(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $this->assertFalse(PDFHelper::isLandscape(self::SAMPLE_PDF));
    }

    public function test_is_portrait_returns_bool(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $this->assertTrue(PDFHelper::isPortrait(self::SAMPLE_PDF));
    }

    public function test_is_landscape_and_is_portrait_are_mutually_exclusive(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $isLandscape = PDFHelper::isLandscape(self::SAMPLE_PDF);
        $isPortrait = PDFHelper::isPortrait(self::SAMPLE_PDF);

        // Genau eines sollte true sein (außer bei quadratischen PDFs)
        $size = PDFHelper::getPageSize(self::SAMPLE_PDF);
        if ($size !== null && !$size->isSquare()) {
            $this->assertNotEquals($isLandscape, $isPortrait);
        }
    }

    public function test_get_all_page_sizes_returns_array(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $sizes = PDFHelper::getAllPageSizes(self::SAMPLE_PDF);
        $this->assertNotEmpty($sizes);

        $pageCount = PDFHelper::getPageCount(self::SAMPLE_PDF);
        $this->assertCount($pageCount, $sizes);
    }

    public function test_has_uniform_page_size_returns_bool(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $this->assertTrue(PDFHelper::hasUniformPageSize(self::SAMPLE_PDF));

        $mixed = PdfProbe::boxed(sys_get_temp_dir() . '/pdfhelper-gemischt-' . bin2hex(random_bytes(6)) . '.pdf', [['media' => '0 0 595 842'], ['media' => '0 0 1191 842']]);
        try {
            $this->assertFalse(PDFHelper::hasUniformPageSize($mixed));
        } finally {
            unlink($mixed);
        }
    }

    public function test_get_format_description_returns_string(): void {
        if (!file_exists(self::SAMPLE_PDF)) {
            $this->markTestSkipped('Sample PDF nicht vorhanden');
        }

        $this->assertSame('Letter Portrait (215.9 x 279.4 mm)', PDFHelper::getFormatDescription(self::SAMPLE_PDF));
    }

    public function test_seitenmasse_gelten_fuer_die_genannte_seite(): void {
        // A4 hoch, A3 quer, A4 hoch mit Anzeigedrehung
        $path = PdfProbe::boxed(sys_get_temp_dir() . '/pdfhelper-masse-' . bin2hex(random_bytes(6)) . '.pdf', [
            ['media' => '0 0 595 842'],
            ['media' => '0 0 1191 842'],
            ['media' => '0 0 595 842', 'rotate' => 90],
        ]);

        try {
            $this->assertSame([595.0, 842.0], [PDFHelper::getPageSize($path)?->widthPt, PDFHelper::getPageSize($path)?->heightPt]);
            $second = PDFHelper::getPageSize($path, 2);
            $this->assertSame([1191.0, 842.0, 2], [$second?->widthPt, $second?->heightPt, $second?->pageNumber]);
            $this->assertEquals(PDFHelper::getAllPageSizes($path), [1 => PDFHelper::getPageSize($path), 2 => $second, 3 => PDFHelper::getPageSize($path, 3)]);

            $this->assertTrue(PDFHelper::isPortrait($path, 1));
            $this->assertTrue(PDFHelper::isLandscape($path, 2));
            $this->assertTrue(PDFHelper::isLandscape($path, 3), 'Gedreht angezeigt liegt A4 quer');
            $this->assertSame([PaperFormat::A4, PaperFormat::A3, PaperFormat::A4], array_map(static fn (int $page): ?PaperFormat => PDFHelper::detectFormat($path, $page), [1, 2, 3]));
            $this->assertTrue(PDFHelper::isFormat($path, PaperFormat::A3, 2));
            $this->assertFalse(PDFHelper::isFormat($path, PaperFormat::A4, 2));

            $this->assertNull(PDFHelper::getPageSize($path, 4), 'Seite gibt es nicht');
        } finally {
            unlink($path);
        }
    }

    public function test_seiten_eines_textes(): void {
        $this->assertSame(['eins', '', 'drei'], PDFHelper::textPages("eins\f\fdrei\f"), 'Der letzte Seitenvorschub beendet die letzte Seite');
        $this->assertSame(['eins', 'zwei'], PDFHelper::textPages("eins\fzwei"));
        $this->assertSame(['eins', ''], PDFHelper::textPages("eins\f\f"), 'Eine leere letzte Seite zählt');
    }
}
