<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFRedactLineBreakTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Helper\{PDFPageHelper, PDFRedactHelper, PDFTermSearch};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Begriffe, die über den Zeilenumbruch laufen: Jede Zeile verliert ihren Teil,
 * in der Textebene wie in den Pixeln darunter, und was daneben oder darunter
 * nur so aussieht, bleibt stehen.
 */
final class PDFRedactLineBreakTest extends BaseTestCase {
    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        PDFRedactHelper::resetVersionCache();
        PDFRedactHelper::resetEngineCache();
        if (!PDFRedactHelper::toolsAvailable() || !PDFPageHelper::isAvailable() || !PdfProbe::toolsAvailable()) {
            $this->markTestSkipped('mutool (mutool-pdf-redact), pdftotext oder poppler nicht verfügbar');
        }
        if (!PDFRedactHelper::engineWorks()) {
            $this->markTestSkipped('MuPDF ' . (PDFRedactHelper::mutoolVersion() ?? '?') . ' besteht die Schwärzungs-Sonde nicht - Schwärzen ist damit nicht verfügbar');
        }
        $this->dir = sys_get_temp_dir() . '/pdf-redact-break-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->dir) && is_dir($this->dir)) {
            PdfProbe::removeDir($this->dir);
        }
    }

    /** Textzeile in 10 pt; $matrix dreht sie um ihren Anfang, $font F1 = Helvetica, F2 = Courier */
    private static function line(float $x, float $y, string $text, string $matrix = '1 0 0 1', string $font = 'F1'): string {
        return "BT /$font 10 Tf $matrix $x $y Tm ($text) Tj ET\n";
    }

    /**
     * Einseitige PDF.
     *
     * @param string $page weitere Einträge der Seite (Rotate, CropBox)
     * @param array<int, string> $more weitere Objekte ab Nummer 7; /Im0 ist Objekt 7
     */
    private function pdf(string $content, string $page = '', array $more = []): string {
        $image = $more === [] ? '' : '/XObject << /Im0 7 0 R >>';

        return PagesProbe::write($this->dir . '/' . bin2hex(random_bytes(4)) . '.pdf', [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] $page /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >> $image >> >>",
            4 => PagesProbe::stream('', $content),
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            6 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
        ] + $more);
    }

    /** @return list<string> */
    private static function words(string $text): array {
        $words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        sort($words);

        return $words;
    }

    /**
     * Schwärzt den Begriff und prüft am Ergebnis: so viele Rechtecke, kein Rest
     * in der ganzen Datei, sonst fehlt kein Wort.
     */
    private function assertRedacted(string $rest, string $source, string $term, int $rects, bool $wholeLine = false): string {
        $found = PDFRedactHelper::findText($source, [$term], $wholeLine);
        $this->assertCount($rects, $found[1] ?? [], 'Fundstellen');
        $output = $source . '.geschwaerzt.pdf';
        $report = null;
        $this->assertSame($rects, PDFRedactHelper::redact($source, $output, $found, [$term], null, $report), 'Abgelehnt: ' . $report['rejected']);
        $this->assertSame([], PDFRedactHelper::findRemnants($output, [$term]));
        $this->assertSame(self::words($rest), self::words(PdfProbe::pageText($output, 1)));

        return $output;
    }

    /** @return array<string, array{0: string, 1: string, 2: int, 3: string, 4?: string}> Inhalt, Begriff, Rechtecke, was bleibt, Seitenangaben */
    public static function wrappedTerms(): array {
        $two = self::line(72, 700, 'Dieses Schreiben geht an Max') . self::line(72, 684, 'Mustermann in Musterstadt');
        $rest = 'Dieses Schreiben geht an in Musterstadt';
        $table = self::line(72, 700, '01.02.') . self::line(130, 700, 'Lastschrift Max') . self::line(300, 700, '12,00')
            . self::line(130, 684, 'Mustermann GmbH') . self::line(72, 660, '02.02.') . self::line(130, 660, 'Gutschrift') . self::line(300, 660, '13,00');

        return [
            'Fließtext' => [$two, 'Max Mustermann', 2, $rest],
            'doppelter Zeilenabstand' => [self::line(72, 700, 'Schreiben an Max') . self::line(72, 676, 'Mustermann in'), 'Max Mustermann', 2, 'Schreiben an in'],
            'über drei Zeilen' => [
                self::line(72, 700, 'Vertrag mit Max') . self::line(72, 684, 'Moritz') . self::line(72, 668, 'Mustermann vom Montag'),
                'Max Moritz Mustermann', 3, 'Vertrag mit vom Montag',
            ],
            'Trennstrich in der letzten Zeile dazu' => [
                self::line(72, 700, 'Vertrag mit Max') . self::line(72, 684, 'Muster-') . self::line(72, 668, 'mann vom Montag'),
                'Max Mustermann', 3, 'Vertrag mit vom Montag',
            ],
            'Zelle einer Tabelle' => [$table, 'Max Mustermann', 2, '01.02. Lastschrift 12,00 GmbH 02.02. Gutschrift 13,00'],
            'rechte Spalte' => [
                self::line(72, 700, 'Links steht Text') . self::line(320, 700, 'Rechts steht Max') . self::line(72, 684, 'und noch mehr davon') . self::line(320, 684, 'Mustermann allein'),
                'Max Mustermann', 2, 'Links steht Text und noch mehr davon Rechts steht allein',
            ],
            'zentriert' => [self::line(290, 700, 'Max') . self::line(270, 684, 'Mustermann'), 'Max Mustermann', 2, ''],
            'große Wortabstände' => [
                self::line(72, 700, 'Verwendung  von Max', font: 'F2') . self::line(72, 684, 'Mustermann        12,00', font: 'F2'),
                'Max Mustermann', 2, 'Verwendung von 12,00',
            ],
            'Bindestrich des Begriffs' => [self::line(72, 700, 'Rechnung RE-2026-') . self::line(72, 684, '0815 offen'), 'RE-2026-0815', 2, 'Rechnung offen'],
            'IBAN in Gruppen, Eingabe ohne Leerzeichen' => [
                self::line(72, 700, 'IBAN DE02 1203 0000') . self::line(72, 684, '0000 2020 51 Konto'), 'DE02120300000000202051', 2, 'IBAN Konto',
            ],
            'IBAN hart umbrochen, Eingabe in Gruppen' => [
                self::line(72, 700, 'DE0212030000000') . self::line(72, 684, '0202051 Konto'), 'DE02 1203 0000 0000 2020 51', 2, 'Konto',
            ],
            'E-Mail-Adresse in einer schmalen Zelle' => [
                self::line(72, 700, 'an max.muster') . self::line(72, 684, 'mann@example.org gesendet'), 'max.mustermann@example.org', 2, 'an gesendet',
            ],
            'Text senkrecht nach oben' => [
                self::line(100, 300, 'Rand mit Max', '0 1 -1 0') . self::line(120, 300, 'Mustermann hier', '0 1 -1 0'), 'Max Mustermann', 2, 'Rand mit hier',
            ],
            'Text senkrecht nach unten' => [
                self::line(120, 600, 'Rand mit Max', '0 -1 1 0') . self::line(100, 600, 'Mustermann hier', '0 -1 1 0'), 'Max Mustermann', 2, 'Rand mit hier',
            ],
            'Begriff in einer senkrechten Zeile' => [self::line(100, 300, 'Rand mit Max Mustermann hier', '0 1 -1 0'), 'Max Mustermann', 2, 'Rand mit hier'],
            'Text auf dem Kopf' => [
                self::line(400, 300, 'Rand mit Max', '-1 0 0 -1') . self::line(400, 316, 'Mustermann hier', '-1 0 0 -1'), 'Max Mustermann', 2, 'Rand mit hier',
            ],
            'Seite gedreht um 90' => [$two, 'Max Mustermann', 2, $rest, '/Rotate 90 /CropBox [50 100 550 800]'],
            'Seite gedreht um 180' => [$two, 'Max Mustermann', 2, $rest, '/Rotate 180'],
            'Seite gedreht um 270' => [$two, 'Max Mustermann', 2, $rest, '/Rotate 270 /CropBox [50 100 550 800]'],
            // Fällt die mittlere Zeile weg, stehen ihre Nachbarn untereinander
            'Reste rücken zusammen' => [
                self::line(72, 700, 'Kunde Max') . self::line(72, 688, 'Max Mustermann') . self::line(72, 676, 'Mustermann zahlt'), 'Max Mustermann', 3, 'Kunde zahlt',
            ],
        ];
    }

    #[DataProvider('wrappedTerms')]
    public function test_a_term_across_a_line_break_is_redacted(string $content, string $term, int $rects, string $rest, string $page = ''): void {
        $this->assertRedacted($rest, $this->pdf($content, $page), $term, $rects);
    }

    /** Je Zeile ein eigenes Rechteck: Was zwischen den beiden Teilen steht, bleibt. */
    public function test_each_line_gets_its_own_rectangle(): void {
        $found = PDFRedactHelper::findText($this->pdf(self::line(300, 700, 'Schreiben an Max') . self::line(72, 700, 'Ort') . self::line(290, 684, 'Mustermann')), ['Max Mustermann'])[1];

        $this->assertCount(2, $found);
        foreach ($found as $rect) {
            $this->assertLessThan(15.0, $rect['y1'] - $rect['y0'], 'höher als eine Zeile');
            $this->assertGreaterThan(285.0, $rect['x0']);
        }
        $this->assertGreaterThan($found[0]['y0'] + 10.0, $found[1]['y0']);
    }

    public function test_whole_lines_on_both_sides_of_the_break(): void {
        $source = $this->pdf(self::line(72, 730, 'Davor') . self::line(72, 700, 'Kunde Max') . self::line(400, 700, '12,00') . self::line(72, 680, 'Mustermann GmbH') . self::line(72, 650, 'Danach'));

        $this->assertRedacted('Davor Danach', $source, 'Max Mustermann', 2, true);
    }

    /**
     * MuPDF entfernt jeden Buchstaben, den ein Rechteck berührt: Bei einfachem
     * Zeilenabstand verlor die Nachbarzeile sonst, was unter dem Treffer steht.
     *
     * @return array<string, array{0: string, 1: float, 2: string}> Schrift, Zeilenabstand, Textmatrix
     */
    public static function tightLines(): array {
        return [
            'Helvetica' => ['F1', 11.5, '1 0 0 1'],
            'Courier' => ['F2', 11.0, '1 0 0 1'],
            'senkrecht' => ['F1', 11.5, '0 1 -1 0'],
        ];
    }

    #[DataProvider('tightLines')]
    public function test_neighbouring_lines_keep_their_letters(string $font, float $leading, string $matrix): void {
        $text = static fn (int $row, string $text): string => $matrix === '1 0 0 1'
            ? self::line(72, 700 - $row * $leading, $text, $matrix, $font)
            : self::line(100 + $row * $leading, 300, $text, $matrix, $font);
        $content = $text(0, '1.234,56 gypqj 7.890,12') . $text(1, 'Mustermann') . $text(2, '9.876,54 ABCDE 3.210,98');

        $this->assertRedacted('1.234,56 gypqj 7.890,12 9.876,54 ABCDE 3.210,98', $this->pdf($content), 'Mustermann', 1);
        $this->assertRedacted('1.234,56 gypqj 7.890,12 9.876,54 ABCDE 3.210,98', $this->pdf($content), 'Mustermann', 1, $matrix === '1 0 0 1');
    }

    /** @return array<string, array{0: string, 1: string, 2?: string}> Inhalt, Begriff, Seitenangaben */
    public static function lookalikes(): array {
        // Nachname | Vorname: "Max" endet Zeile eins, "Mustermann" beginnt Zeile zwei
        $names = self::line(72, 700, 'Mustermann') . self::line(200, 700, 'Max') . self::line(72, 684, 'Mustermann') . self::line(200, 684, 'Erika');

        return [
            'Zeilen einer Namenstabelle' => [$names, 'Max Mustermann'],
            'Zeilen einer gedrehten Namenstabelle' => [$names, 'Max Mustermann', '/Rotate 90'],
            'eine Zeile dazwischen' => [self::line(72, 700, 'Kunde Max') . self::line(72, 684, 'Zwischenzeile') . self::line(72, 668, 'Mustermann zahlt'), 'Max Mustermann'],
            'weit darunter' => [self::line(72, 700, 'Kunde Max') . self::line(72, 640, 'Mustermann zahlt'), 'Max Mustermann'],
            'nicht am Zeilenende' => [self::line(72, 700, 'Kunde Max zahlt') . self::line(72, 684, 'Mustermann nicht'), 'Max Mustermann'],
            'nicht am Zeilenanfang' => [self::line(72, 700, 'Kunde Max') . self::line(72, 684, 'Herr Mustermann'), 'Max Mustermann'],
            'falsche Reihenfolge' => [self::line(72, 700, 'Mustermann') . self::line(72, 684, 'Max'), 'Max Mustermann'],
            'Wort ohne Trennstrich getrennt' => [self::line(72, 700, 'Kunde Muster') . self::line(72, 684, 'mann zahlt'), 'Mustermann'],
            'kurze Zahl getrennt' => [self::line(72, 700, 'Betrag 12') . self::line(72, 684, '34 Euro'), '1234'],
            'Datum und Betrag untereinander' => [self::line(72, 700, 'bis 01.02.20') . self::line(72, 684, '26,00 Euro'), '01.02.2026'],
        ];
    }

    #[DataProvider('lookalikes')]
    public function test_neighbouring_words_are_not_taken_for_the_term(string $content, string $term, string $page = ''): void {
        $this->assertSame([], PDFRedactHelper::findText($this->pdf($content, $page), [$term]));
    }

    /**
     * Gescannte Seite mit unsichtbarer Textebene, wie eine Texterkennung sie
     * anlegt: Auch die Pixel unter beiden Teilen sind aus dem Bild entfernt.
     */
    public function test_pixels_under_both_lines_leave_a_scanned_page(): void {
        if (!PDFRedactHelper::supportsImages()) {
            $this->markTestSkipped('MuPDF ' . PDFRedactHelper::mutoolVersion() . ' entfernt keine Bildpixel');
        }
        // Ein Bildpunkt je Punkt; die Zeilen als graue Streifen (100) auf Weiß, der Begriff darin dunkel (30)
        $bars = [[72, 130, 700, 100], [140, 175, 700, 30], [72, 150, 680, 30], [160, 230, 680, 100]];
        $pixels = str_repeat(str_repeat("\xFF", 595), 842);
        foreach ($bars as [$x0, $x1, $y, $tone]) {
            for ($row = 842 - $y - 8; $row < 842 - $y; $row++) {
                $pixels = substr_replace($pixels, str_repeat(chr($tone), $x1 - $x0), $row * 595 + $x0, $x1 - $x0);
            }
        }
        $hidden = static fn (int $x, int $y, string $text, int $width): string => sprintf("BT 3 Tr /F1 10 Tf %.3F Tz 1 0 0 1 %d %d Tm (%s) Tj ET\n", $width / PDFRedactLineBreakTest::width($text) * 100, $x, $y, $text);
        $source = $this->pdf(
            "q 595 0 0 842 0 0 cm /Im0 Do Q\n" . $hidden(72, 700, 'Schreiben', 58) . $hidden(140, 700, 'Max', 35) . $hidden(72, 680, 'Mustermann', 78) . $hidden(160, 680, 'Musterstadt', 70),
            more: [7 => PagesProbe::stream('/Type /XObject /Subtype /Image /Width 595 /Height 842 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode', (string) gzcompress($pixels))],
        );

        $output = $this->assertRedacted('Schreiben Musterstadt', $source, 'Max Mustermann', 2);

        exec(sprintf('pdfimages -png %s %s 2>&1', escapeshellarg($output), escapeshellarg($this->dir . '/bild')), $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $files = glob($this->dir . '/bild-*.png') ?: [];
        $this->assertCount(1, $files);
        $image = imagecreatefrompng($files[0]);
        $this->assertNotFalse($image);
        $this->assertSame([595, 842], [imagesx($image), imagesy($image)]);
        $tones = [];
        for ($x = 0; $x < 595; $x++) {
            for ($y = 0; $y < 842; $y++) {
                $tone = imagecolorsforindex($image, (int) imagecolorat($image, $x, $y))['red'];
                $tones[$tone] = ($tones[$tone] ?? 0) + 1;
            }
        }
        $this->assertArrayNotHasKey(30, $tones, 'Pixel des Begriffs stehen noch im Bild');
        $this->assertSame((130 - 72) * 8 + (230 - 160) * 8, $tones[100] ?? 0, 'Die übrigen Wörter sind unversehrt');
    }

    /** Breite in Helvetica 10 pt */
    public static function width(string $text): float {
        $widths = ['S' => 667, 'c' => 500, 'h' => 556, 'r' => 333, 'e' => 556, 'i' => 222, 'b' => 556, 'n' => 556, 'M' => 833, 'a' => 556, 'x' => 500, 'u' => 556, 's' => 500, 't' => 278, 'm' => 833, 'd' => 556];

        return array_sum(array_map(static fn (string $char): int => $widths[$char], str_split($text))) / 100;
    }

    /** Viele Zeilen, viele Begriffe: Die Suche über den Umbruch bleibt im Rahmen. */
    public function test_search_stays_fast_on_dense_pages(): void {
        $content = '';
        for ($row = 0; $row < 75; $row++) {
            $content .= self::line(20, 820 - $row * 10.5, str_repeat('Max 12- ', 11) . 'Max');
        }
        $source = $this->pdf($content);
        $page = PDFRedactHelper::pageLines($source)[1];

        $before = getrusage();
        $terms = array_merge(array_map(static fn (int $n): string => 'Max ' . implode(' Max ', range(1, $n)), range(1, 15)), [str_repeat('Max 12- ', 40)]);
        $hits = (new PDFTermSearch($terms))->hits($page['lines'], $page['flows']);
        $after = getrusage();
        $this->assertNotFalse($before);
        $this->assertNotFalse($after);

        $this->assertNotSame([], $hits);
        $seconds = ($after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec']) + ($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec']) / 1e6;
        $this->assertLessThan(10.0, $seconds, 'Rechenzeit der Suche');
    }
}
