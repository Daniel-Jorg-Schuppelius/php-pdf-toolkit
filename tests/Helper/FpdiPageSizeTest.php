<?php
/*
 * Created on   : Fri Dec 04 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FpdiPageSizeTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Helper\FileSystem\File;
use PDFToolkit\Helper\{FpdiPageSize, TempPath};
use PDFToolkit\Writers\ZugferdWriter;
use RuntimeException;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\Tcpdf\Fpdi as TcpdfFpdi;
use TCPDF;
use Tests\Contracts\BaseTestCase;

final class FpdiPageSizeTest extends BaseTestCase {
    public function test_importierte_seite_liefert_ihre_groesse(): void {
        $path = TempPath::file('fpdi-size', 'pdf');
        try {
            $source = new TCPDF('L', 'mm', 'A5');
            $source->setPrintHeader(false);
            $source->setPrintFooter(false);
            $source->AddPage();
            File::write($path, $source->Output('', 'S'));

            foreach (self::adapters() as $pdf) {
                $pdf->setSourceFile($path);
                $template = $pdf->importPage(1);

                $size = FpdiPageSize::of($pdf, $template, 1);

                $this->assertSame('L', $size['orientation'], $pdf::class);
                $this->assertEqualsWithDelta(210.0, (float) $size['width'], 0.1, $pdf::class);
                $this->assertEqualsWithDelta(148.0, (float) $size['height'], 0.1, $pdf::class);
            }
        } finally {
            File::delete($path);
        }
    }

    /**
     * getTemplateSize() liefert fuer eine unbekannte Vorlage false. Die
     * Schreiber nutzten den Wert ungeprueft (Warnung "array offset on false",
     * Seite mit Breite und Hoehe null) - jetzt eine Ausnahme mit Seitennummer.
     */
    public function test_unbekannte_vorlage_ist_eine_klare_ausnahme(): void {
        foreach (self::adapters() as $pdf) {
            try {
                FpdiPageSize::of($pdf, 'unbekannt', 3);
                $this->fail('Keine Ausnahme fuer ' . $pdf::class);
            } catch (RuntimeException $e) {
                $this->assertSame('Seite 3: Groesse der importierten Seite nicht lesbar', $e->getMessage());
            }
        }
    }

    /**
     * FPDIs TCPDF-Adapter greift auf Interna von TCPDF 6 zu und gilt unter
     * TCPDF 7 als nicht benutzbar; die Schreiber nehmen ihn dort nicht.
     *
     * @return list<Fpdi|TcpdfFpdi>
     */
    private static function adapters(): array {
        return (new ZugferdWriter)->isFpdiAvailable() ? [new Fpdi, new TcpdfFpdi] : [new Fpdi];
    }
}
