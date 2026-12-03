<?php
/*
 * Created on   : Thu Dec 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TesseractDataDownloadTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Helper\TesseractDataHelper;
use ReflectionProperty;
use Tests\Contracts\BaseTestCase;

/**
 * Nachladen der Sprachdaten (Scan 03.12.2026, S4-05): fester Commit, Pruefsumme
 * je Datei, Ziel nur das konfigurierte Datenverzeichnis - nie das Verzeichnis des
 * Pakets. Laeuft ohne Netz: der Download ist durch eine Attrappe ersetzt.
 */
final class TesseractDataDownloadTest extends BaseTestCase {
    private const COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $workDir;

    /** @var list<string> Adressen, die die Attrappe gesehen hat */
    private array $requested = [];

    protected function setUp(): void {
        parent::setUp();
        TesseractDataHelper::reset();
        $this->workDir = sys_get_temp_dir() . '/tessdata-download-' . bin2hex(random_bytes(6));
        $this->requested = [];
    }

    protected function tearDown(): void {
        TesseractDataHelper::reset();
        if (is_dir($this->workDir)) {
            PdfProbe::removeDir($this->workDir);
        }
    }

    public function test_table_pins_a_commit_and_knows_every_supported_language(): void {
        $table = TesseractDataHelper::checksums();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $table['commit']);
        foreach (TesseractDataHelper::SUPPORTED_LANGUAGES as $language) {
            $this->assertArrayHasKey($language . '.traineddata', $table['files'], "Pruefsumme fuer $language");
            $this->assertGreaterThan(1024 * 1024, $table['files'][$language . '.traineddata']['size']);
        }
    }

    public function test_download_comes_from_the_pinned_commit_and_is_kept_when_the_checksum_matches(): void {
        $this->useTable(['fra' => 'bonjour', 'osd' => 'osd-daten']);
        $this->serve(['fra' => 'bonjour', 'osd' => 'osd-daten']);

        $this->assertTrue(TesseractDataHelper::ensureTrainedData($this->workDir, 'fra'));

        $this->assertSame('bonjour', file_get_contents($this->workDir . '/fra.traineddata'));
        $this->assertContains('https://raw.githubusercontent.com/tesseract-ocr/tessdata/' . self::COMMIT . '/fra.traineddata', $this->requested);
        foreach ($this->requested as $url) {
            $this->assertStringNotContainsString('/main/', $url);
        }
        $this->assertSame([], glob($this->workDir . '/*.part') ?: [], 'keine Teildatei bleibt liegen');
    }

    public function test_download_with_wrong_content_is_discarded(): void {
        $this->useTable(['fra' => 'bonjour', 'osd' => 'osd-daten']);
        // Gleiche Laenge, anderer Inhalt: nur die Pruefsumme faellt auf
        $this->serve(['fra' => 'BONJOUR', 'osd' => 'osd-daten']);

        $this->assertFalse(TesseractDataHelper::ensureTrainedData($this->workDir, 'fra'));

        $this->assertFileDoesNotExist($this->workDir . '/fra.traineddata');
        $this->assertSame([], glob($this->workDir . '/*.part') ?: [], 'keine Teildatei bleibt liegen');
    }

    public function test_download_with_wrong_size_is_discarded(): void {
        $this->useTable(['fra' => 'bonjour', 'osd' => 'osd-daten']);
        $this->serve(['fra' => 'bonjour und mehr', 'osd' => 'osd-daten']);

        $this->assertFalse(TesseractDataHelper::ensureTrainedData($this->workDir, 'fra'));
        $this->assertFileDoesNotExist($this->workDir . '/fra.traineddata');
    }

    public function test_no_download_without_a_known_checksum(): void {
        $this->useTable(['osd' => 'osd-daten']);
        $this->serve(['fra' => 'bonjour', 'osd' => 'osd-daten']);

        $this->assertFalse(TesseractDataHelper::ensureTrainedData($this->workDir, 'fra'));

        $this->assertFileDoesNotExist($this->workDir . '/fra.traineddata');
        foreach ($this->requested as $url) {
            $this->assertStringNotContainsString('fra.traineddata', $url, 'ohne Pruefsumme wird nicht einmal angefragt');
        }
    }

    public function test_no_download_when_the_caller_forbids_it(): void {
        $this->useTable(['fra' => 'bonjour', 'osd' => 'osd-daten']);
        $this->serve(['fra' => 'bonjour', 'osd' => 'osd-daten']);

        $this->assertFalse(TesseractDataHelper::ensureTrainedData($this->workDir, 'fra', false));
        $this->assertNotContains('https://raw.githubusercontent.com/tesseract-ocr/tessdata/' . self::COMMIT . '/fra.traineddata', $this->requested);
    }

    /**
     * Ohne konfiguriertes Datenverzeichnis wird zur Laufzeit nichts geladen: das
     * Verzeichnis des Pakets liegt auf Servern unter vendor/.
     */
    public function test_runtime_never_downloads_into_the_package_directory(): void {
        $bundled = TesseractDataHelper::getLocalDataPath();
        if (is_file($bundled . '/ukr.traineddata')) {
            $this->markTestSkipped('ukr liegt bereits im Verzeichnis des Pakets');
        }
        $this->useTable(['ukr' => 'pryvit', 'osd' => 'osd-daten']);
        $this->serve(['ukr' => 'pryvit', 'osd' => 'osd-daten']);
        $before = glob($bundled . '/*') ?: [];

        $this->assertNull(TesseractDataHelper::configuredDataPath());
        $this->assertNull(TesseractDataHelper::getUsableDataPath('ukr'));

        $this->assertSame([], $this->requested, 'kein Download ohne Datenverzeichnis');
        $this->assertSame($before, glob($bundled . '/*') ?: [], 'Verzeichnis des Pakets unveraendert');
    }

    public function test_runtime_downloads_into_the_configured_data_directory(): void {
        $this->useTable(['ukr' => 'pryvit', 'osd' => 'osd-daten', 'deu' => 'deu-daten', 'eng' => 'eng-daten']);
        $this->serve(['ukr' => 'pryvit', 'osd' => 'osd-daten', 'deu' => 'deu-daten', 'eng' => 'eng-daten']);
        TesseractDataHelper::configure(dataPath: $this->workDir);

        $this->assertSame($this->workDir, TesseractDataHelper::configuredDataPath());
        $this->assertSame($this->workDir, TesseractDataHelper::getUsableDataPath('ukr'));

        $this->assertSame('pryvit', file_get_contents($this->workDir . '/ukr.traineddata'));
        $this->assertFileExists($this->workDir . '/osd.traineddata');
        $this->assertTrue(TesseractDataHelper::hasConfigs($this->workDir), 'Datenverzeichnis traegt configs/');
    }

    public function test_runtime_download_can_be_switched_off(): void {
        $bundled = TesseractDataHelper::getLocalDataPath();
        if (is_file($bundled . '/ukr.traineddata')) {
            $this->markTestSkipped('ukr liegt bereits im Verzeichnis des Pakets');
        }
        $this->useTable(['ukr' => 'pryvit', 'osd' => 'osd-daten']);
        $this->serve(['ukr' => 'pryvit', 'osd' => 'osd-daten']);
        TesseractDataHelper::configure(dataPath: $this->workDir, download: false);

        $this->assertFalse(TesseractDataHelper::isDownloadEnabled());
        $this->assertNull(TesseractDataHelper::getUsableDataPath('ukr'));

        $this->assertSame([], $this->requested);
        $this->assertFileDoesNotExist($this->workDir . '/ukr.traineddata');
    }

    /**
     * Setzt eine Tabelle mit den Pruefsummen der genannten Inhalte.
     *
     * @param array<string, string> $contents Sprachcode => Inhalt
     */
    private function useTable(array $contents): void {
        $files = [];
        foreach ($contents as $language => $content) {
            $files[$language . '.traineddata'] = ['size' => strlen($content), 'sha256' => hash('sha256', $content)];
        }
        (new ReflectionProperty(TesseractDataHelper::class, 'checksums'))->setValue(null, ['commit' => self::COMMIT, 'files' => $files]);
    }

    /**
     * Attrappe fuer den Download: liefert je Sprachcode den genannten Inhalt.
     *
     * @param array<string, string> $contents Sprachcode => Inhalt
     */
    private function serve(array $contents): void {
        TesseractDataHelper::setDownloader(function (string $url, string $target) use ($contents): int|false {
            $this->requested[] = $url;
            $language = basename($url, '.traineddata');
            if (!isset($contents[$language])) {
                return false;
            }

            return file_put_contents($target, $contents[$language]);
        });
    }
}
