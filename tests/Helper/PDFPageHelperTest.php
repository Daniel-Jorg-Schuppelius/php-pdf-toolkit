<?php
/*
 * Created on   : Fri Oct 09 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFPageHelperTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Enums\PdfToolNote;
use PDFToolkit\Helper\{PDFPageHelper, RasterLimit};
use Tests\Contracts\BaseTestCase;

/**
 * Seiten anordnen, drehen, auf Blätter legen, als Bilder ausgeben.
 *
 * Probe-PDF wie im Grid-Test: drei A4-Seiten, je 5 Zeilen x 2 Spalten
 * beschriftet ("P2-R3C1" = Seite 2, Zeile 3, Spalte 1).
 */
final class PDFPageHelperTest extends BaseTestCase {
    private string $workDir;
    private string $source;

    protected function setUp(): void {
        parent::setUp();

        if (!PDFPageHelper::isAvailable()) {
            $this->markTestSkipped('mutool (mutool-page-arrange) nicht verfügbar');
        }
        foreach (['gs', 'pdftotext', 'pdfinfo', 'pdftoppm'] as $tool) {
            if (trim((string) shell_exec('command -v ' . $tool)) === '') {
                $this->markTestSkipped("$tool nicht verfügbar");
            }
        }

        $this->workDir = sys_get_temp_dir() . '/pdf-page-test-' . bin2hex(random_bytes(6));
        mkdir($this->workDir, 0755, true);
        $this->source = PdfProbe::labelled($this, $this->workDir, 3);
    }

    protected function tearDown(): void {
        RasterLimit::reset();
        if (isset($this->workDir) && is_dir($this->workDir)) {
            PdfProbe::removeDir($this->workDir);
        }
    }

    public function test_scripts_exist(): void {
        $this->assertFileExists(PDFPageHelper::libraryPath());
        foreach (['grid-split.js', 'page-arrange.js', 'page-nup.js', 'pdf-protect.js', 'image-page.js', 'image-exact-page.js', 'page-stamp.js', 'pdf-metadata.js'] as $script) {
            $this->assertFileExists(PDFPageHelper::scriptPath($script));
        }
    }

    public function test_arrange_reorders_rotates_drops_and_duplicates(): void {
        $output = $this->workDir . '/arranged.pdf';

        $pages = PDFPageHelper::arrange($this->source, $output, [
            ['page' => 3, 'rotate' => 90],
            ['page' => 1],
            ['page' => 1],
            ['page' => 2, 'rotate' => 180],
        ]);

        $this->assertSame(4, $pages);
        $this->assertStringStartsWith('P3-', PdfProbe::pageText($output, 1));
        $this->assertSame(90, PdfProbe::pageRotation($output, 1));
        $this->assertStringStartsWith('P1-', PdfProbe::pageText($output, 2));
        $this->assertStringStartsWith('P1-', PdfProbe::pageText($output, 3));
        $this->assertSame(0, PdfProbe::pageRotation($output, 2));
        $this->assertStringStartsWith('P2-', PdfProbe::pageText($output, 4));
        $this->assertSame(180, PdfProbe::pageRotation($output, 4));
    }

    public function test_arrange_inserts_blank_pages_like_the_page_before(): void {
        $output = $this->workDir . '/blank.pdf';

        $pages = PDFPageHelper::arrange($this->source, $output, [
            ['page' => 1, 'rotate' => 90],
            ['page' => 0],
            ['page' => 2],
            ['page' => 0],
        ]);

        $this->assertSame(4, $pages);
        $this->assertSame('', trim(PdfProbe::pageText($output, 2)));
        $this->assertSame('', trim(PdfProbe::pageText($output, 4)));
        // Die leere Seite erbt Rahmen und Drehung der Seite davor
        $this->assertSame(90, PdfProbe::pageRotation($output, 2));
        $this->assertSame(0, PdfProbe::pageRotation($output, 4));
        $this->assertSame(PdfProbe::pageSize($output, 3), PdfProbe::pageSize($output, 4));
        $this->assertStringStartsWith('P2-', PdfProbe::pageText($output, 3));
    }

    public function test_arrange_rejects_bad_sequences(): void {
        $output = $this->workDir . '/bad.pdf';

        $this->assertNull(PDFPageHelper::arrange($this->source, $output, []));
        $this->assertNull(PDFPageHelper::arrange($this->source, $output, [['page' => 9]]));
        $this->assertNull(PDFPageHelper::arrange($this->source, $output, [['page' => 1, 'rotate' => 45]]));
        $this->assertFileDoesNotExist($output);
    }

    public function test_rotate_all_pages_and_a_subset(): void {
        $all = $this->workDir . '/all.pdf';
        $this->assertSame(3, PDFPageHelper::rotate($this->source, $all, 90));
        foreach ([1, 2, 3] as $page) {
            $this->assertSame(90, PdfProbe::pageRotation($all, $page));
        }

        $some = $this->workDir . '/some.pdf';
        $this->assertSame(3, PDFPageHelper::rotate($this->source, $some, 270, [2]));
        $this->assertSame(0, PdfProbe::pageRotation($some, 1));
        $this->assertSame(270, PdfProbe::pageRotation($some, 2));
        $this->assertSame(0, PdfProbe::pageRotation($some, 3));

        // Drehung kommt zur bestehenden hinzu
        $twice = $this->workDir . '/twice.pdf';
        $this->assertSame(3, PDFPageHelper::rotate($all, $twice, 90));
        $this->assertSame(180, PdfProbe::pageRotation($twice, 1));

        $this->assertNull(PDFPageHelper::rotate($this->source, $this->workDir . '/x.pdf', 45));
    }

    public function test_nup_puts_pages_on_sheets(): void {
        $two = $this->workDir . '/two.pdf';
        $this->assertSame(2, PDFPageHelper::nup($this->source, $two, 2));
        $this->assertSame(2, PdfProbe::pageCount($two));
        // Zwei Hochformatseiten nebeneinander brauchen ein Querblatt
        [$width, $height] = PdfProbe::pageSize($two, 1);
        $this->assertGreaterThan($height, $width);
        $this->assertStringContainsString('P1-R1C1', PdfProbe::pageText($two, 1));
        $this->assertStringContainsString('P2-R1C1', PdfProbe::pageText($two, 1));
        $this->assertStringContainsString('P3-R1C1', PdfProbe::pageText($two, 2));

        $four = $this->workDir . '/four.pdf';
        $this->assertSame(1, PDFPageHelper::nup($this->source, $four, 4, 'a4', 5.0));
        [$width, $height] = PdfProbe::pageSize($four, 1);
        $this->assertGreaterThan($width, $height);

        $this->assertNull(PDFPageHelper::nup($this->source, $this->workDir . '/x.pdf', 3));
        $this->assertNull(PDFPageHelper::nup($this->source, $this->workDir . '/x.pdf', 2, 'b5'));
    }

    public function test_nup_one_per_sheet_resizes_and_sixteen_fit_on_one_sheet(): void {
        // 1 je Blatt = Seitengroesse aendern: A4-Seiten auf A5, Inhalt bleibt
        $a5 = $this->workDir . '/a5.pdf';
        $this->assertSame(3, PDFPageHelper::nup($this->source, $a5, 1, 'a5', 0.0));
        [$width, $height] = PdfProbe::pageSize($a5, 2);
        $this->assertEqualsWithDelta(419.5, $width, 1.0);
        $this->assertEqualsWithDelta(595.3, $height, 1.0);
        $this->assertStringContainsString('P2-R1C1', PdfProbe::pageText($a5, 2));

        $sixteen = $this->workDir . '/sixteen.pdf';
        $this->assertSame(1, PDFPageHelper::nup($this->source, $sixteen, 16, 'a3', 2.0, 'portrait', true));
        $this->assertSame(1, PdfProbe::pageCount($sixteen));
        $this->assertStringContainsString('P3-R1C1', PdfProbe::pageText($sixteen, 1));
    }

    public function test_stamp_page_numbers_and_watermarks(): void {
        $numbered = $this->workDir . '/numbered.pdf';
        $this->assertSame(2, PDFPageHelper::stamp($this->source, $numbered, PDFPageHelper::STAMP_NUMBER, 'Seite {n} von {total}', [
            'firstPage' => 2,
            'start' => 7,
        ]));
        $this->assertStringNotContainsString('Seite', PdfProbe::pageText($numbered, 1));
        $this->assertStringContainsString('Seite 7 von 3', PdfProbe::pageText($numbered, 2));
        $this->assertStringContainsString('Seite 8 von 3', PdfProbe::pageText($numbered, 3));
        // Der Seiteninhalt bleibt
        $this->assertStringContainsString('P3-R1C1', PdfProbe::pageText($numbered, 3));

        // Auch auf einer gedrehten Seite liegt der Stempel in der Anzeige unten
        $rotated = $this->workDir . '/rotated.pdf';
        $this->assertSame(3, PDFPageHelper::rotate($this->source, $rotated, 90));
        $rotatedNumbered = $this->workDir . '/rotated-numbered.pdf';
        $this->assertSame(3, PDFPageHelper::stamp($rotated, $rotatedNumbered, PDFPageHelper::STAMP_NUMBER, '{n}'));
        $this->assertSame(90, PdfProbe::pageRotation($rotatedNumbered, 1));
        $this->assertMatchesRegularExpression('/\b1\b/', PdfProbe::pageText($rotatedNumbered, 1));

        // Wasserzeichen mit Umlaut, gekachelt (ohne Drehung, damit pdftotext es liest)
        $watermark = $this->workDir . '/watermark.pdf';
        $this->assertSame(3, PDFPageHelper::stamp($this->source, $watermark, PDFPageHelper::STAMP_WATERMARK, "Entwurf – ungültig\n", [
            'position' => 'fill',
            'angle' => 0,
            'size' => 24,
            'opacity' => 0.4,
            'color' => 'ff0000',
        ]));
        $this->assertGreaterThan(1, substr_count(PdfProbe::pageText($watermark, 2), 'Entwurf – ungültig'));

        $this->assertNull(PDFPageHelper::stamp($this->source, $this->workDir . '/x.pdf', 'stamp', 'x'));
        $this->assertNull(PDFPageHelper::stamp($this->source, $this->workDir . '/x.pdf', PDFPageHelper::STAMP_NUMBER, 'x', ['position' => 'fill']));
        $this->assertNull(PDFPageHelper::stamp($this->source, $this->workDir . '/x.pdf', PDFPageHelper::STAMP_NUMBER, 'x', ['firstPage' => 9]));
        $this->assertNull(PDFPageHelper::stamp($this->source, $this->workDir . '/x.pdf', PDFPageHelper::STAMP_NUMBER, '   '));
        $this->assertNull(PDFPageHelper::stamp($this->source, $this->workDir . '/x.pdf', PDFPageHelper::STAMP_NUMBER, 'x', ['color' => 'rot']));
        $this->assertFileDoesNotExist($this->workDir . '/x.pdf');
    }

    /** Seiten teilen sich oft ein Ressourcen-Wörterbuch; ein zweiter Stempel darf den ersten nicht ändern */
    public function test_a_second_stamp_leaves_the_first_alone(): void {
        $once = $this->workDir . '/einmal.pdf';
        $twice = $this->workDir . '/zweimal.pdf';
        $this->assertSame(3, PDFPageHelper::stamp($this->source, $once, PDFPageHelper::STAMP_WATERMARK, 'Blass', ['opacity' => 0.2, 'angle' => 0]));
        $this->assertSame(3, PDFPageHelper::stamp($once, $twice, PDFPageHelper::STAMP_WATERMARK, 'Kräftig', ['opacity' => 0.9, 'angle' => 0, 'position' => 'top-left']));

        foreach ([1, 3] as $page) {
            $states = PdfProbe::object($twice, "pages/$page/Resources/ExtGState");
            preg_match_all('#\d+ 0 R#', $states, $references);
            $this->assertCount(2, array_unique($references[0]), 'Jeder Stempel hat seine Deckkraft');
            $this->assertStringContainsString('Blass', PdfProbe::pageText($twice, $page));
            $this->assertStringContainsString('Kräftig', PdfProbe::pageText($twice, $page));
        }
    }

    /** "Łódź" ergab still "?ód?" (Nachscan 25.12.2026 N6-13) */
    public function test_characters_the_stamp_font_lacks_are_reported(): void {
        $output = $this->workDir . '/zeichen.pdf';
        $western = 'Übergröße “Çà et là” – 5 € … Œuvre Šárka';

        $this->assertSame(['Ł', 'ź', 'ı', "\u{1F600}"], PDFPageHelper::unsupportedStampCharacters("Łódź ı Łatka \u{1F600} $western"));
        $this->assertSame(3, PDFPageHelper::stamp($this->source, $output, PDFPageHelper::STAMP_WATERMARK, 'Łódź', ['angle' => 0], $notes));
        $this->assertSame([PdfToolNote::CharactersReplaced], $notes);
        $this->assertStringContainsString('?ód?', PdfProbe::pageText($output, 1));

        $this->assertSame([], PDFPageHelper::unsupportedStampCharacters($western));
        $this->assertSame(3, PDFPageHelper::stamp($this->source, $output, PDFPageHelper::STAMP_WATERMARK, $western, ['angle' => 0, 'size' => 14], $notes));
        $this->assertSame([], $notes);
        $this->assertStringContainsString($western, PdfProbe::pageText($output, 1));
    }

    public function test_decomposed_umlauts_are_stamped_as_one_character(): void {
        if (!class_exists(\Normalizer::class)) {
            $this->markTestSkipped('ext-intl nicht verfügbar');
        }
        $output = $this->workDir . '/zerlegt.pdf';

        $this->assertSame([], PDFPageHelper::unsupportedStampCharacters("Pru\u{308}fung"));
        $this->assertSame(3, PDFPageHelper::stamp($this->source, $output, PDFPageHelper::STAMP_NUMBER, "Pru\u{308}fung {n}", [], $notes));
        $this->assertSame([], $notes);
        $this->assertStringContainsString('Prüfung 2', PdfProbe::pageText($output, 2));
    }

    public function test_a_stamp_keeps_resources_with_digit_names(): void {
        $source = PagesProbe::digitNames($this->workDir . '/ziffern.pdf');
        $output = $this->workDir . '/gestempelt.pdf';

        $this->assertSame(2, PDFPageHelper::stamp($source, $output, PDFPageHelper::STAMP_NUMBER, 'Blatt {n}'));

        foreach ([1 => 'Bild eins', 2 => 'Bild zwei'] as $page => $text) {
            $this->assertStringContainsString($text, PdfProbe::pageText($output, $page));
            $this->assertStringContainsString("Blatt $page", PdfProbe::pageText($output, $page));
        }
    }

    public function test_extract_images_from_a_page_range(): void {
        if (trim((string) shell_exec('command -v pdfimages')) === '') {
            $this->markTestSkipped('pdfimages nicht verfügbar');
        }
        $source = PdfProbe::imageHeavy($this, $this->workDir, 2);
        if ($source === null) {
            $this->markTestSkipped('ImageMagick (convert) nicht verfügbar');
        }

        $all = PDFPageHelper::extractImages($source, $this->workDir . '/images');
        $this->assertCount(2, $all);
        $this->assertStringEndsWith('.png', $all[0]);
        $this->assertSame(IMAGETYPE_PNG, getimagesize($all[1])[2] ?? null);

        $second = PDFPageHelper::extractImages($source, $this->workDir . '/images2', 2, 2);
        $this->assertCount(1, $second);
        $this->assertStringContainsString('bild-002-', basename($second[0]));

        // Eine reine Text-PDF hat keine Bilder
        $this->assertSame([], PDFPageHelper::extractImages($this->source, $this->workDir . '/images3'));
    }

    /** 40.000 x 40.000 Bildpunkte passen in eine PDF von einem Kilobyte und kosten beim Öffnen Gigabytes. */
    public function test_extract_images_rejects_an_oversized_image(): void {
        $out = "{$this->workDir}/images";
        $huge = PagesProbe::write("{$this->workDir}/riesig.pdf", $this->withImage(40000, 1));

        $this->assertSame([], PDFPageHelper::extractImages($huge, $out));
        $this->assertSame([], glob("{$out}/*"));

        // Es gilt die Grenze der Rasterwege, auch wenn sie jemand senkt
        $small = PagesProbe::write("{$this->workDir}/klein.pdf", $this->withImage(100, 1));
        $this->assertCount(1, PDFPageHelper::extractImages($small, $out));
        RasterLimit::configure(9999);
        $this->assertSame([], PDFPageHelper::extractImages($small, "{$out}2"));
    }

    /** Dasselbe Bild steht einmal in der Datei und entsteht für jedes Vorkommen neu. */
    public function test_extract_images_limits_the_total(): void {
        RasterLimit::configure(10000);
        $ten = PagesProbe::write("{$this->workDir}/zehn.pdf", $this->withImage(100, 10));
        $eleven = PagesProbe::write("{$this->workDir}/elf.pdf", $this->withImage(100, 11));

        $this->assertCount(10, PDFPageHelper::extractImages($ten, "{$this->workDir}/zehn"));
        $this->assertSame([], PDFPageHelper::extractImages($eleven, "{$this->workDir}/elf"));
        $this->assertSame([], glob("{$this->workDir}/elf/*"));
    }

    /** Bilder eines früheren Laufs im selben Ordner gehören nicht zum Ergebnis. */
    public function test_extract_images_ignores_older_files(): void {
        $pdf = PagesProbe::write("{$this->workDir}/klein.pdf", $this->withImage(100, 1));
        mkdir("{$this->workDir}/images");
        touch("{$this->workDir}/images/bild-009-000.png");

        $this->assertSame(["{$this->workDir}/images/bild-001-000.png"], PDFPageHelper::extractImages($pdf, "{$this->workDir}/images"));
    }

    /**
     * Eine Seite, die ein quadratisches Ein-Bit-Bild $times-mal zeichnet; Daten
     * trägt es nur für die ersten Zeilen.
     *
     * @return array<int, string>
     */
    private function withImage(int $edge, int $times): array {
        return [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 /MediaBox [0 0 600 800] >>',
            3 => '<< /Type /Page /Parent 2 0 R /Contents 4 0 R /Resources << /XObject << /Im1 5 0 R >> >> >>',
            4 => PagesProbe::stream('', str_repeat('q 50 0 0 50 10 10 cm /Im1 Do Q ', $times)),
            5 => PagesProbe::stream("/Type /XObject /Subtype /Image /Width {$edge} /Height {$edge} /ColorSpace /DeviceGray /BitsPerComponent 1 /Filter /FlateDecode", (string) gzcompress(str_repeat("\0", 5000))),
        ];
    }

    public function test_thumbnails_for_all_pages(): void {
        $files = PDFPageHelper::thumbnails($this->source, $this->workDir . '/thumbs');

        $this->assertCount(3, $files);
        $this->assertStringEndsWith('page-1.png', $files[0]);
        $this->assertStringEndsWith('page-3.png', $files[2]);
        $size = getimagesize($files[0]);
        $this->assertNotFalse($size);
        $this->assertLessThan(300, $size[0]);

        $this->assertCount(2, PDFPageHelper::thumbnails($this->source, $this->workDir . '/few', 24, 2));
    }

    public function test_render_pages_as_png_and_jpeg(): void {
        $png = PDFPageHelper::renderPages($this->source, $this->workDir . '/png', 'png', 50);
        $this->assertCount(3, $png);
        $this->assertSame(IMAGETYPE_PNG, getimagesize($png[0])[2] ?? null);

        $jpeg = PDFPageHelper::renderPages($this->source, $this->workDir . '/jpg', 'jpeg', 50, 2, 3, 70);
        $this->assertCount(2, $jpeg);
        $this->assertStringEndsWith('.jpg', $jpeg[0]);
        $this->assertSame(IMAGETYPE_JPEG, getimagesize($jpeg[0])[2] ?? null);

        $this->assertSame([], PDFPageHelper::renderPages($this->source, $this->workDir . '/x', 'gif'));
        $this->assertSame([], PDFPageHelper::renderPages($this->source, $this->workDir . '/x', 'png', 50, 5, 9));
    }

    public function test_black_and_white_keeps_pages_and_leaves_no_grey(): void {
        $output = $this->workDir . '/mono.pdf';

        $this->assertSame(3, PDFPageHelper::toBlackAndWhite($this->source, $output, 150));

        // Seitenmaße bleiben (A4), auf ganze Bildpunkte bei 150 dpi genau
        $info = (string) shell_exec('pdfinfo ' . escapeshellarg($output));
        $this->assertTrue(preg_match('/Page size:\s+([\d.]+) x ([\d.]+) pts/', $info, $m) === 1, $info);
        $this->assertEqualsWithDelta(595.0, (float) $m[1], 1.0);
        $this->assertEqualsWithDelta(842.0, (float) $m[2], 1.0);

        // Je Seite genau ein Bild mit einem Bit je Bildpunkt
        $list = (string) shell_exec('pdfimages -list ' . escapeshellarg($output));
        $this->assertSame(3, preg_match_all('/^\s*\d+\s+\d+\s+image\s+\d+\s+\d+\s+gray\s+1\s+1\s/m', $list), $list);

        // Die Beschriftung ist noch da: Schwarz auf der Seite
        $png = $this->workDir . '/mono-check';
        shell_exec('pdftoppm -r 50 -gray -f 1 -l 1 -singlefile -png ' . escapeshellarg($output) . ' ' . escapeshellarg($png));
        $this->assertFileExists($png . '.png');
        if (function_exists('imagecreatefrompng')) {
            $image = imagecreatefrompng($png . '.png');
            $this->assertNotFalse($image);
            $dark = 0;
            for ($y = 0; $y < imagesy($image); $y += 2) {
                for ($x = 0; $x < imagesx($image); $x += 2) {
                    $dark += (imagecolorat($image, $x, $y) & 0xFF) < 128 ? 1 : 0;
                }
            }
            $this->assertGreaterThan(0, $dark, 'Die gerasterte Seite ist leer');
        }
    }

    public function test_black_and_white_rejects_bad_input(): void {
        $output = $this->workDir . '/mono.pdf';

        $this->assertNull(PDFPageHelper::toBlackAndWhite('/nonexistent.pdf', $output));
        $this->assertNull(PDFPageHelper::toBlackAndWhite($this->source, $output, 10));
        $this->assertNull(PDFPageHelper::toBlackAndWhite($this->source, $output, 300, 1.0));
        $this->assertFileDoesNotExist($output);
    }

    public function test_images_to_pdf_keeps_the_bytes(): void {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD fehlt');
        }
        $wide = $this->workDir . '/wide.jpg';
        $tall = $this->workDir . '/tall.png';
        imagejpeg(imagecreatetruecolor(1200, 800), $wide, 90);
        imagepng(imagecreatetruecolor(300, 500), $tall);
        $output = $this->workDir . '/images.pdf';

        $this->assertSame(2, PDFPageHelper::imagesToPdf([$wide, $tall], $output, 'a4', 10.0));

        $this->assertSame(2, PdfProbe::pageCount($output));
        // Querbild auf Querblatt, Hochbild auf Hochblatt (auto)
        [$w1, $h1] = PdfProbe::pageSize($output, 1);
        [$w2, $h2] = PdfProbe::pageSize($output, 2);
        $this->assertGreaterThan($h1, $w1);
        $this->assertGreaterThan($w2, $h2);
        // Das JPEG liegt unverändert in der PDF
        $this->assertStringContainsString('/DCTDecode', (string) file_get_contents($output));

        $this->assertNull(PDFPageHelper::imagesToPdf([], $output));
        $this->assertNull(PDFPageHelper::imagesToPdf(['/nonexistent.jpg'], $output));
        $this->assertNull(PDFPageHelper::imagesToPdf([$wide], $this->workDir . '/x.pdf', 'b5'));
    }

    public function test_sequence_to_string_with_blank_pages(): void {
        $this->assertSame('1,0,2:90', PDFPageHelper::sequenceToString([['page' => 1], ['page' => 0], ['page' => 2, 'rotate' => 90]]));
        $this->assertNull(PDFPageHelper::sequenceToString([['page' => -1]]));
    }

    public function test_sequence_to_string(): void {
        $this->assertSame('3:90,1,1,2:180', PDFPageHelper::sequenceToString([
            ['page' => 3, 'rotate' => 90], ['page' => 1], ['page' => 1, 'rotate' => 360], ['page' => 2, 'rotate' => -180],
        ]));
        $this->assertNull(PDFPageHelper::sequenceToString([]));
        $this->assertNull(PDFPageHelper::sequenceToString([['page' => -2]]));
        $this->assertNull(PDFPageHelper::sequenceToString([['page' => 1, 'rotate' => 10]]));
    }
}
