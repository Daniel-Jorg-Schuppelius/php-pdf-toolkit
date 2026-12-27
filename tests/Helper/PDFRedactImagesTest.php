<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFRedactImagesTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Helper\PDFRedactHelper;
use PHPUnit\Framework\Attributes\{DataProvider, TestWith};
use Tests\Contracts\BaseTestCase;

/** Bilder unter einer Schwärzung: Was die Fläche verdeckt, steht danach nicht mehr in der Datei. */
final class PDFRedactImagesTest extends BaseTestCase {
    use StripedImages;

    /** Das Muster liegt auf der Seite bei x 100-160, y 620-700 der Anzeige */
    private const PATTERN = '/Type /Pattern /PatternType 1 /PaintType 1 /TilingType 1 /BBox [0 0 60 80] /XStep 60 /YStep 80 /Matrix [1 0 0 1 100 100]';
    private const WITH_IMAGE = ' /Resources << /XObject << /Im1 5 0 R >> >>';
    private const SHOW_IMAGE = 'q 60 0 0 80 0 0 cm /Im1 Do Q';
    private const FILL = '/Pattern cs /P1 scn 100 100 60 80 re f';

    /** Die Maske zeigt ihr Bild an derselben Stelle; gefüllt wird mehr */
    private const MASK = '/Type /XObject /Subtype /Form /BBox [0 0 600 800] /Group << /S /Transparency /CS /DeviceGray >>';
    private const MASK_IMAGE = 'q 60 0 0 80 100 100 cm /Im1 Do Q';
    private const MASKED_FILL = '/GS1 gs 0 0 0.6 rg 50 50 400 400 re f';

    protected function setUp(): void {
        parent::setUp();
        if (!PDFRedactHelper::isAvailable() || !PdfProbe::toolsAvailable()) {
            $this->markTestSkipped('mutool (mutool-pdf-redact) oder poppler nicht verfügbar');
        }
        $this->dir = sys_get_temp_dir() . '/pdf-redact-images-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->dir) && is_dir($this->dir)) {
            PdfProbe::removeDir($this->dir);
        }
    }

    /** @return iterable<string, array{string, array{float, float}, array{float, float}}> Bauart, ein Punkt im Bild, ein Punkt daneben */
    public static function patterns(): iterable {
        yield 'Fläche' => ['Fläche', [110.0, 640.0], [180.0, 640.0]];
        yield 'gekachelt' => ['gekachelt', [300.0, 400.0], [40.0, 400.0]];
        yield 'nur ein Teil der Kachel' => ['Teil', [105.0, 690.0], [140.0, 640.0]];
        yield 'als Schriftfarbe' => ['Schrift', [115.0, 670.0], [400.0, 670.0]];
        yield 'als Umriss' => ['Umriss', [200.0, 500.0], [200.0, 650.0]];
        yield 'im Inhaltsstrom des Musters' => ['inline', [110.0, 640.0], [180.0, 640.0]];
        yield 'in einer Form im Muster' => ['Form im Muster', [110.0, 640.0], [180.0, 640.0]];
        yield 'in einem Muster im Muster' => ['Muster im Muster', [110.0, 640.0], [180.0, 640.0]];
        yield 'in einer verkleinerten Form' => ['Muster in einer Form', [60.0, 710.0], [110.0, 640.0]];
        yield 'gedrehte Seite' => ['gedreht', [130.0, 130.0], [200.0, 130.0]];
        yield 'CropBox und UserUnit' => ['CropBox', [60.0, 440.0], [130.0, 440.0]];
    }

    /**
     * MuPDF schwärzt Muster nicht: Die Fläche läge nur darüber.
     *
     * @param array{float, float} $inside
     * @param array{float, float} $beside
     */
    #[DataProvider('patterns')]
    public function test_an_image_in_a_pattern_is_refused_only_under_the_box(string $kind, array $inside, array $beside): void {
        $source = $this->patternPage($kind);
        $output = $this->dir . '/schwarz.pdf';

        $this->assertNull(PDFRedactHelper::redact($source, $output, $this->box($inside), [], null, $report));
        $this->assertStringEndsWith(': pattern-image@page:1', $report['rejected']);
        $this->assertFileDoesNotExist($output);

        $this->assertSame(1, PDFRedactHelper::redact($source, $output, $this->box($beside), [], null, $report), 'Abgelehnt: ' . $report['rejected']);
        $this->assertLooksSame($source, $output, 1, null, $this->box($beside)[1]);
    }

    /** Die Ablehnung nennt jede betroffene Seite, auch wenn sie sich das Muster teilen */
    public function test_every_page_with_a_covered_pattern_is_named(): void {
        $page = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /Contents 4 0 R /Resources << /Pattern << /P1 7 0 R >> >> >>';
        $source = PagesProbe::write($this->dir . '/seiten.pdf', $this->patternObjects() + [
            2 => '<< /Type /Pages /Kids [3 0 R 8 0 R 9 0 R] /Count 3 >>',
            3 => $page,
            8 => $page,
            9 => $page,
        ] + $this->document(self::FILL, []));
        $under = $this->box([110.0, 640.0])[1];

        $this->assertNull(PDFRedactHelper::redact($source, $this->dir . '/x.pdf', [1 => $under, 2 => $this->box([300.0, 300.0])[1], 3 => $under], [], null, $report));
        $this->assertStringEndsWith(': pattern-image@page:1, pattern-image@page:3', $report['rejected']);
    }

    /** Schattierte Zellen aus dem Windows-Drucker: ein winziges Bild, vielfach wiederholt */
    public function test_a_hatch_does_not_stop_the_redaction(): void {
        $source = PagesProbe::write($this->dir . '/schraffur.pdf', $this->document('BT /F1 12 Tf 110 130 Td (Geheimwort) Tj ET /Pattern cs /P1 scn 100 100 300 80 re f', [
            5 => PagesProbe::stream('/Type /XObject /Subtype /Image /Width 32 /Height 8 /ImageMask true /BitsPerComponent 1', str_repeat("\xAA\xAA\xAA\xAA\x55\x55\x55\x55", 4)),
            7 => PagesProbe::stream('/Type /Pattern /PatternType 1 /PaintType 1 /TilingType 1 /BBox [0 0 10 2] /XStep 10 /YStep 2' . self::WITH_IMAGE, 'q 10 0 0 2 0 0 cm /Im1 Do Q'),
        ], ''));
        $output = $this->dir . '/schwarz.pdf';

        $this->assertSame(1, PDFRedactHelper::redact($source, $output, PDFRedactHelper::findText($source, ['Geheimwort']), ['Geheimwort']));
        $this->assertSame('', trim(PdfProbe::pageText($output, 1)));
    }

    /** @return iterable<string, array{string, array{float, float}, array{float, float}}> Bauart, ein Punkt im Bild, ein Punkt daneben */
    public static function masks(): iterable {
        yield 'Helligkeit' => ['Helligkeit', [110.0, 640.0], [180.0, 640.0]];
        yield 'Deckkraft' => ['Deckkraft', [110.0, 640.0], [180.0, 640.0]];
        yield 'Strichbild' => ['Strichbild', [110.0, 640.0], [180.0, 640.0]];
        yield 'im Inhaltsstrom der Maske' => ['inline', [110.0, 640.0], [180.0, 640.0]];
        yield 'in einer Form in der Maske' => ['Form in der Maske', [110.0, 640.0], [180.0, 640.0]];
        yield 'in einer Maske in der Maske' => ['Maske in der Maske', [110.0, 640.0], [180.0, 640.0]];
        yield 'in einer verkleinerten Form' => ['Maske in einer Form', [60.0, 730.0], [110.0, 640.0]];
        yield 'verschoben gesetzt' => ['verschoben', [310.0, 640.0], [110.0, 640.0]];
        yield 'über einem Bild' => ['über einem Bild', [110.0, 640.0], [180.0, 640.0]];
        yield 'gedrehte Seite' => ['gedreht', [130.0, 130.0], [200.0, 130.0]];
        yield 'CropBox und UserUnit' => ['CropBox', [60.0, 440.0], [130.0, 440.0]];
    }

    /**
     * Auch die Maske eines Grafikzustands nimmt MuPDF unverändert mit.
     *
     * @param array{float, float} $inside
     * @param array{float, float} $beside
     */
    #[DataProvider('masks')]
    public function test_an_image_in_a_soft_mask_is_refused_only_under_the_box(string $kind, array $inside, array $beside): void {
        if (!PDFRedactHelper::supportsImages()) {
            $this->markTestSkipped('MuPDF vor 1.19 lehnt Seiten mit Bildern ganz ab');
        }
        $source = $this->maskPage($kind);
        $output = $this->dir . '/schwarz.pdf';

        $this->assertNull(PDFRedactHelper::redact($source, $output, $this->box($inside), [], null, $report));
        $this->assertStringEndsWith(': mask-image@page:1', $report['rejected']);
        $this->assertFileDoesNotExist($output);

        $this->assertSame(1, PDFRedactHelper::redact($source, $output, $this->box($beside), [], null, $report), 'Abgelehnt: ' . $report['rejected']);
        $this->assertLooksSame($source, $output, 1, null, $this->box($beside)[1]);
    }

    /** Muster und Maske ineinander: Es zählt, was die Seite zeichnet */
    #[TestWith(['Muster in der Maske'])]
    #[TestWith(['Maske im Muster'])]
    public function test_patterns_and_soft_masks_may_be_nested(string $kind): void {
        $source = $this->maskPage($kind);

        $this->assertNull(PDFRedactHelper::redact($source, $this->dir . '/x.pdf', $this->box([110.0, 640.0]), [], null, $report));
        $this->assertStringEndsWith(': pattern-image@page:1', $report['rejected']);
        $this->assertSame(1, PDFRedactHelper::redact($source, $this->dir . '/schwarz.pdf', $this->box([180.0, 640.0]), [], null, $report), 'Abgelehnt: ' . $report['rejected']);
    }

    /** Eine Maske ohne Bild (weicher Rand, Schatten) stört nicht */
    public function test_a_soft_mask_without_an_image_does_not_stop_the_redaction(): void {
        $source = $this->maskPage('Verlauf');
        $output = $this->dir . '/schwarz.pdf';

        $this->assertSame(1, PDFRedactHelper::redact($source, $output, $this->box([110.0, 640.0]), [], null, $report), 'Abgelehnt: ' . $report['rejected']);
        $this->assertLooksSame($source, $output, 1, null, $this->box([110.0, 640.0])[1]);
    }

    /**
     * Text in einer Maske bleibt beim Schwärzen ebenso stehen, mit und ohne Begriff.
     * Fällt unter der Fläche alles weg, was die Seite durch die Maske malt, zeichnet
     * MuPDF die Maske danach nicht mehr - in der Datei steht sie weiter.
     *
     * @param list<string> $terms
     */
    #[TestWith(['Text', []])]
    #[TestWith(['Text', ['Geheimwort']])]
    #[TestWith(['Text unter Text', []])]
    #[TestWith(['Text unter Text', ['Geheimwort']])]
    public function test_text_in_a_soft_mask_is_refused(string $kind, array $terms): void {
        $source = $this->maskPage($kind);

        $this->assertNull(PDFRedactHelper::redact($source, $this->dir . '/x.pdf', [1 => [['x0' => 95.0, 'y0' => 655.0, 'x1' => 260.0, 'y1' => 700.0]]], $terms, null, $report));
        $this->assertStringContainsString('content@page:1', $report['rejected']);
    }

    /** @return iterable<string, array{string}> */
    public static function images(): iterable {
        foreach (['Graustufen', 'Strichbild', 'weiche Maske', 'Maske', 'weiche Maske, gedrehte Seite', 'weiche Maske, zweimal gezeichnet', 'weiche Maske, in einer Form', 'weiche Maske neben anderen'] as $kind) {
            yield $kind => [$kind];
        }
    }

    /**
     * MuPDF 1.19 verlor die Maske: Das Bild deckte seine ganze Fläche schwarz zu.
     * Die Streifen in der unteren Hälfte müssen aus Bild und Maske verschwinden.
     */
    #[DataProvider('images')]
    public function test_only_the_covered_part_of_an_image_goes(string $kind): void {
        if (!PDFRedactHelper::supportsImages()) {
            $this->markTestSkipped('MuPDF vor 1.19 löscht keine Bildpixel');
        }
        $source = $this->page($kind, '');
        $this->assertGreaterThan(0, $this->secretRows($source));
        $output = $this->dir . '/schwarz.pdf';
        // Die gedrehte Seite zeigt die untere Hälfte des Bildes links
        $turned = str_contains($kind, 'gedreht');
        $strip = static fn (float $from, float $to): array => $turned ? ['x0' => 800 - $to, 'y0' => 0.0, 'x1' => 800 - $from, 'y1' => 600.0] : ['x0' => 0.0, 'y0' => $from, 'x1' => 600.0, 'y1' => $to];

        $this->assertSame(1, PDFRedactHelper::redact($source, $output, [1 => [$strip(400.0, 800.0)]]));
        $this->assertSame(0, $this->secretRows($output), 'Der verdeckte Teil steht noch in einem Bild');
        $this->assertSame($this->drawnImages($output), $this->storedImages($output), 'Das Bild von vorher liegt noch in der Datei');
        $this->assertLooksSame($source, $output, 1, null, [$strip(400.0, 800.0)]);

        // Zwei Flächen: Dazwischen und daneben bleibt alles, wie es war
        $areas = [['x0' => 100.0, 'y0' => 300.0, 'x1' => 200.0, 'y1' => 350.0], $strip(500.0, 600.0)];
        $this->assertSame(2, PDFRedactHelper::redact($source, $output, [1 => $areas]));
        $this->assertLooksSame($source, $output, 1, null, $areas);
        $this->assertLessThanOrEqual($this->secretRows($source) * 3 / 4, $this->secretRows($output));
    }

    /** Lässt sich ein Bild nicht einzeln schneiden, geht es vor, dass nichts stehen bleibt */
    #[TestWith(['weiche Maske neben Farbe als Maske'])]
    #[TestWith(['weiche Maske, eine Zahl zu viel'])]
    public function test_nothing_stays_when_an_image_cannot_be_cut_alone(string $kind): void {
        if (!PDFRedactHelper::supportsImages()) {
            $this->markTestSkipped('MuPDF vor 1.19 löscht keine Bildpixel');
        }
        $source = $this->page($kind, '');
        $output = $this->dir . '/schwarz.pdf';

        $this->assertSame(1, PDFRedactHelper::redact($source, $output, [1 => [['x0' => 0.0, 'y0' => 400.0, 'x1' => 600.0, 'y1' => 800.0]]]));
        $this->assertSame(0, $this->secretRows($output));
    }

    /** Bilder und Masken, die der Inhalt zeigt */
    private function drawnImages(string $pdf): int {
        $count = preg_match_all('/^\s*\d+\s+\d+\s+\w+\s/m', (string) shell_exec('pdfimages -list ' . escapeshellarg($pdf)));
        $this->assertNotFalse($count);

        return $count;
    }

    /** Bildobjekte, die in der Datei stehen, gleich ob etwas auf sie zeigt */
    private function storedImages(string $pdf): int {
        $count = preg_match_all('~/Subtype\s*/Image\b~', (string) shell_exec('mutool show ' . escapeshellarg($pdf) . ' grep'));
        $this->assertNotFalse($count);

        return $count;
    }

    /**
     * Fläche von 8 x 8 Punkten um einen Punkt der Anzeige.
     *
     * @param array{float, float} $at
     * @return array<int, list<array{x0: float, y0: float, x1: float, y1: float}>>
     */
    private function box(array $at): array {
        return [1 => [['x0' => $at[0] - 4, 'y0' => $at[1] - 4, 'x1' => $at[0] + 4, 'y1' => $at[1] + 4]]];
    }

    /** @return array<int, string> */
    private function patternObjects(): array {
        return [
            5 => PagesProbe::stream(self::GRAY . self::FLATE, (string) gzcompress($this->pixels())),
            7 => PagesProbe::stream(self::PATTERN . self::WITH_IMAGE, self::SHOW_IMAGE),
        ];
    }

    private function patternPage(string $kind): string {
        $page = '';
        $content = self::FILL;
        $objects = $this->patternObjects();
        $unmoved = str_replace(' /Matrix [1 0 0 1 100 100]', '', self::PATTERN);
        switch ($kind) {
            case 'Fläche':
                break;
            case 'gekachelt':
                $content = '/Pattern cs /P1 scn 100 100 400 600 re f';
                break;
            case 'Teil':
                $objects[7] = PagesProbe::stream(self::PATTERN . self::WITH_IMAGE, 'q 20 0 0 20 0 0 cm /Im1 Do Q');
                break;
            case 'Schrift':
                $content = 'BT /Pattern cs /P1 scn /F1 60 Tf 100 110 Td (HHH) Tj ET';
                break;
            case 'Umriss':
                $content = '/Pattern CS /P1 SCN 20 w 100 300 m 400 300 l S';
                break;
            case 'inline':
                $objects[7] = PagesProbe::stream(self::PATTERN, 'q 60 0 0 80 0 0 cm BI /W 4 /H 4 /CS /G /BPC 8 /F /AHx ID 00112233445566778899AABBCCDDEEFF> EI Q');
                break;
            case 'Form im Muster':
                $objects[7] = PagesProbe::stream(self::PATTERN . ' /Resources << /XObject << /Fm2 8 0 R >> >>', '/Fm2 Do');
                $objects[8] = PagesProbe::stream('/Type /XObject /Subtype /Form /BBox [0 0 60 80]' . self::WITH_IMAGE, self::SHOW_IMAGE);
                break;
            case 'Muster im Muster':
                $objects[7] = PagesProbe::stream(self::PATTERN . ' /Resources << /Pattern << /P2 8 0 R >> >>', '/Pattern cs /P2 scn 0 0 60 80 re f');
                $objects[8] = PagesProbe::stream($unmoved . self::WITH_IMAGE, self::SHOW_IMAGE);
                break;
            case 'Muster in einer Form':
                $content = 'q 0.5 0 0 0.5 0 0 cm /Fm1 Do Q';
                $objects[8] = $objects[7];
                $objects[7] = PagesProbe::stream('/Type /XObject /Subtype /Form /BBox [0 0 600 800] /Resources << /Pattern << /P1 8 0 R >> >>', self::FILL);
                break;
            case 'gedreht':
                $page = '/Rotate 90';
                break;
            case 'CropBox':
                $page = '/CropBox [50 50 500 600] /UserUnit 2';
                break;
            default:
                $this->fail("Unbekannte Probe: $kind");
        }

        return PagesProbe::write($this->dir . '/muster.pdf', $this->document($content, $objects, $page));
    }

    private function maskPage(string $kind): string {
        $page = '';
        $content = self::MASKED_FILL;
        $states = ' /ExtGState << /GS1 << /Type /ExtGState /SMask << /Type /Mask /S /Luminosity /G 7 0 R >> >> >>';
        $objects = [
            5 => PagesProbe::stream(self::GRAY . self::FLATE, (string) gzcompress($this->pixels())),
            7 => PagesProbe::stream(self::MASK . self::WITH_IMAGE, self::MASK_IMAGE),
        ];
        switch ($kind) {
            case 'Helligkeit':
                break;
            case 'Deckkraft':
                $states = str_replace('Luminosity', 'Alpha', $states);
                break;
            case 'Strichbild':
                $objects[5] = PagesProbe::stream('/Type /XObject /Subtype /Image /Width 120 /Height 160 /BitsPerComponent 1 /ImageMask true' . self::FLATE, (string) gzcompress($this->bits()));
                $objects[7] = PagesProbe::stream(self::MASK . self::WITH_IMAGE, '1 g ' . self::MASK_IMAGE);
                break;
            case 'inline':
                $objects[7] = PagesProbe::stream(self::MASK, 'q 60 0 0 80 100 100 cm BI /W 4 /H 4 /CS /G /BPC 8 /F /AHx ID 00112233445566778899AABBCCDDEEFF> EI Q');
                break;
            case 'Form in der Maske':
                $objects[7] = PagesProbe::stream(self::MASK . ' /Resources << /XObject << /Fm2 8 0 R >> >>', 'q 1 0 0 1 100 100 cm /Fm2 Do Q');
                $objects[8] = PagesProbe::stream('/Type /XObject /Subtype /Form /BBox [0 0 60 80]' . self::WITH_IMAGE, self::SHOW_IMAGE);
                break;
            case 'Maske in der Maske':
                $objects[8] = $objects[7];
                $objects[7] = PagesProbe::stream(self::MASK . ' /Resources <<' . str_replace('7 0 R', '8 0 R', $states) . ' >>', '/GS1 gs 1 g 0 0 600 800 re f');
                break;
            case 'Maske in einer Form':
                $content = 'q 0.5 0 0 0.5 0 0 cm /Fm1 Do Q';
                $objects[8] = $objects[7];
                $objects[7] = PagesProbe::stream('/Type /XObject /Subtype /Form /BBox [0 0 600 800] /Resources <<' . str_replace('7 0 R', '8 0 R', $states) . ' >>', self::MASKED_FILL);
                break;
            case 'verschoben':
                $content = '1 0 0 1 200 0 cm /GS1 gs 1 0 0 1 -200 0 cm 0 0 0.6 rg 50 50 400 400 re f';
                break;
            case 'über einem Bild':
                $content = '/GS1 gs q 400 0 0 400 50 50 cm /Im1 Do Q';
                break;
            case 'gedreht':
                $page = '/Rotate 90';
                break;
            case 'CropBox':
                $page = '/CropBox [50 50 500 600] /UserUnit 2';
                break;
            case 'Muster in der Maske':
                $objects[7] = PagesProbe::stream(self::MASK . ' /Resources << /Pattern << /P1 8 0 R >> >>', self::FILL);
                $objects[8] = PagesProbe::stream(self::PATTERN . self::WITH_IMAGE, self::SHOW_IMAGE);
                break;
            case 'Maske im Muster':
                $content = self::FILL;
                $objects[8] = PagesProbe::stream(self::MASK . self::WITH_IMAGE, self::SHOW_IMAGE);
                $objects[7] = PagesProbe::stream(self::PATTERN . ' /Resources <<' . str_replace('7 0 R', '8 0 R', $states) . ' >>', '/GS1 gs 0 0 60 80 re f');
                break;
            case 'Verlauf':
                $objects[7] = PagesProbe::stream(self::MASK . ' /Resources << /Shading << /Sh1 << /ShadingType 2 /ColorSpace /DeviceGray /Coords [50 0 450 0] /Function << /FunctionType 2 /Domain [0 1] /C0 [0] /C1 [1] /N 1 >> >> >> >>', '/Sh1 sh');
                break;
            case 'Text unter Text':
                $content = '/GS1 gs 0 0 0.6 rg BT /F1 40 Tf 100 105 Td (IIIIIIII) Tj ET';
                // Dieselbe Maske
            case 'Text':
                $objects[7] = PagesProbe::stream(self::MASK . ' /Resources << /Font << /F1 6 0 R >> >>', '1 g BT /F1 24 Tf 100 110 Td (Geheimwort) Tj ET');
                break;
            default:
                $this->fail("Unbekannte Probe: $kind");
        }
        $objects = $this->document($content, $objects, $page);
        $objects[3] = str_replace('/Resources <<', '/Resources <<' . $states, $objects[3]);

        return PagesProbe::write($this->dir . '/maske.pdf', $objects);
    }
}
