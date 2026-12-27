<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFRedactSpellingTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use Normalizer;
use PDFToolkit\Helper\{PDFHelper, PDFPageHelper, PDFRedactHelper};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Derselbe Begriff in anderer Schreibweise (zerlegte Umlaute, Trennstrich,
 * gesperrt) und Seiten, deren sichtbarer Bereich nicht die MediaBox ist: Die
 * Suche, das Entfernen und der Nachweis müssen dasselbe Zeichen am selben Ort
 * meinen (Scan 25.12.2026 T2-01, T2-02, C1-09).
 */
final class PDFRedactSpellingTest extends BaseTestCase {
    private const KEPT = 'Zeile ohne Treffer';

    private string $workDir;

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
        $this->workDir = sys_get_temp_dir() . '/pdf-redact-spelling-' . bin2hex(random_bytes(6));
        mkdir($this->workDir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->workDir) && is_dir($this->workDir)) {
            PdfProbe::removeDir($this->workDir);
        }
    }

    /** Textzeile mit absoluter Lage; $text in WinAnsi, $before Operatoren vor der Lage */
    private static function line(float $x, float $y, string $text, string $before = ''): string {
        return sprintf("BT /F1 14 Tf %s 1 0 0 1 %s %s Tm (%s) Tj ET\n", $before, $x, $y, $text);
    }

    /**
     * Einseitige PDF mit fertigem Inhaltsstrom.
     *
     * @param string $page weitere Einträge der Seite (CropBox, Rotate, UserUnit)
     * @param string $info Einträge des Info-Dictionarys
     * @param string $outline Titel eines Lesezeichens als PDF-Zeichenkette
     */
    private function pdf(string $content, string $media = '[0 0 595 842]', string $page = '', string $info = '', string $outline = ''): string {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R' . ($outline === '' ? '' : ' /Outlines 7 0 R') . ' >>',
            2 => '<< /Type /Pages /Count 1 /Kids [4 0 R] >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => "<< /Type /Page /Parent 2 0 R /MediaBox $media $page /Resources << /Font << /F1 3 0 R >> >> /Contents 5 0 R >>",
            5 => sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($content), $content),
            6 => "<< /Producer (Probe) $info >>",
            7 => '<< /Type /Outlines /First 8 0 R /Last 8 0 R /Count 1 >>',
            8 => "<< /Title $outline /Parent 7 0 R /Dest [4 0 R /Fit] >>",
        ];
        if ($outline === '') {
            unset($objects[7], $objects[8]);
        }
        $body = "%PDF-1.7\n";
        $xref = sprintf("xref\n0 %d\n0000000000 65535 f \n", count($objects) + 1);
        foreach ($objects as $number => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($body));
            $body .= "$number 0 obj\n$object\nendobj\n";
        }
        $path = $this->workDir . '/' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($path, $body . $xref . sprintf("trailer\n<< /Size %d /Root 1 0 R /Info 6 0 R >>\nstartxref\n%d\n%%%%EOF\n", count($objects) + 1, strlen($body)));

        return $path;
    }

    private static function hex16(string $text): string {
        return '<FEFF' . strtoupper(bin2hex(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'))) . '>';
    }

    /**
     * Sucht, schwärzt, prüft den Nachweis und was vom Seitentext bleibt - ohne
     * Reihenfolge, die Lücke liest pdftotext als Spaltengrenze.
     *
     * @param array<string, mixed>|null $report
     * @param-out array<string, mixed> $report
     */
    private function assertRedacted(string $rest, string $source, string $term, int $rects, ?array &$report = null, bool $wholeLine = false): void {
        $output = $source . '.geschwaerzt.pdf';
        $found = PDFRedactHelper::findText($source, [$term], $wholeLine);
        $this->assertCount($rects, $found[1] ?? [], 'Fundstellen im Seitentext');
        $count = PDFRedactHelper::redact($source, $output, $found, [$term], null, $report);
        $this->assertSame($rects, $count, 'Abgelehnt: ' . $report['rejected']);
        $this->assertSame([], PDFRedactHelper::findRemnants($output, [$term]));

        $this->assertSame(self::words($rest), self::words(PdfProbe::pageText($output, 1)));
    }

    /** @return list<string> */
    private static function words(string $text): array {
        $words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        sort($words);

        return $words;
    }

    /** @return array<string, array{0: string, 1: string}> Begriff, Schreibweise in den Metadaten */
    public static function spellings(): array {
        $decomposed = (string) Normalizer::normalize('Müller', Normalizer::FORM_D);

        return [
            'Datei zerlegt, Eingabe zusammengesetzt' => ['Müller', $decomposed],
            'Datei zusammengesetzt, Eingabe zerlegt' => [$decomposed, 'Müller'],
            'Großschreibung zerlegt' => ['Müller', (string) Normalizer::normalize('MÜLLER', Normalizer::FORM_D)],
            'freistehender Akzent dahinter' => ['Müller', $decomposed . '´s'],
            'weicher Trennstrich' => ['Müller', "Mül\u{AD}ler"],
            'Trennstrich' => ['Müller', 'Mül-ler'],
            'Zeichen ohne Breite' => ['Müller', "Mül\u{200B}ler"],
        ];
    }

    #[DataProvider('spellings')]
    public function test_metadata_in_another_spelling_loses_the_term(string $term, string $spelling): void {
        $source = $this->pdf(
            self::line(72, 700, "Inhaber M\xFCller Hans") . self::line(72, 650, self::KEPT),
            info: '/Author ' . self::hex16($spelling) . ' /Subject (Kontoauszug)',
            outline: self::hex16("Buchung $spelling"),
        );
        $this->assertContains('string/Author@obj:6', PDFRedactHelper::findRemnants($source, [$term]) ?? [], 'Der Nachweis kennt die Schreibweise');

        $this->assertRedacted('Inhaber Hans ' . self::KEPT, $source, $term, 1, $report);

        $this->assertSame(1, $report['info']);
        $this->assertContains('info', $report['places']);
        $this->assertContains('outline', $report['places']);
        $expanded = ScrubProbe::expanded($source . '.geschwaerzt.pdf');
        $this->assertStringNotContainsString('/Author', $expanded);
        $this->assertStringContainsString('/Subject', $expanded);
        $this->assertStringContainsString('(***)', $expanded, 'Lesezeichen');
    }

    /** Schriften ohne Zerlegung im Skript: Der Begriff muss dort zusammengesetzt ankommen. */
    public function test_terms_in_other_scripts_are_still_found(): void {
        $source = $this->pdf(self::line(72, 650, self::KEPT), info: '/Author ' . self::hex16('Büro 가나 ガス أحمد'));

        foreach (['가나', 'ガス', 'أحمد', (string) Normalizer::normalize('가나', Normalizer::FORM_D)] as $term) {
            $this->assertSame(['string/Author@obj:6'], PDFRedactHelper::findRemnants($source, [$term]), $term);
        }
    }

    /** Ein Begriff, der mitten in einem Umlaut endet, ist kein Treffer; Zahlen mit Bindestrich sind andere Zahlen. */
    public function test_other_words_are_not_taken_for_the_term(): void {
        $source = $this->pdf(
            self::line(72, 700, "Sch\xFCler Schon 12-34 E-Mail") . self::line(72, 650, self::KEPT),
            info: '/Author ' . self::hex16((string) Normalizer::normalize('Schüler 12-34', Normalizer::FORM_D)),
        );

        foreach (['Schu', 'Schön', '1234', 'E-Ma il-'] as $term) {
            $this->assertSame([], PDFRedactHelper::findText($source, [$term]), $term);
            $this->assertSame([], PDFRedactHelper::findRemnants($source, [$term]), $term);
        }
    }

    /** Suche (PHP) und Nachweis (MuJS) falten jedes Zeichen gleich - in jeder MuPDF-Version. */
    public function test_php_and_mujs_share_one_comparison_form(): void {
        $target = $this->workDir . '/zeichen.txt';
        exec(sprintf(
            'mutool run %s %s %s 1-58f 1e00-218f 3000-3000 fb00-fb06 feff-feff ff01-ff5e 2>&1',
            escapeshellarg(dirname(__DIR__) . '/scripts/compact-chars.js'),
            escapeshellarg(dirname(__DIR__, 2) . '/data/mupdf/lib.js'),
            escapeshellarg($target),
        ), $output, $exit);
        $this->assertSame(0, $exit, implode("\n", $output));

        $different = [];
        $lines = file($target, FILE_IGNORE_NEW_LINES) ?: [];
        foreach ($lines as $line) {
            [$code, $folded] = explode('=', $line);
            $php = PDFRedactHelper::compact((string) mb_chr((int) hexdec($code), 'UTF-8'));
            if (implode(' ', array_map(static fn (string $char): string => dechex(mb_ord($char, 'UTF-8')), mb_str_split($php))) !== $folded) {
                $different[] = $code;
            }
        }
        $this->assertGreaterThan(2400, count($lines));
        $this->assertSame([], $different, 'Zeichen, die PHP und scrub-lib.js verschieden falten');
    }

    /** @return array<string, array{0: string, 1: int, 2: string}> Inhalt, Fundstellen, was bleibt */
    public static function brokenTerms(): array {
        return [
            'gesperrt über den Zeichenabstand' => [self::line(72, 700, 'Mustermann', '9 Tc'), 1, ''],
            'gesperrt mit Leerzeichen' => [self::line(72, 700, 'M u s t e r m a n n'), 1, ''],
            'weicher Trennstrich in der Zeile' => [self::line(72, 700, "Kunde Muster\\255mann Rest"), 1, 'Kunde Rest'],
            'Trennstrich in der Zeile' => [self::line(72, 700, 'Kunde Muster-mann Rest'), 1, 'Kunde Rest'],
            'Trennung am Zeilenende' => [self::line(72, 700, 'Kunde Muster-') . self::line(72, 680, 'mann Rest'), 2, 'Kunde Rest'],
            'weicher Trennstrich am Zeilenende' => [self::line(72, 700, "Kunde Muster\\255") . self::line(72, 680, 'mann Rest'), 2, 'Kunde Rest'],
            'Trennung in der rechten Spalte' => [
                self::line(72, 700, 'Links oben') . self::line(330, 700, 'Kunde Muster-') . self::line(72, 680, 'Links unten') . self::line(330, 680, 'mann Rest'),
                2,
                'Links oben Links unten Kunde Rest',
            ],
            'neben der zusammengeschriebenen Stelle' => [self::line(72, 720, 'Mustermann hier') . self::line(72, 690, 'Kunde Muster-') . self::line(72, 670, 'mann Rest'), 3, 'hier Kunde Rest'],
        ];
    }

    #[DataProvider('brokenTerms')]
    public function test_spaced_and_hyphenated_terms_are_redacted(string $content, int $rects, string $rest): void {
        $source = $this->pdf($content . 'BT 0 Tc ET ' . self::line(72, 600, self::KEPT));

        $this->assertRedacted($rest . ' ' . self::KEPT, $source, 'Mustermann', $rects);
    }

    /** Ohne Trennstrich, in anderer Spalte oder mit anderem Rest ist die nächste Zeile keine Fortsetzung. */
    public function test_a_line_end_without_a_break_is_no_match(): void {
        $source = $this->pdf(
            self::line(72, 700, 'Kunde Muster-') . self::line(72, 680, 'betrag Rest')
            . self::line(72, 600, 'Kunde Muster-') . self::line(330, 580, 'mann')
            . self::line(72, 500, 'Kunde Muster') . self::line(72, 480, 'mann')
            . self::line(72, 400, 'Kunde Muster-') . self::line(72, 200, 'mann'),
        );

        $this->assertSame([], PDFRedactHelper::findText($source, ['Mustermann']));
    }

    /** @return array<string, array{0: string, 1: string}> MediaBox, weitere Seitenangaben */
    public static function pageSpaces(): array {
        $crop = '/CropBox [50 100 550 800]';

        return [
            'ohne Besonderheit' => ['[0 0 595 842]', ''],
            'MediaBox versetzt' => ['[-30 -40 565 802]', ''],
            'Drehung 90' => ['[0 0 595 842]', '/Rotate 90'],
            'CropBox versetzt' => ['[0 0 595 842]', $crop],
            'CropBox und Drehung 90' => ['[0 0 595 842]', "$crop /Rotate 90"],
            'CropBox und Drehung 180' => ['[0 0 595 842]', '/CropBox [50 100 540 790] /Rotate 180'],
            'CropBox und Drehung 270' => ['[0 0 595 842]', "$crop /Rotate 270"],
            'CropBox in versetzter MediaBox' => ['[-30 -40 565 802]', '/CropBox [10 20 500 750]'],
            'CropBox größer als die MediaBox' => ['[0 0 595 842]', '/CropBox [-50 -100 900 900]'],
            'UserUnit 2' => ['[0 0 595 842]', '/UserUnit 2'],
            'UserUnit 1,5 mit CropBox und Drehung' => ['[0 0 595 842]', "/UserUnit 1.5 $crop /Rotate 90"],
        ];
    }

    #[DataProvider('pageSpaces')]
    public function test_rectangles_hit_the_word_in_every_page_space(string $media, string $page): void {
        $content = self::line(120, 700, 'Kunde Mustermann Rest') . self::line(120, 650, self::KEPT);

        $this->assertRedacted('Kunde Rest ' . self::KEPT, $this->pdf($content, $media, $page), 'Mustermann', 1);
    }

    /** @return array<string, array{0: string, 1: string}> Seitenangaben, Textmatrix der Zeile bis auf die Lage */
    public static function wholeLines(): array {
        return [
            'Hochformat mit CropBox' => ['/CropBox [50 100 550 800]', '1 0 0 1 480 %d'],
            'Querformat über Drehung 90' => ['/Rotate 90', '0 1 -1 0 %d 700'],
            'Querformat über Drehung 270' => ['/Rotate 270', '0 -1 1 0 %d 130'],
            'Querformat mit CropBox und UserUnit' => ['/Rotate 90 /CropBox [50 100 550 800] /UserUnit 2', '0 1 -1 0 %d 700'],
        ];
    }

    /** "Ganze Zeile" reicht über die Seite, wie sie angezeigt wird: Rechts im Querformat steht der Begriff jenseits der ungedrehten Breite. */
    #[DataProvider('wholeLines')]
    public function test_whole_line_spans_the_displayed_width(string $page, string $matrix): void {
        $text = static fn (int $at, string $text): string => sprintf('BT /F1 9 Tf ' . $matrix . " Tm (%s) Tj ET\n", $at, $text);
        $source = $this->pdf($text(300, 'Mustermann Rest') . $text(400, 'Bleibt'), page: $page);

        $this->assertRedacted('Bleibt', $source, 'Mustermann', 1, wholeLine: true);
    }

    /** Fundstellen liegen in der sichtbaren Seite; Text im abgeschnittenen Rand wird mitgeschwärzt. */
    public function test_rectangles_are_relative_to_the_visible_page(): void {
        $content = self::line(120, 700, 'Mustermann') . self::line(120, 820, 'Rand Mustermann');
        $plain = PDFRedactHelper::findText($this->pdf($content), ['Mustermann'])[1];
        $source = $this->pdf($content, page: '/CropBox [50 100 550 800]');
        $cropped = PDFRedactHelper::findText($source, ['Mustermann'])[1];

        $this->assertCount(2, $cropped);
        foreach ($plain as $i => $rect) {
            $this->assertEqualsWithDelta($rect['x0'] - 50.0, $cropped[$i]['x0'], 0.01);
            $this->assertEqualsWithDelta($rect['y0'] - 42.0, $cropped[$i]['y0'], 0.01);
        }
        $this->assertLessThan(0.0, $cropped[0]['y0'], 'oberhalb der sichtbaren Seite');
        $this->assertRedacted('Rand', $source, 'Mustermann', 2);

        $boxes = PDFHelper::getAllPageBoxes($source)[1];
        $this->assertSame([50.0, 42.0], [$boxes->cropLeftPt, $boxes->cropTopPt]);
    }

    /** Selbst gemessene Rechtecke gelten in der sichtbaren Seite, ohne UserUnit. */
    public function test_own_rectangles_use_the_visible_page(): void {
        $source = $this->pdf(self::line(120, 700, 'Oben') . self::line(120, 200, 'Unten'), page: '/CropBox [50 100 550 800] /UserUnit 2');
        $output = $this->workDir . '/oben.pdf';

        // Untere Hälfte der 500 x 700 Punkte großen Seite
        $this->assertSame(1, PDFRedactHelper::redact($source, $output, [1 => [['x0' => 0.0, 'y0' => 350.0, 'x1' => 500.0, 'y1' => 700.0]]]));
        $this->assertSame('Oben', trim(PdfProbe::pageText($output, 1)));
    }

    /** Die Ablehnung nennt Seite und Grund; die Orte stehen am Ende hinter dem letzten Doppelpunkt. */
    public function test_refusal_names_page_and_reason(): void {
        $source = $this->pdf(self::line(72, 700, 'Kunde Mustermann') . self::line(72, 600, 'Anderswo Mustermann'));
        $report = null;

        $this->assertNull(PDFRedactHelper::redact($source, $this->workDir . '/x.pdf', [], ['Mustermann'], null, $report));
        $this->assertStringEndsWith('(Seite 1 im Inhaltsstrom, aber nicht als Seitentext auffindbar): content@page:1', $report['rejected']);

        $first = [1 => [PDFRedactHelper::findText($source, ['Mustermann'])[1][0]]];
        $this->assertNull(PDFRedactHelper::redact($source, $this->workDir . '/x.pdf', $first, ['Mustermann'], null, $report));
        $this->assertStringEndsWith('(Seite 1 neben den Rechtecken): content@page:1', $report['rejected']);
        $this->assertFileDoesNotExist($this->workDir . '/x.pdf');
    }
}
