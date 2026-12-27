<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ZugferdReaderAttachmentPathTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Readers;

use CommonToolkit\Helper\Platform;
use PDFToolkit\Config\Config;
use PDFToolkit\Helper\PDFAttachmentHelper;
use PDFToolkit\Readers\ZugferdReader;
use Symfony\Component\Process\Process;
use Tests\Contracts\BaseTestCase;
use Tests\Helper\{AttachmentPdf, PdfProbe};

/**
 * Der Name eines Anhangs stammt aus dem Dokument und bestimmt nie einen Pfad
 * (Scan 25.12.2026, T2-04): entnommen wird nach der Nummer. Poppler vor 24.03
 * schrieb bei -saveall auch nach "../"; die hiesige Fassung weist das selbst ab,
 * deshalb schreibt ein Stellvertreter jeden Aufruf mit und bildet das alte
 * Verhalten nach.
 */
final class ZugferdReaderAttachmentPathTest extends BaseTestCase {
    private const INVOICE = '<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"/>';

    private string $workDir = '';

    protected function setUp(): void {
        parent::setUp();
        if (!PDFAttachmentHelper::isAvailable()) {
            $this->markTestSkipped('pdfdetach nicht verfügbar');
        }
        $this->workDir = sys_get_temp_dir() . '/pdftk-anhang-' . bin2hex(random_bytes(6));
        mkdir($this->workDir . '/tmp', 0700, true);
        mkdir($this->workDir . '/bin', 0700);
    }

    protected function tearDown(): void {
        if ($this->workDir !== '') {
            PdfProbe::removeDir($this->workDir);
        }
        parent::tearDown();
    }

    public function test_entnahme_nur_nach_nummer_und_nie_unter_dem_eingebetteten_namen(): void {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Der Stellvertreter ist ein sh-Skript.');
        }
        $pdf = AttachmentPdf::write($this->workDir . '/boese.pdf', [
            ['../probe.txt', 'Ausbruch'],
            ['x.xml ', self::INVOICE],
        ]);

        $result = $this->probe($pdf);

        $this->assertSame([], $this->filesNamed('probe.txt'), 'Anhang unter seinem eingebetteten Namen geschrieben');
        $calls = file($this->workDir . '/aufrufe.log', FILE_IGNORE_NEW_LINES) ?: [];
        $this->assertNotSame([], $calls);
        foreach ($calls as $call) {
            $this->assertMatchesRegularExpression('/^-(list |save \d+ -o )/', $call);
            $this->assertStringNotContainsString('probe.txt', $call);
        }

        $this->assertTrue($result['zugferd']);
        $this->assertSame('x.xml', $result['invoice']['filename'] ?? null);
        $this->assertSame(self::INVOICE, trim($result['invoice']['xml']));
        $this->assertSame(['../probe.txt', 'x.xml'], $result['names']);
        $this->assertSame(['attachment-001.bin', 'attachment-002.bin'], array_map(basename(...), $result['files']));
    }

    /** Gegenprobe: derselbe Stellvertreter bricht bei -saveall wirklich aus. */
    public function test_stellvertreter_bildet_das_alte_poppler_nach(): void {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Der Stellvertreter ist ein sh-Skript.');
        }
        $this->writeStandIn();
        mkdir($this->workDir . '/aus');
        (new Process([$this->workDir . '/bin/pdfdetach', '-saveall', '-o', $this->workDir . '/aus', 'x.pdf']))->run();

        $this->assertSame([$this->workDir . '/probe.txt'], $this->filesNamed('probe.txt'));
    }

    public function test_namen_mit_rand_leerzeichen_umlauten_und_doppelte(): void {
        $reader = new ZugferdReader;
        $pdf = AttachmentPdf::write($this->workDir . '/namen.pdf', [
            [' Übersicht März.xml ', '<notiz>eins</notiz>'],
            ['doppelt.xml', '<notiz>zwei</notiz>'],
            ['doppelt.xml', self::INVOICE],
            [str_repeat('lang', 40) . '.txt', 'vier'],
            ['../probe.txt', 'fuenf'],
        ]);

        // poppler führt die Namen sortiert
        $this->assertSame(['../probe.txt', 'doppelt.xml', 'doppelt.xml', str_repeat('lang', 40) . '.txt', 'Übersicht März.xml'], $reader->listAttachments($pdf));
        $this->assertSame('<notiz>eins</notiz>', trim((string) $reader->extractAttachment($pdf, 'Übersicht März.xml')));
        $this->assertSame('<notiz>eins</notiz>', trim((string) $reader->extractAttachment($pdf, ' Übersicht März.xml ')));
        $this->assertSame('<notiz>zwei</notiz>', trim((string) $reader->extractAttachment($pdf, 'doppelt.xml')), 'Der erste gleichen Namens');
        $this->assertSame('vier', trim((string) $reader->extractAttachment($pdf, str_repeat('lang', 40) . '.txt')));
        $this->assertSame('fuenf', trim((string) $reader->extractAttachment($pdf, '../probe.txt')));
        $this->assertNull($reader->extractAttachment($pdf, 'fehlt.xml'));

        // Auch hinter einem gleichnamigen Anhang wird die Rechnung am Inhalt gefunden
        $this->assertSame(self::INVOICE, trim((string) $reader->extractInvoiceXml($pdf)));
    }

    public function test_extract_all_liefert_jeden_anhang_unter_eigenem_namen(): void {
        $pdf = AttachmentPdf::write($this->workDir . '/alle.pdf', [
            ['../probe.txt', 'eins'],
            ['gleich.txt', 'zwei'],
            ['gleich.txt', 'drei'],
        ]);
        $target = $this->workDir . '/aus/anhaenge';
        mkdir($target, 0700, true);
        file_put_contents($target . '/schon-da.txt', 'fremd');

        $files = PDFAttachmentHelper::extractAll($pdf, $target);

        $this->assertSame(['attachment-001.bin', 'attachment-002.bin', 'attachment-003.bin'], array_map(basename(...), $files));
        $this->assertSame(['eins', 'zwei', 'drei'], array_map(static fn (string $file): string => trim((string) file_get_contents($file)), $files));
        $this->assertSame([], $this->filesNamed('probe.txt'));
    }

    /** Ein Name mit Zeilenumbruch täuscht der Liste keinen weiteren Eintrag vor. */
    public function test_liste_behaelt_die_nummer_als_stelle(): void {
        $this->assertSame(['a', 'c'], PDFAttachmentHelper::parseList(['2 embedded files', '1: a', '7: ../b', '2: c']));
        $this->assertSame(['', 'x.xml '], PDFAttachmentHelper::parseList(['2 embedded files', '1:', '2: x.xml ']));
    }

    public function test_kein_befehl_entpackt_unter_eingebetteten_namen(): void {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/config/executables.json');

        $this->assertStringNotContainsString('saveall', $source);
        $this->assertStringNotContainsString('unpack_files', $source);
        $this->assertNull(Config::getInstance()->buildCommand('pdfdetach-saveall', ['[OUTPUT-DIR]' => '/tmp', '[PDF-FILE]' => '/tmp/x.pdf']));
    }

    /** @return array{zugferd: bool, invoice: array{filename: string, xml: string}|null, failure: ?string, names: list<string>, files: list<string>} */
    private function probe(string $pdf): array {
        $this->writeStandIn();
        $process = new Process(
            [PHP_BINARY, dirname(__DIR__) . '/scripts/attachment_probe.php', $pdf, $this->workDir . '/aus'],
            null,
            ['PATH' => $this->workDir . '/bin' . PATH_SEPARATOR . (getenv('PATH') ?: '/usr/bin:/bin'), 'TMPDIR' => $this->workDir . '/tmp'],
            null,
            60.0,
        );
        $process->run();

        $lines = preg_split('/\R/', trim($process->getOutput())) ?: [];
        /** @var array{zugferd: bool, invoice: array{filename: string, xml: string}|null, failure: ?string, names: list<string>, files: list<string>}|null $decoded */
        $decoded = json_decode((string) end($lines), true);
        $this->assertIsArray($decoded, "Probe ohne JSON-Ergebnis (Exit {$process->getExitCode()}): " . $process->getOutput() . $process->getErrorOutput());

        return $decoded;
    }

    /** pdfdetach, das mitschreibt und bei -saveall wie poppler vor 24.03 den Namen samt "../" übernimmt */
    private function writeStandIn(): void {
        $real = Platform::findExecutable('pdfdetach');
        $this->assertNotNull($real);
        $log = escapeshellarg($this->workDir . '/aufrufe.log');
        file_put_contents($this->workDir . '/bin/pdfdetach', <<<SH
            #!/bin/sh
            echo "\$*" >> {$log}
            if [ "\$1" = "-saveall" ]; then
                echo Ausbruch > "\$3/../probe.txt"
                exit 0
            fi
            exec {$real} "\$@"
            SH);
        chmod($this->workDir . '/bin/pdfdetach', 0700);
    }

    /** @return list<string> */
    private function filesNamed(string $name): array {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->workDir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getFilename() === $name) {
                $found[] = $file->getPathname();
            }
        }

        return $found;
    }
}
