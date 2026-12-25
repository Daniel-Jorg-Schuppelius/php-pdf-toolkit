<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ImagePagesTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Helper\PDFPageHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Bilder auf PDF-Seiten: jede Seite eines TIFF (Nachscan 25.12.2026 N6-03) und
 * aufrecht nach der Aufnahmerichtung (N6-04). Die Bilder entstehen hier.
 */
final class ImagePagesTest extends BaseTestCase {
    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        if (!PDFPageHelper::isAvailable() || !PdfProbe::toolsAvailable() || !function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('mutool, poppler oder GD nicht verfügbar');
        }
        $this->dir = sys_get_temp_dir() . '/image-pages-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->dir) && is_dir($this->dir)) {
            PdfProbe::removeDir($this->dir);
        }
    }

    public function test_every_page_of_a_tiff_gets_its_sheet(): void {
        // Grautöne 60, 120, 180 statt Text; dazwischen ein Vorschaubild, das keine Seite ist
        $tiff = $this->tiff('fax.tiff', [['tone' => 60], ['tone' => 120], ['tone' => 5, 'reduced' => true], ['tone' => 180]]);
        $output = $this->dir . '/fax.pdf';

        $this->assertSame(3, PDFPageHelper::imagesToPdf([$tiff], $output, 'a4', 10.0));

        $this->assertSame(3, PdfProbe::pageCount($output));
        $this->assertSame([60, 120, 180], array_map(fn (int $page): int => $this->tone($output, $page), [1, 2, 3]));
    }

    public function test_a_sheet_without_margin_is_not_blank(): void {
        // Bei dieser Größe bleibt senkrecht ein Rundungsrest von 5.7e-14: So geschrieben verwirft
        // der Betrachter die Lage, und das Blatt ist leer
        $tiff = $this->tiff('lang.tiff', [['tone' => 60, 'width' => 100, 'height' => 2091]]);
        $output = $this->dir . '/lang.pdf';

        $this->assertSame(1, PDFPageHelper::imagesToPdf([$tiff], $output, 'a4', 0.0));

        $this->assertSame(60, $this->tone($output, 1));
    }

    public function test_tiff_pages_keep_their_place_between_other_images(): void {
        $photo = $this->dir . '/foto.png';
        $image = imagecreatetruecolor(200, 100);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 220, 220, 220));
        imagepng($image, $photo);
        // Ohne Endung, wie sie aus einem Upload kommt: MuPDF vor 1.24 kennt das Format nur daran
        $tiff = $this->tiff('upload', [['tone' => 60], ['tone' => 120]]);
        $output = $this->dir . '/gemischt.pdf';

        $this->assertSame(4, PDFPageHelper::imagesToPdf([$photo, $tiff, $photo], $output, 'a4', 10.0));
        $this->assertSame([220, 60, 120, 220], array_map(fn (int $page): int => $this->tone($output, $page), [1, 2, 3, 4]));
    }

    /** Ein Fax in Standardauflösung hat senkrecht halb so viele Zeilen je Zoll: Das Bild ist trotzdem ein A4-Blatt */
    public function test_a_fax_with_unequal_resolution_is_not_squashed(): void {
        $tiff = $this->tiff('standard.tiff', [['tone' => 60, 'width' => 170, 'height' => 115, 'dpi' => [20, 10]]]);
        $output = $this->dir . '/standard.pdf';
        $this->assertSame(1, PDFPageHelper::imagesToPdf([$tiff], $output));

        [$width, $height] = PdfProbe::pageSize($output, 1);
        $this->assertGreaterThan($width, $height, 'Hochformat erwartet');
        $box = $this->inkBox($output, 60);
        $this->assertEqualsWithDelta(230 / 170, $box[3] / $box[2], 0.05);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function orientations(): iterable {
        foreach (range(1, 8) as $orientation) {
            yield "Ausrichtung $orientation" => [$orientation];
        }
    }

    #[DataProvider('orientations')]
    public function test_the_recorded_direction_puts_the_image_upright(int $orientation): void {
        $output = $this->dir . '/aufrecht.pdf';
        $this->assertSame(1, PDFPageHelper::imagesToPdf([$this->photo($orientation)], $output, 'a4', 10.0));

        [$width, $height] = PdfProbe::pageSize($output, 1);
        $this->assertGreaterThan($width, $height, 'Ein Hochbild gehört auf ein Hochblatt');
        // Dunkles Feld oben links im aufrechten Bild von 160 x 240
        [$x, $y, $w, $h] = $this->inkBox($output, 200);
        $image = $this->render($output, 1);
        $dark = fn (float $fx, float $fy): bool => $this->gray($image, (int) ($x + $fx * $w), (int) ($y + $fy * $h)) < 90;
        $this->assertSame([true, false, false, false], [$dark(0.2, 0.15), $dark(0.8, 0.15), $dark(0.2, 0.85), $dark(0.8, 0.85)]);
        $this->assertEqualsWithDelta(1.5, $h / $w, 0.05);
    }

    /** JPEG, dessen gespeicherte Pixel erst nach der Drehung laut EXIF aufrecht stehen */
    private function photo(int $orientation): string {
        $upright = imagecreatetruecolor(160, 240);
        imagefill($upright, 0, 0, (int) imagecolorallocate($upright, 170, 170, 170));
        imagefilledrectangle($upright, 0, 0, 79, 79, (int) imagecolorallocate($upright, 20, 20, 20));
        $swap = $orientation >= 5;
        $stored = imagecreatetruecolor($swap ? 240 : 160, $swap ? 160 : 240);
        for ($x = 0; $x < 160; $x++) {
            for ($y = 0; $y < 240; $y++) {
                [$column, $row] = match ($orientation) {
                    2 => [159 - $x, $y],
                    3 => [159 - $x, 239 - $y],
                    4 => [$x, 239 - $y],
                    5 => [$y, $x],
                    6 => [$y, 159 - $x],
                    7 => [239 - $y, 159 - $x],
                    8 => [239 - $y, $x],
                    default => [$x, $y],
                };
                imagesetpixel($stored, $column, $row, (int) imagecolorat($upright, $x, $y));
            }
        }
        $path = $this->dir . "/foto-$orientation.jpg";
        imagejpeg($stored, $path, 95);
        $exif = "Exif\0\0MM\0*" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, $orientation, 0) . pack('N', 0);
        $jpeg = (string) file_get_contents($path);
        file_put_contents($path, substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));

        return $path;
    }

    /**
     * Schreibt ein unkomprimiertes Graustufen-TIFF, je Eintrag ein Bild.
     *
     * @param list<array{tone: int, reduced?: bool, width?: int, height?: int, dpi?: array{int, int}}> $images
     */
    private function tiff(string $name, array $images): string {
        $data = "II*\0" . pack('V', 8);
        foreach ($images as $index => $image) {
            $width = $image['width'] ?? 100;
            $height = $image['height'] ?? 140;
            [$across, $down] = $image['dpi'] ?? [72, 72];
            $entries = [
                [254, 4, ($image['reduced'] ?? false) ? 1 : 0], [256, 4, $width], [257, 4, $height], [258, 3, 8],
                [259, 3, 1], [262, 3, 1], [273, 4, 0], [277, 3, 1], [278, 4, $height], [279, 4, $width * $height],
                [282, 5, 0], [283, 5, 1], [296, 3, 2],
            ];
            $rationals = strlen($data) + 2 + count($entries) * 12 + 4;
            $pixels = $rationals + 16;
            $data .= pack('v', count($entries));
            foreach ($entries as [$tag, $type, $value]) {
                $value = match (true) {
                    $tag === 273 => $pixels,
                    $type === 5 => $rationals + 8 * $value,
                    default => $value,
                };
                $data .= pack('vvV', $tag, $type, 1) . ($type === 3 ? pack('vv', $value, 0) : pack('V', $value));
            }
            $end = $pixels + $width * $height;
            $data .= pack('V', $index < count($images) - 1 ? $end + $end % 2 : 0)
                . pack('VVVV', $across, 1, $down, 1) . str_repeat(chr($image['tone']), $width * $height) . str_repeat("\0", $end % 2);
        }
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $data);

        return $path;
    }

    private function render(string $pdf, int $page): \GdImage {
        $prefix = $this->dir . '/seite-' . bin2hex(random_bytes(4));
        shell_exec(sprintf('pdftoppm -r 72 -png -singlefile -f %d -l %d %s %s 2>&1', $page, $page, escapeshellarg($pdf), escapeshellarg($prefix)));
        $image = imagecreatefrompng($prefix . '.png');
        $this->assertNotFalse($image);

        return $image;
    }

    private function gray(\GdImage $image, int $x, int $y): int {
        return imagecolorsforindex($image, (int) imagecolorat($image, $x, $y))['red'];
    }

    /** Grauwert in der Mitte der Seite */
    private function tone(string $pdf, int $page): int {
        $image = $this->render($pdf, $page);

        return $this->gray($image, intdiv(imagesx($image), 2), intdiv(imagesy($image), 2));
    }

    /**
     * Rahmen aller Punkte, die höchstens so hell sind: x, y, Breite, Höhe
     *
     * @return array{int, int, int, int}
     */
    private function inkBox(string $pdf, int $limit): array {
        $image = $this->render($pdf, 1);
        [$left, $top, $right, $bottom] = [PHP_INT_MAX, PHP_INT_MAX, -1, -1];
        for ($y = 0; $y < imagesy($image); $y++) {
            for ($x = 0; $x < imagesx($image); $x++) {
                if ($this->gray($image, $x, $y) <= $limit + 5) {
                    [$left, $top, $right, $bottom] = [min($left, $x), min($top, $y), max($right, $x), max($bottom, $y)];
                }
            }
        }

        return [$left, $top, $right - $left + 1, $bottom - $top + 1];
    }
}
