<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : OutputReplacementTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\FileSystem\Folder;
use CommonToolkit\Helper\Platform;
use PDFToolkit\Enums\PdfDecryptResult;
use PDFToolkit\Helper\{PDFCropHelper, PDFHelper, PDFMergeHelper, PDFOptimizeHelper, PDFPageHelper, PDFSanitizeHelper, PDFSecurityHelper, PDFSplitHelper};
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Contracts\BaseTestCase;

/**
 * Jede Methode mit einer Ausgabedatei: Nach einem Fehlschlag steht am Ziel, was
 * vorher dort stand, und ein Lauf ohne Ausgabe ist keiner mit Ergebnis.
 */
final class OutputReplacementTest extends BaseTestCase {
    private string $dir = '';

    protected function setUp(): void {
        parent::setUp();
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Die Stellvertreter sind sh-Skripte.');
        }
        if (!PdfProbe::toolsAvailable() || !PDFPageHelper::isAvailable()) {
            $this->markTestSkipped('Ghostscript, poppler oder mutool nicht verfügbar');
        }
        $this->dir = Folder::createTemp('output_replacement_');
    }

    protected function tearDown(): void {
        if ($this->dir !== '') {
            Folder::delete($this->dir, true);
        }
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function brokenTools(): array {
        // Schreibt in jede PDF der Befehlszeile außer der Quelle, wie ein abgebrochenes Werkzeug
        $half = 'for a; do p=${a#-sOutputFile=}; case "$p" in */quelle.pdf) ;; *.pdf) echo halb > "$p" ;; esac; done; ';

        return [
            'bricht mitten im Schreiben ab' => [$half . 'exit 1'],
            'meldet Erfolg, ohne zu schreiben' => ['echo 1'],
        ];
    }

    #[DataProvider('brokenTools')]
    public function test_failed_tool_leaves_the_target_as_it_was(string $script): void {
        mkdir("{$this->dir}/bin");
        mkdir("{$this->dir}/out");
        copy(PdfProbe::labelled($this, $this->dir, 2), "{$this->dir}/quelle.pdf");
        foreach (['gs', 'mutool', 'qpdf', 'pdfunite', 'pdftk', 'pdfseparate', 'ocrmypdf'] as $tool) {
            $this->standIn($tool, $script);
        }

        $process = new Process([PHP_BINARY, __DIR__ . '/../scripts/output_probe.php', "{$this->dir}/quelle.pdf", "{$this->dir}/out"], env: ['PATH' => "{$this->dir}/bin:" . getenv('PATH')], timeout: 300);
        $process->run();
        $lines = array_filter(explode("\n", $process->getOutput()), static fn (string $line): bool => str_starts_with($line, '{'));
        $this->assertNotSame([], $lines, $process->getOutput() . $process->getErrorOutput());
        $seen = json_decode((string) end($lines), true, 512, JSON_THROW_ON_ERROR);

        $this->assertCount(17, $seen);
        $this->assertSame(array_fill_keys(array_keys($seen), ['ok' => false, 'kept' => true, 'left' => false]), $seen);
    }

    /** Wer am Ort bearbeitet, nennt zweimal denselben Pfad. */
    public function test_source_may_be_the_target(): void {
        $pdf = PdfProbe::labelled($this, $this->dir, 2);
        $other = "{$this->dir}/andere.pdf";
        copy($pdf, $other);
        $work = "{$this->dir}/quelle.pdf";

        $steps = [
            'merge' => [static fn (): bool => PDFMergeHelper::merge([$work, $other], $work), 4],
            'cropToBox' => [static fn (): bool => PDFCropHelper::cropToBox($work, $work, 0, 0, 200, 200, 1), 1],
            'resizeToFit' => [static fn (): bool => PDFCropHelper::resizeToFit($work, $work, 300, 300), 2],
            'flatten' => [static fn (): bool => PDFSanitizeHelper::flatten($work, $work), 2],
            'encrypt' => [static fn (): bool => PDFSecurityHelper::encrypt($work, $work, '', 'besitzer'), 2],
            'decrypt' => [static fn (): bool => PDFSecurityHelper::decrypt($work, $work) === PdfDecryptResult::Ok, 2],
            'extractPages' => [static fn (): bool => PDFSplitHelper::extractPages($work, $work, 2, 2), 1],
            'arrange' => [static fn (): bool => PDFPageHelper::arrange($work, $work, [['page' => 2], ['page' => 1], ['page' => 2]]) !== null, 3],
            'clean' => [static fn (): bool => PDFOptimizeHelper::clean($work, $work), 2],
        ];
        foreach ($steps as $name => [$step, $pages]) {
            copy($pdf, $work);
            $this->assertTrue($step(), $name);
            $this->assertSame($pages, PDFHelper::getPageCount($work), $name);
        }
    }

    /** Das Ergebnis passt nicht mehr auf den Datenträger: Die Quelle, die zugleich Ziel ist, bleibt. */
    public function test_full_disk_does_not_destroy_the_merged_source(): void {
        $qpdf = Platform::findExecutable('qpdf');
        if ($qpdf === null) {
            $this->markTestSkipped('qpdf nicht verfügbar');
        }
        $source = PdfProbe::labelled($this, $this->dir, 2);
        copy($source, "{$this->dir}/q.pdf");
        $this->assertTrue(PDFMergeHelper::merge([$source, $source], "{$this->dir}/voll.pdf"));
        $blocks = intdiv((int) filesize("{$this->dir}/voll.pdf"), 512) - 1;

        // Nur PHP bekommt die Grenze; das Werkzeug schreibt in den Temp-Ordner, auf dem noch Platz ist
        mkdir("{$this->dir}/bin");
        $this->standIn('qpdf', 'ulimit -S -f unlimited; exec ' . escapeshellarg($qpdf) . ' "$@"');
        $process = new Process(['/bin/sh', '-c', 'trap "" XFSZ; ulimit -S -f ' . $blocks . '; exec "$@"', 'sh', PHP_BINARY, __DIR__ . '/../scripts/merge_probe.php', "{$this->dir}/q.pdf", "{$this->dir}/q.pdf", $source], env: ['PATH' => "{$this->dir}/bin:" . getenv('PATH')], timeout: 120);
        $process->run();

        $this->assertStringContainsString('{"ok":false,"notes":[]}', $process->getOutput(), $process->getErrorOutput());
        $this->assertFileEquals($source, "{$this->dir}/q.pdf");
    }

    public function test_page_images_come_complete_or_not_at_all(): void {
        $pdf = PdfProbe::labelled($this, $this->dir, 2);
        $out = "{$this->dir}/bilder";
        mkdir($out);
        // Rest eines früheren Laufs: gehört nicht zum Ergebnis und hindert es nicht
        touch("{$out}/page-9.png");

        $this->assertSame(["{$out}/page-1.png", "{$out}/page-2.png"], PDFPageHelper::renderPages($pdf, $out, dpi: 24));
        $this->assertSame(['page-1.png', 'page-2.png', 'page-9.png'], $this->names($out));

        mkdir("{$this->dir}/bin");
        $this->standIn('pdftoppm', 'for last; do :; done; echo halb > "$last-1.png"; exit 1');
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . '; echo count(PDFToolkit\Helper\PDFPageHelper::renderPages($argv[1], $argv[2])), " Bilder";';
        $process = new Process([PHP_BINARY, '-r', $code, $pdf, "{$this->dir}/neu"], env: ['PATH' => "{$this->dir}/bin:" . getenv('PATH')], timeout: 120);
        $process->run();
        $this->assertStringContainsString('0 Bilder', $process->getOutput(), $process->getErrorOutput());
        $this->assertSame([], $this->names("{$this->dir}/neu"));
    }

    private function standIn(string $tool, string $script): void {
        file_put_contents("{$this->dir}/bin/{$tool}", "#!/bin/sh\n{$script}\n");
        chmod("{$this->dir}/bin/{$tool}", 0755);
    }

    /** @return list<string> */
    private function names(string $dir): array {
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    }
}
