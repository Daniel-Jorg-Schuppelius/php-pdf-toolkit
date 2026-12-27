<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFCropBoxTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Helper\{PDFCropHelper, PDFPageHelper};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Zuschnitt, Seitengröße und Schwarz-Weiß rechnen in der sichtbaren Seite
 * (Nachscan 25.12.2026 N6-07). Maßstab ist dieselbe Seite, deren MediaBox
 * schon so klein ist wie die CropBox: Beide müssen dasselbe Ergebnis geben.
 */
final class PDFCropBoxTest extends BaseTestCase {
    private const VISIBLE = '100 150 495 742';

    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        if (!PDFCropHelper::isAvailable() || !PdfProbe::toolsAvailable() || !function_exists('imagecreatefrompng')) {
            $this->markTestSkipped('Ghostscript, poppler oder GD nicht verfügbar');
        }
        $this->dir = sys_get_temp_dir() . '/pdf-cropbox-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->dir) && is_dir($this->dir)) {
            PdfProbe::removeDir($this->dir);
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function tools(): iterable {
        foreach (['oben', 'unten', 'inhalt', 'bereich', 'etikett', 'schwarzweiss'] as $tool) {
            foreach ([0, 90, 180, 270] as $rotation) {
                yield "$tool, $rotation Grad" => [$tool, $rotation];
            }
        }
    }

    #[DataProvider('tools')]
    public function test_a_cropped_page_is_measured_as_it_is_shown(string $tool, int $rotation): void {
        $cropped = $this->runTool($tool, $this->page("/MediaBox [0 0 595 842] /CropBox [" . self::VISIBLE . "] /Rotate $rotation", 'mit-cropbox'));
        $plain = $this->runTool($tool, $this->page('/MediaBox [' . self::VISIBLE . "] /Rotate $rotation", 'ohne-cropbox'));

        $expected = PdfProbe::pageSize($plain, 1);
        $actual = PdfProbe::pageSize($cropped, 1);
        $this->assertEqualsWithDelta($expected[0], $actual[0], 1.0, 'Breite');
        $this->assertEqualsWithDelta($expected[1], $actual[1], 1.0, 'Höhe');
        $this->assertGreaterThan(20.0, max($this->marks($plain)), 'Der Maßstab ist leer');
        $this->assertEqualsWithDelta($this->marks($plain), $this->marks($cropped), 8.0);
    }

    /** Maße und Zuschnitt gelten der gewählten Seite, nicht der ersten */
    public function test_a_later_page_is_measured_by_its_own_size(): void {
        $source = PdfProbe::boxed($this->dir . '/zwei.pdf', [['media' => '0 0 595 842'], ['media' => '0 0 300 800', 'rotate' => 90]]);
        $this->assertEquals(['width' => 595.0, 'height' => 842.0], PDFCropHelper::getPageDimensions($source));
        $this->assertEquals(['width' => 800.0, 'height' => 300.0], PDFCropHelper::getPageDimensions($source, 2));
        $this->assertNull(PDFCropHelper::getPageDimensions($source, 3));

        $output = $this->dir . '/oben.pdf';
        $this->assertTrue(PDFCropHelper::cropUpperHalf($source, $output, 2));
        $this->assertEqualsWithDelta([800.0, 150.0], PdfProbe::pageSize($output, 1), 1.0);
    }

    private function runTool(string $tool, string $source): string {
        $output = $source . ".$tool.pdf";
        $done = match ($tool) {
            'oben' => PDFCropHelper::cropUpperHalf($source, $output),
            'unten' => PDFCropHelper::cropLowerHalf($source, $output),
            'inhalt' => PDFCropHelper::cropToContent($source, $output, 5.0),
            'bereich' => PDFCropHelper::cropToBox($source, $output, 20.0, 30.0, 250.0, 260.0),
            'etikett' => PDFCropHelper::resizeToFitCentered($source, $output, 283.0, 425.0),
            'schwarzweiss' => PDFPageHelper::toBlackAndWhite($source, $output, 100) === 1,
            default => false,
        };
        $this->assertTrue($done, $tool);

        return $output;
    }

    /** Vier verschieden große Flächen in den Ecken der sichtbaren Seite, eine außerhalb */
    private function page(string $boxes, string $name): string {
        return PagesProbe::write($this->dir . "/$name.pdf", [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => "<< /Type /Page /Parent 2 0 R $boxes /Contents 4 0 R /Resources << >> >>",
            4 => PagesProbe::stream('', '0 g 120 170 30 30 re f 430 170 45 20 re f 120 690 20 40 re f 420 680 50 50 re f 10 10 60 60 re f'),
        ]);
    }

    /**
     * Schwärzung (0-255) je Feld eines groben Rasters
     *
     * @return non-empty-list<float>
     */
    private function marks(string $pdf): array {
        $image = $this->render($pdf);
        $marks = [];
        for ($row = 0; $row < 6; $row++) {
            for ($column = 0; $column < 6; $column++) {
                $x = intdiv($column * imagesx($image), 6);
                $y = intdiv($row * imagesy($image), 6);
                $brightness = PdfProbe::meanBrightness($image, $x, $y, $x + intdiv(imagesx($image), 6) - 1, $y + intdiv(imagesy($image), 6) - 1);
                $marks[] = 255 - $brightness;
            }
        }

        return $marks;
    }

    private function render(string $pdf): \GdImage {
        $prefix = $pdf . '-bild';
        shell_exec(sprintf('pdftoppm -r 72 -png -singlefile -cropbox %s %s 2>&1', escapeshellarg($pdf), escapeshellarg($prefix)));
        $image = imagecreatefrompng($prefix . '.png');
        $this->assertNotFalse($image);

        return $image;
    }
}
