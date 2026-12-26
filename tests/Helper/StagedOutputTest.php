<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : StagedOutputTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\FileSystem\Folder;
use PDFToolkit\Helper\StagedOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Contracts\BaseTestCase;

final class StagedOutputTest extends BaseTestCase {
    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        $this->dir = Folder::createTemp('staged_output_test_');
    }

    protected function tearDown(): void {
        chmod($this->dir, 0700);
        Folder::delete($this->dir, true);
        parent::tearDown();
    }

    public function test_result_replaces_the_target(): void {
        $target = "{$this->dir}/ziel.pdf";
        file_put_contents($target, 'alt');
        chmod($target, 0640);
        $seen = null;

        $this->assertTrue(StagedOutput::write($target, static function (string $work) use (&$seen): bool {
            $seen = $work;

            return !file_exists($work) && file_put_contents($work, 'neu') === 3;
        }));

        $this->assertStringEndsWith('.pdf', (string) $seen, 'Manche Werkzeuge lesen das Format aus der Endung');
        $this->assertStringEqualsFile($target, 'neu');
        $this->assertSame(0640, fileperms($target) & 0777, 'Die Rechte der ersetzten Datei bleiben');
        $this->assertDirectoryDoesNotExist(dirname((string) $seen));
        $this->assertSame(['ziel.pdf'], $this->names());
    }

    public function test_new_target_gets_the_usual_permissions(): void {
        $before = umask(0027);
        try {
            $this->assertTrue(StagedOutput::write("{$this->dir}/neu.pdf", static fn (string $work): bool => file_put_contents($work, 'neu') === 3));
        } finally {
            umask($before);
        }

        $this->assertSame(0640, fileperms("{$this->dir}/neu.pdf") & 0777);
    }

    /** @return array<string, array{callable(string): bool}> */
    public static function failures(): array {
        return [
            'halbe Ausgabe' => [static function (string $work): bool {
                file_put_contents($work, 'halb');

                return false;
            }],
            'nichts geschrieben' => [static fn (string $work): bool => true],
            'leere Datei' => [static fn (string $work): bool => touch($work)],
        ];
    }

    /** @param callable(string): bool $build */
    #[DataProvider('failures')]
    public function test_failure_leaves_the_target_alone(callable $build): void {
        $target = "{$this->dir}/ziel.pdf";
        $this->assertFalse(StagedOutput::write($target, $build));
        $this->assertSame([], $this->names());

        file_put_contents($target, 'alt');
        $this->assertFalse(StagedOutput::write($target, $build));
        $this->assertStringEqualsFile($target, 'alt');
        $this->assertSame(['ziel.pdf'], $this->names());
    }

    public function test_exception_removes_the_work_directory(): void {
        $seen = '';
        try {
            StagedOutput::write("{$this->dir}/ziel.pdf", static function (string $work) use (&$seen): bool {
                $seen = $work;
                file_put_contents($work, 'halb');

                throw new RuntimeException('Abbruch');
            });
            $this->fail('Die Ausnahme gehört dem Aufrufer');
        } catch (RuntimeException) {
            $this->assertDirectoryDoesNotExist(dirname($seen));
            $this->assertSame([], $this->names());
        }
    }

    public function test_link_keeps_pointing_to_the_written_file(): void {
        file_put_contents("{$this->dir}/datei.pdf", 'alt');
        symlink("{$this->dir}/datei.pdf", "{$this->dir}/link.pdf");

        $this->assertTrue(StagedOutput::write("{$this->dir}/link.pdf", static fn (string $work): bool => file_put_contents($work, 'neu') === 3));
        $this->assertTrue(is_link("{$this->dir}/link.pdf"));
        $this->assertStringEqualsFile("{$this->dir}/datei.pdf", 'neu');
    }

    public function test_pipe_is_not_replaced_by_a_file(): void {
        (new Process(['mkfifo', "{$this->dir}/ausgabe"]))->mustRun();
        // Lesend und schreibend geöffnet blockiert weder das Öffnen noch das Schreiben
        $reader = fopen("{$this->dir}/ausgabe", 'r+');
        $this->assertNotFalse($reader);

        $this->assertTrue(StagedOutput::write("{$this->dir}/ausgabe", static fn (string $work): bool => file_put_contents($work, 'neu') === 3));
        $this->assertSame('neu', fread($reader, 3));
        $this->assertSame('fifo', filetype("{$this->dir}/ausgabe"));
        fclose($reader);
    }

    public function test_existing_file_in_a_read_only_directory_is_overwritten(): void {
        file_put_contents("{$this->dir}/ziel.pdf", 'alt');
        chmod($this->dir, 0500);
        if (is_writable($this->dir)) {
            $this->markTestSkipped('Root darf in jeden Ordner schreiben');
        }

        $this->assertTrue(StagedOutput::write("{$this->dir}/ziel.pdf", static fn (string $work): bool => file_put_contents($work, 'neu') === 3));
        $this->assertStringEqualsFile("{$this->dir}/ziel.pdf", 'neu');
        $this->assertFalse(StagedOutput::write("{$this->dir}/anderes.pdf", static fn (string $work): bool => file_put_contents($work, 'neu') === 3));
    }

    /**
     * Voller Datenträger, nachgestellt mit einer Obergrenze je Datei: Der letzte
     * Block passt nur zum Teil, das Schreiben meldet dafür keinen Fehler.
     */
    public function test_full_disk_keeps_the_original(): void {
        file_put_contents("{$this->dir}/fertig.pdf", str_repeat('x', 3 * 8192 + 4000));
        $target = "{$this->dir}/ziel.pdf";
        file_put_contents($target, 'alt');

        $process = new Process(['/bin/sh', '-c', 'trap "" XFSZ; ulimit -S -f 52; exec "$@"', 'sh', PHP_BINARY, __DIR__ . '/../scripts/staged_output_probe.php', "{$this->dir}/fertig.pdf", $target], timeout: 60);
        $process->run();

        $this->assertStringContainsString('{"ok":false}', $process->getOutput(), $process->getErrorOutput());
        $this->assertStringEqualsFile($target, 'alt');
        $this->assertSame(['fertig.pdf', 'ziel.pdf'], $this->names());
    }

    /** @return list<string> */
    private function names(): array {
        return array_values(array_diff(scandir($this->dir) ?: [], ['.', '..']));
    }
}
