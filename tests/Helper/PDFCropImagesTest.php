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
 *
 * Die Probebilder (120 x 160) tragen oben Flächen, unten in jeder Zeile ein
 * Streifenmuster: An ihm ist der abgeschnittene Teil im entpackten Bild zu
 * erkennen ({@see secretRows()}).
 */
final class PDFCropImagesTest extends BaseTestCase {
    private const WIDTH = 120;
    private const HEIGHT = 160;

    private const GRAY = '/Type /XObject /Subtype /Image /Width 120 /Height 160 /ColorSpace /DeviceGray /BitsPerComponent 8';
    private const FLATE = ' /Filter /FlateDecode';
    private const FULL_PAGE = 'q 600 0 0 800 0 0 cm /Im1 Do Q';

    private string $dir;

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
        foreach (['Graustufen', 'JPEG', 'Schwarz-Weiß', 'Farbtabelle', 'Strichbild', 'weiche Maske', 'Maske', 'in einer Form', 'gedrehte Seite', 'zweimal gezeichnet', 'mehrere Bilder', 'Text auf der Kante'] as $kind) {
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

    // ------------------------------------------------------------------ Probedateien

    /** Seite, von der nur die obere Hälfte sichtbar ist */
    private function page(string $kind): string {
        $gray = $this->pixels();
        $plain = PagesProbe::stream(self::GRAY . self::FLATE, (string) gzcompress($gray));
        $bits = (string) gzcompress($this->bits());
        $bitmap = '/Type /XObject /Subtype /Image /Width 120 /Height 160 /BitsPerComponent 1';
        [$content, $objects, $page] = match ($kind) {
            'Graustufen' => [self::FULL_PAGE, [5 => $plain], ''],
            'JPEG' => [self::FULL_PAGE, [5 => PagesProbe::stream(str_replace('Gray', 'RGB', self::GRAY) . ' /Filter /DCTDecode', $this->jpeg())], ''],
            'Schwarz-Weiß' => [self::FULL_PAGE, [5 => PagesProbe::stream($bitmap . ' /ColorSpace /DeviceGray' . self::FLATE, $bits)], ''],
            'Farbtabelle' => [self::FULL_PAGE, [5 => PagesProbe::stream($bitmap . ' /ColorSpace [/Indexed /DeviceRGB 1 <102030F0E0D0>]' . self::FLATE, $bits)], ''],
            'Strichbild' => ['0 0 0.4 rg ' . self::FULL_PAGE, [5 => PagesProbe::stream($bitmap . ' /ImageMask true' . self::FLATE, $bits)], ''],
            'weiche Maske' => ['0.8 1 0.8 rg 0 0 600 800 re f ' . self::FULL_PAGE, [
                5 => PagesProbe::stream(self::GRAY . ' /SMask 7 0 R' . self::FLATE, (string) gzcompress($gray)),
                7 => PagesProbe::stream(self::GRAY . self::FLATE, (string) gzcompress($gray)),
            ], ''],
            'Maske' => ['0.8 1 0.8 rg 0 0 600 800 re f ' . self::FULL_PAGE, [
                5 => PagesProbe::stream(self::GRAY . ' /Mask 7 0 R' . self::FLATE, (string) gzcompress($gray)),
                7 => PagesProbe::stream($bitmap . ' /ImageMask true' . self::FLATE, $bits),
            ], ''],
            'in einer Form' => ['q /Fm1 Do Q', [
                5 => $plain,
                7 => PagesProbe::stream('/Type /XObject /Subtype /Form /BBox [0 0 600 800] /Resources << /XObject << /Im1 5 0 R >> >>', self::FULL_PAGE),
            ], ''],
            'gedrehte Seite' => [self::FULL_PAGE, [5 => $plain], '/Rotate 90'],
            // Beide Male reicht es über die Kante, einmal auch noch darunter
            'zweimal gezeichnet' => ['q 300 0 0 800 0 0 cm /Im1 Do Q q 280 0 0 800 310 0 cm /Im1 Do Q q 100 0 0 200 10 100 cm /Im1 Do Q', [5 => $plain], ''],
            'mehrere Bilder' => ['q 300 0 0 800 0 0 cm /Im1 Do Q q 200 0 0 300 320 450 cm /Im2 Do Q q 200 0 0 300 320 50 cm /Im1 Do Q', [
                5 => $plain,
                7 => PagesProbe::stream(self::GRAY . self::FLATE, (string) gzcompress(str_repeat(chr(90), self::WIDTH * self::HEIGHT))),
            ], ''],
            'Text auf der Kante' => [self::FULL_PAGE . ' BT 3 Tr /F1 30 Tf 100 390 Td (Unsichtbare Zeile) Tj ET', [5 => $plain], ''],
            'Füllmuster' => ['/Pattern cs /P1 scn 0 0 600 800 re f', [
                5 => $plain,
                7 => PagesProbe::stream('/Type /Pattern /PatternType 1 /PaintType 1 /TilingType 1 /BBox [0 0 600 800] /XStep 600 /YStep 800 /Resources << /XObject << /Im1 5 0 R >> >>', self::FULL_PAGE),
            ], ''],
            'Farbe als Maske' => ['0.8 1 0.8 rg 0 0 600 800 re f ' . self::FULL_PAGE, [5 => PagesProbe::stream(self::GRAY . ' /Mask [60 60]' . self::FLATE, (string) gzcompress($gray))], ''],
            'schräg' => ['q 598 20 -20 798 10 -10 cm /Im1 Do Q', [5 => $plain], ''],
            'zwei Seiten' => [self::FULL_PAGE, [
                5 => $plain,
                2 => '<< /Type /Pages /Kids [3 0 R 8 0 R] /Count 2 >>',
                8 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /Contents 4 0 R /Resources << /XObject << /Im1 5 0 R >> >> >>',
            ], ''],
            default => $this->fail("Unbekannte Probe: $kind"),
        };

        return PagesProbe::write($this->dir . '/quelle.pdf', $this->document($content, $objects, '/CropBox [0 400 600 800] ' . $page));
    }

    /**
     * @param array<int, string> $objects Objekt 5 = /Im1, Objekt 7 = /Im2, /Fm1 und /P1
     * @return array<int, string>
     */
    private function document(string $content, array $objects, string $page = '/CropBox [0 400 600 800]'): array {
        $used = isset($objects[7]) ? ' /Im2 7 0 R /Fm1 7 0 R' : '';
        $pattern = isset($objects[7]) ? ' /Pattern << /P1 7 0 R >>' : '';
        $images = isset($objects[5]) ? "/XObject << /Im1 5 0 R$used >>$pattern" : '';

        return $objects + [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] $page /Contents 4 0 R /Resources << /Font << /F1 6 0 R >> $images >> >>",
            4 => PagesProbe::stream('', $content),
            6 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
    }

    /** Graustufen: oben Kacheln in fünf Tönen, unten Streifen aus 60 und 180 */
    private function pixels(): string {
        $data = '';
        for ($y = 0; $y < self::HEIGHT; $y++) {
            for ($x = 0; $x < self::WIDTH; $x++) {
                $data .= chr($y < self::HEIGHT / 2 ? 100 + (intdiv($x, 24) + intdiv($y, 16)) % 5 * 15 : 60 + $x % 2 * 120);
            }
        }

        return $data;
    }

    /** Ein Bit je Punkt: oben Kacheln, unten Streifen */
    private function bits(): string {
        $data = '';
        for ($y = 0; $y < self::HEIGHT; $y++) {
            for ($x = 0; $x < self::WIDTH; $x += 8) {
                $data .= $y < self::HEIGHT / 2 ? ((intdiv($x, 24) + intdiv($y, 16)) % 2 === 1 ? "\xFF" : "\0") : "\xAA";
            }
        }

        return $data;
    }

    private function jpeg(): string {
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        $this->assertNotFalse($image);
        foreach (str_split($this->pixels()) as $index => $tone) {
            imagesetpixel($image, $index % self::WIDTH, intdiv($index, self::WIDTH), ord($tone) * 0x010101);
        }
        ob_start();
        imagejpeg($image, null, 95);

        return (string) ob_get_clean();
    }

    // ------------------------------------------------------------------ Messung

    /** Bildpixel löscht MuPDF erst ab 1.19 */
    private function erasesPixels(): bool {
        return version_compare((string) PDFRedactHelper::mutoolVersion(), '1.19', '>=');
    }

    /** Verfahren, mit dem das erste Bild gepackt ist (Spalte enc von pdfimages) */
    private function encoding(string $pdf): ?string {
        $list = (string) shell_exec('pdfimages -list ' . escapeshellarg($pdf) . ' 2>/dev/null');

        return preg_match('/^\s*1\s+0\s+\w+\s+\d+\s+\d+\s+\w+\s+\d\s+\d+\s+(\w+)/m', $list, $match) === 1 ? $match[1] : null;
    }

    /** Zeilen aller entpackten Bilder (auch der Masken), die das Streifenmuster tragen */
    private function secretRows(string $pdf, ?int $page = null): int {
        $prefix = $this->dir . '/bild-' . bin2hex(random_bytes(3));
        $range = $page === null ? '' : "-f $page -l $page";
        shell_exec(sprintf('pdfimages -png %s %s %s 2>&1', $range, escapeshellarg($pdf), escapeshellarg($prefix)));
        $rows = 0;
        foreach (glob($prefix . '*.png') ?: [] as $file) {
            $image = imagecreatefrompng($file);
            $this->assertNotFalse($image);
            for ($y = 0; $y < imagesy($image); $y++) {
                $steps = 0;
                for ($x = 1; $x < imagesx($image); $x++) {
                    $steps += abs($this->tone($image, $x, $y) - $this->tone($image, $x - 1, $y)) > 50 ? 1 : 0;
                }
                $rows += $steps > imagesx($image) / 2 ? 1 : 0;
            }
        }

        return $rows;
    }

    /**
     * Die sichtbare Seite ist Punkt für Punkt dieselbe.
     *
     * @param array{int, int, int, int}|null $area nur dieser Ausschnitt: links, oben, Breite, Höhe
     */
    private function assertLooksSame(string $before, string $after, int $page = 1, ?array $area = null): void {
        $images = [];
        foreach ([$before, $after] as $index => $pdf) {
            $prefix = $this->dir . "/ansicht-$index";
            shell_exec(sprintf('pdftoppm -r 72 -cropbox -png -singlefile -f %d -l %d %s %s 2>&1', $page, $page, escapeshellarg($pdf), escapeshellarg($prefix)));
            $image = imagecreatefrompng($prefix . '.png');
            $this->assertNotFalse($image);
            $images[] = $image;
        }
        $this->assertSame([imagesx($images[0]), imagesy($images[0])], [imagesx($images[1]), imagesy($images[1])]);
        [$left, $top, $width, $height] = $area ?? [0, 0, imagesx($images[0]), imagesy($images[0])];
        $different = 0;
        for ($y = $top; $y < $top + $height; $y++) {
            for ($x = $left; $x < $left + $width; $x++) {
                $different += abs($this->tone($images[0], $x, $y) - $this->tone($images[1], $x, $y)) > 8 ? 1 : 0;
            }
        }
        $this->assertSame(0, $different, 'Sichtbares hat sich geändert');
    }

    private function tone(\GdImage $image, int $x, int $y): int {
        $color = imagecolorsforindex($image, (int) imagecolorat($image, $x, $y));

        return intdiv($color['red'] + $color['green'] + $color['blue'], 3);
    }
}
