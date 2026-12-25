<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFDamageTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Enums\PdfToolNote;
use PDFToolkit\Helper\{PDFDamageHelper, PDFOptimizeHelper};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Beschädigte PDFs (Nachscan 25.12.2026 N6-08): Komprimieren und Reparieren
 * sagen, dass Inhalt fehlen kann; heile Dateien bekommen den Hinweis nicht.
 */
final class PDFDamageTest extends BaseTestCase {
    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        if (!PDFDamageHelper::isAvailable() || !PdfProbe::toolsAvailable()) {
            $this->markTestSkipped('mutool (mutool-pdf-check) oder poppler nicht verfügbar');
        }
        $this->dir = sys_get_temp_dir() . '/pdf-damage-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->dir) && is_dir($this->dir)) {
            PdfProbe::removeDir($this->dir);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function files(): iterable {
        yield 'heil' => ['heil', false];
        // Nur die Querverweise sind hin: Alles Geschriebene ist noch da
        yield 'Querverweise fehlen' => ['ohne-xref', false];
        yield 'leere Seite ohne Inhalt' => ['leer', false];
        yield 'Inhaltsstrom beschädigt' => ['strom', true];
        yield 'Inhaltsstrom fehlt' => ['fehlt', true];
        yield 'Schrift fehlt' => ['schrift', true];
        yield 'auf 60 Prozent gekürzt' => ['gekuerzt', true];
    }

    #[DataProvider('files')]
    public function test_inspect_finds_missing_content(string $kind, bool $damaged): void {
        $found = PDFDamageHelper::inspect($this->source($kind));
        $this->assertNotNull($found);
        $this->assertSame($damaged, $found['damaged']);
        $this->assertSame(4, $found['pages']);
        $this->assertGreaterThan(0, $found['marks']);
    }

    #[DataProvider('files')]
    public function test_repair_tells_about_missing_content(string $kind, bool $damaged): void {
        $output = $this->dir . '/repariert.pdf';
        $this->assertTrue(PDFOptimizeHelper::clean($this->source($kind), $output, $notes));

        $this->assertSame($damaged, in_array(PdfToolNote::DamagedSource, $notes, true));
        if (!$damaged) {
            $this->assertSame([], $notes);
        }
        $this->assertStringContainsString('Seite 1 Zeile 9', PdfProbe::pageText($output, 1));
    }

    #[DataProvider('files')]
    public function test_compression_tells_about_missing_content(string $kind, bool $damaged): void {
        if (!PDFOptimizeHelper::isAvailable()) {
            $this->markTestSkipped('Ghostscript (gs-compress) nicht verfügbar');
        }
        $output = $this->dir . '/klein.pdf';
        PDFOptimizeHelper::compress($this->source($kind), $output, PDFOptimizeHelper::LEVEL_CUSTOM, 150, 60, $failed, $notes);

        $this->assertSame($damaged, in_array(PdfToolNote::DamagedSource, $notes, true));
        // Ein Ergebnis mit weniger Seiten würde das Original ersetzen
        $this->assertSame($kind === 'gekuerzt', $failed);
        $this->assertFalse($failed && is_file($output), 'Eine lückenhafte Ausgabe blieb liegen');
    }

    /** Ghostscript liest aus dieser Datei mehr als MuPDF: Dann gilt dessen Fassung */
    public function test_repair_takes_the_version_with_more_content(): void {
        $source = $this->dir . '/doppelt.pdf';
        // Ein Nachtrag mit falscher Stelle: Der Verweis auf den Inhalt von Seite 2 führt ins Leere
        $raw = (string) file_get_contents($this->source('heil'));
        $offset = strpos($raw, "\n7 0 obj\n");
        $this->assertNotFalse($offset);
        $broken = str_replace(sprintf('%010d 00000 n', $offset + 1), '0000000000 65535 f', $raw);
        $this->assertNotSame($raw, $broken);
        file_put_contents($source, $broken);
        $output = $this->dir . '/repariert.pdf';

        $this->assertTrue(PDFOptimizeHelper::clean($source, $output, $notes));
        $this->assertContains(PdfToolNote::DamagedSource, $notes);
        $rescued = str_contains(PdfProbe::pageText($output, 2), 'Seite 2 Zeile 9');
        $this->assertSame($rescued, in_array(PdfToolNote::SourceRewritten, $notes, true));
    }

    public function test_harmless_messages_do_not_count(): void {
        $this->assertFalse(PDFDamageHelper::reported([
            '   **** This file had errors that were repaired or ignored.',
            'warning: trying to repair broken xref',
            'warning: object missing \'endobj\' token',
            'error: cannot find startxref',
            '**** Warning: Fonts with Subtype = /TrueType should be embedded.',
        ]));
        $this->assertTrue(PDFDamageHelper::reported(['', '   **** Error: Page drawing error occurred.', '               Output may be incorrect.']));
        $this->assertTrue(PDFDamageHelper::reported(['library error: zlib error: invalid distance too far back']));
    }

    /** Vier Seiten mit je zehn Zeilen in gepackten Strömen, wie üblich */
    private function source(string $kind): string {
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
        $kids = [];
        for ($page = 1; $page <= 4; $page++) {
            $number = 2 + 2 * $page;
            $kids[] = "$number 0 R";
            $objects[$number] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents %d 0 R >>', $number + 1);
            $text = '';
            for ($line = 0; $line < 10; $line++) {
                $text .= sprintf("BT /F1 12 Tf 72 %d Td (Seite %d Zeile %d %s) Tj ET\n", 780 - 18 * $line, $page, $line, md5("$page-$line"));
            }
            $objects[$number + 1] = PagesProbe::stream('/Filter /FlateDecode', (string) gzcompress($text));
        }
        $objects[2] = sprintf('<< /Type /Pages /Count 4 /Kids [%s] >>', implode(' ', $kids));
        if ($kind === 'strom') {
            $objects[9] = substr_replace($objects[9], str_repeat("\xFF\x00\x13", 30), 150, 90);
        } elseif ($kind === 'fehlt') {
            unset($objects[9]);
        } elseif ($kind === 'schrift') {
            $objects[8] = str_replace('3 0 R', '77 0 R', $objects[8]);
        } elseif ($kind === 'leer') {
            $objects[8] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>';
            unset($objects[9]);
        }
        ksort($objects);
        $path = PagesProbe::write($this->dir . "/$kind.pdf", $objects);
        $raw = (string) file_get_contents($path);
        if ($kind === 'gekuerzt') {
            file_put_contents($path, substr($raw, 0, (int) (strlen($raw) * 0.6)));
        } elseif ($kind === 'ohne-xref') {
            file_put_contents($path, substr($raw, 0, (int) strrpos($raw, "xref\n0 ")) . "trailer\n<< /Size 12 /Root 1 0 R >>\n%%EOF\n");
        }

        return $path;
    }
}
