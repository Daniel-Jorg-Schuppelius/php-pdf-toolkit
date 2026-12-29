<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : OcrFailedPageTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Readers;

use CommonToolkit\Helper\Platform;
use FPDF;
use PDFToolkit\Helper\TesseractPageOcr;
use PDFToolkit\Readers\TesseractReader;
use Symfony\Component\Process\Process;
use Tests\Contracts\BaseTestCase;
use Tests\Helper\PdfProbe;

/**
 * Eine gescheiterte Seite verwirft das ganze OCR-Ergebnis, wie die Zeitgrenze
 * (Scan 25.12.2026, T2-03): vorher fehlte sie still, und das Teilergebnis lag
 * 24 Stunden im Cache. Geprüft mit Stellvertretern in einem eigenen Prozess.
 */
final class OcrFailedPageTest extends BaseTestCase {
    private string $workDir = '';
    private string $pdf = '';

    protected function setUp(): void {
        parent::setUp();
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Die Stellvertreter sind sh-Skripte.');
        }
        if (!(new TesseractReader)->isAvailable()) {
            $this->markTestSkipped('tesseract oder pdftoppm nicht verfügbar');
        }
        $this->workDir = sys_get_temp_dir() . '/pdftk-ocr-' . bin2hex(random_bytes(6));
        mkdir($this->workDir . '/bin', 0700, true);
        $this->pdf = $this->workDir . '/scan.pdf';
        $fpdf = new FPDF;
        // Keine Textebene: die Wörter liefert der Stellvertreter
        foreach ([1, 2, 3] as $page) {
            $fpdf->AddPage();
            if ($page !== 2) {
                $fpdf->Rect(20, 20, 100, 1, 'F');
            }
        }
        $fpdf->Output('F', $this->pdf);

        $this->standIn('mogrify', 'exit 0');
        $this->tesseract();
    }

    protected function tearDown(): void {
        if ($this->workDir !== '') {
            PdfProbe::removeDir($this->workDir);
        }
        parent::tearDown();
    }

    public function test_gescheiterte_seite_ergibt_kein_teilergebnis_und_keinen_cache(): void {
        // Wie ein vom Kernel beendeter Prozess
        $this->tesseract('*page-2.png) exit 137;;');
        $this->assertSame(['text' => null, 'rows' => null, 'boxPages' => [], 'cacheFiles' => 0], $this->probe());

        // Der nächste Lauf mit heilem Werkzeug liest alles, nichts kommt aus dem Cache
        $this->tesseract();
        $this->assertSame($this->complete(), $this->probe());
    }

    public function test_fehlende_ausgabe_gilt_als_gescheitert(): void {
        $this->tesseract('*page-3.png) exit 0;;');

        $this->assertSame(['text' => null, 'rows' => null, 'boxPages' => [], 'cacheFiles' => 0], $this->probe());
    }

    public function test_leere_seite_ist_kein_fehler(): void {
        $this->tesseract('*page-2.png) : > "$2.txt"; printf "level\n" > "$2.tsv"; exit 0;;');

        $this->assertSame([
            // Der leere Abschnitt bleibt: Wort3 steht auf Seite 3
            'text' => "Wort1\n\n\n--- Seite ---\n\n\n\n--- Seite ---\n\nWort3\n",
            'rows' => "Wort1\nWort3",
            'boxPages' => [1, 3],
            'cacheFiles' => 4,
        ], $this->probe());
    }

    public function test_weniger_gerasterte_seiten_als_die_pdf_hat(): void {
        $real = (string) Platform::findExecutable('pdftoppm');
        // Der Seitenbereich steht hinter dem Namensanfang der Bilder
        $this->standIn('pdftoppm', "{$real} \"\$@\"\nfor arg; do case \"\$arg\" in */page) rm -f \"\$arg\"-2.png;; esac; done");

        $this->assertSame(['text' => null, 'rows' => null, 'boxPages' => [], 'cacheFiles' => 0], $this->probe());
    }

    public function test_fehlercode_beim_rastern_trotz_seitenbildern(): void {
        $real = (string) Platform::findExecutable('pdftoppm');
        $this->standIn('pdftoppm', "{$real} \"\$@\"\nexit 137");

        $this->assertSame(['text' => null, 'rows' => null, 'boxPages' => [], 'cacheFiles' => 0], $this->probe());
    }

    /** Das echte Tesseract endet auf einer leeren Seite mit 0; Seitenfläche ohne Text bleibt gültig. */
    public function test_leere_seite_mit_dem_echten_werkzeug(): void {
        foreach ([3, 6, 12] as $psm) {
            $ocr = TesseractPageOcr::tsvPerPage($this->pdf, 'deu', 100, $psm);

            $this->assertNull($ocr['error']);
            $this->assertSame([1, 2, 3], array_keys($ocr['pages']));
        }
    }

    /** @return array{text: string, rows: string, boxPages: list<int>, cacheFiles: int} */
    private function complete(): array {
        return [
            'text' => "Wort1\n\n\n--- Seite ---\n\nWort2\n\n\n--- Seite ---\n\nWort3\n",
            'rows' => "Wort1\nWort2\nWort3",
            'boxPages' => [1, 2, 3],
            // Text (deu und Vorgabesprache), Zeilen, Wortboxen
            'cacheFiles' => 4,
        ];
    }

    /** Tesseract, das je Seite "Wort<Nummer>" liest; $case greift vorher (Zweig eines case über das Bild). */
    private function tesseract(string $case = ''): void {
        $this->standIn('tesseract', <<<SH
            [ -n "\$2" ] || exit 0
            case "\$1" in {$case} esac
            n=\${1##*-}; n=\${n%.png}
            printf 'Wort%s\\n' "\$n" > "\$2.txt"
            printf 'level\\n1\\t1\\t0\\t0\\t0\\t0\\t0\\t0\\t100\\t100\\t-1\\t\\n5\\t1\\t1\\t1\\t1\\t1\\t10\\t10\\t30\\t10\\t90\\tWort%s\\n' "\$n" > "\$2.tsv"
            SH);
    }

    private function standIn(string $program, string $body): void {
        file_put_contents($this->workDir . '/bin/' . $program, "#!/bin/sh\n{$body}\n");
        chmod($this->workDir . '/bin/' . $program, 0700);
    }

    /** @return array{text: ?string, rows: ?string, boxPages: list<int>, cacheFiles: int} */
    private function probe(): array {
        $process = new Process(
            [PHP_BINARY, dirname(__DIR__) . '/scripts/ocr_probe.php', $this->pdf, $this->workDir . '/cache'],
            null,
            ['PATH' => $this->workDir . '/bin' . PATH_SEPARATOR . (getenv('PATH') ?: '/usr/bin:/bin')],
            null,
            120.0,
        );
        $process->run();

        $lines = preg_split('/\R/', trim($process->getOutput())) ?: [];
        /** @var array{text: ?string, rows: ?string, boxPages: list<int>, cacheFiles: int}|null $decoded */
        $decoded = json_decode((string) end($lines), true);
        $this->assertIsArray($decoded, "Probe ohne JSON-Ergebnis (Exit {$process->getExitCode()}): " . $process->getOutput() . $process->getErrorOutput());

        return $decoded;
    }
}
