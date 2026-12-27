<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : WkhtmltopdfWriterTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Writers;

use CommonToolkit\Helper\FileSystem\Folder;
use CommonToolkit\Helper\Platform;
use PDFToolkit\Entities\PDFContent;
use PDFToolkit\Enums\PDFWriterType;
use PDFToolkit\Writers\{DompdfWriter, WkhtmltopdfWriter};
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Contracts\BaseTestCase;

final class WkhtmltopdfWriterTest extends BaseTestCase {
    private WkhtmltopdfWriter $writer;
    private string $tempDir;

    protected function setUp(): void {
        $this->writer = new WkhtmltopdfWriter;
        $this->tempDir = sys_get_temp_dir();
    }

    public function test_get_name(): void {
        $this->assertSame(PDFWriterType::Wkhtmltopdf, WkhtmltopdfWriter::getType());
    }

    public function test_get_priority(): void {
        $this->assertEquals(30, WkhtmltopdfWriter::getPriority());
    }

    public function test_supports_html(): void {
        $this->assertTrue(WkhtmltopdfWriter::supportsHtml());
    }

    public function test_supports_text(): void {
        $this->assertTrue(WkhtmltopdfWriter::supportsText());
    }

    public function test_is_available_returns_bool(): void {
        $this->assertSame(Platform::findExecutable('wkhtmltopdf') !== null, $this->writer->isAvailable());
    }

    public function test_can_handle_returns_correct_value(): void {
        $content = PDFContent::fromHtml('<p>Test</p>');

        // Wenn wkhtmltopdf verfügbar ist, sollte canHandle true sein
        if ($this->writer->isAvailable()) {
            $this->assertTrue($this->writer->canHandle($content));
        } else {
            $this->assertFalse($this->writer->canHandle($content));
        }
    }

    #[Group('integration')]
    #[Group('external')]
    public function test_create_pdf_from_html(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('wkhtmltopdf is not available');
        }

        $html = '<html><body><h1>wkhtmltopdf Test</h1><p>Hello World</p></body></html>';
        $content = PDFContent::fromHtml($html);
        $outputPath = $this->tempDir . '/wkhtmltopdf_test_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
            $this->assertGreaterThan(0, filesize($outputPath));

            // Prüfe PDF-Header
            $pdfContent = (string) file_get_contents($outputPath);
            $this->assertStringStartsWith('%PDF-', $pdfContent);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    #[Group('external')]
    public function test_create_pdf_from_text(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('wkhtmltopdf is not available');
        }

        $text = "wkhtmltopdf Text Test\n\nZeile 1\nZeile 2\nZeile 3";
        $content = PDFContent::fromText($text);
        $outputPath = $this->tempDir . '/wkhtmltopdf_text_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    #[Group('external')]
    public function test_create_pdf_with_metadata(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('wkhtmltopdf is not available');
        }

        $html = '<html><body><h1>Metadata Test</h1></body></html>';
        $content = PDFContent::fromHtml($html, [
            'title' => 'wkhtmltopdf Titel',
            'author' => 'wkhtmltopdf Autor',
            'subject' => 'wkhtmltopdf Betreff',
        ]);
        $outputPath = $this->tempDir . '/wkhtmltopdf_meta_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    #[Group('external')]
    public function test_create_pdf_with_advanced_css(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('wkhtmltopdf is not available');
        }

        // wkhtmltopdf hat die beste CSS-Unterstützung (WebKit)
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
    <style>
        body { font-family: Arial, sans-serif; }
        h1 { 
            color: #2c3e50; 
            border-bottom: 3px solid #3498db;
            padding-bottom: 10px;
        }
        .gradient {
            background: linear-gradient(to right, #3498db, #2ecc71);
            color: white;
            padding: 20px;
            border-radius: 10px;
        }
        table { 
            border-collapse: collapse; 
            width: 100%;
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
        }
        th { background-color: #3498db; color: white; }
        th, td { padding: 12px; border: 1px solid #ddd; }
        tr:nth-child(even) { background-color: #f2f2f2; }
    </style>
</head>
<body>
    <h1>Advanced CSS Test</h1>
    <div class="gradient">
        <p>Gradient Background with border-radius</p>
    </div>
    <table>
        <tr><th>Feature</th><th>Support</th></tr>
        <tr><td>Gradients</td><td>Yes</td></tr>
        <tr><td>Border-radius</td><td>Yes</td></tr>
        <tr><td>Box-shadow</td><td>Yes</td></tr>
    </table>
</body>
</html>
HTML;

        $content = PDFContent::fromHtml($html);
        $outputPath = $this->tempDir . '/wkhtmltopdf_css_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    #[Group('external')]
    public function test_create_pdf_with_landscape_orientation(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('wkhtmltopdf is not available');
        }

        $html = '<html><body><h1>Landscape Test</h1></body></html>';
        $content = PDFContent::fromHtml($html);
        $outputPath = $this->tempDir . '/wkhtmltopdf_landscape_' . uniqid() . '.pdf';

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
    #[Group('external')]
    public function test_create_pdf_string(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('wkhtmltopdf is not available');
        }

        $html = '<html><body><p>String Test</p></body></html>';
        $content = PDFContent::fromHtml($html);

        $pdfString = $this->writer->createPdfString($content);

        $this->assertNotNull($pdfString);
        $this->assertStringStartsWith('%PDF-', $pdfString);
        $this->assertGreaterThan(100, strlen($pdfString));
    }

    #[Group('integration')]
    #[Group('external')]
    public function test_create_pdf_with_different_paper_sizes(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('wkhtmltopdf is not available');
        }

        $html = '<html><body><h1>Paper Size Test</h1></body></html>';
        $content = PDFContent::fromHtml($html);

        $paperSizes = ['A4', 'A5', 'Letter', 'Legal'];

        foreach ($paperSizes as $size) {
            $outputPath = $this->tempDir . '/wkhtmltopdf_' . strtolower($size) . '_' . uniqid() . '.pdf';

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
    #[Group('external')]
    public function test_create_pdf_with_margins(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('wkhtmltopdf is not available');
        }

        $html = '<html><body><h1>Margin Test</h1><p>Content with custom margins</p></body></html>';
        $content = PDFContent::fromHtml($html);
        $outputPath = $this->tempDir . '/wkhtmltopdf_margins_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath, [
                'margins' => [
                    'top' => '30mm',
                    'bottom' => '30mm',
                    'left' => '20mm',
                    'right' => '20mm',
                ],
            ]);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    #[Group('external')]
    public function test_create_pdf_with_special_characters(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('wkhtmltopdf is not available');
        }

        $html = '<html><head><meta charset="UTF-8"></head><body><p>Sonderzeichen: äöü ÄÖÜ ß € © ® ™ α β γ δ</p></body></html>';
        $content = PDFContent::fromHtml($html);
        $outputPath = $this->tempDir . '/wkhtmltopdf_special_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    #[Group('external')]
    public function test_create_pdf_with_grayscale(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('wkhtmltopdf is not available');
        }

        $html = '<html><body style="background: #3498db;"><h1 style="color: red;">Grayscale Test</h1></body></html>';
        $content = PDFContent::fromHtml($html);
        $outputPath = $this->tempDir . '/wkhtmltopdf_grayscale_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath, [
                'grayscale' => true,
            ]);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    #[Group('external')]
    public function test_create_pdf_with_custom_dpi(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('wkhtmltopdf is not available');
        }

        $html = '<html><body><h1>DPI Test</h1></body></html>';
        $content = PDFContent::fromHtml($html);
        $outputPath = $this->tempDir . '/wkhtmltopdf_dpi_' . uniqid() . '.pdf';

        try {
            $result = $this->writer->createPdf($content, $outputPath, [
                'dpi' => 150,
            ]);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    /**
     * Scan 03.12.2026, S4-11: HTML aus fremden Dokumenten darf weder lokale Dateien
     * einbinden noch Skripte ausfuehren. Geprueft am gebauten Befehl - laeuft auch
     * ohne installiertes wkhtmltopdf.
     */
    public function test_command_blocks_local_files_and_javascript_by_default(): void {
        $command = $this->buildCommand([]);

        $this->assertStringContainsString(' --disable-local-file-access ', $command);
        $this->assertStringContainsString(' --disable-javascript ', $command);
        $this->assertStringNotContainsString('--allow ', $command);
        $this->assertStringNotContainsString('--enable-local-file-access', $command);
    }

    public function test_command_allows_only_named_local_paths(): void {
        $command = $this->buildCommand(['allow_local_paths' => ['/srv/briefpapier', "/tmp/o'brien"], 'disable_javascript' => false]);

        $this->assertStringContainsString(' --disable-local-file-access ', $command);
        $this->assertStringContainsString(' --allow ' . escapeshellarg('/srv/briefpapier') . ' ', $command);
        $this->assertStringContainsString(' --allow ' . escapeshellarg("/tmp/o'brien") . ' ', $command);
        $this->assertStringNotContainsString('--disable-javascript', $command);
    }

    /** Die Option der anderen Writer gilt auch hier, als Pfad oder Liste. */
    public function test_command_takes_chroot_as_local_path(): void {
        $this->assertStringContainsString(' --allow ' . escapeshellarg('/srv/briefpapier') . ' ', $this->buildCommand(['chroot' => '/srv/briefpapier']));

        $command = $this->buildCommand(['chroot' => ['/srv/logos', '/srv/schriften'], 'allow_local_paths' => ['/srv/briefpapier']]);
        foreach (['/srv/logos', '/srv/schriften', '/srv/briefpapier'] as $path) {
            $this->assertStringContainsString(' --allow ' . escapeshellarg($path) . ' ', $command);
        }
    }

    /** Ein <iframe> auf eine interne Adresse stünde sonst lesbar in der PDF. */
    public function test_command_blocks_network_by_default(): void {
        foreach ([[], ['remote_enabled' => false], ['chroot' => '/srv/briefpapier']] as $options) {
            $command = $this->buildCommand($options);
            $this->assertStringContainsString(' --proxy http://127.0.0.1:1 ', $command);
            $this->assertStringContainsString(' --load-error-handling ignore ', $command, 'Ein gesperrtes Bild darf den Lauf nicht abbrechen');
            $this->assertStringContainsString(' --load-media-error-handling ignore ', $command);
            $this->assertStringNotContainsString('--bypass-proxy-for', $command);
        }
    }

    public function test_command_allows_network_only_on_request(): void {
        $command = $this->buildCommand(['remote_enabled' => true]);

        $this->assertStringNotContainsString('--proxy', $command);
        $this->assertStringContainsString(' --disable-local-file-access ', $command);
        $this->assertStringContainsString(' --disable-javascript ', $command);
    }

    /** Wer das Kommando über Config::buildCommand() baut, bekommt dieselben Sperren. */
    public function test_configured_command_carries_the_same_locks(): void {
        $config = json_decode((string) file_get_contents(__DIR__ . '/../../config/executables.json'), true, 512, JSON_THROW_ON_ERROR);
        $template = ' ' . implode(' ', $config['shellExecutables']['wkhtmltopdf']['arguments']) . ' ';

        foreach (['--disable-local-file-access', '--disable-javascript', '--proxy http://127.0.0.1:1', '--load-error-handling ignore', '--load-media-error-handling ignore'] as $lock) {
            $this->assertStringContainsString(" {$lock} ", $this->buildCommand([]));
            $this->assertStringContainsString(" {$lock} ", $template);
        }
    }

    /**
     * wkhtmltopdf meldet eine nicht geladene Netzquelle mit Rückgabewert 1, obwohl
     * die PDF fertig ist (hier ein Stellvertreter, das Werkzeug ist selten installiert).
     */
    public function test_blocked_network_source_does_not_discard_the_pdf(): void {
        $dir = Folder::createTemp('wkhtmltopdf_test_');
        try {
            $this->assertTrue((new DompdfWriter)->createPdf(PDFContent::fromHtml('<p>Rechnung</p>'), "{$dir}/fertig.pdf"));
            $finished = 'for last; do :; done; cp ' . escapeshellarg("{$dir}/fertig.pdf") . ' "$last"; ';
            $refused = 'echo "Exit with code 1 due to network error: ConnectionRefusedError" >&2; exit 1';
            $content = PDFContent::fromHtml('<p>x</p><iframe src="http://192.0.2.1/"></iframe>');
            $target = "{$dir}/ziel.pdf";

            $this->assertTrue($this->standIn($dir, $finished . $refused)->createPdf($content, $target));
            $this->assertFileEquals("{$dir}/fertig.pdf", $target);

            // Mit freigegebenem Netz ist es ein Fehler, ohne fertige PDF ebenso; die vorhandene Datei bleibt
            file_put_contents($target, 'alt');
            $this->assertFalse($this->standIn($dir, $finished . $refused)->createPdf($content, $target, ['remote_enabled' => true]));
            $this->assertFalse($this->standIn($dir, $refused)->createPdf($content, $target));
            $this->assertFalse($this->standIn($dir, $finished . 'exit 1')->createPdf($content, $target));
            $this->assertStringEqualsFile($target, 'alt');
        } finally {
            Folder::delete($dir, true);
        }
    }

    private function standIn(string $dir, string $script): WkhtmltopdfWriter {
        file_put_contents("{$dir}/wkhtmltopdf", "#!/bin/sh\n{$script}\n");
        chmod("{$dir}/wkhtmltopdf", 0755);
        $writer = new WkhtmltopdfWriter;
        (new ReflectionProperty(WkhtmltopdfWriter::class, 'executableConfig'))->setValue($writer, ['path' => "{$dir}/wkhtmltopdf"]);

        return $writer;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function buildCommand(array $options): string {
        $method = new ReflectionMethod(WkhtmltopdfWriter::class, 'buildCommand');

        return (string) $method->invoke(new WkhtmltopdfWriter, '/tmp/in.html', '/tmp/out.pdf', PDFContent::fromHtml('<p>x</p>'), $options);
    }
}
