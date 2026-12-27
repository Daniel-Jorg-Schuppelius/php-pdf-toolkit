<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFReaderRegistryMixedPagesTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Registries;

use CommonToolkit\Helper\Platform;
use PDFToolkit\Entities\{PDFDocument, WordBox};
use PDFToolkit\Enums\PDFReaderType;
use PDFToolkit\Helper\{OcrCache, PDFHelper, PDFSplitHelper, PDFTextProvider, RasterLimit};
use PDFToolkit\Readers\{PDFToTextReader, TesseractReader};
use PDFToolkit\Registries\PDFReaderRegistry;
use Symfony\Component\Process\Process;
use Tests\Contracts\BaseTestCase;
use Tests\Helper\{PdfProbe, ScanPdf};

/**
 * Dokumente, in denen nur ein Teil der Seiten eine Textebene trägt: Der Text
 * enthält alle Seiten in ihrer Reihenfolge, OCR läuft nur für die übrigen.
 */
final class PDFReaderRegistryMixedPagesTest extends BaseTestCase {
    private const string LETTER = "Dear customer, please find attached the invoice for the delivery.\nWe kindly ask you for payment within fourteen days.";
    private const string INVOICE = "Invoice number 4711 from the supplier\nTotal amount to be paid is 1234.50 EUR\nThank you for your order";
    private const string SECOND_INVOICE = "Invoice number 4712 from the supplier\nTotal amount to be paid is 99.90 EUR\nThank you for your order";

    private string $workDir = '';

    protected function setUp(): void {
        parent::setUp();
        if (!(new TesseractReader)->isAvailable() || !(new PDFToTextReader)->isAvailable() || !PDFSplitHelper::isPageExtractionAvailable()) {
            $this->markTestSkipped('tesseract, pdftoppm, pdftotext oder ein Werkzeug zum Herauslösen fehlt');
        }
        PDFReaderRegistry::resetInstance();
        OcrCache::configure(enabled: false);
        $this->workDir = sys_get_temp_dir() . '/pdftk-mixed-' . bin2hex(random_bytes(6));
        mkdir($this->workDir, 0700);
    }

    protected function tearDown(): void {
        RasterLimit::reset();
        OcrCache::reset();
        if ($this->workDir !== '') {
            PdfProbe::removeDir($this->workDir);
        }
        parent::tearDown();
    }

    public function test_gescannte_seite_hinter_einer_textseite_steht_im_text(): void {
        $document = $this->extract([['text' => self::LETTER], ['scan' => self::INVOICE]]);

        $pages = $this->pages($document, 2);
        $this->assertStringContainsString('Dear customer', $pages[0]);
        $this->assertStringContainsString('4711', $pages[1]);
        $this->assertSame(PDFReaderType::Pdftotext, $document->reader);
        $this->assertTrue($document->isScanned);
        $this->assertSame([2], $document->getMeta(PDFDocument::META_OCR_PAGES));
        $this->assertSame([], $document->unreadPages());
    }

    public function test_seiten_stehen_in_ihrer_reihenfolge_und_leere_bleiben_leer(): void {
        $document = $this->extract([['scan' => self::INVOICE], ['text' => self::LETTER], [], ['scan' => self::SECOND_INVOICE], ['text' => 'Attachment 1']]);

        $pages = $this->pages($document, 5);
        $this->assertStringContainsString('4711', $pages[0]);
        $this->assertStringContainsString('Dear customer', $pages[1]);
        $this->assertSame('', trim($pages[2]));
        $this->assertStringContainsString('4712', $pages[3]);
        $this->assertSame('Attachment 1', trim($pages[4]));
        $this->assertSame([1, 4], $document->getMeta(PDFDocument::META_OCR_PAGES));
        $this->assertSame([], $document->unreadPages());
    }

    public function test_stempel_auf_einem_scan_ist_keine_textebene(): void {
        $document = $this->extract([['text' => self::LETTER], ['text' => 'Received', 'scan' => self::INVOICE]]);

        $pages = $this->pages($document, 2);
        $this->assertStringContainsString('Received', $pages[1]);
        $this->assertStringContainsString('4711', $pages[1]);
    }

    public function test_text_mit_leerer_seite_braucht_keine_ocr(): void {
        $document = $this->extract([['text' => self::LETTER], [], ['text' => 'Attachment 1']]);

        $this->pages($document, 3);
        $this->assertFalse($document->isScanned);
        $this->assertSame([], $document->metadata);
    }

    public function test_reines_textdokument_bleibt_unveraendert(): void {
        $path = ScanPdf::write($this->workDir . '/text.pdf', [['text' => self::LETTER], ['text' => self::LETTER]]);
        $plain = (new PDFToTextReader)->extractText($path);

        $document = PDFReaderRegistry::getInstance()->extractText($path, ['language' => 'eng', 'qualityCheck' => false, 'dpi' => 150]);

        $this->assertSame($plain, $document->text);
        $this->assertFalse($document->isScanned);
        $this->assertSame([], $document->metadata);
    }

    public function test_zu_viele_gescannte_seiten_gelten_als_nicht_gelesen(): void {
        RasterLimit::configureMaxPages(1);

        $document = $this->extract([['text' => self::LETTER], ['scan' => self::INVOICE], ['scan' => self::SECOND_INVOICE]]);

        $this->assertStringContainsString('Dear customer', (string) $document->text);
        $this->assertSame([2, 3], $document->unreadPages());
        $this->assertFalse($document->isScanned);
    }

    public function test_nicht_lesbare_seite_wird_genannt_die_uebrigen_bleiben(): void {
        $path = ScanPdf::write($this->workDir . '/broken.pdf', [
            ['text' => self::LETTER],
            ['scan' => self::INVOICE],
            ['scan' => "This page is BROKEN for the engine\nand cannot be read at all"],
        ]);

        // Der selektive Weg versucht hier erst das ganze Dokument und behält danach die Textebene
        foreach (['extractText', 'extractWithSelectiveOcr'] as $method) {
            $result = $this->probeWithFailingPage($method, $path);

            $pages = PDFHelper::textPages((string) $result['text']);
            $this->assertCount(3, $pages, $method);
            $this->assertStringContainsString('Dear customer', $pages[0]);
            $this->assertStringContainsString('4711', $pages[1]);
            $this->assertSame('', trim($pages[2]));
            $this->assertSame([3], $result['unreadPages'], $method);
            $this->assertTrue($result['isScanned']);
            $this->assertFalse($result['ocrFailed'], 'Text liegt vor, nur unvollständig');
        }
    }

    public function test_selektive_ocr_nennt_eine_nicht_lesbare_seite(): void {
        $path = ScanPdf::write($this->workDir . '/broken.pdf', [['text' => self::LETTER], ['scan' => 'This page is BROKEN']]);

        $result = $this->probeWithFailingPage('extractWithSelectiveOcr', $path);

        $this->assertStringContainsString('Dear customer', (string) $result['text']);
        $this->assertSame([2], $result['unreadPages']);
        $this->assertFalse($result['isScanned']);
    }

    public function test_selektive_ocr_liest_die_haelfte_der_seiten_nach(): void {
        $document = $this->extractSelective([['text' => self::LETTER], ['scan' => self::INVOICE]]);

        $pages = $this->pages($document, 2);
        $this->assertStringContainsString('Dear customer', $pages[0]);
        $this->assertStringContainsString('4711', $pages[1]);
        $this->assertTrue($document->getMeta('selectiveOcr'));
        $this->assertSame([2], $document->getMeta('lowQualityPages'));
    }

    public function test_selektive_ocr_zaehlt_nur_seiten_des_dokuments(): void {
        $document = $this->extractSelective([['text' => self::LETTER], ['text' => self::LETTER], ['scan' => self::INVOICE]]);

        $this->pages($document, 3);
        $this->assertSame(1, substr_count((string) $document->text, '4711'));
        $this->assertSame([3], $document->getMeta('lowQualityPages'));
    }

    public function test_selektive_ocr_liest_bei_vielen_scans_das_ganze_dokument(): void {
        $document = $this->extractSelective([['text' => self::LETTER], ['scan' => self::INVOICE], ['scan' => self::SECOND_INVOICE]]);

        $this->assertTrue($document->isScanned);
        foreach (['Dear customer', '4711', '4712'] as $expected) {
            $this->assertStringContainsString($expected, (string) $document->text);
        }
    }

    public function test_wortboxen_kommen_nur_auf_der_gescannten_seite_aus_der_ocr(): void {
        $path = ScanPdf::write($this->workDir . '/boxes.pdf', [['text' => self::LETTER], ['scan' => self::INVOICE], ['text' => self::LETTER]]);

        foreach (['extractText', 'extractWithSelectiveOcr'] as $method) {
            $document = PDFReaderRegistry::getInstance()->$method($path, ['language' => 'eng', 'qualityCheck' => false, 'dpi' => 150]);
            $this->assertSame([2], $document->ocrPages(), $method);

            $boxes = (new PDFTextProvider($path, $document))->wordBoxes('eng');

            $pages = array_map(static fn (WordBox $box): int => $box->page, $boxes);
            $this->assertSame([1, 2, 3], array_values(array_unique($pages)), $method);
            foreach ($boxes as $box) {
                $this->assertSame($box->page === 2, $box->confidence !== null, "Seite {$box->page}: {$box->text}");
            }
            $this->assertContains('4711', array_map(static fn (WordBox $box): string => $box->text, $boxes));
        }
    }

    public function test_wortboxen_eines_ganz_gescannten_dokuments_kommen_aus_der_ocr(): void {
        $path = ScanPdf::write($this->workDir . '/scan.pdf', [['scan' => self::INVOICE], ['scan' => self::SECOND_INVOICE]]);

        $boxes = (new PDFTextProvider($path))->wordBoxes('eng');

        $this->assertSame([1, 2], array_values(array_unique(array_map(static fn (WordBox $box): int => $box->page, $boxes))));
        $this->assertNotContains(null, array_map(static fn (WordBox $box): ?float => $box->confidence, $boxes));
    }

    public function test_ohne_erkannte_woerter_behaelt_die_seite_ihre_textebene(): void {
        $path = ScanPdf::write($this->workDir . '/stamp.pdf', [['text' => self::LETTER], ['text' => 'Received'], ['text' => 'Received']]);
        $document = new PDFDocument('', PDFReaderType::Pdftotext, true, $path, [PDFDocument::META_OCR_PAGES => [2, 3]]);
        RasterLimit::configureMaxPages(1);

        $boxes = (new PDFTextProvider($path, $document))->wordBoxes('eng');

        $this->assertSame([1, 2, 3], array_values(array_unique(array_map(static fn (WordBox $box): int => $box->page, $boxes))));
        $this->assertContains('Received', array_map(static fn (WordBox $box): string => $box->text, $boxes));
    }

    /** @param list<array{text?: string, scan?: string}> $pages */
    private function extract(array $pages): PDFDocument {
        return PDFReaderRegistry::getInstance()->extractText(ScanPdf::write($this->workDir . '/mixed.pdf', $pages), ['language' => 'eng', 'qualityCheck' => false, 'dpi' => 150]);
    }

    /** @param list<array{text?: string, scan?: string}> $pages */
    private function extractSelective(array $pages): PDFDocument {
        return PDFReaderRegistry::getInstance()->extractWithSelectiveOcr(ScanPdf::write($this->workDir . '/mixed.pdf', $pages), ['language' => 'eng', 'qualityCheck' => false, 'dpi' => 150]);
    }

    /** @return list<string> */
    private function pages(PDFDocument $document, int $expected): array {
        $pages = explode("\f", (string) $document->text);
        $this->assertSame('', array_pop($pages), 'Jede Seite endet mit einem Seitenvorschub');
        $this->assertCount($expected, $pages);

        return $pages;
    }

    /**
     * Tesseract, das an der Seite mit dem Wort BROKEN wie nach einem Abschuss durch
     * den Kernel endet; OCRmyPDF scheitert ganz.
     *
     * @return array{text: ?string, isScanned: bool, ocrFailed: bool, unreadPages: list<int>}
     */
    private function probeWithFailingPage(string $method, string $pdf): array {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Die Stellvertreter sind sh-Skripte.');
        }
        $tesseract = (string) Platform::findExecutable('tesseract');
        $bin = $this->workDir . '/bin';
        if (!is_dir($bin)) {
            mkdir($bin, 0700);
        }
        file_put_contents($bin . '/tesseract', "#!/bin/sh\n{$tesseract} \"\$@\" || exit \$?\n[ -f \"\$2.txt\" ] && grep -q BROKEN \"\$2.txt\" && exit 137\nexit 0\n");
        file_put_contents($bin . '/ocrmypdf', "#!/bin/sh\nexit 1\n");
        chmod($bin . '/tesseract', 0700);
        chmod($bin . '/ocrmypdf', 0700);

        $process = new Process(
            [PHP_BINARY, dirname(__DIR__) . '/scripts/reader_probe.php', $method, $pdf],
            null,
            ['PATH' => $bin . PATH_SEPARATOR . (getenv('PATH') ?: '/usr/bin:/bin')],
            null,
            300.0,
        );
        $process->run();

        $lines = preg_split('/\R/', trim($process->getOutput())) ?: [];
        /** @var array{text: ?string, isScanned: bool, ocrFailed: bool, unreadPages: list<int>}|null $decoded */
        $decoded = json_decode((string) end($lines), true);
        $this->assertIsArray($decoded, "Probe ohne JSON-Ergebnis (Exit {$process->getExitCode()}): " . $process->getOutput() . $process->getErrorOutput());

        return $decoded;
    }
}
