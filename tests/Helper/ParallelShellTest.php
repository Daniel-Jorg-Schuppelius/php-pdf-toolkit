<?php
/*
 * Created on   : Tue Oct 13 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ParallelShellTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Shell;
use PDFToolkit\Helper\ParallelShell;
use Symfony\Component\Process\Process;
use Tests\Contracts\BaseTestCase;

class ParallelShellTest extends BaseTestCase {
    protected function tearDown(): void {
        ParallelShell::configure(null);
        parent::tearDown();
    }

    public function test_grenze_der_anwendung_gilt_auch_gegen_den_aufrufer(): void {
        $this->requireUnix();
        $dir = sys_get_temp_dir() . '/parallel-shell-test-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        // Jeder Befehl zählt, wie viele gerade laufen, er selbst eingeschlossen
        $command = static fn (int $n): string => sprintf('touch %1$s/an-%2$d; sleep 0.15; ls %1$s | grep -c "^an-" > %1$s/zahl-%2$d; rm %1$s/an-%2$d', escapeshellarg($dir), $n);
        $peak = static function (?int $max) use ($dir, $command): int {
            ParallelShell::run(array_map($command, range(1, 4)), $max);

            return max(array_map(static fn (string $file): int => (int) file_get_contents($file), glob($dir . '/zahl-*') ?: ['']));
        };

        try {
            ParallelShell::configure(1);
            $this->assertSame(1, $peak(null));
            $this->assertSame(1, $peak(4));

            ParallelShell::configure(null);
            $this->assertGreaterThan(1, $peak(4));
        } finally {
            array_map(unlink(...), glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    public function test_grenze_unter_eins_zaehlt_als_eins(): void {
        $this->assertNull(ParallelShell::configuredLimit());
        ParallelShell::configure(0);
        $this->assertSame(1, ParallelShell::configuredLimit());
        ParallelShell::configure(6);
        $this->assertSame(6, ParallelShell::configuredLimit());
    }

    public function test_liefert_exit_codes_je_schluessel(): void {
        $this->requireUnix();

        $codes = ParallelShell::run(['eins' => 'exit 0', 'zwei' => 'exit 2', 'drei' => 'exit 3'], 2);

        ksort($codes);
        $this->assertSame(['drei' => 3, 'eins' => 0, 'zwei' => 2], $codes);
        $this->assertSame([], ParallelShell::run([]));
    }

    public function test_zeitgrenze_beendet_haengende_seite_samt_kindern(): void {
        $this->requireUnix();
        if (!is_dir('/proc/self') || !$this->hasGnuTimeout()) {
            $this->markTestSkipped('Braucht /proc und GNU timeout.');
        }
        $marker = sprintf('sleep %d.%04d', 40 + random_int(0, 9), random_int(0, 9999));
        $started = microtime(true);

        $codes = ParallelShell::run(['fertig' => 'exit 0', 'haengt' => "$marker | cat"], 2, 0.5);

        $this->assertSame(0, $codes['fertig']);
        $this->assertSame(Shell::EXIT_TIMEOUT, $codes['haengt']);
        $this->assertLessThan(3.0, microtime(true) - $started);

        $deadline = microtime(true) + 2.0;
        while ($this->processesWith($marker) !== [] && microtime(true) < $deadline) {
            usleep(20000);
        }
        $this->assertSame([], $this->processesWith($marker), 'Nach dem Abbruch darf nichts weiterlaufen.');
    }

    private function requireUnix(): void {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Die Befehle sind sh-Syntax.');
        }
    }

    private function hasGnuTimeout(): bool {
        $probe = new Process(['timeout', '--version']);
        $probe->run();

        return $probe->isSuccessful() && str_contains($probe->getOutput(), 'coreutils');
    }

    /**
     * @return list<string>
     */
    private function processesWith(string $marker): array {
        $found = [];
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $cmdline = @file_get_contents($file);
            if (is_string($cmdline) && str_contains(str_replace("\0", ' ', $cmdline), $marker)) {
                $found[] = $cmdline;
            }
        }

        return $found;
    }
}
