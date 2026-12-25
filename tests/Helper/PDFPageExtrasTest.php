<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFPageExtrasTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Enums\PdfToolNote;
use PDFToolkit\Helper\{PDFCropHelper, PDFPageExtrasHelper, PDFPageHelper};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Werkzeuge, die nur den Inhalt einer Seite übernehmen, verloren ausgefüllte
 * Felder und Stempel und machten ausgeblendete Ebenen sichtbar (Nachscan
 * 25.12.2026 N6-05, N6-11). Geprüft wird an der Ausgabe: Wo steht welches Wort,
 * und ist Verstecktes wirklich nicht mehr in der Datei?
 */
final class PDFPageExtrasTest extends BaseTestCase {
    private const VISIBLE = ['Seite', 'Wert%d', 'Stempel%d'];

    private string $workDir = '';

    protected function setUp(): void {
        parent::setUp();
        if (!PDFPageHelper::isAvailable() || !PdfProbe::toolsAvailable()) {
            $this->markTestSkipped('mutool oder poppler nicht verfügbar');
        }
        $this->workDir = sys_get_temp_dir() . '/pdftk-extras-' . bin2hex(random_bytes(6));
        mkdir($this->workDir, 0700, true);
    }

    protected function tearDown(): void {
        if ($this->workDir !== '') {
            PdfProbe::removeDir($this->workDir);
        }
        parent::tearDown();
    }

    /** @return array<string, array{0: bool, 1: array{0: int, 1: int}|null}> */
    public static function sources(): array {
        return [
            'gezeichnete Felder' => [true, null],
            'Felder ohne Erscheinungsbild' => [false, null],
            'gedrehte Seite' => [true, [1, 90]],
        ];
    }

    /** @param array{0: int, 1: int}|null $rotate */
    #[DataProvider('sources')]
    public function test_nup_keeps_what_is_seen_and_drops_what_is_hidden(bool $drawn, ?array $rotate): void {
        $source = ExtrasProbe::build($this->file('quelle'), 2, true, $drawn, $rotate);

        $single = $this->file('einzeln');
        $this->assertSame(2, PDFPageHelper::nup($source, $single, 1, 'a4', 0, 'portrait', false, $notes));
        $this->assertSame([PdfToolNote::HiddenLayersRemoved, PdfToolNote::AnnotationsFlattened], $notes);
        $scale = 595.28 / 400;
        foreach ([1, 2] as $page) {
            $this->assertWords($source, $page, $single, $page, $scale, 0.0, (841.89 - 400 * $scale) / 2);
        }
        $this->assertHiddenIsGone($single);

        // Zwei auf einem Blatt ohne Abstand: Rundungsreste wie 5.7e-14 machten das Blatt leer
        $sheet = $this->file('blatt');
        $this->assertSame(1, PDFPageHelper::nup($source, $sheet, 2, 'a4', 0, 'auto', false, $notes));
        $scale = 841.89 / 2 / 400;
        $top = (595.28 - 400 * $scale) / 2;
        $this->assertWords($source, 1, $sheet, 1, $scale, 0.0, $top);
        $this->assertWords($source, 2, $sheet, 1, $scale, 841.89 / 2, $top, ['Wert2', 'Stempel2']);
        $this->assertHiddenIsGone($sheet);
    }

    #[DataProvider('sources')]
    public function test_grid_keeps_what_is_seen_in_its_field(bool $drawn): void {
        $source = ExtrasProbe::build($this->file('quelle'), 2, true, $drawn);

        $grid = $this->file('raster');
        $this->assertSame(4, PDFCropHelper::cropToGrid($source, $grid, 2, 1, 1, 0, [], $notes));
        $this->assertSame([PdfToolNote::AnnotationsFlattened], $notes);
        // Eine gemeinsame Datei behält die Ebene und ihren Zustand, ausgeblendete Kommentare fallen weg
        $this->assertNull(ExtrasProbe::wordAt($grid, 1, ExtrasProbe::HIDDEN));
        $this->assertFalse(PagesProbe::carries($grid, 'Versteckt'));

        $files = PDFCropHelper::cropToGridFiles($source, $this->workDir . '/teile', 2, 1, 1, 0, [], $notes);
        $this->assertCount(4, $files);
        $this->assertSame([PdfToolNote::HiddenLayersRemoved, PdfToolNote::AnnotationsFlattened], $notes);

        foreach ([1, 2] as $page) {
            foreach ([[$grid, 2 * $page - 1, 2 * $page], [$files[2 * $page - 2], 1, null], [$files[2 * $page - 1], null, 1]] as [$file, $upper, $lower]) {
                if ($upper !== null) {
                    $this->assertWords($source, $page, $file, $upper, 1.0, 0.0, 0.0, ['Seite', "Wert$page"]);
                    $this->assertNull(ExtrasProbe::wordAt($file, $upper, "Stempel$page"), 'Der Stempel steht in der unteren Hälfte');
                }
                if ($lower !== null) {
                    $this->assertWords($source, $page, $file, $lower, 1.0, 0.0, -200.0, ["Stempel$page"]);
                    $this->assertNull(ExtrasProbe::wordAt($file, $lower, "Wert$page"), 'Das Feld steht in der oberen Hälfte');
                }
            }
            $this->assertFalse(PagesProbe::carries($files[2 * $page - 1], "Wert$page"), 'Ein Einzelteil trägt nur seinen Ausschnitt');
        }
        foreach ($files as $file) {
            $this->assertHiddenIsGone($file);
        }
    }

    public function test_a_shared_appearance_keeps_its_place_on_every_page(): void {
        // Dasselbe Erscheinungsbild an zwei Stellen, über seine Matrix um 90 Grad gedreht
        $source = PagesProbe::write($this->file('quelle'), [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [10 0 R 11 0 R] /Count 2 /MediaBox [0 0 400 400] >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => PagesProbe::stream('/Type /XObject /Subtype /Form /BBox [0 0 100 20] /Matrix [0 1 -1 0 0 0] /Resources << /Font << /F1 3 0 R >> >>', 'BT /F1 12 Tf 2 5 Td (Freigabe) Tj ET'),
            10 => '<< /Type /Page /Parent 2 0 R /Annots [12 0 R] >>',
            11 => '<< /Type /Page /Parent 2 0 R /Annots [13 0 R] >>',
            12 => '<< /Type /Annot /Subtype /Stamp /F 4 /Rect [50 50 70 150] /AP << /N 4 0 R >> >>',
            13 => '<< /Type /Annot /Subtype /Stamp /F 4 /Rect [300 200 340 400] /AP << /N 4 0 R >> >>',
        ]);
        $output = $this->file('inhalt');

        $this->assertTrue(PDFPageExtrasHelper::intoContent($source, $output, $notes));
        $this->assertSame([PdfToolNote::AnnotationsFlattened], $notes);
        $this->assertSame(['pages' => 2, 'annotations' => 0, 'hiddenLayers' => 0], PDFPageExtrasHelper::inspect($output));
        foreach ([1, 2] as $page) {
            $this->assertWords($source, $page, $output, $page, 1.0, 0.0, 0.0, ['Freigabe']);
        }
    }

    public function test_what_cannot_be_drawn_is_reported(): void {
        $source = PagesProbe::write($this->file('quelle'), [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 /MediaBox [0 0 400 400] >>',
            3 => '<< /Type /Page /Parent 2 0 R /Annots [4 0 R] >>',
            4 => '<< /Type /Annot /Subtype /Screen /F 4 /Rect [50 50 150 150] >>',
        ]);

        $this->assertSame(1, PDFPageHelper::nup($source, $this->file('blatt'), 1, 'a4', 0, 'auto', false, $notes));
        $this->assertSame([PdfToolNote::AnnotationsLost], $notes);
    }

    public function test_plain_files_stay_without_notes(): void {
        $source = PagesProbe::build($this->file('quelle'), ['outline', 'links']);

        $this->assertSame(['pages' => 3, 'annotations' => 3, 'hiddenLayers' => 0], PDFPageExtrasHelper::inspect($source));
        $this->assertFalse(PDFPageExtrasHelper::withoutHiddenLayers($source, $this->file('ebenen'), $notes));
        $this->assertFileDoesNotExist($this->file('ebenen'));
        // Verknüpfungen zeigen selbst nichts und fallen beim Einbetten ohne Hinweis weg
        $this->assertSame(1, PDFPageHelper::nup($source, $this->file('blatt'), 4, 'a4', 5, 'auto', false, $notes));
        $this->assertSame([], $notes);
        $this->assertNull(PDFPageExtrasHelper::inspect($this->file('fehlt')));
    }

    /**
     * Steht jedes Wort im Ergebnis dort, wo es nach Verkleinern und Verschieben
     * stehen muss?
     *
     * @param list<string>|null $words
     */
    private function assertWords(string $source, int $page, string $result, int $resultPage, float $scale, float $left, float $top, ?array $words = null): void {
        foreach ($words ?? array_map(static fn (string $word): string => sprintf($word, $page), self::VISIBLE) as $word) {
            $from = ExtrasProbe::wordAt($source, $page, $word);
            $to = ExtrasProbe::wordAt($result, $resultPage, $word);
            $this->assertNotNull($from, "$word steht nicht in der Quelle");
            $this->assertNotNull($to, "$word fehlt auf Seite $resultPage");
            $this->assertEqualsWithDelta($from[0] * $scale + $left, $to[0], 2.0, "$word: waagerecht");
            // Von MuPDF gezeichnete Felder setzen den Text etwas höher als poppler
            $this->assertEqualsWithDelta($from[1] * $scale + $top, $to[1], 3.0, "$word: senkrecht");
        }
    }

    private function assertHiddenIsGone(string $pdf): void {
        foreach (['Versteckt', ExtrasProbe::HIDDEN] as $word) {
            $this->assertFalse(PagesProbe::carries($pdf, $word), "$word steht noch in der Datei");
        }
        $this->assertSame(['annotations' => 0, 'hiddenLayers' => 0], array_slice(PDFPageExtrasHelper::inspect($pdf) ?? [], 1));
    }

    private function file(string $name): string {
        return "{$this->workDir}/{$name}.pdf";
    }
}
