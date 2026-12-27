<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFMergeHelperTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Platform;
use PDFToolkit\Enums\PdfToolNote;
use PDFToolkit\Helper\{PDFMergeHelper, PDFPageExtrasHelper};
use Symfony\Component\Process\Process;
use Tests\Contracts\BaseTestCase;

/**
 * Beim Zusammenführen gingen Anmerkungen verloren, und Ausgeblendetes einer
 * späteren Datei wurde sichtbar (Nachscan 25.12.2026 N6-12, N6-11).
 */
final class PDFMergeHelperTest extends BaseTestCase {
    private string $workDir = '';

    protected function setUp(): void {
        parent::setUp();
        if (!PDFMergeHelper::isAvailable() || !PDFPageExtrasHelper::isAvailable() || !PdfProbe::toolsAvailable()) {
            $this->markTestSkipped('Werkzeug zum Zusammenführen, mutool oder poppler nicht verfügbar');
        }
        $this->workDir = sys_get_temp_dir() . '/pdftk-merge-' . bin2hex(random_bytes(6));
        mkdir($this->workDir . '/bin', 0700, true);
    }

    protected function tearDown(): void {
        if ($this->workDir !== '') {
            PdfProbe::removeDir($this->workDir);
        }
        parent::tearDown();
    }

    public function test_fields_stamps_and_links_of_every_file_survive(): void {
        $first = ExtrasProbe::build($this->file('eins'), 2);
        $second = PagesProbe::build($this->file('zwei'), ['links', 'note', 'form']);
        // /Type ist an einer Anmerkung freigestellt; pdfunite ließ solche Verknüpfungen zurück
        file_put_contents($second, str_replace('/Type /Annot /Subtype /Link', '            /Subtype /Link', (string) file_get_contents($second)));
        $expected = $this->annotations($first) + $this->annotations($second);
        $output = $this->file('zusammen');

        $this->assertTrue(PDFMergeHelper::merge([$first, $second], $output, $notes));

        $this->assertSame([], $notes);
        $this->assertSame(['pages' => 5, 'annotations' => $expected, 'hiddenLayers' => 0], PDFPageExtrasHelper::inspect($output));
        $this->assertNotNull(ExtrasProbe::wordAt($output, 2, 'Wert2'));
        $this->assertNotNull(ExtrasProbe::wordAt($output, 1, 'Stempel1'));
        $this->assertStringContainsString('VERTRAULICH Eintrag', PdfProbe::pageText($output, 4));
        $this->assertStringContainsString('Seite 3', PdfProbe::pageText($output, 5));
    }

    public function test_hidden_layers_do_not_become_visible(): void {
        $plain = ExtrasProbe::build($this->file('offen'), 1);
        $layered = ExtrasProbe::build($this->file('ebene'), 1, true);
        $output = $this->file('zusammen');

        // Die zweite Datei verliert ihre Ebenenangaben: Der Text fällt vorher weg
        $this->assertTrue(PDFMergeHelper::merge([$plain, $layered], $output, $notes));
        $this->assertSame([PdfToolNote::HiddenLayersRemoved], $notes);
        $this->assertFalse(PagesProbe::carries($output, ExtrasProbe::HIDDEN));
        $this->assertNotNull(ExtrasProbe::wordAt($output, 2, 'Wert1'));

        // Die Angaben der ersten gelten weiter: Der Text bleibt, ausgeblendet
        $this->assertTrue(PDFMergeHelper::merge([$layered, $plain], $output, $notes));
        $this->assertSame([], $notes);
        $this->assertSame(1, PDFPageExtrasHelper::inspect($output)['hiddenLayers'] ?? null);
        $this->assertNull(ExtrasProbe::wordAt($output, 1, ExtrasProbe::HIDDEN));
    }

    public function test_an_unwritable_target_is_a_failure(): void {
        $source = ExtrasProbe::build($this->file('eins'), 1);

        $this->assertFalse(PDFMergeHelper::merge([$source, $source], $this->workDir . '/fehlt/ziel.pdf'));
        $this->assertFalse(PDFMergeHelper::merge([$source], $this->file('ziel')));
        $this->assertFalse(PDFMergeHelper::merge([$source, $this->file('fehlt')], $this->file('ziel')));
        $this->assertFileDoesNotExist($this->file('ziel'));
    }

    /**
     * Ein Werkzeug meldet Erfolg und lässt etwas weg: Das nächste übernimmt,
     * und erst wenn keines alles bringt, steht es im Hinweis.
     */
    public function test_a_lossy_tool_hands_over_to_the_next(): void {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Die Stellvertreter sind sh-Skripte.');
        }
        $qpdf = Platform::findExecutable('qpdf');
        $mutool = Platform::findExecutable('mutool');
        if ($qpdf === null || $mutool === null) {
            $this->markTestSkipped('qpdf oder mutool nicht verfügbar');
        }
        $plain = ExtrasProbe::build($this->file('eins'), 1);
        $layered = ExtrasProbe::build($this->file('ebene'), 1, true);
        // Verliert Anmerkungen und Ebenen und endet mit 0
        $lossy = 'for last; do :; done; files=""; for a; do [ "$a" = "$last" ] || files="$files $a"; done; exec ' . escapeshellarg($mutool) . ' merge -o "$last" $files';
        $this->standIn('qpdf', 'exit 2');
        $this->standIn('pdfunite', $lossy);
        $this->standIn('pdftk', 'exec ' . escapeshellarg($qpdf) . ' "$1" --pages . 1-z "$2" 1-z -- "$5"');

        $output = $this->file('zusammen');
        $this->assertSame(['ok' => true, 'notes' => []], $this->merge($output, $plain, $plain));
        $this->assertSame(8, $this->annotations($output));
        $this->assertSame(['ok' => true, 'notes' => []], $this->merge($output, $layered, $plain));
        $this->assertSame(1, PDFPageExtrasHelper::inspect($output)['hiddenLayers'] ?? null);

        $this->standIn('pdftk', 'exit 1');
        $this->assertSame(['ok' => true, 'notes' => ['annotations-lost']], $this->merge($output, $plain, $plain));
        $this->assertSame(2, PdfProbe::pageCount($output));
        // Ausgeblendetes sichtbar zu machen ist schlimmer als kein Ergebnis
        $this->assertSame(['ok' => false, 'notes' => []], $this->merge($this->file('sichtbar'), $layered, $plain));
        $this->assertFileDoesNotExist($this->file('sichtbar'));
    }

    /** @return array{ok: bool, notes: list<string>} */
    private function merge(string $output, string ...$inputs): array {
        $process = new Process([PHP_BINARY, __DIR__ . '/../scripts/merge_probe.php', $output, ...array_values($inputs)], env: ['PATH' => $this->workDir . '/bin:' . getenv('PATH')], timeout: 120);
        $process->run();
        $lines = array_filter(explode("\n", trim($process->getOutput())), static fn (string $line): bool => str_starts_with($line, '{'));
        $this->assertNotSame([], $lines, $process->getOutput() . $process->getErrorOutput());

        return json_decode((string) end($lines), true, 512, JSON_THROW_ON_ERROR);
    }

    private function standIn(string $tool, string $script): void {
        file_put_contents("{$this->workDir}/bin/{$tool}", "#!/bin/sh\n{$script}\n");
        chmod("{$this->workDir}/bin/{$tool}", 0755);
    }

    private function annotations(string $pdf): int {
        $extras = PDFPageExtrasHelper::inspect($pdf);
        $this->assertNotNull($extras);

        return $extras['annotations'];
    }

    private function file(string $name): string {
        return "{$this->workDir}/{$name}.pdf";
    }
}
