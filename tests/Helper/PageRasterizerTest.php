<?php
/*
 * Created on   : Tue Dec 29 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PageRasterizerTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Helper\{PDFPageHelper, PageRasterizer, ParallelShell, RasterLimit, TesseractPageOcr};
use Tests\Contracts\BaseTestCase;

/**
 * Rastern in mehreren Abschnitten (0.47.0): dieselben Bilder unter denselben Namen
 * wie aus einem Lauf, jede Seite genau einmal, und kein Teilergebnis.
 */
final class PageRasterizerTest extends BaseTestCase {
    private string $dir = '';

    protected function setUp(): void {
        parent::setUp();
        if (PHP_OS_FAMILY === 'Windows' || !PdfProbe::toolsAvailable()) {
            $this->markTestSkipped('Ghostscript und poppler-utils werden gebraucht.');
        }
        $this->dir = sys_get_temp_dir() . '/pdftk-raster-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void {
        ParallelShell::configure(null);
        RasterLimit::reset();
        if ($this->dir !== '') {
            PdfProbe::removeDir($this->dir);
        }
        parent::tearDown();
    }

    public function test_seitenbilder_sind_dieselben_wie_aus_einem_lauf(): void {
        $pdf = PdfProbe::labelled($this, $this->dir, 12);

        foreach ([['png', 1, 0, false], ['jpeg', 3, 11, true]] as [$format, $first, $last, $cropBox]) {
            $hashes = [];
            foreach ([1, 4] as $processes) {
                ParallelShell::configure($processes);
                $files = PDFPageHelper::renderPages($pdf, "{$this->dir}/{$format}-{$processes}", $format, 40, $first, $last, cropBox: $cropBox);
                $hashes[$processes] = $this->hashes($files);
            }

            $this->assertCount($last === 0 ? 12 : 9, $hashes[1]);
            $this->assertSame($hashes[1], $hashes[4]);
        }
    }

    public function test_bilder_fuer_die_texterkennung_sind_dieselben_wie_aus_einem_lauf(): void {
        $pdf = PdfProbe::labelled($this, $this->dir, 11);

        $hashes = [];
        foreach ([1, 4] as $processes) {
            ParallelShell::configure($processes);
            mkdir("{$this->dir}/ocr-{$processes}");
            $pages = TesseractPageOcr::rasterize($pdf, "{$this->dir}/ocr-{$processes}", 40, $error);
            $this->assertNull($error);
            $this->assertSame(range(1, 11), array_keys($pages ?? []));
            $hashes[$processes] = $this->hashes(array_values($pages ?? []));
        }

        $this->assertSame('page-01.png', array_key_first($hashes[1]));
        $this->assertSame($hashes[1], $hashes[4]);
    }

    public function test_abschnitte_decken_jede_seite_genau_einmal(): void {
        $pdf = PdfProbe::labelled($this, $this->dir, 104);

        // Prozesse, erste und letzte Seite => Abschnitte
        foreach ([[1, 1, 40, 1], [2, 1, 40, 8], [4, 1, 7, 7], [4, 5, 104, 17], [4, 9, 9, 1]] as [$processes, $first, $last, $count]) {
            ParallelShell::configure($processes);
            $spans = [];
            $exitCode = PageRasterizer::run($pdf, 72, $first, $last, static function (int $from, int $to) use (&$spans): string {
                $spans[] = [$from, $to];

                return 'true';
            });

            $this->assertSame(0, $exitCode);
            $this->assertCount($count, $spans);
            $this->assertSame(range($first, $last), array_merge(...array_map(static fn (array $span): array => range($span[0], $span[1]), $spans)));
        }
    }

    /** Große Seiten nacheinander: Der Speicherbedarf bleibt der einer Seite an der Grenze */
    public function test_grosse_seiten_laufen_nicht_gleichzeitig(): void {
        $pdf = PdfProbe::labelled($this, $this->dir, 3);
        ParallelShell::configure(4);
        $spans = 0;
        $command = static function () use (&$spans): string {
            $spans++;

            return 'true';
        };

        RasterLimit::configure(600_000);
        PageRasterizer::run($pdf, 72, 1, 3, $command);
        $this->assertSame(1, $spans);
    }

    public function test_ein_gescheiterter_abschnitt_verwirft_den_lauf(): void {
        $pdf = PdfProbe::labelled($this, $this->dir, 3);
        ParallelShell::configure(4);

        $exitCode = PageRasterizer::run($pdf, 72, 1, 3, static fn (int $first): string => $first === 2 ? '(echo Seite defekt >&2; exit 3)' : 'true', $messages);

        $this->assertSame(3, $exitCode);
        $this->assertSame('Seite defekt', $messages);

        $this->assertSame(0, PageRasterizer::run($pdf, 72, 1, 3, static fn (): string => 'echo Hinweis >&2', $messages));
        $this->assertSame('', $messages);
        $this->assertNull(PageRasterizer::run($pdf, 72, 1, 3, static fn (): ?string => null));
    }

    /**
     * @param list<string> $files
     * @return array<string, string> Dateiname => Prüfsumme
     */
    private function hashes(array $files): array {
        $hashes = [];
        foreach ($files as $file) {
            $hashes[basename($file)] = (string) hash_file('sha256', $file);
        }

        return $hashes;
    }
}
