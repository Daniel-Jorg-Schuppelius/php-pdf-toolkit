<?php
/*
 * Created on   : Wed Nov 11 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFPhantomSpaceHelperTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Helper\PDFPhantomSpaceHelper;
use Tests\Contracts\BaseTestCase;

/**
 * Phantom-Leerzeichen (pdf-phantom-spaces.js) an einer handgeschriebenen PDF
 * mit den drei Mustern, die der PDF24-Druckertreiber für bedingte
 * Trennstriche aus Word erzeugt (gemessen an FM-SSDV0-2ZEG0, 11.11.2026):
 *
 * - Leerzeichen-Tj, danach "0 0 Td" (Trennstelle im Wort)
 * - Silbe mit Leerzeichen am Ende, das Td rückt nur um die Silbe vor
 * - Leerzeichen am Ende eines Textobjekts, der Trennstrich in einem neuen
 *   Textobjekt mit Tm an derselben Stelle (Zeilenende)
 *
 * dazu ein echtes Leerzeichen, das bleiben muss, und eine CID-Schrift mit
 * ToUnicode wie in der Originaldatei. Den Text prüft MuPDF (mutool draw -F
 * txt): pdftotext verwirft Phantom-Leerzeichen ohnehin und sähe keinen
 * Unterschied.
 */
final class PDFPhantomSpaceHelperTest extends BaseTestCase {
    private string $workDir;

    protected function setUp(): void {
        parent::setUp();
        if (!PDFPhantomSpaceHelper::isAvailable() || !PdfProbe::toolsAvailable()) {
            $this->markTestSkipped('mutool (mutool-pdf-phantom-spaces) oder poppler nicht verfügbar');
        }
        $this->workDir = sys_get_temp_dir() . '/pdf-phantom-test-' . bin2hex(random_bytes(6));
        mkdir($this->workDir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->workDir) && is_dir($this->workDir)) {
            PdfProbe::removeDir($this->workDir);
        }
    }

    /**
     * Helvetica-Breiten (1/1000): I 278, n 556, h 556, a 556, l 222, t 278,
     * s 500, Leerzeichen 278, A 667, b 556, y 500, e 556, v 500, r 333, - 333.
     * Bei 12 pt: "In" 10.008, "halts" 25.344, " " 3.336, "Ana" 21.348,
     * "ly" 8.664, "Ab" 14.676.
     */
    private const CONTENT = <<<'PDF'
        BT
        /F1 12 Tf
        1 0 0 1 72 720 Tm
        (In) Tj
        10.008 0 Td ( ) Tj
        0 0 Td (halts) Tj
        25.344 0 Td ( ) Tj
        3.336 0 Td (ver) Tj
        ET
        BT
        /F1 12 Tf
        1 0 0 1 72 700 Tm
        (Ana ) Tj
        21.348 0 Td (ly ) Tj
        8.664 0 Td (se) Tj
        ET
        BT
        /F1 12 Tf
        1 0 0 1 72 680 Tm
        (Ab) Tj
        14.676 0 Td ( ) Tj
        ET
        BT
        /F1 12 Tf
        1 0 0 1 86.676 680 Tm
        (-) Tj
        ET
        BT
        /F2 12 Tf
        1 0 0 1 72 660 Tm
        <00010002> Tj
        10.008 0 Td <0003> Tj
        0 0 Td <00040005000600070008> Tj
        ET
        PDF;

    private const PLAIN_CONTENT = "BT\n/F1 12 Tf\n1 0 0 1 72 720 Tm\n(Inhalts ver) Tj\nET\n";

    /**
     * CID-Schrift F3 wie SkyPDF (14.12.2026): Code + 0x1D = Unicode, die
     * ToUnicode-Tabelle beginnt bei <0010> und kennt das Leerzeichen <0003>
     * nicht. Erst Trennstelle ("0 0 Td"), dann echtes Leerzeichen.
     */
    private const GAP_CONTENT = <<<'PDF'
        BT
        /F3 12 Tf
        1 0 0 1 72 640 Tm
        <002C0051> Tj
        10.008 0 Td <0003> Tj
        0 0 Td <004B0044004F00570056> Tj
        25.344 0 Td <0003> Tj
        3.336 0 Td <005900480055> Tj
        ET
        PDF;

    /**
     * SkyPDF im Blocksatz (15.12.2026): Die Trennstelle rückt um 0,24 pt vor
     * oder zurück ("<0003> Tj .24 0 TD", "-.24 0 TD"), kaum ein Zehntel des
     * Leerzeichens (3,336 pt). Ein Leerzeichen mit 1,5 pt Vorschub (45 %)
     * bleibt stehen.
     * Leerzeichen am Ende eines Textstücks bleiben bei der genauen Regel, auch
     * wenn das nächste Wort eng folgt ("Ab  " endet bei 14,676 pt, "ver" bei
     * 15,3 pt), wie "(LATE PAYMENT WARNING:  ) Tj" bei Capital One.
     */
    private const ADVANCE_CONTENT = <<<'PDF'
        BT
        /F1 12 Tf
        1 0 0 1 72 620 Tm
        (In) Tj
        10.008 0 TD ( ) Tj
        .24 0 TD (halts) Tj
        25.344 0 TD ( ) Tj
        1.5 0 TD (ver) Tj
        ET
        BT
        /F1 12 Tf
        1 0 0 1 72 610 Tm
        (Ana) Tj
        21.348 0 TD ( ) Tj
        -.24 0 TD (lyse) Tj
        ET
        BT
        /F1 12 Tf
        1 0 0 1 72 600 Tm
        (Ab  ) Tj
        15.3 0 Td (ver) Tj
        ET
        PDF;

    /** I n h a l t s v e r: Code = Unicode - 0x1D */
    private const GAP_ENTRIES = ['002C' => '0049', '0044' => '0061', '0048' => '0065', '004B' => '0068', '004F' => '006C', '0051' => '006E', '0055' => '0072', '0056' => '0073', '0057' => '0074', '0059' => '0076'];

    public function test_original_carries_the_phantom_spaces(): void {
        $text = self::mupdfText($this->pdf('original.pdf', self::CONTENT));

        $this->assertStringContainsString('In halts ver', $text);
        $this->assertStringContainsString('Ana ly se', $text);
    }

    public function test_removes_phantom_spaces_and_keeps_real_ones(): void {
        $source = $this->pdf('original.pdf', self::CONTENT);
        $output = $this->workDir . '/bereinigt.pdf';

        $this->assertTrue(PDFPhantomSpaceHelper::removePhantomSpaces($source, $output));

        $text = self::mupdfText($output);
        $this->assertStringContainsString('Inhalts ver', $text, 'Trennstelle weg, echtes Leerzeichen bleibt');
        $this->assertStringContainsString('Analyse', $text, 'Silben mit Leerzeichen am Ende');
        $this->assertStringContainsString('Ab-', $text, 'Trennstrich am Zeilenende in neuem Textobjekt');
        $this->assertSame(2, substr_count($text, 'Inhalts'), 'Auch die CID-Schrift mit ToUnicode');
    }

    /** Ein Leerzeichen zeichnet nichts: Die Seite sieht danach gleich aus. */
    public function test_the_page_looks_the_same(): void {
        $source = $this->pdf('original.pdf', self::CONTENT);
        $output = $this->workDir . '/bereinigt.pdf';
        $this->assertTrue(PDFPhantomSpaceHelper::removePhantomSpaces($source, $output));

        $this->assertSame($this->render($source, 'vorher'), $this->render($output, 'nachher'));
    }

    public function test_nothing_to_remove_writes_no_output(): void {
        $source = $this->pdf('sauber.pdf', self::PLAIN_CONTENT);
        $output = $this->workDir . '/bereinigt.pdf';

        $this->assertFalse(PDFPhantomSpaceHelper::removePhantomSpaces($source, $output));
        $this->assertFileDoesNotExist($output);
    }

    public function test_original_without_space_mapping_glues_the_words(): void {
        $text = self::mupdfText($this->pdf('luecke.pdf', self::GAP_CONTENT, self::GAP_ENTRIES));

        $this->assertStringNotContainsString('Inhalts ver', $text);
        $this->assertStringContainsString("\u{FFFD}", $text, 'MuPDF liest das Leerzeichen-Glyph als Ersatzzeichen');
    }

    /**
     * Das Leerzeichen wird nach dem Versatz der Tabelle nachgetragen; danach
     * greift die Phantom-Regel wie bei einer vollständigen Tabelle.
     */
    public function test_fills_the_missing_space_and_removes_phantoms(): void {
        $source = $this->pdf('luecke.pdf', self::GAP_CONTENT, self::GAP_ENTRIES);
        $output = $this->workDir . '/bereinigt.pdf';

        $this->assertTrue(PDFPhantomSpaceHelper::removePhantomSpaces($source, $output));

        $this->assertStringContainsString('Inhalts ver', self::mupdfText($output));
        $this->assertSame($this->render($source, 'vorher'), $this->render($output, 'nachher'), 'Die Seite sieht gleich aus');
    }

    public function test_removes_phantoms_with_a_small_advance(): void {
        $source = $this->pdf('vorschub.pdf', self::ADVANCE_CONTENT);
        $this->assertStringContainsString('In halts ver', self::mupdfText($source));
        $output = $this->workDir . '/bereinigt.pdf';

        $this->assertTrue(PDFPhantomSpaceHelper::removePhantomSpaces($source, $output));

        $text = self::mupdfText($output);
        $this->assertStringContainsString('Inhalts ver', $text, 'Kleiner Vorschub: Phantom; 45 %: echtes Leerzeichen');
        $this->assertStringContainsString('Analyse', $text, 'Kleiner Rückschritt: Phantom');
        $this->assertStringContainsString('Ab ver', $text, 'Leerzeichen am Ende eines Textstücks');
        $this->assertSame($this->render($source, 'vorher'), $this->render($output, 'nachher'), 'Die Seite sieht gleich aus');
    }

    /** Ohne festen Versatz ist der Code des Leerzeichens nicht ableitbar: nichts ändern. */
    public function test_no_fill_without_a_common_offset(): void {
        $entries = self::GAP_ENTRIES;
        $entries['0059'] = '0077'; // v -> w: ein Eintrag weicht ab
        $source = $this->pdf('luecke-ohne-versatz.pdf', self::GAP_CONTENT, $entries);
        $output = $this->workDir . '/bereinigt.pdf';

        $this->assertFalse(PDFPhantomSpaceHelper::removePhantomSpaces($source, $output));
        $this->assertFileDoesNotExist($output);
    }

    /**
     * ToUnicode als bfrange mit langem Array (512 Einträge, gut 3500 Zeichen):
     * Daran brach das Skript mit "regexec failed" ab (MuJS, [^\]]* ab etwa
     * 1000 Zeichen) - gemessen 14.12.2026 an 491 von 3825 Katalog-PDFs.
     */
    public function test_long_bfrange_array_is_read(): void {
        $source = $this->pdf('langes-array.pdf', self::CONTENT, null, 'array');
        $this->assertSame(2, substr_count(self::mupdfText($source), 'In halts'), 'MuPDF liest das Array: beide Zeilen mit Trennstelle');
        $output = $this->workDir . '/bereinigt.pdf';

        $this->assertTrue(PDFPhantomSpaceHelper::removePhantomSpaces($source, $output));

        $this->assertSame(2, substr_count(self::mupdfText($output), 'Inhalts'), 'Auch die CID-Schrift mit langem bfrange-Array');
    }

    /**
     * ToUnicode über 64 KB in Blöcken zu 100 bfrange-Einträgen (wie PDF::API2
     * in Znuny-Tickets): RegExp.exec mit /g lief endlos, weil MuJS lastIndex
     * als 16-Bit-Zahl führt (14.12.2026, Kassenbuch-Ticket aus Katalog 2036).
     */
    public function test_to_unicode_beyond_64_kb_is_read(): void {
        $source = $this->pdf('lange-tabelle.pdf', self::CONTENT, null, 'blocks');
        $output = $this->workDir . '/bereinigt.pdf';

        $this->assertTrue(PDFPhantomSpaceHelper::removePhantomSpaces($source, $output));

        $this->assertSame(2, substr_count(self::mupdfText($output), 'Inhalts'), 'Auch die CID-Schrift mit der langen Tabelle');
    }

    public function test_invalid_input_is_refused(): void {
        $source = $this->workDir . '/kein.pdf';
        file_put_contents($source, 'kein PDF');

        $this->assertFalse(PDFPhantomSpaceHelper::removePhantomSpaces($source, $this->workDir . '/aus.pdf'));
    }

    private static function mupdfText(string $pdf): string {
        $text = (string) shell_exec(sprintf('mutool draw -q -F txt -o - %s 2>/dev/null', escapeshellarg($pdf)));

        return trim((string) preg_replace('/[ \t]+/', ' ', $text));
    }

    /** Pixel der ersten Seite als PNG-Inhalt (pdftoppm) */
    private function render(string $pdf, string $name): string {
        $base = $this->workDir . '/' . $name;
        exec(sprintf('pdftoppm -f 1 -l 1 -r 72 -png -singlefile %s %s 2>&1', escapeshellarg($pdf), escapeshellarg($base)), $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $image = imagecreatefrompng($base . '.png');
        $this->assertNotFalse($image);
        $pixels = '';
        for ($y = 0; $y < imagesy($image); $y++) {
            for ($x = 0; $x < imagesx($image); $x++) {
                $pixels .= pack('N', imagecolorat($image, $x, $y));
            }
        }

        return md5($pixels);
    }

    /**
     * PDF mit Helvetica (WinAnsi, /Widths) als F1 und einer CID-Schrift
     * (Identity-H, /W, ToUnicode) als F2: 1=I, 2=n, 3=Leerzeichen, 4=h,
     * 5=a, 6=l, 7=t, 8=s. Mit $gapEntries dazu F3: eine CID-Schrift, deren
     * ToUnicode-Tabelle nur diese Einträge kennt (Codebereich ab <0010>).
     *
     * $f2Cmap wählt die Form der ToUnicode-Tabelle von F2: 'bfchar' (die acht
     * Einträge), 'array' (ein bfrange-Array über <0001>-<0200>, danach
     * Füllwerte) oder 'blocks' (die acht Einträge, danach Blöcke zu 100
     * Einzel-bfrange mit Füllwerten bis über 64 KB).
     *
     * @param array<string, string>|null $gapEntries Code => Unicode (je vier Hex-Ziffern)
     */
    private function pdf(string $name, string $content, ?array $gapEntries = null, string $f2Cmap = 'bfchar'): string {
        $widths = array_fill(0, 95, 556);
        foreach ([32 => 278, 45 => 333, 65 => 667, 73 => 278, 98 => 556, 101 => 556, 108 => 222, 114 => 333, 115 => 500, 116 => 278, 118 => 500, 121 => 500] as $code => $width) {
            $widths[$code - 32] = $width;
        }
        $toUnicode = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
            . "8 beginbfchar\n<0001> <0049>\n<0002> <006E>\n<0003> <0020>\n<0004> <0068>\n<0005> <0061>\n<0006> <006C>\n<0007> <0074>\n<0008> <0073>\nendbfchar\n"
            . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
        $unicodes = ['0049', '006E', '0020', '0068', '0061', '006C', '0074', '0073'];
        if ($f2Cmap === 'array') {
            $items = array_merge(array_map(static fn (string $u): string => "<$u>", $unicodes), array_fill(0, 504, '<003F>'));
            $toUnicode = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
                . "1 beginbfrange\n<0001> <0200> [" . implode(' ', $items) . "]\nendbfrange\n"
                . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
        } elseif ($f2Cmap === 'blocks') {
            $lines = [];
            foreach ($unicodes as $i => $unicode) {
                $code = sprintf('%04X', $i + 1);
                $lines[] = "<$code> <$code> <$unicode>";
            }
            for ($code = 0x10; count($lines) < 3600; $code++) {
                $lines[] = sprintf('<%04X> <%04X> <003F>', $code, $code);
            }
            $toUnicode = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
            foreach (array_chunk($lines, 100) as $block) {
                $toUnicode .= count($block) . " beginbfrange\n" . implode("\n", $block) . "\nendbfrange\n";
            }
            $toUnicode .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
            self::assertGreaterThan(65536, strlen($toUnicode));
        }

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> >>',
            4 => self::stream($content),
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding /FirstChar 32 /LastChar 126 /Widths [' . implode(' ', $widths) . '] >>',
            6 => '<< /Type /Font /Subtype /Type0 /BaseFont /Helvetica /Encoding /Identity-H /DescendantFonts [7 0 R] /ToUnicode 8 0 R >>',
            7 => '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /Helvetica /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor 9 0 R /DW 1000 /W [1 [278 556 278 556 556 222 278 500]] >>',
            8 => self::stream($toUnicode),
            9 => '<< /Type /FontDescriptor /FontName /Helvetica /Flags 32 /FontBBox [-166 -225 1000 931] /ItalicAngle 0 /Ascent 718 /Descent -207 /CapHeight 718 /StemV 88 >>',
        ];
        if ($gapEntries !== null) {
            $gapCmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n1 begincodespacerange\n<0010> <0081>\nendcodespacerange\n"
                . count($gapEntries) . " beginbfchar\n";
            foreach ($gapEntries as $code => $unicode) {
                $gapCmap .= "<$code> <$unicode>\n";
            }
            $gapCmap .= "endbfchar\nendcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
            $objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R /F3 10 0 R >> >> >>';
            $objects[10] = '<< /Type /Font /Subtype /Type0 /BaseFont /Helvetica /Encoding /Identity-H /DescendantFonts [11 0 R] /ToUnicode 12 0 R >>';
            // Breiten wie Helvetica: Leerzeichen 278, I 278, a e h n 556, l 222, r 333, s v 500, t 278
            $objects[11] = '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /Helvetica /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor 9 0 R /DW 1000 '
                . '/W [3 [278] 44 [278] 68 [556] 72 [556] 75 [556] 79 [222] 81 [556] 85 [333] 86 [500] 87 [278] 89 [500]] >>';
            $objects[12] = self::stream($gapCmap);
        }

        $pdf = "%PDF-1.7\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "$number 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer' . "\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";

        $path = $this->workDir . '/' . $name;
        file_put_contents($path, $pdf);

        return $path;
    }

    private static function stream(string $data): string {
        return '<< /Length ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream";
    }
}
