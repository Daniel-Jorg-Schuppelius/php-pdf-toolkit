<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TcpdfWriterTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Writers;

use PDFToolkit\Entities\PDFContent;
use PDFToolkit\Enums\PDFWriterType;
use PDFToolkit\Writers\TcpdfWriter;
use PHPUnit\Framework\Attributes\Group;
use Tests\Contracts\BaseTestCase;
use Tests\Helper\PdfProbe;

final class TcpdfWriterTest extends BaseTestCase {
    private TcpdfWriter $writer;
    private string $tempDir;

    protected function setUp(): void {
        $this->writer = new TcpdfWriter;
        $this->tempDir = sys_get_temp_dir();
    }

    public function test_get_name(): void {
        $this->assertSame(PDFWriterType::Tcpdf, TcpdfWriter::getType());
    }

    public function test_get_priority(): void {
        $this->assertEquals(20, TcpdfWriter::getPriority());
    }

    public function test_supports_html(): void {
        $this->assertTrue(TcpdfWriter::supportsHtml());
    }

    public function test_supports_text(): void {
        $this->assertTrue(TcpdfWriter::supportsText());
    }

    public function test_is_available_returns_bool(): void {
        // TCPDF ist optional, also prüfen wir nur den Rückgabetyp
        $this->assertIsBool($this->writer->isAvailable());
    }

    public function test_can_handle_returns_correct_value(): void {
        $content = PDFContent::fromHtml('<p>Test</p>');

        // Wenn TCPDF verfügbar ist, sollte canHandle true sein
        if ($this->writer->isAvailable()) {
            $this->assertTrue($this->writer->canHandle($content));
        } else {
            $this->assertFalse($this->writer->canHandle($content));
        }
    }

    #[Group('integration')]
    public function test_create_pdf_from_html(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $html = '<html><body><h1>TCPDF Test</h1><p>Hello World</p></body></html>';
        $content = PDFContent::fromHtml($html);
        $outputPath = $this->tempDir . '/tcpdf_test_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
            $this->assertGreaterThan(0, filesize($outputPath));

            // Prüfe PDF-Header
            $pdfContent = file_get_contents($outputPath);
            $this->assertStringStartsWith('%PDF-', $pdfContent);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    public function test_create_pdf_from_text(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $text = "TCPDF Text Test\n\nZeile 1\nZeile 2\nZeile 3";
        $content = PDFContent::fromText($text);
        $outputPath = $this->tempDir . '/tcpdf_text_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    public function test_create_pdf_with_metadata(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $html = '<html><body><h1>Metadata Test</h1></body></html>';
        $content = PDFContent::fromHtml($html, [
            'title' => 'TCPDF Titel',
            'author' => 'TCPDF Autor',
            'subject' => 'TCPDF Betreff',
        ]);
        $outputPath = $this->tempDir . '/tcpdf_meta_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    public function test_create_pdf_with_css(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        // TCPDF hat eingeschränkte CSS-Unterstützung
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
    <style>
        body { font-family: helvetica; font-size: 12pt; }
        h1 { color: #0000FF; }
        table { border: 1px solid black; }
        td { padding: 5px; }
    </style>
</head>
<body>
    <h1>TCPDF CSS Test</h1>
    <table>
        <tr><td>Zelle 1</td><td>Zelle 2</td></tr>
    </table>
</body>
</html>
HTML;

        $content = PDFContent::fromHtml($html);
        $outputPath = $this->tempDir . '/tcpdf_css_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    public function test_create_pdf_with_landscape_orientation(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $html = '<html><body><h1>Landscape Test</h1></body></html>';
        $content = PDFContent::fromHtml($html);
        $outputPath = $this->tempDir . '/tcpdf_landscape_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath, [
                'orientation' => 'landscape',
            ]);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    public function test_create_pdf_string(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $html = '<html><body><p>String Test</p></body></html>';
        $content = PDFContent::fromHtml($html);

        $pdfString = $this->writer->createPdfString($content);

        $this->assertNotNull($pdfString);
        $this->assertStringStartsWith('%PDF-', $pdfString);
        $this->assertGreaterThan(100, strlen($pdfString));
    }

    #[Group('integration')]
    public function test_create_pdf_with_different_paper_sizes(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $html = '<html><body><h1>Paper Size Test</h1></body></html>';
        $content = PDFContent::fromHtml($html);

        $paperSizes = ['A4', 'A5', 'LETTER', 'LEGAL'];

        foreach ($paperSizes as $size) {
            $outputPath = $this->tempDir . '/tcpdf_' . strtolower($size) . '_' . uniqid() . '.pdf';

            try {
                $result = $this->writer->createPdf($content, $outputPath, [
                    'paper_size' => $size,
                ]);

                $this->assertTrue($result, "Failed for paper size: $size");
                $this->assertFileExists($outputPath);
            } finally {
                @unlink($outputPath);
            }
        }
    }

    #[Group('integration')]
    public function test_create_pdf_with_special_characters(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $html = '<html><body><p>Sonderzeichen: äöü ÄÖÜ ß € © ®</p></body></html>';
        $content = PDFContent::fromHtml($html);
        $outputPath = $this->tempDir . '/tcpdf_special_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    public function test_create_pdf_with_margins(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $html = '<html><body><h1>Margin Test</h1><p>Content with custom margins</p></body></html>';
        $content = PDFContent::fromHtml($html);
        $outputPath = $this->tempDir . '/tcpdf_margins_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath, [
                'margins' => [
                    'top' => 30,
                    'bottom' => 30,
                    'left' => 20,
                    'right' => 20,
                ],
            ]);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    public function test_lokale_bilder_nur_aus_genannten_ordnern(): void {
        // Im Arbeitsverzeichnis: Dort liest TCPDF 7 von sich aus
        $directory = 'var/tcpdf-bild-' . bin2hex(random_bytes(6));
        mkdir($directory . '/daneben', 0700, true);
        $root = (string) realpath($directory);
        try {
            $image = imagecreatetruecolor(60, 40);
            imagefilledrectangle($image, 0, 0, 59, 39, (int) imagecolorallocate($image, 200, 10, 10));
            imagepng($image, $root . '/bild.png');
            $svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="60" height="40"><image xlink:href="' . $root . '/bild.png" width="60" height="40"/></svg>';
            file_put_contents($root . '/bild.svg', $svg);
            $sources = [
                'absolut' => $root . '/bild.png',
                'file' => 'file://' . $root . '/bild.png',
                'relativ' => $directory . '/bild.png',
                'svg' => $root . '/bild.svg',
                'svg in data' => 'data:image/svg+xml;base64,' . base64_encode($svg),
            ];

            foreach ($sources as $name => $source) {
                $this->assertSame(0, $this->countImages($source), $name . ' ohne Freigabe');
                $this->assertSame(0, $this->countImages($source, $root . '/daneben'), $name . ' mit anderem Ordner');
                $this->assertSame(1, $this->countImages($source, $root), $name . ' mit Freigabe');
            }
            $this->assertSame(1, $this->countImages('data:image/png;base64,' . base64_encode((string) file_get_contents($root . '/bild.png'))), 'Eingebettete Bilder gehen immer');
        } finally {
            PdfProbe::removeDir($root);
        }
    }

    private function countImages(string $source, ?string $chroot = null): int {
        $pdf = $this->writer->createPdfString(PDFContent::fromHtml('<html><body><p>Text</p><img src="' . $source . '"></body></html>'), $chroot === null ? [] : ['chroot' => $chroot]);
        $this->assertNotNull($pdf, 'Das übrige Dokument entsteht trotzdem');

        return substr_count($pdf, '/Subtype /Image');
    }
}
