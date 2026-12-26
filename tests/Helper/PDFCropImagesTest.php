<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFCropImagesTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Enums\PdfToolNote;
use PDFToolkit\Helper\{PDFCropHelper, PDFRedactHelper};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Bilder an der Schnittkante: Was abgeschnitten ist, steht in keinem Bild der
 * Datei mehr, und was sichtbar bleibt, sieht aus wie vorher. Geht das bei einem
 * Bild nicht, bleibt es ganz und der Hinweis sagt es.
 */
final class PDFCropImagesTest extends BaseTestCase {
    use StripedImages;

    protected function setUp(): void {
        parent::setUp();
        if (!PDFCropHelper::isGridAvailable() || !PdfProbe::toolsAvailable()) {
            $this->markTestSkipped('mutool (mutool-grid-split) oder poppler nicht verfügbar');
        }
        $this->dir = sys_get_temp_dir() . '/pdf-crop-images-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->dir) && is_dir($this->dir)) {
            PdfProbe::removeDir($this->dir);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function removable(): iterable {
        foreach (['Graustufen', 'JPEG', 'Schwarz-Weiß', 'Farbtabelle', 'Strichbild', 'weiche Maske', 'Maske', 'in einer Form', 'gedrehte Seite', 'UserUnit', 'zweimal gezeichnet', 'mehrere Bilder', 'Text auf der Kante'] as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('removable')]
    public function test_nothing_of_the_cut_part_stays_in_an_image(string $kind): void {
        $source = $this->page($kind);
        $this->assertGreaterThan(0, $this->secretRows($source));
        $output = $this->dir . '/sauber.pdf';

        $this->assertSame(1, PDFCropHelper::removeHiddenContent($source, $output, $notes));

        $this->assertLooksSame($source, $output);
        if (!$this->erasesPixels()) {
            $this->assertSame([PdfToolNote::CutContentRemains], $notes);

            return;
        }
        $this->assertSame([], $notes);
        $this->assertSame(0, $this->secretRows($output), 'Der abgeschnittene Teil steht noch in einem Bild');
    }

    /** @return iterable<string, array{string}> */
    public static function kept(): iterable {
        foreach (['Füllmuster', 'Farbe als Maske', 'schräg'] as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('kept')]
    public function test_an_image_that_cannot_be_cut_is_noted(string $kind): void {
        $source = $this->page($kind);
        $output = $this->dir . '/sauber.pdf';

        $this->assertSame(1, PDFCropHelper::removeHiddenContent($source, $output, $notes));

        $this->assertLooksSame($source, $output);
        $this->assertSame([PdfToolNote::CutContentRemains], $notes);
    }

    /** Seite 2 zeigt dasselbe Bild ganz: Sie behält es, Seite 1 bekommt ein eigenes */
    public function test_a_shared_image_stays_whole_on_the_page_that_shows_it(): void {
        $source = $this->page('zwei Seiten');
        $output = $this->dir . '/sauber.pdf';

        $this->assertSame(2, PDFCropHelper::removeHiddenContent($source, $output, $notes));

        $this->assertLooksSame($source, $output, 1);
        $this->assertLooksSame($source, $output, 2);
        $this->assertGreaterThan(0, $this->secretRows($output, 2));
        if ($this->erasesPixels()) {
            $this->assertSame([], $notes);
            $this->assertSame(0, $this->secretRows($output, 1));
        }
    }

    /**
     * Kleine Bilder schreibt Ghostscript sonst in den Inhaltsstrom; dort lässt
     * sich ein Strichbild nicht schneiden.
     */
    #[DataProvider('smallImages')]
    public function test_small_images_can_be_removed_after_a_ghostscript_crop(string $dictionary): void {
        if (!PDFCropHelper::isAvailable()) {
            $this->markTestSkipped('Ghostscript (gs-crop) nicht verfügbar');
        }
        if (!$this->erasesPixels()) {
            $this->markTestSkipped('MuPDF vor 1.19 löscht keine Bildpixel');
        }
        // 16 x 16 Punkte: oben zwei Flächen, unten Streifen
        $rows = str_contains($dictionary, 'BitsPerComponent 1 ')
            ? str_repeat("\xFF\x00", 8) . str_repeat("\xAA\xAA", 8)
            : str_repeat(str_repeat(chr(40), 8) . str_repeat(chr(200), 8), 8) . str_repeat(chr(60) . chr(180), 64);
        $source = PagesProbe::write($this->dir . '/klein.pdf', $this->document('0 g ' . self::FULL_PAGE, [
            5 => PagesProbe::stream("/Type /XObject /Subtype /Image /Width 16 /Height 16 $dictionary", $rows),
        ], ''));
        $this->assertGreaterThan(0, $this->secretRows($source));
        $upper = $this->dir . '/oben.pdf';
        $output = $this->dir . '/sauber.pdf';
        $this->assertTrue(PDFCropHelper::cropUpperHalf($source, $upper));

        $this->assertSame(1, PDFCropHelper::removeHiddenContent($upper, $output, $notes));

        $this->assertSame([], $notes);
        $this->assertSame(0, $this->secretRows($output));
        $this->assertLooksSame($upper, $output);
    }

    /** @return iterable<string, array{string}> */
    public static function smallImages(): iterable {
        yield 'Graustufen' => ['/ColorSpace /DeviceGray /BitsPerComponent 8 '];
        yield 'Strichbild' => ['/ImageMask true /BitsPerComponent 1 '];
    }

    /**
     * Ein Bild im Inhaltsstrom, dessen Vorfilter die Zahl der Farben nicht nennt:
     * Es liegt abseits und muss Schwärzen und Schneiden überstehen.
     */
    public function test_inline_images_elsewhere_survive(): void {
        if (!$this->erasesPixels()) {
            $this->markTestSkipped('MuPDF 1.17 schreibt Bilder im Inhaltsstrom unbrauchbar neu');
        }
        $rows = '';
        for ($y = 0; $y < 16; $y++) {
            $rows .= "\0" . implode('', array_map(static fn (int $x): string => chr(($x * $y * 7) % 256), range(0, 15)));
        }
        $image = 'BI /W 16 /H 16 /CS /G /BPC 8 /F [/AHx /Fl] /DP [null << /Predictor 15 /Columns 16 >>] ID ' . bin2hex((string) gzcompress($rows)) . '> EI';
        $source = PagesProbe::write($this->dir . '/inline.pdf', $this->document(
            "BT /F1 12 Tf 72 700 Td (Geheimwort) Tj ET q 100 0 0 100 200 500 cm $image Q BT /F1 12 Tf 72 100 Td (Unten) Tj ET",
            [],
        ));

        $cut = $this->dir . '/beschnitten.pdf';
        $this->assertSame(1, PDFCropHelper::removeHiddenContent($source, $cut, $notes));
        $this->assertSame([], $notes);
        $this->assertFalse(PagesProbe::carries($cut, 'Unten'));
        $this->assertLooksSame($source, $cut);

        if (PDFRedactHelper::isAvailable()) {
            $redacted = $this->dir . '/geschwaerzt.pdf';
            $this->assertSame(1, PDFRedactHelper::redact($source, $redacted, PDFRedactHelper::findText($source, ['Geheimwort']), ['Geheimwort']));
            $this->assertLooksSame($source, $redacted, area: [200, 200, 100, 100]);
        }
    }

    /** Ghostscript macht beim Skalieren aus verlustfreien Bildern JPEGs, wenn es darf */
    public function test_resizing_can_keep_images_lossless(): void {
        // Verläufe mit Rauschen wie in einem Foto: Nur dafür wählt Ghostscript JPEG
        mt_srand(1);
        $photo = '';
        for ($i = 0; $i < 300 * 400; $i++) {
            $photo .= chr((int) (128 + 60 * sin($i % 300 / 40) + 50 * cos(intdiv($i, 300) / 30) + mt_rand(-6, 6)));
        }
        $source = PagesProbe::write($this->dir . '/foto.pdf', $this->document(self::FULL_PAGE, [
            5 => PagesProbe::stream('/Type /XObject /Subtype /Image /Width 300 /Height 400 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode', (string) gzcompress($photo)),
        ]));
        $output = $this->dir . '/etikett.pdf';
        foreach (['jpeg' => false, 'image' => true] as $encoding => $lossless) {
            $this->assertTrue(PDFCropHelper::resizeToFitCentered($source, $output, 300.0, 200.0, $lossless));
            $this->assertSame($encoding, $this->encoding($output));
        }
        // Ein JPEG bleibt so oder so dasselbe
        $this->assertTrue(PDFCropHelper::resizeToFitCentered($this->page('JPEG'), $output, 300.0, 200.0, true));
        $this->assertSame('jpeg', $this->encoding($output));
    }
}
