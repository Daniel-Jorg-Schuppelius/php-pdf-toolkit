<?php
/*
 * Created on   : Fri Dec 04 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FpdiPageSize.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use RuntimeException;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\Tcpdf\Fpdi as TcpdfFpdi;

/**
 * Groesse einer mit FPDI importierten Seite fuer AddPage() und useTemplate().
 * getTemplateSize() liefert fuer eine unbekannte Vorlage false; wer die Werte
 * ungeprueft nutzt, legt eine Seite ohne Groesse an.
 *
 * @internal von den Schreibern genutzt, keine zugesagte Schnittstelle
 */
final class FpdiPageSize {
    /**
     * @return array{width: float|int, height: float|int, orientation: string}
     * @throws RuntimeException wenn FPDI fuer die Vorlage keine Groesse kennt
     */
    public static function of(Fpdi|TcpdfFpdi $pdf, mixed $template, int $pageNo): array {
        $size = $pdf->getTemplateSize($template);
        if (!is_array($size)) {
            throw new RuntimeException("Seite {$pageNo}: Groesse der importierten Seite nicht lesbar");
        }

        return ['width' => $size['width'], 'height' => $size['height'], 'orientation' => $size['orientation']];
    }
}
