<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ExtrasProbe.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

/**
 * Handgeschriebene Probe-PDFs, bei denen etwas neben dem Seiteninhalt steht:
 * ausgefüllte Felder, Stempel, Verknüpfungen und eine ausgeblendete Ebene.
 * Seiten 400 x 400 pt, je Seite n:
 *  "Seite n" (im Inhalt, 40/360), Feld mit dem Wert "Wertn" (Rect 40 300 140 320),
 *  Stempel "Stempeln" (Rect 200 100 300 120, Erscheinungsbild halb so groß, über
 *  Matrix und BBox verschoben), dazu ein ausgeblendeter Kommentar "Verstecktn" und
 *  eine Verknüpfung auf die nächste Seite.
 */
final class ExtrasProbe {
    /** Text auf der ausgeblendeten Ebene */
    public const HIDDEN = 'Ausgeblendet';

    /**
     * @param bool $layer Seite 1 trägt eine ausgeblendete Ebene mit {@see HIDDEN}
     * @param bool $drawn Felder haben ein Erscheinungsbild; ohne zeichnet sie der Betrachter
     * @param array{0: int, 1: int}|null $rotate Drehung einer Seite: [Seite, Grad]
     */
    public static function build(string $path, int $pages = 2, bool $layer = false, bool $drawn = true, ?array $rotate = null): string {
        $font = '/Resources << /Font << /F1 3 0 R >> >>';
        $kids = $fields = [];
        $objects = [3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'];
        for ($page = 1; $page <= $pages; $page++) {
            $n = 10 * $page;
            $kids[] = "$n 0 R";
            $fields[] = ($n + 2) . ' 0 R';
            $text = "BT /F1 12 Tf 40 360 Td (Seite $page) Tj ET";
            if ($layer && $page === 1) {
                $text .= ' /OC /L1 BDC BT /F1 12 Tf 40 330 Td (' . self::HIDDEN . ') Tj ET EMC';
            }
            // Der Inhalt hinterlässt eine verschobene Zeichenfläche: Angehängtes darf davon nicht abhängen
            $objects[$n] = sprintf('<< /Type /Page /Parent 2 0 R /Contents %d 0 R%s /Annots [%d 0 R %d 0 R %d 0 R %d 0 R] >>', $n + 1, $rotate !== null && $rotate[0] === $page ? ' /Rotate ' . $rotate[1] : '', $n + 2, $n + 4, $n + 6, $n + 7);
            $objects[$n + 1] = PagesProbe::stream('', $text . ' 1 0 0 1 77 77 cm');
            $objects[$n + 2] = sprintf('<< /Type /Annot /Subtype /Widget /FT /Tx /T (feld%d) /V (Wert%d) /DA (/F1 12 Tf 0 g) /F 4 /P %d 0 R /Rect [40 300 140 320]%s >>', $page, $page, $n, $drawn ? ' /AP << /N ' . ($n + 3) . ' 0 R >>' : '');
            $objects[$n + 3] = PagesProbe::stream("/Type /XObject /Subtype /Form /BBox [0 0 100 20] $font", "BT /F1 12 Tf 2 5 Td (Wert$page) Tj ET");
            $objects[$n + 4] = sprintf('<< /Type /Annot /Subtype /Stamp /F 4 /P %d 0 R /Rect [200 100 300 120] /AP << /N %d 0 R >> >>', $n, $n + 5);
            $objects[$n + 5] = PagesProbe::stream("/Type /XObject /Subtype /Form /BBox [10 10 60 20] /Matrix [1 0 0 1 500 0] $font", "BT /F1 6 Tf 11 12.5 Td (Stempel$page) Tj ET");
            $objects[$n + 6] = sprintf('<< /Type /Annot /Subtype /FreeText /F 2 /Rect [40 200 140 220] /Contents (Versteckt%d) /AP << /N %d 0 R >> >>', $page, $n + 8);
            $objects[$n + 7] = sprintf('<< /Type /Annot /Subtype /Link /Rect [40 355 100 375] /Border [0 0 0] /Dest [%d 0 R /Fit] >>', $page < $pages ? $n + 10 : 10);
            $objects[$n + 8] = PagesProbe::stream("/Type /XObject /Subtype /Form /BBox [0 0 100 20] $font", "BT /F1 12 Tf 2 5 Td (Versteckt$page) Tj ET");
        }
        $objects[1] = sprintf('<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [%s] /DA (/F1 12 Tf 0 g) /DR << /Font << /F1 3 0 R >> >> >>%s >>', implode(' ', $fields), $layer ? ' /OCProperties << /OCGs [4 0 R] /D << /OFF [4 0 R] /Order [4 0 R] >> >>' : '');
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d /MediaBox [0 0 400 400] /Resources << /Font << /F1 3 0 R >>%s >> >>', implode(' ', $kids), $pages, $layer ? ' /Properties << /L1 4 0 R >>' : '');
        if ($layer) {
            $objects[4] = '<< /Type /OCG /Name (Entwurf) >>';
        }
        ksort($objects);

        return PagesProbe::write($path, $objects);
    }

    /**
     * Lage eines Worts auf einer Seite in Punkten von links oben (pdftotext
     * -bbox), auf ganze Punkte gerundet; null, wenn es dort nicht steht.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function wordAt(string $pdf, int $page, string $word): ?array {
        $xml = (string) shell_exec(sprintf('pdftotext -bbox -f %d -l %d %s - 2>/dev/null', $page, $page, escapeshellarg($pdf)));
        if (preg_match('#<word xMin="([\d.-]+)" yMin="([\d.-]+)"[^>]*>' . preg_quote($word, '#') . '</word>#', $xml, $match) !== 1) {
            return null;
        }

        return [(int) round((float) $match[1]), (int) round((float) $match[2])];
    }
}
