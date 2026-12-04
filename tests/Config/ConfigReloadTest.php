<?php
/*
 * Created on   : Fri Dec 04 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ConfigReloadTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Config;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use PDFToolkit\Config\Config;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

final class ConfigReloadTest extends TestCase {
    private string $dir = '';

    protected function setUp(): void {
        $this->dir = sys_get_temp_dir() . '/pdftoolkit-config-reload-' . bin2hex(random_bytes(6));
        Folder::create($this->dir);
    }

    protected function tearDown(): void {
        if ($this->dir !== '' && Folder::exists($this->dir)) {
            Folder::delete($this->dir, true);
        }
    }

    public function test_verzeichnis_ohne_json_laedt_nichts_nach(): void {
        Config::getInstance()->reload($this->dir);

        $this->assertNotNull(Config::getInstance()->getConfig('PDFSettings', 'pdftoppm_dpi'));
    }

    /**
     * glob() liefert false statt einer Liste, wenn alle Treffer ausserhalb von
     * open_basedir liegen (hier: ein Verweis auf eine Systemdatei). Vorher
     * scheiterte reload() daran mit einem TypeError aus dem ConfigLoader.
     * Eigener Prozess: open_basedir laesst sich nicht wieder lockern.
     */
    public function test_unlesbares_verzeichnis_ist_eine_klare_ausnahme(): void {
        if (PHP_OS_FAMILY === 'Windows' || !File::exists('/etc/passwd')) {
            $this->markTestSkipped('Braucht einen Verweis auf eine Datei ausserhalb von open_basedir');
        }
        symlink('/etc/passwd', $this->dir . '/aussen.json');

        $process = new Process([PHP_BINARY, dirname(__DIR__) . '/scripts/config_reload_probe.php', $this->dir], null, null, null, 60.0);
        $process->run();

        $lines = preg_split('/\R/', trim($process->getOutput())) ?: [];
        $result = json_decode((string) end($lines), true);
        $this->assertIsArray($result, "Probe ohne JSON-Ergebnis (Exit {$process->getExitCode()}): " . $process->getOutput() . $process->getErrorOutput());
        $this->assertSame(RuntimeException::class, $result['class'], (string) $result['message']);
        $this->assertStringStartsWith('Konfigurationsverzeichnis nicht lesbar', (string) $result['message']);
    }
}
