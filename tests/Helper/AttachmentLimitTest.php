<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AttachmentLimitTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use InvalidArgumentException;
use PDFToolkit\Enums\AttachmentFailure;
use PDFToolkit\Helper\{AttachmentLimit, PDFAttachmentHelper};
use PDFToolkit\Readers\ZugferdReader;
use Symfony\Component\Process\Process;
use Tests\Contracts\BaseTestCase;

/**
 * Größengrenze für eingebettete Dateien: Eine kleine PDF darf weder die Platte
 * noch den Speicher füllen, und eine abgelehnte Datei bleibt nirgends liegen.
 */
final class AttachmentLimitTest extends BaseTestCase {
    private const string INVOICE = '<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"/>';

    private string $workDir = '';

    protected function setUp(): void {
        parent::setUp();
        if (!PDFAttachmentHelper::isAvailable()) {
            $this->markTestSkipped('pdfdetach nicht verfügbar');
        }
        AttachmentLimit::reset();
        $this->workDir = sys_get_temp_dir() . '/pdftk-grenze-' . bin2hex(random_bytes(6));
        mkdir($this->workDir . '/tmp', 0700, true);
    }

    protected function tearDown(): void {
        AttachmentLimit::reset();
        if ($this->workDir !== '') {
            PdfProbe::removeDir($this->workDir);
        }
        parent::tearDown();
    }

    public function test_vorgaben_kommen_aus_den_einstellungen(): void {
        $this->assertSame(256 * 1024 * 1024, AttachmentLimit::maxBytes());
        $this->assertSame(20 * 1024 * 1024, AttachmentLimit::maxContentBytes());

        AttachmentLimit::configure(maxBytes: 5000, maxContentBytes: 3000);
        $this->assertSame([5000, 3000], [AttachmentLimit::maxBytes(), AttachmentLimit::maxContentBytes()]);

        AttachmentLimit::reset();
        $this->assertSame(AttachmentLimit::DEFAULT_MAX_BYTES, AttachmentLimit::maxBytes());

        $this->expectException(InvalidArgumentException::class);
        AttachmentLimit::configure(maxBytes: 0);
    }

    /** Mit den Vorgaben und weniger Speicher, als die entpackte Datei braucht */
    public function test_bombe_als_rechnung_beendet_den_prozess_nicht(): void {
        $pdf = AttachmentPdf::write($this->workDir . '/bombe.pdf', [AttachmentPdf::bomb('factur-x.xml', 40)]);
        $this->assertLessThan(5000, filesize($pdf));

        $process = new Process(
            [PHP_BINARY, '-d', 'memory_limit=32M', dirname(__DIR__) . '/scripts/attachment_probe.php', $pdf, $this->workDir . '/aus'],
            null,
            ['TMPDIR' => $this->workDir . '/tmp'],
            null,
            120.0,
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $lines = preg_split('/\R/', trim($process->getOutput())) ?: [];
        $result = json_decode((string) end($lines), true);
        $this->assertIsArray($result);
        $this->assertTrue($result['zugferd'], 'Der Name genügt');
        $this->assertNull($result['invoice']);
        $this->assertSame('too-large', $result['failure']);
        $this->assertSame([], $this->filesIn($this->workDir . '/tmp'), 'Im Temp-Ordner bleibt nichts liegen');
    }

    public function test_extract_one_bricht_an_der_grenze_ab(): void {
        $pdf = AttachmentPdf::write($this->workDir . '/bombe.pdf', [AttachmentPdf::bomb('daten.bin', 8)]);
        $target = $this->workDir . '/daten.bin';

        $this->assertFalse(PDFAttachmentHelper::extractOne($pdf, 1, $target, 1_000_000, $failure));
        $this->assertSame(AttachmentFailure::TooLarge, $failure);
        $this->assertFileDoesNotExist($target);

        AttachmentLimit::configure(maxBytes: 8 * 1_048_576 - 1);
        $this->assertFalse(PDFAttachmentHelper::extractOne($pdf, 1, $target, failure: $failure));
        $this->assertSame(AttachmentFailure::TooLarge, $failure);

        // Genau an der Grenze ist erlaubt
        AttachmentLimit::configure(maxBytes: 8 * 1_048_576);
        $this->assertTrue(PDFAttachmentHelper::extractOne($pdf, 1, $target, failure: $failure));
        $this->assertNull($failure);
        $this->assertSame(8 * 1_048_576, filesize($target));
    }

    public function test_extract_one_nennt_einen_fehlenden_anhang(): void {
        $pdf = AttachmentPdf::write($this->workDir . '/klein.pdf', [['notiz.txt', 'eins']]);

        $this->assertFalse(PDFAttachmentHelper::extractOne($pdf, 2, $this->workDir . '/fehlt.bin', failure: $failure));
        $this->assertSame(AttachmentFailure::Unreadable, $failure);
    }

    public function test_extract_all_zaehlt_alle_anhaenge_zusammen(): void {
        $pdf = AttachmentPdf::write($this->workDir . '/viele.pdf', [
            ['a.bin', str_repeat('a', 4000)],
            ['b.bin', str_repeat('b', 4000)],
            ['c.bin', str_repeat('c', 4000)],
        ]);
        $target = $this->workDir . '/aus';

        AttachmentLimit::configure(maxBytes: 11_000);
        $this->assertSame([], PDFAttachmentHelper::extractAll($pdf, $target, $failure));
        $this->assertSame(AttachmentFailure::TooLarge, $failure);
        $this->assertSame([], $this->filesIn($target));

        AttachmentLimit::configure(maxBytes: 13_000);
        $this->assertCount(3, PDFAttachmentHelper::extractAll($pdf, $target, $failure));
        $this->assertNull($failure);
    }

    public function test_extract_all_unterscheidet_keine_anhaenge_von_einem_fehler(): void {
        $none = AttachmentPdf::write($this->workDir . '/ohne.pdf', []);
        $this->assertSame([], PDFAttachmentHelper::extractAll($none, $this->workDir . '/aus', $failure));
        $this->assertNull($failure);

        $broken = $this->workDir . '/kaputt.pdf';
        file_put_contents($broken, 'keine PDF');
        $this->assertSame([], PDFAttachmentHelper::extractAll($broken, $this->workDir . '/aus', $failure));
        $this->assertSame(AttachmentFailure::Unreadable, $failure);
    }

    public function test_zu_grosse_xml_anlage_verdeckt_die_rechnung_nicht(): void {
        AttachmentLimit::configure(maxContentBytes: 100_000);
        $reader = new ZugferdReader;
        $pdf = AttachmentPdf::write($this->workDir . '/beides.pdf', [
            AttachmentPdf::bomb('a-anlage.xml', 1),
            ['b-rechnung.xml', self::INVOICE],
        ]);

        $this->assertTrue($reader->isZugferdPdf($pdf));
        $this->assertSame(self::INVOICE, trim((string) $reader->extractInvoiceXml($pdf, $failure)));
        $this->assertNull($failure);
        $this->assertNull($reader->extractAttachment($pdf, 'a-anlage.xml', $failure));
        $this->assertSame(AttachmentFailure::TooLarge, $failure);
    }

    /** @return list<string> */
    private function filesIn(string $dir): array {
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    }
}
