<?php
/*
 * Created on   : Thu Dec 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFHelperContentOrderTextTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Config\Config;
use PDFToolkit\Helper\PDFHelper;
use Tests\Contracts\BaseTestCase;

/**
 * Text in Content-Stream-Reihenfolge (`pdftotext -raw`, seit 0.34.0; vorher im
 * Core von ckonverter). Die Arbeitsdatei traegt Dokumenttext: sie darf weder
 * nach Erfolg noch nach einem Fehlschlag liegen bleiben. Gezaehlt wird in einem
 * Kindprozess mit eigenem TMPDIR - im gemeinsamen Temp-Ordner legen parallele
 * Laeufe laufend eigene pdftotext-Dateien an.
 */
final class PDFHelperContentOrderTextTest extends BaseTestCase {
    private const SAMPLE_PDF = __DIR__ . '/../../.samples/PDF/test-text.pdf';

    private string $workDir;

    protected function setUp(): void {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/pdf-content-order-test-' . bin2hex(random_bytes(6));
        mkdir($this->workDir . '/tmp', 0700, true);
    }

    protected function tearDown(): void {
        if (isset($this->workDir) && is_dir($this->workDir)) {
            PdfProbe::removeDir($this->workDir);
        }
    }

    public function test_der_schluessel_meint_wirklich_raw(): void {
        $config = json_decode((string) file_get_contents(__DIR__ . '/../../config/executables.json'), true);
        $entry = $config['shellExecutables'][PDFHelper::CONTENT_ORDER_COMMAND] ?? null;

        $this->assertIsArray($entry);
        $this->assertSame('pdftotext', $entry['path']);
        $this->assertContains('-raw', $entry['arguments']);
        $this->assertNotContains('-raw', $config['shellExecutables']['pdftotext-raw']['arguments'], 'pdftotext-raw bleibt der Standardmodus');
    }

    public function test_text_kommt_und_keine_arbeitsdatei_bleibt(): void {
        $this->requireTool();

        [$result, $left] = $this->inOwnTemp(self::SAMPLE_PDF);

        $this->assertStringStartsWith('TEXT:', $result);
        $this->assertGreaterThan(5, (int) substr($result, 5));
        $this->assertSame([], $left, 'Die Arbeitsdatei traegt Dokumenttext und muss weg sein');
    }

    public function test_kein_pdf_kein_text_und_keine_arbeitsdatei(): void {
        $this->requireTool();
        $noPdf = $this->workDir . '/kein.pdf';
        file_put_contents($noPdf, 'kein PDF');

        [$result, $left] = $this->inOwnTemp($noPdf);

        $this->assertSame('NULL', $result);
        $this->assertSame([], $left, 'Auch nach einem Fehlschlag bleibt nichts liegen');
    }

    public function test_fehlende_datei(): void {
        $this->assertNull(PDFHelper::contentOrderText(''));
        $this->assertNull(PDFHelper::contentOrderText($this->workDir . '/gibt-es-nicht.pdf'));
    }

    private function requireTool(): void {
        if (!Config::getInstance()->isExecutableAvailable(PDFHelper::CONTENT_ORDER_COMMAND)) {
            $this->markTestSkipped('pdftotext fehlt');
        }
    }

    /**
     * Ruft contentOrderText() in einem Kindprozess mit TMPDIR = eigenem, leerem Ordner.
     *
     * @return array{0: string, 1: list<string>} Ergebnis ("TEXT:<Laenge>" oder "NULL") und was im Temp-Ordner blieb
     */
    private function inOwnTemp(string $pdf): array {
        $script = $this->workDir . '/probe.php';
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . '$t = PDFToolkit\Helper\PDFHelper::contentOrderText($argv[1]);' . "\n"
            . 'echo $t === null ? "NULL" : "TEXT:" . strlen($t);' . "\n");
        $tmp = $this->workDir . '/tmp';
        $output = [];
        $code = 0;
        exec(sprintf('TMPDIR=%s %s %s %s 2>/dev/null', escapeshellarg($tmp), escapeshellarg(PHP_BINARY), escapeshellarg($script), escapeshellarg($pdf)), $output, $code);
        $this->assertSame(0, $code, 'Kindprozess gescheitert');

        return [trim((string) end($output)), array_values(array_diff(scandir($tmp) ?: [], ['.', '..']))];
    }
}
