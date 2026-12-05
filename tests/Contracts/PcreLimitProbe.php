<?php
/*
 * Created on   : Fri Dec 04 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PcreLimitProbe.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Contracts;

use Symfony\Component\Process\Process;

/**
 * Fuehrt einen Fall aus tests/scripts/pcre_limit_probe.php in einem frischen
 * PHP-Prozess aus, in dem jedes Muster mit Wiederholung oder Alternative an
 * der PCRE-Grenze scheitert (preg_* liefert false bzw. null).
 */
trait PcreLimitProbe {
    /** @return array{result: mixed, class: ?string, message: ?string} */
    private function underExhaustedPcreLimit(string $case): array {
        $process = new Process([
            PHP_BINARY,
            '-d', 'pcre.jit=0',
            '-d', 'pcre.backtrack_limit=1',
            '-d', 'pcre.recursion_limit=1',
            dirname(__DIR__) . '/scripts/pcre_limit_probe.php',
            $case,
        ], null, null, null, 60.0);
        $process->run();

        $lines = explode("\n", trim($process->getOutput()));
        $decoded = json_decode((string) end($lines), true);
        $this->assertIsArray($decoded, "Probe ohne JSON-Ergebnis (Exit {$process->getExitCode()}): " . $process->getOutput() . $process->getErrorOutput());

        return ['result' => $decoded['result'] ?? null, 'class' => $decoded['class'] ?? null, 'message' => $decoded['message'] ?? null];
    }
}
