<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PackageArchiveTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;

/**
 * Was Composer den Verbrauchern ausliefert (`git archive`, .gitattributes):
 * alles, was zur Laufzeit und beim Deploy gelesen wird, aber keine Tests und
 * kein Entwicklerwerkzeug (Scan 25.12.2026 Q1-13).
 */
final class PackageArchiveTest extends TestCase {
    /** Hauptordner und Dateien, die das Paket ausmachen */
    private const SHIPPED = ['LICENSE', 'README.md', 'SECURITY.md', 'composer.json', 'config', 'data', 'scripts', 'src'];

    public function test_archive_ships_the_runtime_and_nothing_else(): void {
        $root = dirname(__DIR__);
        exec(sprintf('git -C %s archive --worktree-attributes HEAD 2>/dev/null | tar -t 2>/dev/null', escapeshellarg($root)), $archived);
        exec(sprintf('git -C %s ls-files 2>/dev/null', escapeshellarg($root)), $tracked);
        if ($archived === [] || $tracked === []) {
            $this->markTestSkipped('Kein Git-Checkout oder git/tar nicht verfügbar');
        }
        $archived = array_values(array_filter($archived, static fn (string $path): bool => !str_ends_with($path, '/')));

        $top = array_values(array_unique(array_map(static fn (string $path): string => explode('/', $path)[0], $archived)));
        sort($top);
        $this->assertSame(self::SHIPPED, $top);
        $this->assertSame(['scripts/install-tessdata.php'], array_values(array_filter($archived, static fn (string $path): bool => str_starts_with($path, 'scripts/'))));

        // src/, config/ und data/ (Schriften, MuPDF-Skripte, Sonde, Prüfsummen) vollständig
        $runtime = static fn (array $paths): array => array_values(array_filter($paths, static fn (string $path): bool => preg_match('~^(src|config|data)/~', $path) === 1));
        $this->assertSame([], array_values(array_diff($runtime($tracked), $archived)));
    }
}
