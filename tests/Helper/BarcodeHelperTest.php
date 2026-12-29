<?php
/*
 * Created on   : Sat Oct 18 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : BarcodeHelperTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\Platform;
use PDFToolkit\Helper\{BarcodeHelper, PDFPageHelper};
use Symfony\Component\Process\Process;
use Tests\Contracts\BaseTestCase;

/**
 * Strichcodes lesen (zbarimg): auf einem Bild und auf den Seiten einer PDF.
 * Den Code zeichnet {@see BarcodeProbe} (Code 39) mit GD.
 */
final class BarcodeHelperTest extends BaseTestCase {
    private string $workDir;

    protected function setUp(): void {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/barcode-test-' . bin2hex(random_bytes(6));
        mkdir($this->workDir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->workDir) && is_dir($this->workDir)) {
            PdfProbe::removeDir($this->workDir);
        }
    }

    private function requireZbar(): void {
        if (!BarcodeHelper::isAvailable()) {
            $this->markTestSkipped('zbarimg (zbar-tools) nicht verfügbar');
        }
    }

    public function test_parse_xml_reads_type_and_data(): void {
        $xml = '<barcodes xmlns="http://zbar.sourceforge.net/2008/barcode"><source href="x.png"><index num="0">'
            . '<symbol type="CODE-39" quality="63"><data><![CDATA[TRENN 0815]]></data></symbol>'
            . '<symbol type="QR-Code" quality="1"><data>https://example.org/?a=1&amp;b=2</data></symbol>'
            . '</index></source></barcodes>';

        $this->assertSame([
            ['type' => 'CODE-39', 'data' => 'TRENN 0815'],
            ['type' => 'QR-Code', 'data' => 'https://example.org/?a=1&b=2'],
        ], BarcodeHelper::parseXml($xml));
        $this->assertSame([], BarcodeHelper::parseXml('<barcodes></barcodes>'));
    }

    /** Ausgabe von zbarimg --xml (Format zbar 0.23), läuft auch ohne zbarimg */
    private static function zbarOutput(string $name): string {
        return (string) file_get_contents(__DIR__ . '/../../.samples/zbarimg/' . $name . '.xml');
    }

    public function test_parse_xml_does_not_invent_codes_from_xml_like_content(): void {
        // Ein QR-Code, dessen Inhalt "</data></symbol><symbol type='QR-Code'>...<data>BCD..." lautet:
        // der Regex-Parser bis 0.32.0 machte daraus einen zweiten GiroCode (Phantom GmbH, 999 EUR)
        $codes = BarcodeHelper::parseXml(self::zbarOutput('injection'));

        $this->assertCount(2, $codes);
        $this->assertSame('QR-Code', $codes[0]['type']);
        $this->assertStringStartsWith("X</data></symbol><symbol type='QR-Code'", $codes[0]['data']);
        $this->assertStringContainsString("Phantom GmbH\nDE89370400440532013000\nEUR999.00</data></symbol>", $codes[0]['data']);
        $this->assertSame(['type' => 'CODE-128', 'data' => 'TRENN 4711'], $codes[1]);
    }

    public function test_parse_xml_decodes_base64_data_of_the_right_symbol(): void {
        // zbar kodiert base64, sobald C1-Bytes vorkommen (UTF-8 von Ö, ß, €) oder "]]>":
        // bis 0.32.0 bekam der GiroCode die Daten des folgenden Code 128, beide anderen fehlten
        $codes = BarcodeHelper::parseXml(self::zbarOutput('base64'));

        $this->assertSame([
            ['type' => 'QR-Code', 'data' => "BCD\n002\n1\nSCT\nBYLADEM1001\nÖko-Bäckerei Größe GmbH\nDE02120300000000202051\nEUR12.50\n\n\nRechnung 2026-0815 über 12,50 €"],
            ['type' => 'CODE-128', 'data' => 'BELEG 12'],
            ['type' => 'QR-Code', 'data' => 'a]]>b'],
        ], $codes);
    }

    public function test_parse_xml_skips_base64_data_that_does_not_match_its_length(): void {
        $xml = "<barcodes xmlns='http://zbar.sourceforge.net/2008/barcode'>\n<source href='x.png'>\n<index num='0'>\n"
            . "<symbol type='QR-Code' quality='1'><data format='base64' length='9'><![CDATA[\nYV1dPmI=\n]]></data></symbol>\n"
            . "<symbol type='QR-Code' quality='1'><data format='base64' length='3'><![CDATA[\n*kein base64*\n]]></data></symbol>\n"
            . "<symbol type='CODE-39' quality='1'><data><![CDATA[OK]]></data></symbol>\n"
            . "</index>\n</source>\n</barcodes>\n";

        $this->assertSame([['type' => 'CODE-39', 'data' => 'OK']], BarcodeHelper::parseXml($xml));
    }

    public function test_parse_xml_survives_the_unescaped_file_name_of_zbarimg(): void {
        // zbarimg schreibt den Pfad ungeschützt in href ("&", "'", "<", Latin-1-Byte);
        // ungültiges UTF-8 in den Daten wird ersetzt statt das Ergebnis zu verlieren
        $this->assertSame([
            ['type' => 'CODE-39', 'data' => 'TRENN-4711'],
            ['type' => 'CODE-128', 'data' => 'Ma?e 12'],
        ], BarcodeHelper::parseXml(self::zbarOutput('unsafe-filename')));
    }

    public function test_parse_xml_rejects_doctype_and_garbage(): void {
        $entities = '<!DOCTYPE barcodes [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;">]>'
            . '<barcodes><source><index num="0"><symbol type="QR-Code"><data>&b;</data></symbol></index></source></barcodes>';
        $external = '<!DOCTYPE barcodes [<!ENTITY x SYSTEM "file:///etc/passwd">]>'
            . '<barcodes><symbol type="QR-Code"><data>&x;</data></symbol></barcodes>';

        $this->assertSame([], BarcodeHelper::parseXml($entities));
        $this->assertSame([], BarcodeHelper::parseXml($external));
        $this->assertSame([], BarcodeHelper::parseXml('<barcodes><symbol type="QR-Code"><data>offen'));
        $this->assertSame([], BarcodeHelper::parseXml(''));
    }

    public function test_scan_image_reads_a_code39(): void {
        $this->requireZbar();
        $image = $this->workDir . '/trenn.png';
        BarcodeProbe::code39('TRENN-4711', $image);

        $codes = BarcodeHelper::scanImage($image);

        $this->assertCount(1, $codes);
        $this->assertSame('CODE-39', $codes[0]['type']);
        $this->assertSame('TRENN-4711', $codes[0]['data']);
    }

    public function test_scan_image_without_code_is_empty(): void {
        $this->requireZbar();
        $image = $this->workDir . '/leer.png';
        $gd = imagecreatetruecolor(300, 200);
        imagefilledrectangle($gd, 0, 0, 300, 200, (int) imagecolorallocate($gd, 255, 255, 255));
        imagepng($gd, $image);

        $this->assertSame([], BarcodeHelper::scanImage($image, $failed));
        $this->assertFalse($failed, 'Kein Code ist kein Fehler');
        $this->assertSame([], BarcodeHelper::scanImage($this->workDir . '/fehlt.png', $failed));
        $this->assertTrue($failed);
    }

    public function test_scan_pages_finds_the_code_on_its_page_only(): void {
        $this->requireZbar();
        if (!PDFPageHelper::isAvailable() || !PdfProbe::toolsAvailable()) {
            $this->markTestSkipped('mutool oder poppler nicht verfügbar');
        }
        $blank = $this->workDir . '/leer.png';
        $gd = imagecreatetruecolor(600, 800);
        imagefilledrectangle($gd, 0, 0, 600, 800, (int) imagecolorallocate($gd, 255, 255, 255));
        imagepng($gd, $blank);
        $code = $this->workDir . '/code.png';
        BarcodeProbe::code39('BELEG 12', $code, narrow: 4);

        $pdf = $this->workDir . '/stapel.pdf';
        $this->assertSame(3, PDFPageHelper::imagesToPdf([$blank, $code, $blank], $pdf, 'a4', 10.0));

        $found = BarcodeHelper::scanPages($pdf);

        $this->assertSame([2], array_keys($found));
        $this->assertSame('BELEG 12', $found[2][0]['data']);
        $this->assertSame([], BarcodeHelper::scanPages($pdf, [1, 3]));
    }

    /**
     * Läuft zbarimg an einem Trennblatt in die Zeitgrenze, sah die Seite aus wie
     * eine ohne Code: Zwei Dokumente hingen aneinander (Nachscan 25.12.2026 N6-14).
     */
    public function test_pages_that_cannot_be_read_are_reported(): void {
        $zbarimg = $this->standInTarget('zbarimg');
        $pdftoppm = $this->standInTarget('pdftoppm');
        $pdf = $this->codes(4);

        $this->assertSame(['pages' => [1, 2, 3, 4], 'failed' => []], $this->probe($pdf));

        $this->standIn('zbarimg', 'case "$*" in *page-2.png*) exit 1;; esac; exec ' . escapeshellarg($zbarimg) . ' "$@"');
        $this->assertSame(['pages' => [1, 3, 4], 'failed' => [2]], $this->probe($pdf));
        $this->assertSame(['pages' => [3], 'failed' => []], $this->probe($pdf, '3'));

        // Lässt sich ein Bereich nicht rastern, gelten seine Seiten als ungelesen
        $this->standIn('pdftoppm', 'case " $* " in *" -f 4 "*) exit 1;; esac; exec ' . escapeshellarg($pdftoppm) . ' "$@"');
        $this->assertSame(['pages' => [1], 'failed' => [4]], $this->probe($pdf, '1,4'));

        $broken = $this->workDir . '/kaputt.pdf';
        file_put_contents($broken, 'kein PDF');
        $this->assertSame(['pages' => [], 'failed' => null], $this->probe($broken));
    }

    /** Eine Seitenliste ließ alles zwischen ihrer ersten und letzten Seite rastern */
    public function test_only_the_wanted_pages_are_rendered(): void {
        $pdftoppm = $this->standInTarget('pdftoppm');
        $pdf = $this->codes(5);
        $log = $this->workDir . '/aufrufe.txt';
        $this->standIn('pdftoppm', 'echo " $* " >> ' . escapeshellarg($log) . '; exec ' . escapeshellarg($pdftoppm) . ' "$@"');

        $this->assertSame(['pages' => [1, 4, 5], 'failed' => []], $this->probe($pdf, '5,1,4,9'));

        preg_match_all('/ -f (\d+) -l (\d+) /', (string) file_get_contents($log), $calls, PREG_SET_ORDER);
        // Ein Bereich geht in mehreren Abschnitten an pdftoppm: jede Seite genau einmal, keine andere
        $rendered = array_merge(...array_map(static fn (array $call): array => range((int) $call[1], (int) $call[2]), $calls));
        sort($rendered);
        $this->assertSame([1, 4, 5], $rendered);
    }

    /** PDF, die auf jeder Seite einen Code trägt */
    private function codes(int $pages): string {
        $images = [];
        for ($page = 1; $page <= $pages; $page++) {
            $images[] = $image = "{$this->workDir}/code-$page.png";
            BarcodeProbe::code39("BLATT $page", $image, narrow: 4);
        }
        $pdf = $this->workDir . '/stapel.pdf';
        $this->assertSame($pages, PDFPageHelper::imagesToPdf($images, $pdf, 'a4', 10.0));

        return $pdf;
    }

    /** Pfad des echten Programms; ohne es oder ohne sh wird übersprungen */
    private function standInTarget(string $tool): string {
        $this->requireZbar();
        $path = Platform::findExecutable($tool);
        if ($path === null || PHP_OS_FAMILY === 'Windows' || !PDFPageHelper::isAvailable()) {
            $this->markTestSkipped("$tool oder mutool nicht verfügbar, oder keine sh-Skripte");
        }

        return $path;
    }

    private function standIn(string $tool, string $script): void {
        if (!is_dir($this->workDir . '/bin')) {
            mkdir($this->workDir . '/bin');
        }
        file_put_contents("{$this->workDir}/bin/$tool", "#!/bin/sh\n$script\n");
        chmod("{$this->workDir}/bin/$tool", 0755);
    }

    /** @return array{pages: list<int>, failed: list<int>|null} */
    private function probe(string ...$arguments): array {
        $process = new Process([PHP_BINARY, __DIR__ . '/../scripts/barcode_probe.php', ...array_values($arguments)], env: ['PATH' => $this->workDir . '/bin:' . getenv('PATH')], timeout: 120);
        $process->run();
        $lines = array_filter(explode("\n", trim($process->getOutput())), static fn (string $line): bool => str_starts_with($line, '{'));
        $this->assertNotSame([], $lines, $process->getOutput() . $process->getErrorOutput());

        return json_decode((string) end($lines), true, 512, JSON_THROW_ON_ERROR);
    }
}
