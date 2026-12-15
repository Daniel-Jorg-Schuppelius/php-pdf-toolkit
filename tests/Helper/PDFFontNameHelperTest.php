<?php
/*
 * Created on   : Tue Dec 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFFontNameHelperTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Helper\PDFFontNameHelper;
use Tests\Contracts\BaseTestCase;

/**
 * Namenlose Schriften (pdf-font-names.js) an einer PDF, die mutool selbst
 * erzeugt: eingebettete Standardschriften von MuPDF unter Hex-Namen wie von
 * SkyPDF ("AAAAAB+FEF852ED92C-Roman", gemessen am Prüfungsbericht 15.12.2026).
 *
 * - F1 Helvetica unter Hex-Namen: wird Arial
 * - F2 Times-Bold unter Hex-Namen: wird Times New Roman, fett
 * - F3 Helvetica-Bold unter Hex-Namen, alle Breiten 700: passt zu keiner, bleibt
 * - F4 Courier unter ihrem Namen: kein Hex-Name, bleibt
 *
 * Je Rolle eine andere Grundschrift: addFont legt gleiche Schriften nur
 * einmal an, die Namen überschrieben sich sonst gegenseitig.
 */
final class PDFFontNameHelperTest extends BaseTestCase {
    private string $workDir;

    protected function setUp(): void {
        parent::setUp();
        if (!PDFFontNameHelper::isAvailable() || !PdfProbe::toolsAvailable()) {
            $this->markTestSkipped('mutool (mutool-pdf-font-names) oder poppler nicht verfügbar');
        }
        $this->workDir = sys_get_temp_dir() . '/pdf-font-names-test-' . bin2hex(random_bytes(6));
        mkdir($this->workDir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->workDir) && is_dir($this->workDir)) {
            PdfProbe::removeDir($this->workDir);
        }
    }

    /** Erzeugt die Testdatei; mutool run <skript> <ausgabe> <schriften> */
    private const GENERATOR = <<<'JS'
        var out = scriptArgs[0];
        var wanted = scriptArgs[1].split(",");
        var doc = new PDFDocument();

        function hex4(n) {
            var s = n.toString(16).toUpperCase();
            while (s.length < 4) s = "0" + s;
            return s;
        }

        function shown(font, text) {
            var h = "";
            for (var i = 0; i < text.length; i++) h += hex4(font.encodeCharacter(text.charCodeAt(i)));
            return "<" + h + ">";
        }

        function embedded(base14, name, flatWidth) {
            var font = new Font(base14);
            var ref = doc.addFont(font);
            var cid = ref.get("DescendantFonts").get(0);
            var pdfName = doc.newName(name);
            ref.put("BaseFont", pdfName);
            cid.put("BaseFont", pdfName);
            cid.get("FontDescriptor").put("FontName", pdfName);
            if (flatWidth > 0) {
                cid.put("W", doc.newArray());
                cid.put("DW", flatWidth);
            }
            return { ref: ref, font: font };
        }

        var all = {
            F1: function () { return embedded("Helvetica", "AAAAAA+FEF852ED92C-Roman", 0); },
            F2: function () { return embedded("Times-Bold", "AAAAAB+FEF8DEC76E-Roman", 0); },
            F3: function () { return embedded("Helvetica-Bold", "AAAAAC+FEFD82C1169-Roman", 700); },
            F4: function () { return embedded("Courier", "AAAAAD+Courier", 0); }
        };
        var dict = {};
        var content = "";
        for (var i = 0; i < wanted.length; i++) {
            var f = all[wanted[i]]();
            dict[wanted[i]] = f.ref;
            content += "BT /" + wanted[i] + " 12 Tf 72 " + (720 - 20 * i) + " Td " + shown(f.font, "Inhalt Analyse 2025") + " Tj ET\n";
        }
        var page = doc.addPage([0, 0, 595, 842], 0, doc.addObject({ Font: dict }), content);
        doc.insertPage(-1, page);
        doc.save(out, "compress");
        JS;

    public function test_hash_named_fonts_get_the_matching_standard_name(): void {
        $source = $this->pdf('quelle.pdf', ['F1', 'F2', 'F3', 'F4']);
        $output = $this->workDir . '/benannt.pdf';

        $this->assertTrue(PDFFontNameHelper::nameUnnamedFonts($source, $output));

        $this->assertSame('/AAAAAA+Arial', self::baseFont($output, 'F1'));
        $this->assertSame('/AAAAAB+Times#20New#20Roman-Bold', self::baseFont($output, 'F2'));
        $this->assertSame('/AAAAAC+FEFD82C1169-Roman', self::baseFont($output, 'F3'), 'Breiten passen zu keiner Standardschrift');
        $this->assertSame('/AAAAAD+Courier', self::baseFont($output, 'F4'), 'Kein Hex-Name');
        $this->assertSame('/AAAAAA+Arial', trim(PdfProbe::object($output, 'pages/1/Resources/Font/F1/DescendantFonts/1/FontDescriptor/FontName')));
    }

    public function test_the_page_looks_the_same(): void {
        $source = $this->pdf('quelle.pdf', ['F1', 'F2', 'F3', 'F4']);
        $output = $this->workDir . '/benannt.pdf';

        $this->assertTrue(PDFFontNameHelper::nameUnnamedFonts($source, $output));

        $this->assertSame($this->render($source, 'vorher'), $this->render($output, 'nachher'));
    }

    public function test_nothing_to_name_writes_no_output(): void {
        $source = $this->pdf('quelle.pdf', ['F3', 'F4']);
        $output = $this->workDir . '/benannt.pdf';

        $this->assertFalse(PDFFontNameHelper::nameUnnamedFonts($source, $output));
        $this->assertFileDoesNotExist($output);
    }

    public function test_invalid_input_is_refused(): void {
        $source = $this->workDir . '/kaputt.pdf';
        file_put_contents($source, 'kein PDF');

        $this->assertFalse(PDFFontNameHelper::nameUnnamedFonts($source, $this->workDir . '/aus.pdf'));
    }

    /** mutool show zählt Array-Einträge im Pfad ab 1 (DescendantFonts/1) */
    private static function baseFont(string $pdf, string $font): string {
        return trim(PdfProbe::object($pdf, "pages/1/Resources/Font/$font/BaseFont"));
    }

    /** @param list<string> $fonts Schriften aus GENERATOR (F1 bis F4) */
    private function pdf(string $name, array $fonts): string {
        $script = $this->workDir . '/erzeugen.js';
        file_put_contents($script, self::GENERATOR);
        $path = $this->workDir . '/' . $name;
        exec(sprintf('mutool run %s %s %s 2>&1', escapeshellarg($script), escapeshellarg($path), escapeshellarg(implode(',', $fonts))), $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        return $path;
    }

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
}
