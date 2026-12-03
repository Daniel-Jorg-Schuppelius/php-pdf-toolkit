<?php
/*
 * Created on   : Thu Dec 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFHelperInvisibleTextTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Config\Config;
use PDFToolkit\Helper\PDFHelper;
use Tests\Contracts\BaseTestCase;

/**
 * OCR-Textebene am Bau erkannt, nicht am Erzeuger: unsichtbarer Text
 * (Rendermodus 3) ueber einem Seitenbild (seit 0.34.0; vorher im Core von
 * ckonverter). Handgeschriebene Ein-Seiten-PDFs.
 */
final class PDFHelperInvisibleTextTest extends BaseTestCase {
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void {
        parent::setUp();
        if (!Config::getInstance()->isExecutableAvailable(PDFHelper::TRACE_PAGE_COMMAND)) {
            $this->markTestSkipped('mutool fehlt');
        }
    }

    protected function tearDown(): void {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function test_unsichtbarer_text_ueber_seitenbild_ist_ocr_ebene(): void {
        $this->assertTrue(PDFHelper::hasInvisibleTextOverImage($this->pdf(renderMode: 3, image: true)));
    }

    public function test_sichtbarer_text_ist_digital_auch_mit_hintergrundbild(): void {
        $this->assertFalse(PDFHelper::hasInvisibleTextOverImage($this->pdf(renderMode: 0, image: true)));
    }

    public function test_unsichtbarer_text_ohne_bild_ist_keine_ocr_ebene(): void {
        $this->assertFalse(PDFHelper::hasInvisibleTextOverImage($this->pdf(renderMode: 3, image: false)));
    }

    public function test_kein_pdf_ist_false(): void {
        $noPdf = $this->files[] = sys_get_temp_dir() . '/pdf-ocrlayer-' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($noPdf, 'kein PDF');
        $this->assertFalse(PDFHelper::hasInvisibleTextOverImage($noPdf));
    }

    /** Ein-Seiten-PDF: optional ein 1x1-Graustufenbild ueber die Seite, darueber Text im Rendermodus $renderMode. */
    private function pdf(int $renderMode, bool $image): string {
        $content = ($image ? "q 595 0 0 842 0 0 cm /Im1 Do Q\n" : '') . "BT /F1 12 Tf {$renderMode} Tr 72 720 Td (Kontoauszug 1.234,56) Tj ET\n";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> /XObject << /Im1 6 0 R >> >> >>',
            '<< /Length ' . strlen($content) . " >>\nstream\n{$content}endstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            "<< /Type /XObject /Subtype /Image /Width 1 /Height 1 /ColorSpace /DeviceGray /BitsPerComponent 8 /Length 1 >>\nstream\n\x80\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        $file = $this->files[] = sys_get_temp_dir() . '/pdf-ocrlayer-' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($file, $pdf);

        return $file;
    }
}
