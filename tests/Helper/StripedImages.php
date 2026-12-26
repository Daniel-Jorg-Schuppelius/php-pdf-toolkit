<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : StripedImages.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Helper\PDFRedactHelper;

/**
 * Probeseiten (600 x 800) mit einem Bild in verschiedenen Bauarten. Die Bilder
 * (120 x 160) tragen oben Flächen, unten in jeder Zeile ein Streifenmuster: An ihm
 * ist im entpackten Bild zu erkennen, ob ein Teil der unteren Hälfte noch in der
 * Datei steht ({@see secretRows()}).
 */
trait StripedImages {
    private const WIDTH = 120;
    private const HEIGHT = 160;

    private const GRAY = '/Type /XObject /Subtype /Image /Width 120 /Height 160 /ColorSpace /DeviceGray /BitsPerComponent 8';
    private const FLATE = ' /Filter /FlateDecode';
    private const FULL_PAGE = 'q 600 0 0 800 0 0 cm /Im1 Do Q';
    private const BACKDROP = '0.8 1 0.8 rg 0 0 600 800 re f ';

    private string $dir;

    // ------------------------------------------------------------------ Probedateien

    /**
     * Seite mit einem Bild; $page = weitere Einträge der Seite. Die Vorgabe zeigt
     * nur die obere Hälfte.
     */
    private function page(string $kind, string $page = '/CropBox [0 400 600 800]'): string {
        $gray = $this->pixels();
        $plain = PagesProbe::stream(self::GRAY . self::FLATE, (string) gzcompress($gray));
        $bits = (string) gzcompress($this->bits());
        $bitmap = '/Type /XObject /Subtype /Image /Width 120 /Height 160 /BitsPerComponent 1';
        $masked = [5 => PagesProbe::stream(self::GRAY . ' /SMask 8 0 R' . self::FLATE, (string) gzcompress($gray)), 8 => $plain];
        [$content, $objects, $rotate] = match ($kind) {
            'Graustufen' => [self::FULL_PAGE, [5 => $plain], ''],
            'JPEG' => [self::FULL_PAGE, [5 => PagesProbe::stream(str_replace('Gray', 'RGB', self::GRAY) . ' /Filter /DCTDecode', $this->jpeg())], ''],
            'Schwarz-Weiß' => [self::FULL_PAGE, [5 => PagesProbe::stream($bitmap . ' /ColorSpace /DeviceGray' . self::FLATE, $bits)], ''],
            'Farbtabelle' => [self::FULL_PAGE, [5 => PagesProbe::stream($bitmap . ' /ColorSpace [/Indexed /DeviceRGB 1 <102030F0E0D0>]' . self::FLATE, $bits)], ''],
            'Strichbild' => ['0 0 0.4 rg ' . self::FULL_PAGE, [5 => PagesProbe::stream($bitmap . ' /ImageMask true' . self::FLATE, $bits)], ''],
            'weiche Maske' => [self::BACKDROP . self::FULL_PAGE, $masked, ''],
            'weiche Maske, gedrehte Seite' => [self::BACKDROP . self::FULL_PAGE, $masked, '/Rotate 90'],
            'weiche Maske, zweimal gezeichnet' => [self::BACKDROP . 'q 300 0 0 800 0 0 cm /Im1 Do Q q 280 0 0 800 310 0 cm /Im1 Do Q', $masked, ''],
            'weiche Maske, in einer Form' => [self::BACKDROP . 'q 0.5 0 0 0.5 0 0 cm /Fm1 Do Q', [
                5 => $masked[5],
                7 => PagesProbe::stream('/Type /XObject /Subtype /Form /BBox [0 0 1200 1600] /Resources << /XObject << /Im1 5 0 R >> >>', 'q 1200 0 0 1600 0 0 cm /Im1 Do Q'),
                8 => $masked[8],
            ], ''],
            // Daneben ein Bild ohne Maske und eines im Inhaltsstrom, beide unten
            'weiche Maske neben anderen' => [self::BACKDROP . 'q 300 0 0 800 0 0 cm /Im1 Do Q q 140 0 0 800 310 0 cm /Im2 Do Q q 100 0 0 100 480 200 cm BI /W 4 /H 4 /CS /G /BPC 8 /F /AHx ID 3CB43CB43CB43CB43CB43CB43CB43CB4> EI Q', [
                7 => $plain,
            ] + $masked, ''],
            'Maske' => [self::BACKDROP . self::FULL_PAGE, [
                5 => PagesProbe::stream(self::GRAY . ' /Mask 7 0 R' . self::FLATE, (string) gzcompress($gray)),
                7 => PagesProbe::stream($bitmap . ' /ImageMask true' . self::FLATE, $bits),
            ], ''],
            'in einer Form' => ['q /Fm1 Do Q', [
                5 => $plain,
                7 => PagesProbe::stream('/Type /XObject /Subtype /Form /BBox [0 0 600 800] /Resources << /XObject << /Im1 5 0 R >> >>', self::FULL_PAGE),
            ], ''],
            'gedrehte Seite' => [self::FULL_PAGE, [5 => $plain], '/Rotate 90'],
            'UserUnit' => [self::FULL_PAGE, [5 => $plain], '/UserUnit 2'],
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
            // MuPDF nimmt die ersten sechs Zahlen
            'weiche Maske, eine Zahl zu viel' => [self::BACKDROP . 'q 300 0 0 800 0 0 cm /Im1 Do Q q 1 0 0 1 0 700 cm 280 0 0 800 310 -700 7 cm /Im1 Do Q', $masked, ''],
            'weiche Maske neben Farbe als Maske' => [self::BACKDROP . 'q 300 0 0 800 0 0 cm /Im1 Do Q q 280 0 0 800 310 0 cm /Im2 Do Q', [
                7 => PagesProbe::stream(self::GRAY . ' /Mask [60 60]' . self::FLATE, (string) gzcompress($gray)),
            ] + $masked, ''],
            'Farbe als Maske' => [self::BACKDROP . self::FULL_PAGE, [5 => PagesProbe::stream(self::GRAY . ' /Mask [60 60]' . self::FLATE, (string) gzcompress($gray))], ''],
            'schräg' => ['q 598 20 -20 798 10 -10 cm /Im1 Do Q', [5 => $plain], ''],
            'zwei Seiten' => [self::FULL_PAGE, [
                5 => $plain,
                2 => '<< /Type /Pages /Kids [3 0 R 8 0 R] /Count 2 >>',
                8 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /Contents 4 0 R /Resources << /XObject << /Im1 5 0 R >> >> >>',
            ], ''],
            default => $this->fail("Unbekannte Probe: $kind"),
        };

        return PagesProbe::write($this->dir . '/quelle.pdf', $this->document($content, $objects, "$page $rotate"));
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
     * @param list<array{x0: float, y0: float, x1: float, y1: float}> $except ohne diese Flächen
     */
    private function assertLooksSame(string $before, string $after, int $page = 1, ?array $area = null, array $except = []): void {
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
                foreach ($except as $rect) {
                    // Mit einem Punkt Rand: Kantenglättung
                    if ($x >= $rect['x0'] - 1 && $x <= $rect['x1'] + 1 && $y >= $rect['y0'] - 1 && $y <= $rect['y1'] + 1) {
                        continue 2;
                    }
                }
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
