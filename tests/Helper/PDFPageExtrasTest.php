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
use PDFToolkit\Helper\{PDFCropHelper, PDFPageExtrasHelper, PDFPageHelper, PDFSplitHelper};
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

    #[DataProvider('sources')]
    public function test_extracted_pages_keep_fields_stamps_and_hidden_state(bool $drawn): void {
        $source = ExtrasProbe::build($this->file('quelle'), 3, true, $drawn);
        $output = $this->file('teil');

        $this->assertTrue(PDFSplitHelper::extractPages($source, $output, 1, 2, $notes));

        $this->assertSame([], $notes);
        // Je Seite Feld, Stempel und ausgeblendeter Kommentar; auf Seite 1 dazu die Verknüpfung auf Seite 2
        $this->assertSame(['pages' => 2, 'annotations' => 7, 'hiddenLayers' => 1], PDFPageExtrasHelper::inspect($output));
        foreach ([1, 2] as $page) {
            $this->assertWords($source, $page, $output, $page, 1.0, 0.0, 0.0);
        }
        $this->assertNull(ExtrasProbe::wordAt($output, 1, ExtrasProbe::HIDDEN), 'Die Ebene bleibt ausgeblendet');
        foreach (['Seite 3', 'Wert3', 'Stempel3', 'feld3'] as $gone) {
            $this->assertFalse(PagesProbe::carries($output, $gone), "$gone gehört nicht zum Teil");
        }
        $this->assertStringContainsString('feld2', PagesProbe::everything($output), 'Das Feld bleibt ausfüllbar');
    }

    public function test_extracted_pages_keep_their_bookmarks_and_targets(): void {
        $source = PagesProbe::build($this->file('quelle'), ['outline', 'dests', 'links', 'form', 'note', 'struct', 'openaction', 'shared-resources']);
        file_put_contents($source, str_replace('/Root 1 0 R >>', '/Root 1 0 R /Info << /Title (Gesamtakte) >> >>', (string) file_get_contents($source)));
        $output = $this->file('teil');

        $this->assertTrue(PDFSplitHelper::extractPageSet($source, $output, [3, 1], $notes));

        $this->assertSame([], $notes);
        $this->assertSame(2, PdfProbe::pageCount($output));
        $this->assertStringContainsString('Seite 3', PdfProbe::pageText($output, 1));
        $this->assertStringContainsString('Briefkopf', PdfProbe::pageText($output, 2));
        $outline = PdfProbe::outline($output);
        $this->assertStringContainsString('Kapitel 1', $outline);
        $this->assertStringContainsString('Kapitel 3', $outline);
        $this->assertStringContainsString('Ziel 3', PagesProbe::everything($output));
        $this->assertFalse(PagesProbe::carries($output), 'Von Seite 2 bleibt nichts, auch kein Lesezeichen');
        $this->assertFalse(PagesProbe::carries($output, 'Gesamtakte'), 'Dokumentangaben der Quelle gehören nicht zum Teil');
        $this->assertSame(0, PagesProbe::strayPages($output));
    }

    /**
     * Seiten mit gemeinsamen direkten Wörterbüchern: Beim Neuzählen zeigten die
     * Verweise darin danach auf fremde Objekte.
     */
    public function test_extracted_pages_keep_shared_resources_intact(): void {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [10 0 R 11 0 R 12 0 R] /Count 3 /MediaBox [0 0 400 400] >>',
            20 => '<< /ProcSet [/PDF /Text] /Font << /F1 30 0 R /F2 31 0 R >> /ExtGState << /GS1 32 0 R >> >>',
            30 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            31 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
            32 => '<< /Type /ExtGState /ca 1 >>',
        ];
        foreach ([1, 2, 3] as $page) {
            $objects[9 + $page] = sprintf('<< /Type /Page /Parent 2 0 R /Resources 20 0 R /Contents %d 0 R /Annots [%d 0 R] >>', 12 + $page, 15 + $page);
            $objects[12 + $page] = PagesProbe::stream('', "/GS1 gs BT /F1 12 Tf 40 360 Td (Blatt$page) Tj ET BT /F2 12 Tf 40 330 Td (Betrag$page) Tj ET");
            $objects[15 + $page] = '<< /Type /Annot /Subtype /Link /Rect [40 355 100 375] /Border [0 0 0] /A << /S /URI /URI (https://example.org/) >> >>';
        }
        $source = PagesProbe::write($this->file('quelle'), $objects);
        $output = $this->file('teil');

        $this->assertTrue(PDFSplitHelper::extractPages($source, $output, 2, 3));

        foreach ([1, 2] as $page) {
            foreach (['F1' => 'Helvetica', 'F2' => 'Courier'] as $font => $name) {
                $this->assertStringContainsString($name, PdfProbe::object($output, "pages/$page/Resources/Font/$font"));
            }
            $this->assertStringContainsString('ExtGState', PdfProbe::object($output, "pages/$page/Resources/ExtGState/GS1"));
            $this->assertWords($source, $page + 1, $output, $page, 1.0, 0.0, 0.0, ['Blatt' . ($page + 1), 'Betrag' . ($page + 1)]);
        }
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
