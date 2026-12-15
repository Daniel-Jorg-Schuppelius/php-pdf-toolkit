<?php
/*
 * Created on   : Tue Dec 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFFontNameHelper.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\FileSystem\File;
use ERRORToolkit\Traits\ErrorLog;
use PDFToolkit\Config\Config;

/**
 * Namenlose Schriften nach ihren Breiten benennen (data/mupdf/pdf-font-names.js).
 *
 * SkyPDF bettet Arial als "AAAAAB+FEF852ED92C-Roman" ein, ohne name-Tabelle in
 * der Schrift. pdf2docx trägt "FEF852ED92C" in die DOCX ein, Word kennt das
 * nicht und setzt eine Serifenschrift mit anderen Breiten ein: Jede Seite lief
 * über (5 Seiten PDF, 9 Seiten Word). Das Skript vergleicht die Breiten einer
 * eingebetteten Schrift mit Hex-Namen mit Helvetica, Times und Courier (je
 * normal und fett) und trägt bei Übereinstimmung Arial, Times New Roman bzw.
 * Courier New als Namen ein. Gezeichnet wird weiter die eingebettete Schrift,
 * die Seiten sehen gleich aus.
 *
 * Gedacht als Vorstufe für Werkzeuge, die Schriftnamen übernehmen (PDF nach
 * DOCX/ODT), nicht für die Datei, die der Kunde zurückbekommt.
 */
final class PDFFontNameHelper {
    use ErrorLog;

    /**
     * Schreibt die PDF mit benannten Schriften nach $outputPath - nur, wenn es
     * etwas zu benennen gab.
     *
     * @return bool true: $outputPath enthält die PDF; false: nichts gefunden,
     *              Skript nicht verfügbar oder gescheitert ($outputPath entsteht
     *              nicht, die Eingabe gilt unverändert)
     */
    public static function nameUnnamedFonts(string $inputPath, string $outputPath): bool {
        if (!PDFHelper::isValidPdf($inputPath)) {
            self::logError('Ungültige PDF-Datei', ['path' => $inputPath]);
            return false;
        }
        if (!self::isAvailable()) {
            return false;
        }

        $pages = PDFPageHelper::runScript('mutool-pdf-font-names', 'pdf-font-names.js', [
            '[INPUT]' => $inputPath,
            '[OUTPUT]' => $outputPath,
        ]);
        if ($pages === null || !File::exists($outputPath)) {
            return false;
        }

        self::logInfo('Namenlose Schriften nach ihren Breiten benannt', ['input' => $inputPath, 'pages' => $pages]);

        return true;
    }

    public static function isAvailable(): bool {
        return Config::getInstance()->isExecutableAvailable('mutool-pdf-font-names');
    }
}
