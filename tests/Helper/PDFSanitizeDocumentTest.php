<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFSanitizeDocumentTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Helper\{PDFMetadataHelper, PDFSanitizeHelper};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Was das Bereinigen als entfernt meldet, steht nicht mehr in der Datei
 * (Nachscan 25.12.2026 N6-02): Kommentare und Feldwerte, die der Strukturbaum
 * noch festhält, Skripte abseits von Anmerkung und Dokument, Metadaten an
 * Seiten und Bildern. Nachgesehen wird in den Bytes und allen entpackten
 * Strömen der Ausgabe.
 */
final class PDFSanitizeDocumentTest extends BaseTestCase {
    private const NOTE = 'VERTRAULICH Kommentar';
    private const AUTHOR = 'Pruefer Beispiel';
    private const VALUE = 'VERTRAULICH Feldwert';
    private const SCRIPT = 'app.alert';

    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        if (!PDFSanitizeHelper::isAvailable()) {
            $this->markTestSkipped('mutool (mutool-pdf-sanitize) nicht verfügbar');
        }
        $this->dir = sys_get_temp_dir() . '/pdf-sanitize-doc-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->dir) && is_dir($this->dir)) {
            PdfProbe::removeDir($this->dir);
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function containers(): iterable {
        yield 'lose Objekte' => [false];
        yield 'Objektströme' => [true];
    }

    #[DataProvider('containers')]
    public function test_comments_and_fields_leave_with_the_structure_tree(bool $objectStreams): void {
        $source = $this->source($objectStreams);
        foreach ([self::NOTE, self::AUTHOR, self::VALUE] as $text) {
            $this->assertTrue(PagesProbe::carries($source, $text), "Probe ohne $text");
        }
        $output = $this->dir . '/sauber.pdf';
        $this->assertSame(1, PDFSanitizeHelper::sanitize($source, $output, [PDFSanitizeHelper::REMOVE_ANNOTATIONS, PDFSanitizeHelper::REMOVE_FORMS], $notes));

        $this->assertSame([], $notes);
        foreach ([self::NOTE, self::AUTHOR, self::VALUE, 'Notizfenster'] as $text) {
            $this->assertFalse(PagesProbe::carries($output, $text), "$text steht noch in der Datei");
        }
        $this->assertStringContainsString('Sichtbarer Absatz', PdfProbe::pageText($output, 1));
        // Verknüpfung, Lesezeichen und der Strukturbaum des Textes bleiben
        $this->assertTrue(PagesProbe::carries($output, 'https://example.org/'));
        $this->assertTrue(PagesProbe::carries($output, 'Lesezeichen mit Skript'));
        $this->assertStringContainsString('/StructTreeRoot', PdfProbe::object($output, 'trailer/Root'));
    }

    #[DataProvider('containers')]
    public function test_javascript_leaves_everywhere_and_follow_up_actions_stay(bool $objectStreams): void {
        $source = $this->source($objectStreams);
        $this->assertTrue(PagesProbe::carries($source, self::SCRIPT));
        $output = $this->dir . '/ohne-skript.pdf';
        $this->assertSame(1, PDFSanitizeHelper::sanitize($source, $output, [PDFSanitizeHelper::REMOVE_JAVASCRIPT], $notes));

        $this->assertSame([], $notes);
        $this->assertFalse(PagesProbe::carries($output, self::SCRIPT), 'Skript steht noch in der Datei');
        $this->assertFalse(PagesProbe::carries($output, 'JavaScript'));
        // Alles andere bleibt: Text, Verknüpfung, Sprung hinter dem Skript, Medienaktion, Feld, Kommentar
        $this->assertStringContainsString('Sichtbarer Absatz', PdfProbe::pageText($output, 1));
        foreach (['https://example.org/', self::NOTE, self::VALUE, 'Lesezeichen mit Skript', '/Rendition'] as $text) {
            $this->assertTrue(PagesProbe::carries($output, $text), "$text fehlt");
        }
        $flat = $this->flat($output);
        $this->assertMatchesRegularExpression('#/Title\(Lesezeichen mit Skript\)#', $flat);
        $this->assertSame(2, preg_match_all('#/S/GoTo\b#', $flat), 'Sprung hinter dem Skript (Lesezeichen) und OpenAction');
        $this->assertStringContainsString('/OpenAction', $flat);
    }

    public function test_every_step_alone_keeps_the_rest(): void {
        $source = $this->source(false);
        $output = $this->dir . '/einzeln.pdf';

        $this->assertSame(1, PDFSanitizeHelper::sanitize($source, $output, [PDFSanitizeHelper::REMOVE_FORMS]));
        $this->assertFalse(PagesProbe::carries($output, self::VALUE));
        $this->assertTrue(PagesProbe::carries($output, self::NOTE));

        $this->assertSame(1, PDFSanitizeHelper::sanitize($source, $output, [PDFSanitizeHelper::REMOVE_ANNOTATIONS]));
        $this->assertFalse(PagesProbe::carries($output, self::NOTE));
        $this->assertTrue(PagesProbe::carries($output, self::VALUE));

        $this->assertSame(1, PDFSanitizeHelper::sanitize($source, $output, [PDFSanitizeHelper::REMOVE_LINKS]));
        $this->assertFalse(PagesProbe::carries($output, 'https://example.org/'));
        $this->assertTrue(PagesProbe::carries($output, self::VALUE));

        $this->assertSame(1, PDFSanitizeHelper::sanitize($source, $output, [PDFSanitizeHelper::REMOVE_OUTLINE]));
        $this->assertFalse(PagesProbe::carries($output, 'Lesezeichen mit Skript'));
    }

    public function test_scripts_in_an_xfa_form_leave_with_the_form_description(): void {
        $xfa = '<template xmlns="http://www.xfa.org/schema/xfa-template/2.8/"><event><script contentType="application/x-javascript">app.alert(1)</script></event></template>';
        foreach ([$xfa => false, '<template xmlns="http://www.xfa.org/schema/xfa-template/2.8/"><field name="x"/></template>' => true] as $content => $stays) {
            $source = PagesProbe::write($this->dir . '/xfa.pdf', [
                1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [5 0 R] /XFA [(template) 6 0 R] >> >>',
                2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
                3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Annots [5 0 R] >>',
                5 => '<< /Type /Annot /Subtype /Widget /FT /Tx /T (x) /V (Wert) /Rect [10 10 100 30] >>',
                6 => PagesProbe::stream('', $content),
            ]);
            $output = $this->dir . '/xfa-sauber.pdf';
            $this->assertSame(1, PDFSanitizeHelper::sanitize($source, $output, [PDFSanitizeHelper::REMOVE_JAVASCRIPT], $notes));
            $this->assertSame([], $notes);
            $this->assertSame($stays, PagesProbe::carries($output, 'xfa-template'));
            $this->assertTrue(PagesProbe::carries($output, '(Wert)'));
        }
    }

    public function test_an_annotation_on_a_hidden_layer_leaves_with_the_layer(): void {
        $source = PagesProbe::write($this->dir . '/ebene.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R /OCProperties << /OCGs [7 0 R] /D << /OFF [7 0 R] >> >> /StructTreeRoot 8 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Annots [5 0 R 6 0 R] >>',
            5 => '<< /Type /Annot /Subtype /Text /Rect [10 10 30 30] /Contents (' . self::NOTE . ') /OC 7 0 R /Popup 6 0 R >>',
            6 => '<< /Type /Annot /Subtype /Popup /Rect [40 10 90 30] /Parent 5 0 R /Contents (Notizfenster) >>',
            7 => '<< /Type /OCG /Name (Verborgen) >>',
            8 => '<< /Type /StructTreeRoot /K 9 0 R >>',
            9 => '<< /Type /StructElem /S /Annot /P 8 0 R /Pg 3 0 R /K << /Type /OBJR /Obj 5 0 R >> /Alt (' . self::NOTE . ') >>',
        ]);
        $output = $this->dir . '/ebene-sauber.pdf';
        $this->assertSame(1, PDFSanitizeHelper::sanitize($source, $output, [PDFSanitizeHelper::REMOVE_HIDDEN_LAYERS], $notes));
        $this->assertSame([], $notes);
        foreach ([self::NOTE, 'Notizfenster', 'Verborgen'] as $text) {
            $this->assertFalse(PagesProbe::carries($output, $text), $text);
        }
    }

    /** AA, AF und EF sind auch gültige Ressourcennamen: die Schriften bleiben */
    public function test_resources_named_like_the_removed_entries_stay(): void {
        $font = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $source = PagesProbe::write($this->dir . '/namen.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /AA 5 0 R /AF 5 0 R /EF 5 0 R /JS 5 0 R /FT 5 0 R >> /ExtGState << /AA << /SMask << /S /Luminosity /G 6 0 R >> >> >> >> >>',
            4 => PagesProbe::stream('', 'BT /AA 12 Tf 72 700 Td (Eins) Tj /AF 12 Tf 0 -20 Td (Zwei) Tj /EF 12 Tf 0 -20 Td (Drei) Tj /JS 12 Tf 0 -20 Td (Vier) Tj ET'),
            5 => $font,
            6 => PagesProbe::stream('/Type /XObject /Subtype /Form /BBox [0 0 10 10] /Group << /S /Transparency >>', ''),
        ]);
        $output = $this->dir . '/namen-sauber.pdf';
        $this->assertSame(1, PDFSanitizeHelper::sanitize($source, $output, [...PDFSanitizeHelper::REMOVALS, ...PDFSanitizeHelper::EXTENDED_REMOVALS], $notes));
        $this->assertSame([], $notes);
        $this->assertSame(['Eins', 'Zwei', 'Drei', 'Vier'], preg_split('/\s+/', trim(PdfProbe::pageText($output, 1))));
        $flat = $this->flat($output);
        foreach (['/AA', '/AF', '/EF', '/JS', '/FT'] as $name) {
            $this->assertMatchesRegularExpression("#$name \\d+ 0 R#", $flat, $name);
        }
        $this->assertStringContainsString('/AA<</SMask', $flat);
    }

    public function test_clearing_metadata_reaches_pages_images_and_photos(): void {
        if (!PDFMetadataHelper::isAvailable()) {
            $this->markTestSkipped('mutool-pdf-metadata nicht verfügbar');
        }
        $photo = $this->photo();
        $xmp = static fn (string $text): string => PagesProbe::stream('/Type /Metadata /Subtype /XML', "<x:xmpmeta xmlns:x=\"adobe:ns:meta/\"><Ort>$text</Ort></x:xmpmeta>");
        $source = PagesProbe::write($this->dir . '/foto.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R /Metadata 6 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Metadata 7 0 R /Resources << /XObject << /Im1 5 0 R /Im2 9 0 R >> >> >>',
            4 => PagesProbe::stream('', 'q 200 0 0 200 50 500 cm /Im1 Do Q q 200 0 0 200 300 500 cm /Im2 Do Q'),
            5 => PagesProbe::stream('/Type /XObject /Subtype /Image /Width 8 /Height 8 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Metadata 8 0 R', $photo),
            6 => $xmp('VERTRAULICH Dokument'),
            7 => $xmp('VERTRAULICH Seite'),
            8 => $xmp('VERTRAULICH Bild'),
            // Dasselbe Foto noch einmal gepackt: der Anhang der Kamera steht erst hinter dem ersten Filter
            9 => PagesProbe::stream('/Type /XObject /Subtype /Image /Width 8 /Height 8 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter [/FlateDecode /DCTDecode]', (string) gzcompress($photo)),
        ]);
        $this->assertTrue(PagesProbe::carries($source, 'VERTRAULICH Kamera'));
        $output = $this->dir . '/foto-sauber.pdf';

        $this->assertTrue(PDFMetadataHelper::clear($source, $output));

        $this->assertFalse(PagesProbe::carries($output), 'Metadaten stehen noch in der Datei');
        $this->assertSame(2, PdfProbe::imageCount($output, 1));
        // Das Bild selbst ist unverändert
        $this->assertSame($this->render($source), $this->render($output));
        $this->assertStringContainsString('/DCTDecode', (string) file_get_contents($output));
    }

    private function source(bool $objectStreams): string {
        $js = static fn (string $what, string $next = ''): string => '<< /S /JavaScript /JS (' . self::SCRIPT . "\\('$what'\\)) $next >>";
        $source = PagesProbe::write($this->dir . '/quelle.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R /Outlines 20 0 R /StructTreeRoot 30 0 R /MarkInfo << /Marked true >> /AcroForm << /Fields [12 0 R] /DA (/F1 12 Tf 0 g) /DR << /Font << /F1 5 0 R >> >> >>'
                . ' /Names << /JavaScript << /Names [(start) ' . $js('Dokument') . '] >> >> /OpenAction << /S /GoTo /D [3 0 R /Fit] /Next ' . $js('OpenAction') . ' >> >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /StructParents 0 /Resources << /Font << /F1 5 0 R >> >> /Annots [6 0 R 7 0 R 8 0 R 9 0 R 13 0 R] /AA << /O ' . $js('Seite') . ' >> >>',
            4 => PagesProbe::stream('', '/P << /MCID 0 >> BDC BT /F1 12 Tf 72 700 Td (Sichtbarer Absatz) Tj ET EMC'),
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            // Kommentar mit Fenster und Antwort
            6 => '<< /Type /Annot /Subtype /Text /Rect [400 700 420 720] /Contents (' . self::NOTE . ') /T (' . self::AUTHOR . ') /P 3 0 R /StructParent 1 /Popup 7 0 R >>',
            7 => '<< /Type /Annot /Subtype /Popup /Rect [430 600 560 700] /Parent 6 0 R /Contents (Notizfenster) >>',
            // Verknüpfung mit Skript als Folgeaktion
            8 => '<< /Type /Annot /Subtype /Link /Rect [72 690 200 710] /Border [0 0 0] /P 3 0 R /StructParent 2 /A << /S /URI /URI (https://example.org/) /Next [' . $js('Folge') . '] >> >>',
            // Medienfläche, deren Wiedergabeaktion ein Skript trägt
            9 => '<< /Type /Annot /Subtype /Screen /Rect [300 300 400 400] /P 3 0 R /A << /S /Rendition /OP 0 /AN 9 0 R /R << /S /MR /N (Film) >> /JS (' . self::SCRIPT . '\\(4\\)) >> >>',
            12 => '<< /FT /Tx /T (kunde) /V (' . self::VALUE . ') /DV (' . self::VALUE . ') /Kids [13 0 R] /AA << /K ' . $js('Feld') . ' >> >>',
            13 => '<< /Type /Annot /Subtype /Widget /Parent 12 0 R /Rect [72 600 300 620] /P 3 0 R /F 4 /StructParent 3 /AP << /N 14 0 R >> >>',
            14 => PagesProbe::stream('/Type /XObject /Subtype /Form /BBox [0 0 228 20] /Resources << /Font << /F1 5 0 R >> >>', 'BT /F1 12 Tf 2 5 Td (' . self::VALUE . ') Tj ET'),
            20 => '<< /Type /Outlines /First 21 0 R /Last 22 0 R /Count 2 >>',
            21 => '<< /Title (Lesezeichen mit Skript) /Parent 20 0 R /Next 22 0 R /A ' . $js('Lesezeichen', '/Next << /S /GoTo /D [3 0 R /Fit] >>') . ' >>',
            22 => '<< /Title (Nur Skript) /Parent 20 0 R /Prev 21 0 R /A ' . $js('Nur') . ' >>',
            30 => '<< /Type /StructTreeRoot /K 31 0 R /ParentTree << /Nums [0 [32 0 R] 1 33 0 R 2 34 0 R 3 35 0 R] >> /ParentTreeNextKey 4 >>',
            31 => '<< /Type /StructElem /S /Document /P 30 0 R /K [32 0 R 33 0 R 34 0 R 35 0 R] >>',
            32 => '<< /Type /StructElem /S /P /P 31 0 R /Pg 3 0 R /K 0 >>',
            33 => '<< /Type /StructElem /S /Annot /P 31 0 R /Pg 3 0 R /K << /Type /OBJR /Obj 6 0 R >> /Alt (' . self::NOTE . ') >>',
            34 => '<< /Type /StructElem /S /Link /P 31 0 R /Pg 3 0 R /K << /Type /OBJR /Obj 8 0 R >> >>',
            35 => '<< /Type /StructElem /S /Form /P 31 0 R /Pg 3 0 R /K << /Type /OBJR /Obj 13 0 R >> /ActualText (' . self::VALUE . ') >>',
        ]);
        if (!$objectStreams) {
            return $source;
        }
        $packed = PagesProbe::withObjectStreams($source, $this->dir . '/gepackt.pdf');
        if ($packed === null) {
            $this->markTestSkipped('qpdf nicht verfügbar');
        }
        $this->assertStringNotContainsString(self::NOTE, (string) file_get_contents($packed));

        return $packed;
    }

    /** JPEG 8x8 mit Kameradaten in APP1 (Exif), APP13 und einem Kommentar */
    private function photo(): string {
        $image = imagecreatetruecolor(8, 8);
        $this->assertNotFalse($image);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 40, 40));
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();
        $segment = static fn (int $marker, string $data): string => "\xFF" . chr($marker) . pack('n', strlen($data) + 2) . $data;

        return substr($jpeg, 0, 2)
            . $segment(0xE1, "Exif\0\0MM\0*\0\0\0\x08VERTRAULICH Kamera, 48.1 N 11.5 E")
            . $segment(0xED, "Photoshop 3.0\0VERTRAULICH Bildtext")
            . $segment(0xFE, 'VERTRAULICH Anmerkung')
            . substr($jpeg, 2);
    }

    private function render(string $pdf): string {
        shell_exec(sprintf('pdftoppm -r 36 -singlefile -png %s %s 2>&1', escapeshellarg($pdf), escapeshellarg($this->dir . '/bild')));
        $bytes = (string) file_get_contents($this->dir . '/bild.png');
        unlink($this->dir . '/bild.png');

        return md5($bytes);
    }

    /** Alle Objekte ohne die Leerzeichen, die jede MuPDF-Version anders setzt */
    private function flat(string $pdf): string {
        return preg_replace('/\s*([\[\]\/()<>])\s*/', '$1', (string) shell_exec(sprintf('mutool show %s grep 2>/dev/null', escapeshellarg($pdf)))) ?? '';
    }
}
