<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : OcrSkippedPageTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Readers;

use CommonToolkit\Helper\Platform;
use PDFToolkit\Helper\{PDFOcrHelper, PDFPageHelper};
use Symfony\Component\Process\Process;
use Tests\Contracts\BaseTestCase;
use Tests\Helper\PdfProbe;

/**
 * Scheitert Tesseract an einer Seite, übernimmt ocrmypdf sie ohne Text und
 * endet mit 0. Der Helfer nennt die Seiten, der Reader liefert kein
 * Teilergebnis, die Registry trennt "gescheitert" von "keine Schrift"
 * (Nachscan 25.12.2026). Geprüft mit dem echten ocrmypdf und einem Tesseract,
 * das an einer Seite scheitert, in einem eigenen Prozess.
 */
final class OcrSkippedPageTest extends BaseTestCase {
    private const FONT = __DIR__ . '/../../vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf';

    private string $workDir = '';

    protected function setUp(): void {
        parent::setUp();
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Der Stellvertreter ist ein sh-Skript.');
        }
        if (!PDFOcrHelper::isAvailable() || !PDFPageHelper::isAvailable() || !function_exists('imagettftext') || !is_file(self::FONT) || Platform::findExecutable('pdftotext') === null) {
            $this->markTestSkipped('ocrmypdf, mutool, pdftotext oder GD mit FreeType nicht verfügbar');
        }
        $this->workDir = sys_get_temp_dir() . '/pdftk-ocrskip-' . bin2hex(random_bytes(6));
        mkdir($this->workDir . '/bin', 0700, true);
        mkdir($this->workDir . '/tmp', 0700);
    }

    protected function tearDown(): void {
        if ($this->workDir !== '') {
            PdfProbe::removeDir($this->workDir);
        }
        parent::tearDown();
    }

    public function test_textausgabe_nennt_die_gescheiterten_seiten(): void {
        $this->assertSame([], PDFOcrHelper::skippedPages("Seite eins\n\fSeite zwei\n"));
        $this->assertSame([], PDFOcrHelper::skippedPages(''));
        $this->assertSame([2], PDFOcrHelper::skippedPages("Seite eins\n\f[skipped page]\f\fSeite vier"));
        // Nicht verlangte Nachbarseiten teilen sich einen Abschnitt
        $this->assertSame([4, 7], PDFOcrHelper::skippedPages("[OCR skipped on page(s) 1-3]\f[skipped page]\f[OCR skipped on page(s) 5]\fText\f[skipped page]"));
        // Ältere Versionen nennen jede Seite einzeln
        $this->assertSame([3], PDFOcrHelper::skippedPages("[OCR skipped on page 1]\f[OCR skipped on page 2]\f[skipped page]"));
        // Der Wortlaut mitten im Text einer Seite ist Text
        $this->assertSame([], PDFOcrHelper::skippedPages('Hinweis: [skipped page] steht im Beleg'));
    }

    public function test_uebersprungene_seiten_werden_gemeldet(): void {
        $scan = $this->scan(['Rechnung 1001', 'Rechnung 2002', 'Rechnung 3003']);
        $output = $this->workDir . '/suchbar.pdf';

        $this->failOn(2);
        $this->assertSame(['ok' => true, 'skipped' => [2], 'messages' => [], 'rest' => []], $this->probe('helper', $scan, $output));
        $this->assertStringContainsString('1001', PdfProbe::pageText($output, 1));
        $this->assertSame('', trim(PdfProbe::pageText($output, 2)), 'Die Seite steht ohne Text in der Ausgabe');

        $this->failOn(null);
        $this->assertSame(['ok' => true, 'skipped' => [], 'messages' => [], 'rest' => []], $this->probe('helper', $scan, $output));
        $this->assertStringContainsString('2002', PdfProbe::pageText($output, 2));
    }

    public function test_seitennummern_gelten_auch_mit_seitenliste(): void {
        $scan = $this->scan(['Rechnung 1001', 'Rechnung 2002', 'Rechnung 3003', 'Rechnung 4004']);
        $output = $this->workDir . '/suchbar.pdf';

        $this->failOn(4);
        $this->assertSame(['ok' => true, 'skipped' => [4], 'messages' => [], 'rest' => []], $this->probe('helper', $scan, $output, '3,4'));
        $this->assertSame('', trim(PdfProbe::pageText($output, 1)), 'Nicht verlangt, kein Fehler');
        $this->assertStringContainsString('3003', PdfProbe::pageText($output, 3));
    }

    public function test_leser_liefert_kein_teilergebnis(): void {
        $scan = $this->scan(['Rechnung 1001 Muster', 'Rechnung 2002 Muster']);

        $this->failOn(2);
        $this->assertNull($this->probe('reader', $scan));

        $this->failOn(null);
        $this->assertStringContainsString('2002', (string) $this->probe('reader', $scan));
    }

    public function test_registry_trennt_gescheitert_von_leer(): void {
        $scan = $this->scan(['Rechnung 1001 Muster', 'Rechnung 2002 Muster']);
        $this->failOn(2);
        $this->assertSame(['text' => null, 'ocrFailed' => true, 'metadata' => ['ocrFailed' => true]], $this->probe('registry', $scan));

        // Ein leeres Blatt ist gelesen und trägt keine Schrift
        $this->failOn(null);
        $this->assertSame(['text' => null, 'ocrFailed' => false, 'metadata' => []], $this->probe('registry', $this->scan([''])));
    }

    /**
     * Bild-PDF ohne Textebene, je Seite eine Zeile.
     *
     * @param list<string> $lines
     */
    private function scan(array $lines): string {
        $images = [];
        foreach ($lines as $index => $line) {
            $page = imagecreatetruecolor(1440, 720);
            imagefill($page, 0, 0, (int) imagecolorallocate($page, 255, 255, 255));
            if ($line !== '') {
                imagettftext($page, 48, 0, 120, 300, (int) imagecolorallocate($page, 0, 0, 0), self::FONT, $line);
            }
            imagepng($page, $images[] = $this->workDir . "/seite{$index}.png");
        }
        $pdf = $this->workDir . '/scan' . count($lines) . '.pdf';
        $this->assertSame(count($lines), PDFPageHelper::imagesToPdf($images, $pdf, 'a4', 10.0, 'landscape'));

        return $pdf;
    }

    /** Tesseract, das nur an Seite $page scheitert: für ocrmypdf wie an einem zu großen Bild, sonst wie abgeschossen. */
    private function failOn(?int $page): void {
        $real = (string) Platform::findExecutable('tesseract');
        $case = $page === null ? '' : sprintf('case "$*" in */%06d_*txt*) echo "Image too large"; exit 1;; *page-%d.png*) exit 137;; esac', $page, $page);
        file_put_contents($this->workDir . '/bin/tesseract', "#!/bin/sh\n{$case}\nexec " . escapeshellarg($real) . " \"\$@\"\n");
        chmod($this->workDir . '/bin/tesseract', 0700);
    }

    private function probe(string $mode, string $pdf, string $output = '-', ?string $pages = null): mixed {
        $process = new Process(
            array_filter([PHP_BINARY, dirname(__DIR__) . '/scripts/ocr_skip_probe.php', $mode, $pdf, $output, $pages], static fn (?string $part): bool => $part !== null),
            null,
            ['PATH' => $this->workDir . '/bin' . PATH_SEPARATOR . (getenv('PATH') ?: '/usr/bin:/bin'), 'TMPDIR' => $this->workDir . '/tmp'],
            null,
            300.0,
        );
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $lines = preg_split('/\R/', trim($process->getOutput())) ?: [];

        return json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
    }
}
