<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ScanPdf.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use FPDF;
use PDFToolkit\Helper\PDFPageHelper;
use RuntimeException;

/**
 * Baut PDFs, in denen Seiten mit Textebene, gescannte (nur ein Bild) und leere
 * Seiten nebeneinander stehen.
 */
final class ScanPdf {
    /**
     * @param list<array{text?: string, scan?: string}> $pages je Seite: "text" als Textebene, "scan" als
     *                                                         Bild, beides = Stempel auf einem Scan, nichts = leer
     */
    public static function write(string $path, array $pages): string {
        $pdf = new FPDF;
        $pdf->SetAutoPageBreak(false);
        foreach ($pages as $index => $page) {
            $pdf->AddPage();
            if (isset($page['scan'])) {
                $pdf->Image(self::image($path . '.' . $index, $page['scan']), 0, 0, 210, 297);
            }
            $pdf->SetFont('Helvetica', '', 12);
            $pdf->SetXY(isset($page['scan']) ? 150 : 10, 5);
            foreach (isset($page['text']) ? explode("\n", $page['text']) : [] as $line) {
                $pdf->Cell(0, 8, $line, 0, 2);
            }
        }
        $pdf->Output('F', $path);

        return $path;
    }

    private static function image(string $base, string $text): string {
        $source = new FPDF;
        $source->AddPage();
        $source->SetFont('Helvetica', '', 16);
        $source->SetY(40);
        foreach (explode("\n", $text) as $line) {
            $source->Cell(0, 12, $line, 0, 1);
        }
        $source->Output('F', $base . '.pdf');

        return PDFPageHelper::renderPages($base . '.pdf', $base, dpi: 200)[0]
            ?? throw new RuntimeException('Seitenbild nicht erzeugt');
    }
}
