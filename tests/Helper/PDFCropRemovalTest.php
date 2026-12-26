<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFCropRemovalTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Enums\PdfToolNote;
use PDFToolkit\Helper\{PDFCropHelper, PDFRedactHelper};
use Tests\Contracts\BaseTestCase;

/**
 * Abgeschnitten heißt entfernt (Nachscan 25.12.2026 N6-10): Die Teile eines
 * Rasters tragen nichts vom Nachbarfeld, Ränder stehen nicht mehr in der
 * Datei. Gelingt das nicht, sagt es der Hinweis - nie keins von beidem.
 */
final class PDFCropRemovalTest extends BaseTestCase {
    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        if (!PDFCropHelper::isGridAvailable() || !PdfProbe::toolsAvailable()) {
            $this->markTestSkipped('mutool (mutool-grid-split) oder poppler nicht verfügbar');
        }
        $this->dir = sys_get_temp_dir() . '/pdf-crop-removal-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->dir) && is_dir($this->dir)) {
            PdfProbe::removeDir($this->dir);
        }
    }

    public function test_separate_parts_carry_only_their_own_field(): void {
        $source = $this->receipts();
        foreach (['Oben', 'Unten'] as $text) {
            $this->assertTrue(PagesProbe::carries($source, "Beleg $text"));
        }

        $files = PDFCropHelper::cropToGridFiles($source, $this->dir . '/teile', 2, 1, notes: $notes);

        $this->assertCount(2, $files);
        $complete = $this->assertCompleteOrNoted($notes);
        foreach (['Oben' => 0, 'Unten' => 1] as $own => $index) {
            $other = $own === 'Oben' ? 'Unten' : 'Oben';
            $text = PdfProbe::pageText($files[$index], 1);
            $this->assertStringContainsString("Beleg $own", $text);
            $this->assertStringContainsString("Stempel $own", $text);
            $this->assertStringContainsString("Unsichtbar $own", $text);
            if ($complete) {
                // Seitentext, Form, OCR-Ebene, Auszeichnung und Metadaten des Nachbarn
                $this->assertFalse(PagesProbe::carries($files[$index], $other), "Teil $own trägt Inhalt von $other");
                $this->assertStringNotContainsString($other, $text);
            }
        }
    }

    public function test_cut_margins_are_gone_in_the_common_file(): void {
        $source = PagesProbe::write($this->dir . '/ecken.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R /Outlines 8 0 R /StructTreeRoot 10 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R 6 0 R] /Count 2 /MediaBox [0 0 600 800] /Resources << /Font << /F1 5 0 R >> >> >>',
            3 => '<< /Type /Page /Parent 2 0 R /Contents 4 0 R /StructParents 0 >>',
            4 => PagesProbe::stream('', '/P << /MCID 0 >> BDC BT /F1 12 Tf 10 780 Td (VERTRAULICH links oben) Tj ET EMC BT /F1 12 Tf 20 10 Td (VERTRAULICH unten) Tj ET BT /F1 12 Tf 250 400 Td (Mitte bleibt) Tj ET 5 5 m 5 795 l S'),
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            // Seite 2 liegt außerhalb des Bereichs und benutzt denselben Strom: Sie bleibt, wie sie ist
            6 => '<< /Type /Page /Parent 2 0 R /Contents 7 0 R >>',
            7 => PagesProbe::stream('', 'BT /F1 12 Tf 10 780 Td (Rand von Seite zwei) Tj ET'),
            8 => '<< /Type /Outlines /First 9 0 R /Last 9 0 R /Count 1 >>',
            9 => '<< /Title (Anfang) /Parent 8 0 R /Dest [3 0 R /Fit] >>',
            10 => '<< /Type /StructTreeRoot /K 11 0 R >>',
            11 => '<< /Type /StructElem /S /P /P 10 0 R /Pg 3 0 R /K 0 /ActualText (VERTRAULICH links oben) >>',
        ]);
        $output = $this->dir . '/ohne-rand.pdf';

        $this->assertSame(3, PDFCropHelper::cropToGrid($source, $output, 2, 1, 1, 1, [50.0], $notes));

        if ($this->assertCompleteOrNoted($notes)) {
            $this->assertFalse(PagesProbe::carries($output), 'Der abgeschnittene Rand steht noch in der Datei');
        }
        $this->assertStringContainsString('Mitte bleibt', PdfProbe::pageText($output, 1) . PdfProbe::pageText($output, 2));
        $this->assertStringContainsString('Rand von Seite zwei', PdfProbe::pageText($output, 3));
        // Das Lesezeichen zeigt auf den ersten Teil
        $this->assertStringContainsString('#page=1', str_replace('#1', '#page=1', PdfProbe::outline($output)));
        $this->assertSame(0, PagesProbe::strayPages($output));
    }

    public function test_pixels_of_a_scan_leave_the_neighbours_file(): void {
        $files = PDFCropHelper::cropToGridFiles($this->scan(), $this->dir . '/teile', 2, 1, notes: $notes);

        $this->assertCount(2, $files);
        if (!$this->assertCompleteOrNoted($notes)) {
            return;
        }
        // Obere Hälfte dunkelgrau (60), untere hellgrau (180): je Datei nur der eigene Ton
        $this->assertSame([true, false], $this->tones($files[0]));
        $this->assertSame([false, true], $this->tones($files[1]));
    }

    public function test_removing_hidden_content_after_a_ghostscript_crop(): void {
        if (!PDFCropHelper::isAvailable()) {
            $this->markTestSkipped('Ghostscript (gs-crop) nicht verfügbar');
        }
        $upper = $this->dir . '/oben.pdf';
        $this->assertTrue(PDFCropHelper::cropUpperHalf($this->scan(), $upper));
        $this->assertSame([true, true], $this->tones($upper), 'Ghostscript nimmt Bildteile inzwischen selbst heraus - Hinweis im Docblock anpassen');

        $output = $this->dir . '/oben-sauber.pdf';
        $this->assertSame(1, PDFCropHelper::removeHiddenContent($upper, $output, $notes));
        if ($this->assertCompleteOrNoted($notes)) {
            $this->assertSame([true, false], $this->tones($output));
        }
        $this->assertSame(PdfProbe::pageSize($upper, 1), PdfProbe::pageSize($output, 1));
    }

    public function test_notes_and_fields_outside_the_page_go_with_the_rest(): void {
        $source = PagesProbe::write($this->dir . '/anmerkungen.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [8 0 R 9 0 R] /DA (/F1 12 Tf 0 g) >> /StructTreeRoot 10 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 /MediaBox [0 0 600 800] /CropBox [0 400 600 800] >>',
            3 => '<< /Type /Page /Parent 2 0 R /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> /Annots [6 0 R 7 0 R 8 0 R 9 0 R 12 0 R] >>',
            4 => PagesProbe::stream('', 'BT /F1 12 Tf 50 700 Td (Oben bleibt) Tj 0 -600 Td (VERTRAULICH unten) Tj ET'),
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            6 => '<< /Type /Annot /Subtype /Text /Rect [500 700 520 720] /Contents (Notiz oben) /P 3 0 R >>',
            7 => '<< /Type /Annot /Subtype /Text /Rect [500 100 520 120] /Contents (VERTRAULICH Notiz) /P 3 0 R /Popup 12 0 R >>',
            8 => '<< /Type /Annot /Subtype /Widget /FT /Tx /T (oben) /V (Wert oben) /Rect [50 600 200 620] /P 3 0 R >>',
            9 => '<< /Type /Annot /Subtype /Widget /FT /Tx /T (unten) /V (VERTRAULICH Wert) /Rect [50 60 200 80] /P 3 0 R >>',
            10 => '<< /Type /StructTreeRoot /K 11 0 R >>',
            11 => '<< /Type /StructElem /S /P /P 10 0 R /Pg 3 0 R /ActualText (VERTRAULICH unten) >>',
            12 => '<< /Type /Annot /Subtype /Popup /Rect [300 500 500 600] /Parent 7 0 R >>',
        ]);
        $output = $this->dir . '/sauber.pdf';

        $this->assertSame(1, PDFCropHelper::removeHiddenContent($source, $output, $notes));

        if ($this->assertCompleteOrNoted($notes)) {
            $this->assertFalse(PagesProbe::carries($output));
        }
        foreach (['Notiz oben', 'Wert oben'] as $kept) {
            $this->assertTrue(PagesProbe::carries($output, $kept), $kept);
        }
        $this->assertStringContainsString('Oben bleibt', PdfProbe::pageText($output, 1));
    }

    public function test_letters_on_the_edge_and_rotated_pages_stay_complete(): void {
        // Gedreht und mit Versatz: Schnittkante bei y = 500 im Nutzerraum
        $source = PagesProbe::write($this->dir . '/kante.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 700 1000] /CropBox [100 100 700 900] /Rotate 180 /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            4 => PagesProbe::stream('', 'BT /F1 20 Tf 200 495 Td (Kante) Tj 0 200 Td (Hoch) Tj 0 -400 Td (Tief) Tj ET'),
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ]);
        $files = PDFCropHelper::cropToGridFiles($source, $this->dir . '/teile', 2, 1, notes: $notes);
        $this->assertCount(2, $files);
        $complete = $this->assertCompleteOrNoted($notes);
        // 180 Grad gedreht: der erste Teil der Anzeige ist der untere im Nutzerraum
        foreach ([['Tief', 'Hoch'], ['Hoch', 'Tief']] as $index => [$own, $other]) {
            $this->assertTrue(PagesProbe::carries($files[$index], 'Kante'), "Teil $index: Wort auf der Schnittkante fehlt");
            $this->assertTrue(PagesProbe::carries($files[$index], $own));
            if ($complete) {
                $this->assertFalse(PagesProbe::carries($files[$index], $other));
            }
        }
    }

    /**
     * Ein Schnitt quer durch die Zeilen: Ein großer Buchstabe ragt weit über die
     * Kante, daneben enden Zeilen in kleiner Schrift. Jede behält nur den
     * Buchstaben, den die Kante trifft.
     */
    public function test_letters_beside_a_protruding_one_go_as_well(): void {
        $lines = 'BT /F1 60 Tf 280 600 Td (W) Tj ET ';
        $expected = [];
        foreach (range(0, 4) as $row) {
            // Courier 10 Punkt: 6 Punkt je Buchstabe; in der letzten Zeile beginnt einer genau an der Kante
            $lines .= sprintf('BT /F1 10 Tf %d %d Td (%s) Tj ET ', 200 + $row, 500 - 14 * $row, str_repeat('abcdefghij', 5));
            $expected[] = substr(str_repeat('abcdefghij', 5), 0, (int) ceil((300 - 200 - $row) / 6));
        }
        $source = PagesProbe::write($this->dir . '/quer.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /CropBox [0 0 300 800] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            4 => PagesProbe::stream('', $lines),
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>',
        ]);
        $output = $this->dir . '/schmal.pdf';

        $this->assertSame(1, PDFCropHelper::removeHiddenContent($source, $output, $notes));

        if ($this->assertCompleteOrNoted($notes)) {
            // pdftotext liest die ganze MediaBox, auch was abgeschnitten ist
            $this->assertSame(['W', ...$expected], preg_split('/\s+/', trim(PdfProbe::pageText($output, 1))));
        }
    }

    /**
     * Viele Erzeuger legen die ganze Seite in eine Form, oft in eine zweite
     * verschachtelt: Auch dort bleibt nichts vom Nachbarfeld, weder Linien noch
     * Auszeichnungen oder ungenutzte Ressourcen.
     */
    public function test_forms_across_the_edge_are_cleaned_inside(): void {
        $font = '/Font << /F1 5 0 R >>';
        $stamp = static fn (string $name): string => PagesProbe::stream("/Type /XObject /Subtype /Form /BBox [0 0 200 40] /Resources << $font >>", "BT /F1 12 Tf 5 5 Td (Stempel $name) Tj ET");
        $half = static fn (string $name, int $y): string => "/Span << /ActualText (Beleg $name) >> BDC BT /F1 14 Tf 72 $y Td (Beleg $name) Tj ET EMC "
            . '2 w 72 ' . ($y - 10) . ' m 400 ' . ($y - 10) . ' l S q 1 0 0 1 300 ' . ($y - 200) . " cm /Fm$name Do Q 0.5 g 72 " . ($y - 90) . " 60 30 re f 0 g\n";
        $source = PagesProbe::write($this->dir . '/formen.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /Contents 4 0 R /Resources << /XObject << /Seite 9 0 R >> >> >>',
            4 => PagesProbe::stream('', 'q /Seite Do Q'),
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            6 => $stamp('Oben'),
            7 => $stamp('Unten'),
            8 => PagesProbe::stream("/Type /XObject /Subtype /Form /BBox [0 0 600 800] /Resources << $font /XObject << /FmOben 6 0 R /FmUnten 7 0 R >> >>", $half('Oben', 750) . $half('Unten', 350)),
            9 => PagesProbe::stream('/Type /XObject /Subtype /Form /BBox [0 0 600 800] /Resources << /XObject << /Innen 8 0 R >> >>', 'q /Innen Do Q'),
        ]);
        $files = PDFCropHelper::cropToGridFiles($source, $this->dir . '/teile', 2, 1, notes: $notes);

        $this->assertCount(2, $files);
        $complete = $this->assertCompleteOrNoted($notes);
        foreach (['Oben' => 0, 'Unten' => 1] as $own => $index) {
            $other = $own === 'Oben' ? 'Unten' : 'Oben';
            $text = PdfProbe::pageText($files[$index], 1);
            $this->assertStringContainsString("Beleg $own", $text);
            $this->assertStringContainsString("Stempel $own", $text);
            if ($complete) {
                $this->assertFalse(PagesProbe::carries($files[$index], $other), "Teil $own trägt Inhalt von $other");
                // Linie und Fläche: nur die eigenen (MuPDF 1.17 zeichnet eigene Flächen dazu)
                $everything = PagesProbe::everything($files[$index]);
                foreach ([[740, 660], [340, 260]] as $half => [$line, $area]) {
                    $this->assertSame($half === $index ? 1 : 0, preg_match_all("/\b72 $line m\b/", $everything), "Linie $half in Teil $own");
                    $this->assertSame($half === $index ? 1 : 0, preg_match_all("/\b72 $area 60 30 re\b/", $everything), "Fläche $half in Teil $own");
                }
            }
        }
    }

    /**
     * Was außerhalb gezeichnet wird, setzt oft Farbe und Strichstärke für das,
     * was bleibt: Die Fläche und die Linie unten müssen aussehen wie vorher.
     */
    public function test_colours_set_outside_still_apply_inside(): void {
        $source = PagesProbe::write($this->dir . '/farben.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /Contents 4 0 R /Resources << >> >>',
            4 => PagesProbe::stream('', '0.8 g 50 700 500 50 re f 50 100 500 50 re f 1 0 0 RG 20 w 50 600 m 550 600 l S 50 250 m 550 250 l S'),
        ]);
        $files = PDFCropHelper::cropToGridFiles($source, $this->dir . '/teile', 2, 1, notes: $notes);

        $this->assertCount(2, $files);
        $this->assertCompleteOrNoted($notes);
        shell_exec(sprintf('pdftoppm -r 72 -png -singlefile %s %s 2>&1', escapeshellarg($files[1]), escapeshellarg($this->dir . '/unten')));
        $image = imagecreatefrompng($this->dir . '/unten.png');
        $this->assertNotFalse($image);
        $color = static fn (int $x, int $y): array => array_values(array_slice(imagecolorsforindex($image, (int) imagecolorat($image, $x, $y)), 0, 3));
        $this->assertEqualsWithDelta([204, 204, 204], $color(300, 275), 3, 'Fläche');
        $this->assertEqualsWithDelta([255, 0, 0], $color(300, 150 + 7), 3, 'Linie, 20 Punkt stark');
    }

    public function test_a_failed_split_leaves_no_half_set(): void {
        // Der zweite Teil lässt sich nicht schreiben: Dort steht ein Ordner, und er ist nicht leer
        mkdir($this->dir . '/teile/000002.pdf/voll', 0755, true);
        $this->assertSame([], PDFCropHelper::cropToGridFiles($this->receipts(), $this->dir . '/teile', 2, 1));
        $this->assertFileDoesNotExist($this->dir . '/teile/000001.pdf');
        $this->assertDirectoryExists($this->dir . '/teile/000002.pdf');
    }

    /** Namen nur aus Ziffern: Beide Teile behalten ihr Bild */
    public function test_images_named_with_digits_survive_the_cut(): void {
        $files = PDFCropHelper::cropToGridFiles(PagesProbe::digitNames($this->dir . '/ziffern.pdf'), $this->dir . '/teile', 2, 1, notes: $notes);

        $this->assertCount(4, $files);
        $this->assertNotContains(PdfToolNote::SourceRewritten, (array) $notes);
        foreach (['Bild eins', 'Bild eins', 'Bild zwei', ''] as $index => $text) {
            $this->assertSame($text, trim(PdfProbe::pageText($files[$index], 1)), "Teil $index");
        }
    }

    /**
     * Zwei Belege auf einer Seite, jeder mit Text, Linie, Form, unsichtbarer
     * OCR-Ebene und Auszeichnung; dazu eine Miniatur und Ressourcen, die keiner nennt.
     */
    private function receipts(): string {
        $half = static fn (string $name, int $y): string => "/Span << /ActualText (Beleg $name) >> BDC BT /F1 14 Tf 72 $y Td (Beleg $name) Tj ET EMC "
            . "q 0.5 w 72 " . ($y - 10) . " m 400 " . ($y - 10) . " l S Q q 1 0 0 1 300 " . ($y - 200) . " cm /Fm$name Do Q "
            . "BT 3 Tr /F1 10 Tf 72 " . ($y - 100) . " Td (Unsichtbar $name) Tj 0 Tr ET\n";
        $form = static fn (string $name): string => PagesProbe::stream('/Type /XObject /Subtype /Form /BBox [0 0 200 40] /Resources << /Font << /F1 5 0 R >> >>', "BT /F1 12 Tf 5 5 Td (Stempel $name) Tj ET");

        return PagesProbe::write($this->dir . '/belege.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> /XObject << /FmOben 6 0 R /FmUnten 7 0 R /Rest 8 0 R >> >> >>',
            4 => PagesProbe::stream('', $half('Oben', 750) . $half('Unten', 350)),
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            6 => $form('Oben'),
            7 => $form('Unten'),
            8 => $form('Oben und Unten ungenutzt'),
        ]);
    }

    /** Seite aus einem Bild: obere Hälfte Grauwert 60, untere 180 */
    private function scan(): string {
        $pixels = str_repeat(str_repeat(chr(60), 60), 40) . str_repeat(str_repeat(chr(180), 60), 40);

        return PagesProbe::write($this->dir . '/scan.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /Contents 4 0 R /Resources << /XObject << /Im1 5 0 R >> >> >>',
            4 => PagesProbe::stream('', 'q 600 0 0 800 0 0 cm /Im1 Do Q'),
            5 => PagesProbe::stream('/Type /XObject /Subtype /Image /Width 60 /Height 80 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode', (string) gzcompress($pixels)),
        ]);
    }

    /**
     * Kommen die Grautöne 60 und 180 in den Bildern der Datei vor?
     *
     * @return array{bool, bool}
     */
    private function tones(string $pdf): array {
        $prefix = $this->dir . '/bild-' . bin2hex(random_bytes(3));
        shell_exec(sprintf('pdfimages -png %s %s 2>&1', escapeshellarg($pdf), escapeshellarg($prefix)));
        $found = [false, false];
        foreach (glob($prefix . '*.png') ?: [] as $file) {
            $image = imagecreatefrompng($file);
            $this->assertNotFalse($image);
            for ($y = 0; $y < imagesy($image); $y++) {
                $color = imagecolorsforindex($image, (int) imagecolorat($image, 5, $y));
                foreach ([60, 180] as $i => $tone) {
                    $found[$i] = $found[$i] || abs($color['red'] - $tone) < 12;
                }
            }
        }

        return $found;
    }

    /**
     * Entweder ist alles entfernt oder der Hinweis steht da. MuPDF 1.17 löscht
     * keine Bildpixel, 1.21 verschiebt beim Schwärzen Text (dann gilt die
     * unveränderte Seite) - sonst muss es ohne Hinweis gehen.
     *
     * @param list<PdfToolNote>|null $notes
     */
    private function assertCompleteOrNoted(?array $notes): bool {
        if ($notes === []) {
            return true;
        }
        $this->assertSame([PdfToolNote::CutContentRemains], $notes);
        $this->assertMatchesRegularExpression('/^1\.(17|21)\./', (string) PDFRedactHelper::mutoolVersion(), 'Abgeschnittener Inhalt blieb stehen');

        return false;
    }
}
