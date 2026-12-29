<?php
/*
 * Created on   : Fri Oct 09 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFPageHelper.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\Data\NumberHelper;
use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\{Platform, Shell};
use ERRORToolkit\Traits\ErrorLog;
use GdImage;
use PDFToolkit\Config\Config;
use PDFToolkit\Enums\PdfToolNote;

/**
 * Seiten einer PDF anordnen, drehen, auf Blätter legen, stempeln und als
 * Bilder ausgeben.
 *
 * Anordnen, Drehen, Seiten pro Blatt und Stempel laufen über MuPDF-Skripte
 * (data/mupdf/*.js, mutool run): Die Seiten behalten ihren Inhaltsstrom,
 * nichts wird gerendert, Text bleibt Text. Die Skripte laufen mit MuPDF 1.17
 * bis 1.27. Bilder und Miniaturen liefert pdftoppm, unter der
 * Pixelgrenze von {@see RasterLimit}.
 */
final class PDFPageHelper {
    use ErrorLog;

    /** Mehr Miniaturen fragt kein Dialog ab; darüber liefert thumbnails() die ersten */
    public const MAX_THUMBNAILS = 300;

    /** Reicht für jeden Strich: pdftoppm glättet, auch feine Linien färben einen Bildpunkt */
    private const int BLANK_CHECK_DPI = 36;

    /** Herausgezogene Bilder zusammen: so viele von größtmöglicher Fläche gehen auch aus einer einzelnen Seite */
    private const int IMAGES_PER_CALL = 10;

    /** Bildpunkte, die auch das kleinste herausgezogene Bild zählt */
    private const int SMALLEST_IMAGE = 4096;

    /** Seiten je Blatt, die page-nup.js kennt; 1 legt jede Seite allein auf das Blatt (Seitengröße ändern) */
    public const NUP_PER_SHEET = [1, 2, 4, 6, 8, 9, 12, 16];

    /** Stempel: Seitenzahlen ({n}, {total}) oder Wasserzeichen */
    public const STAMP_NUMBER = 'number';
    public const STAMP_WATERMARK = 'watermark';
    public const STAMP_MODES = [self::STAMP_NUMBER, self::STAMP_WATERMARK];

    /** Positionen eines Stempels; fill kachelt ein Wasserzeichen über die Seite */
    public const STAMP_POSITIONS = [
        'top-left', 'top-center', 'top-right', 'middle-left', 'center', 'middle-right',
        'bottom-left', 'bottom-center', 'bottom-right', 'fill',
    ];

    /** Blätter, die lib.js kennt */
    public const SHEETS = ['a3', 'a4', 'a5', 'letter', 'legal'];

    public const ORIENTATIONS = ['auto', 'portrait', 'landscape'];

    /**
     * Pfad eines MuPDF-Skripts aus data/mupdf.
     */
    public static function scriptPath(string $name): string {
        return dirname(__DIR__, 2) . '/data/mupdf/' . $name;
    }

    /**
     * Gemeinsame Hilfsdatei der Skripte; jedes Skript bekommt sie als erstes Argument.
     */
    public static function libraryPath(): string {
        return self::scriptPath('lib.js');
    }

    /**
     * Ordnet die Seiten neu: Reihenfolge, Drehung je Seite, Weglassen,
     * Verdoppeln und leere Seiten in einem Schritt.
     *
     * Nicht genannte Seiten fallen ganz weg: mit Inhalt, Anmerkungen,
     * Feldwerten, Lesezeichen und Strukturbaum. Das Skript sieht an der
     * geschriebenen Datei nach und scheitert, wenn etwas davon übrig ist. Die
     * verbliebenen Seiten behalten ihre Objekte, Lesezeichen und Verknüpfungen
     * auf sie gelten weiter.
     *
     * @param string $inputPath Pfad zur Quell-PDF
     * @param string $outputPath Pfad zur Ziel-PDF
     * @param list<array{page: int, rotate?: int}> $sequence Zielseiten in ihrer Reihenfolge:
     *        Quellseite (1-basiert; 0 = leere Seite wie die davor) und Drehung in Grad, die zur bestehenden hinzukommt
     * @param list<PdfToolNote>|null $notes Hinweise zum Ergebnis
     * @param-out list<PdfToolNote> $notes
     * @return int|null Seitenzahl des Ergebnisses, null bei Fehler
     */
    public static function arrange(string $inputPath, string $outputPath, array $sequence, ?array &$notes = null): ?int {
        $notes = [];
        $text = self::sequenceToString($sequence);
        if ($text === null) {
            return null;
        }

        $pages = self::runScript('mutool-page-arrange', 'page-arrange.js', [
            '[INPUT]' => $inputPath,
            '[OUTPUT]' => $outputPath,
            '[SEQUENCE]' => $text,
            '[MODE]' => [],
        ], notes: $notes, written: $written);
        if ($pages === null || !$written) {
            return null;
        }

        self::logInfo('PDF-Seiten angeordnet', ['input' => $inputPath, 'pages' => $pages]);

        return $pages;
    }

    /**
     * Löst Seiten als eigene Datei heraus, mit ihren Formularfeldern,
     * Kommentaren, Verknüpfungen, Lesezeichen und Ebenen. Metadaten, Anhänge,
     * Skripte und Strukturbaum der Quelle bleiben zurück, ein Zugriffsschutz
     * ebenso. Den einfachen Weg für Dateien ohne all das kennt
     * {@see PDFSplitHelper::extractPageSet()}.
     *
     * @param list<int> $pages 1-basierte Seitennummern in Zielreihenfolge
     * @param list<PdfToolNote>|null $notes Hinweise zum Ergebnis
     * @param-out list<PdfToolNote> $notes
     * @return int|null Seitenzahl des Ergebnisses, null bei Fehler
     */
    public static function extract(string $inputPath, string $outputPath, array $pages, ?array &$notes = null): ?int {
        $notes = [];
        $sequence = $pages === [] || min($pages) < 1 ? null : self::sequenceToString(array_map(static fn (int $page): array => ['page' => $page], $pages));
        if ($sequence === null) {
            return null;
        }
        $work = TempPath::file('pdf-extract', 'pdf');
        try {
            $count = self::runScript('mutool-page-arrange', 'page-arrange.js', [
                '[INPUT]' => $inputPath,
                '[OUTPUT]' => $outputPath,
                '[SEQUENCE]' => $sequence,
                '[MODE]' => ['extract', $work],
            ], notes: $notes, written: $written);
        } finally {
            File::delete($work);
        }

        return $written ? $count : null;
    }

    /**
     * Dreht Seiten um einen Winkel; die übrigen bleiben, wie sie sind.
     *
     * @param int $angle 90, 180 oder 270
     * @param list<int>|null $pages Seitennummern (1-basiert); null = alle
     * @return int|null Seitenzahl des Ergebnisses, null bei Fehler
     */
    public static function rotate(string $inputPath, string $outputPath, int $angle, ?array $pages = null): ?int {
        if (!in_array($angle, [90, 180, 270], true)) {
            self::logError('Ungültiger Rotationswinkel', ['angle' => $angle]);
            return null;
        }

        $count = PDFHelper::getPageCount($inputPath);
        if ($count < 1) {
            self::logError('Konnte Seitenzahl nicht ermitteln', ['path' => $inputPath]);
            return null;
        }

        $selected = $pages === null ? null : array_flip(array_map('intval', $pages));
        $sequence = [];
        for ($page = 1; $page <= $count; $page++) {
            $sequence[] = $selected === null || isset($selected[$page])
                ? ['page' => $page, 'rotate' => $angle]
                : ['page' => $page];
        }

        return self::arrange($inputPath, $outputPath, $sequence);
    }

    /**
     * Legt mehrere Seiten verkleinert auf ein Blatt (Seiten pro Blatt, N-up).
     * Reihenfolge auf dem Blatt: zeilenweise, links -> rechts, oben -> unten.
     *
     * @param int $perSheet 1, 2, 4, 6, 8, 9, 12 oder 16 (1 = Seitengröße ändern)
     * @param string $sheet a3, a4, a5, letter oder legal
     * @param float $gapMm Abstand zwischen den Seiten und zum Blattrand in Millimetern
     * @param string $orientation auto, portrait oder landscape
     * @param bool $frame Dünner Rahmen um jede belegte Zelle
     * @param list<PdfToolNote>|null $notes Hinweise zum Ergebnis: Formularfelder, Stempel und
     *        Kommentare stehen danach fest auf dem Blatt, ausgeblendete Ebenen fallen weg
     * @param-out list<PdfToolNote> $notes
     * @return int|null Zahl der Blätter, null bei Fehler
     */
    public static function nup(string $inputPath, string $outputPath, int $perSheet, string $sheet = 'a4', float $gapMm = 5.0, string $orientation = 'auto', bool $frame = false, ?array &$notes = null): ?int {
        $notes = [];
        $sheet = strtolower($sheet);
        $orientation = strtolower($orientation);
        if (!in_array($perSheet, self::NUP_PER_SHEET, true)) {
            self::logError('Seiten je Blatt muss 1, 2, 4, 6, 8, 9, 12 oder 16 sein', ['perSheet' => $perSheet]);
            return null;
        }
        if (!in_array($sheet, self::SHEETS, true) || !in_array($orientation, self::ORIENTATIONS, true) || $gapMm < 0) {
            self::logError('Ungültige Blattangaben', ['sheet' => $sheet, 'orientation' => $orientation, 'gapMm' => $gapMm]);
            return null;
        }

        $sheets = self::runScript('mutool-page-nup', 'page-nup.js', [
            '[INPUT]' => $inputPath,
            '[OUTPUT]' => $outputPath,
            '[PER-SHEET]' => (string) $perSheet,
            '[SHEET]' => $sheet,
            '[GAP-MM]' => NumberHelper::toUSFormat($gapMm),
            '[ORIENTATION]' => $orientation,
            '[FRAME]' => $frame ? '1' : '0',
        ], notes: $notes, written: $written);
        if ($sheets === null || !$written) {
            return null;
        }

        self::logInfo('PDF-Seiten auf Blätter gelegt', ['input' => $inputPath, 'perSheet' => $perSheet, 'sheets' => $sheets]);

        return $sheets;
    }

    /**
     * Zeichen eines Stempeltexts, die auf der Seite als Fragezeichen erschienen:
     * Die Stempelschrift kennt nur Westeuropa (Windows-1252). Für eine Rückfrage,
     * bevor gestempelt wird.
     *
     * @return list<string> jedes Zeichen einmal, in der Reihenfolge des Texts
     */
    public static function unsupportedStampCharacters(string $text): array {
        $missing = array_filter(mb_str_split(self::stampText($text), 1, 'UTF-8'), static function (string $character): bool {
            $byte = mb_convert_encoding($character, 'Windows-1252', 'UTF-8');

            return mb_convert_encoding($byte, 'UTF-8', 'Windows-1252') !== $character;
        });

        return array_values(array_unique($missing));
    }

    /** Eine Zeile; zerlegte Umlaute (macOS) als ein Zeichen, sonst fehlten der Schrift die Punkte */
    private static function stampText(string $text): string {
        $text = trim((string) preg_replace('/[\r\n]+/', ' ', $text));
        $composed = class_exists(\Normalizer::class) ? \Normalizer::normalize($text, \Normalizer::FORM_C) : false;

        return $composed === false ? $text : $composed;
    }

    /**
     * Stempelt Text über den Seiteninhalt: Seitenzahlen oder ein Wasserzeichen.
     * Der Text reist in einer Datei, nie auf der Befehlszeile.
     *
     * @param string $mode STAMP_NUMBER (Text mit {n} und {total}) oder STAMP_WATERMARK
     * @param string $text Der Text bzw. das Muster, z. B. "Seite {n} von {total}"
     * @param array{position?: string, size?: float, marginMm?: float, angle?: float, opacity?: float, color?: string, firstPage?: int, start?: int} $options
     *        position aus {@see STAMP_POSITIONS} (Vorgabe bottom-center bzw. center), size in Punkt (10 bzw. 48),
     *        marginMm (10), angle in Grad (0 bzw. 45), opacity 0-1 (1 bzw. 0.3), color rrggbb (000000 bzw. 808080),
     *        firstPage (1), start = Wert von {n} auf der ersten gestempelten Seite (1)
     * @param list<PdfToolNote>|null $notes Hinweise, darunter {@see PdfToolNote::CharactersReplaced};
     *        welche Zeichen das trifft, sagt vorab {@see unsupportedStampCharacters()}
     * @param-out list<PdfToolNote> $notes
     * @return int|null Zahl der gestempelten Seiten, null bei Fehler
     */
    public static function stamp(string $inputPath, string $outputPath, string $mode, string $text, array $options = [], ?array &$notes = null): ?int {
        $notes = [];
        if (!in_array($mode, self::STAMP_MODES, true)) {
            self::logError('Unbekannter Stempel-Modus', ['mode' => $mode]);
            return null;
        }
        $watermark = $mode === self::STAMP_WATERMARK;
        $position = strtolower((string) ($options['position'] ?? ($watermark ? 'center' : 'bottom-center')));
        $size = (float) ($options['size'] ?? ($watermark ? 48 : 10));
        $marginMm = (float) ($options['marginMm'] ?? 10);
        $angle = (float) ($options['angle'] ?? ($watermark ? 45 : 0));
        $opacity = (float) ($options['opacity'] ?? ($watermark ? 0.3 : 1));
        $color = strtolower((string) ($options['color'] ?? ($watermark ? '808080' : '000000')));
        $firstPage = (int) ($options['firstPage'] ?? 1);
        $start = (int) ($options['start'] ?? 1);

        $text = self::stampText($text);
        if ($text === '') {
            self::logError('Der Stempeltext ist leer');
            return null;
        }
        if (!in_array($position, self::STAMP_POSITIONS, true) || ($position === 'fill' && !$watermark)) {
            self::logError('Ungültige Stempel-Position', ['position' => $position, 'mode' => $mode]);
            return null;
        }
        if ($size < 4 || $size > 400 || $marginMm < 0 || $marginMm > 200 || $opacity < 0 || $opacity > 1
            || $firstPage < 1 || preg_match('/^[0-9a-f]{6}$/', $color) !== 1) {
            self::logError('Ungültige Stempel-Angaben', ['size' => $size, 'marginMm' => $marginMm, 'opacity' => $opacity, 'firstPage' => $firstPage, 'color' => $color]);
            return null;
        }

        $dir = Platform::getTempDirectory() . '/pdfstamp_' . bin2hex(random_bytes(8));
        Folder::create($dir, 0700);
        $textFile = $dir . '/text.txt';

        try {
            File::write($textFile, $text . "\n");

            $stamped = self::runScript('mutool-page-stamp', 'page-stamp.js', [
                '[INPUT]' => $inputPath,
                '[OUTPUT]' => $outputPath,
                '[MODE]' => $mode,
                '[TEXT-FILE]' => $textFile,
                '[POSITION]' => $position,
                '[SIZE]' => NumberHelper::toUSFormat($size),
                '[MARGIN-MM]' => NumberHelper::toUSFormat($marginMm),
                '[ANGLE]' => NumberHelper::toUSFormat($angle),
                '[OPACITY]' => NumberHelper::toUSFormat($opacity, 3),
                '[COLOR]' => $color,
                '[FIRST-PAGE]' => (string) $firstPage,
                '[START]' => (string) $start,
            ], notes: $notes, written: $written);
        } finally {
            Folder::delete($dir, true);
        }
        if ($stamped === null || !$written) {
            return null;
        }

        self::logInfo('PDF-Seiten gestempelt', ['input' => $inputPath, 'mode' => $mode, 'pages' => $stamped]);

        return $stamped;
    }

    /**
     * Zieht die eingebetteten Bilder eines Seitenbereichs als PNG heraus
     * (pdfimages); der Dateiname trägt die Seitennummer.
     *
     * Hat ein Bild mehr als {@see RasterLimit::maxPixels()} Pixel oder sind es
     * zusammen zu viele, entsteht keines.
     *
     * @param string $outputDir Verzeichnis (wird angelegt)
     * @param int $firstPage Erste Seite (1-basiert)
     * @param int $lastPage Letzte Seite (0 = bis zur letzten)
     * @return list<string> Pfade in Seitenreihenfolge; leer, wenn es keine Bilder gibt oder ein Fehler auftrat
     */
    public static function extractImages(string $inputPath, string $outputDir, int $firstPage = 1, int $lastPage = 0): array {
        if (!PDFHelper::isValidPdf($inputPath)) {
            self::logError('Ungültige PDF-Datei', ['path' => $inputPath]);
            return [];
        }
        $count = PDFHelper::getPageCount($inputPath);
        $firstPage = max(1, $firstPage);
        $lastPage = $lastPage < 1 || $lastPage > $count ? $count : $lastPage;
        if ($count < 1 || $firstPage > $lastPage) {
            self::logError('Seitenbereich liegt außerhalb der Datei', ['first' => $firstPage, 'last' => $lastPage, 'pages' => $count]);
            return [];
        }

        $config = Config::getInstance();
        if (!$config->isExecutableAvailable('pdfimages-extract')) {
            self::logError('pdfimages ist nicht konfiguriert oder nicht verfügbar');
            return [];
        }

        Folder::create($outputDir);
        $images = self::countImages($inputPath, $firstPage, $lastPage);
        if ($images === null || $images === 0) {
            return [];
        }

        $files = StagedOutput::writeFiles($outputDir, static function (string $work) use ($config, $inputPath, $firstPage, $lastPage): ?int {
            $command = $config->buildCommand('pdfimages-extract', [
                '[FIRST]' => (string) $firstPage,
                '[LAST]' => (string) $lastPage,
                '[PDF-FILE]' => $inputPath,
                '[OUTPUT-PREFIX]' => $work . '/bild',
            ]);
            if ($command === null) {
                self::logError('Konnte pdfimages-Befehl nicht erstellen');
                return null;
            }

            $output = [];
            $returnCode = 0;
            $timeout = ToolTimeout::forRendering($inputPath, $lastPage - $firstPage + 1);
            if (!Shell::executeShellCommand($command . ' 2>&1', $output, $returnCode, timeout: $timeout) || $returnCode !== 0) {
                self::logError('pdfimages fehlgeschlagen', ['returnCode' => $returnCode, 'output' => implode("\n", $output)]);
                return null;
            }

            return Folder::fileCount($work);
        });
        self::logInfo('Bilder aus PDF gezogen', ['input' => $inputPath, 'images' => count($files)]);

        return $files;
    }

    /**
     * Zahl der eingebetteten Bilder eines Seitenbereichs, gelesen ohne sie
     * auszupacken; null, wenn sie sich nicht lesen lassen oder zu groß sind.
     *
     * Ein Bild aus lauter gleichen Punkten packt sich tausendfach: 195 KB PDF
     * ergaben ein PNG von 40.000 x 40.000 Pixeln. Je Bild gilt deshalb
     * {@see RasterLimit::maxPixels()}, zusammen so viel, wie auch
     * {@see renderPages()} über die Seiten schreiben dürfte.
     */
    private static function countImages(string $inputPath, int $firstPage, int $lastPage): ?int {
        $command = Config::getInstance()->commandArguments('pdfimages-list-range', [
            '[FIRST]' => (string) $firstPage,
            '[LAST]' => (string) $lastPage,
            '[PDF-FILE]' => $inputPath,
        ]);
        if ($command === null) {
            return null;
        }

        $largest = RasterLimit::maxPixels();
        $total = $largest * max(self::IMAGES_PER_CALL, min(RasterLimit::maxPages(), $lastPage - $firstPage + 1));
        $count = 0;
        $pixels = 0;
        $error = null;
        // Zeile für Zeile: Eine kleine PDF kann eine Million Bilder nennen
        $rest = '';
        $result = Shell::run($command, ToolTimeout::forSize($inputPath), onOutput: static function (string $chunk, bool $isError) use ($largest, $total, &$count, &$pixels, &$error, &$rest): void {
            if ($isError) {
                return;
            }
            $lines = explode("\n", $rest . $chunk);
            $rest = (string) array_pop($lines);
            foreach ($lines as $line) {
                // "   1     0 image     400   300  rgb  ...": Seite, Nummer, Art, Breite, Höhe
                if (preg_match('/^\s*\d+\s+\d+\s+\S+\s+(\d+)\s+(\d+)\s/', $line, $m) !== 1) {
                    continue;
                }
                $size = (int) $m[1] * (int) $m[2];
                $count++;
                // Auch das kleinste Bild belegt einen Block auf dem Datenträger
                $pixels += max($size, self::SMALLEST_IMAGE);
                if ($size > $largest) {
                    $error ??= "Bild mit {$m[1]} x {$m[2]} Pixeln, erlaubt sind {$largest}";
                } elseif ($pixels > $total) {
                    $error ??= "Bilder mit zusammen mehr als {$total} Pixeln";
                }
            }
        });
        if (!$result->isSuccessful()) {
            $error = 'Bilder nicht auflistbar (pdfimages -list)';
        }
        if ($error !== null) {
            return self::logErrorAndReturn(null, "Bilder werden nicht herausgezogen: {$error}", ['path' => $inputPath]);
        }

        return $count;
    }

    /**
     * Schreibt eine PDF neu als reines Schwarz-Weiß: Jede Seite wird gerastert,
     * jeder Bildpunkt ist danach schwarz oder weiß (ein Bit), die Seitenmaße
     * bleiben. Das Ergebnis besteht nur aus Bildern - Text ist nicht mehr
     * markierbar.
     *
     * Für Belege, die ein Drucker ohne Graustufen ausgibt (Thermo-
     * Etikettendrucker): Ein Etikett, das als geglättetes Bild vorliegt, hat
     * graue Kanten; der Drucker rastert sie, Schrift und Strichcode fransen
     * aus. Mit festem Schwellwert entscheidet diese Funktion selbst, statt es
     * dem Drucker zu überlassen. Farbe und Grauflächen gehen dabei verloren.
     *
     * @param int $dpi Auflösung des Ergebnisses; wird gesenkt, wenn eine Seite sonst über {@see RasterLimit::maxPixels()} läge
     * @param float $threshold Helligkeit 0..1, unter der ein Bildpunkt schwarz wird
     * @return int|null Seitenzahl des Ergebnisses, null bei Fehler, auch über {@see RasterLimit::maxPages()} Seiten
     */
    public static function toBlackAndWhite(string $inputPath, string $outputPath, int $dpi = 600, float $threshold = 0.5): ?int {
        if (!PDFHelper::isValidPdf($inputPath)) {
            self::logError('Ungültige PDF-Datei', ['path' => $inputPath]);
            return null;
        }
        if ($dpi < 72 || $threshold <= 0.0 || $threshold >= 1.0) {
            self::logError('Ungültige Angaben für Schwarz-Weiß', ['dpi' => $dpi, 'threshold' => $threshold]);
            return null;
        }
        if (!Config::getInstance()->isExecutableAvailable('gs-mono-png')) {
            self::logError('Ghostscript (gs-mono-png) ist nicht konfiguriert oder nicht verfügbar');
            return null;
        }

        $pageCount = PDFHelper::getPageCount($inputPath);
        $reason = 'Seitenzahl nicht lesbar';
        $effectiveDpi = $pageCount > 0 ? RasterLimit::dpiFor($inputPath, (float) $dpi, error: $reason) : null;
        if ($effectiveDpi === null) {
            self::logError('Seiten nicht rasterbar', ['path' => $inputPath, 'pages' => $pageCount, 'reason' => $reason]);
            return null;
        }
        // Ganze Zahl: aus ihr rechnet das Skript die Seitenmaße zurück
        $effectiveDpi = (int) max(1, floor($effectiveDpi));

        // Ohne Schwellwert rastert pngmono Grauwerte zu Punktmustern
        $postscript = sprintf('{%s lt {0} {1} ifelse} settransfer', NumberHelper::toUSFormat($threshold, 3));

        $workDir = TempPath::directory('pdf-mono');
        try {
            $images = [];
            for ($page = 1; $page <= $pageCount; $page++) {
                $image = sprintf('%s/seite-%04d.png', $workDir, $page);
                $output = [];
                $returnCode = 0;
                $ok = ConfinedTool::execute('gs-mono-png', [
                    '[DPI]' => (string) $effectiveDpi,
                    '[FIRST-PAGE]' => sprintf('-dFirstPage=%d', $page),
                    '[LAST-PAGE]' => sprintf('-dLastPage=%d', $page),
                    '[OUTPUT]' => $image,
                    '[POSTSCRIPT]' => $postscript,
                    '[INPUT]' => $inputPath,
                ], $output, $returnCode, ToolTimeout::forRendering($inputPath, 1), mergeStderr: true);

                if (!$ok || $returnCode !== 0 || !File::exists($image)) {
                    self::logError('Ghostscript-Rastern in Schwarz-Weiß fehlgeschlagen', [
                        'page' => $page,
                        'returnCode' => $returnCode,
                        'output' => implode("\n", $output),
                    ]);
                    return null;
                }
                $images[] = $image;
            }

            $pages = self::runScript('mutool-image-exact-page', 'image-exact-page.js', [
                '[OUTPUT]' => $outputPath,
                '[DPI]' => (string) $effectiveDpi,
                '[IMAGES]' => $images,
            ], ToolTimeout::forSize(...$images), written: $written);
            if ($pages === null || !$written) {
                return null;
            }

            self::logInfo('PDF in Schwarz-Weiß geschrieben', ['input' => $inputPath, 'pages' => $pages, 'dpi' => $effectiveDpi]);

            return $pages;
        } finally {
            Folder::delete($workDir, true);
        }
    }

    /**
     * Legt Bilder je auf eine Seite eines Blatts, ohne sie neu zu kodieren
     * (JPEG bleibt JPEG). Jedes Bild wird in den Bereich innerhalb des Rands
     * eingepasst und zentriert, über seine Größe bei 150 dpi nicht vergrößert.
     * Ein TIFF mit mehreren Seiten (Fax, Scan) ergibt je Seite ein Blatt; die
     * Aufnahmerichtung (EXIF) stellt das Bild aufrecht.
     *
     * @param list<string> $imagePaths Bilder in Seitenreihenfolge
     * @param string $sheet a3, a4, a5, letter oder legal
     * @param float $marginMm Rand rundum in Millimetern
     * @param string $orientation auto (Blatt dreht sich nach dem Bild), portrait oder landscape
     * @return int|null Seitenzahl des Ergebnisses (bei mehrseitigen TIFF mehr als Bilder), null bei Fehler
     */
    public static function imagesToPdf(array $imagePaths, string $outputPath, string $sheet = 'a4', float $marginMm = 0.0, string $orientation = 'auto'): ?int {
        $sheet = strtolower($sheet);
        $orientation = strtolower($orientation);
        if ($imagePaths === []) {
            self::logError('Keine Bilder angegeben');
            return null;
        }
        if (!in_array($sheet, self::SHEETS, true) || !in_array($orientation, self::ORIENTATIONS, true) || $marginMm < 0) {
            self::logError('Ungültige Blattangaben', ['sheet' => $sheet, 'orientation' => $orientation, 'marginMm' => $marginMm]);
            return null;
        }
        foreach ($imagePaths as $path) {
            if (!File::exists($path)) {
                self::logError('Bilddatei nicht gefunden', ['path' => $path]);
                return null;
            }
        }

        $workDir = null;
        try {
            foreach ($imagePaths as $index => $path) {
                // MuPDF erkennt ein TIFF vor 1.24 nur an der Endung
                if (self::isTiffWithoutExtension($path)) {
                    $workDir ??= TempPath::directory('tiff-pages');
                    File::copy($path, "$workDir/$index.tiff");
                    $imagePaths[$index] = "$workDir/$index.tiff";
                }
            }
            $pages = self::runScript('mutool-image-page', 'image-page.js', [
                '[OUTPUT]' => $outputPath,
                '[SHEET]' => $sheet,
                '[MARGIN-MM]' => NumberHelper::toUSFormat($marginMm),
                '[ORIENTATION]' => $orientation,
                // Mehrere Pfade als Liste: ein Argument je Bild
                '[IMAGES]' => $imagePaths,
            ], ToolTimeout::forSize(...$imagePaths), written: $written);
        } finally {
            if ($workDir !== null) {
                Folder::delete($workDir, true);
            }
        }
        if ($pages === null || !$written) {
            return null;
        }

        self::logInfo('Bilder auf PDF-Seiten gelegt', ['images' => count($imagePaths), 'pages' => $pages, 'sheet' => $sheet]);

        return $pages;
    }

    private static function isTiffWithoutExtension(string $path): bool {
        if (in_array(strtolower(File::extension($path)), ['tif', 'tiff'], true)) {
            return false;
        }
        $head = File::readPartial($path, 16);

        return $head !== false && File::mimeTypeFromMagicBytes($head) === 'image/tiff';
    }

    /**
     * Miniaturen aller Seiten in einem Aufruf, für Seitenübersichten. Seit
     * 0.32.1 zeigen sie die sichtbare Seite (CropBox), wie ein Betrachter.
     *
     * @param string $outputDir Verzeichnis (wird angelegt)
     * @param int $dpi Auflösung; 24 dpi ergibt rund 200 x 280 Pixel je A4-Seite
     * @param int $maxPages Obergrenze; darüber kommen nur die ersten Seiten
     * @return list<string> Pfade der PNG-Dateien in Seitenreihenfolge, leer bei Fehler
     */
    public static function thumbnails(string $inputPath, string $outputDir, int $dpi = 24, int $maxPages = self::MAX_THUMBNAILS): array {
        $count = PDFHelper::getPageCount($inputPath);
        if ($count < 1) {
            self::logError('Konnte Seitenzahl nicht ermitteln', ['path' => $inputPath]);
            return [];
        }

        return self::renderPages($inputPath, $outputDir, 'png', max(12, min(72, $dpi)), 1, min($count, max(1, $maxPages), RasterLimit::maxPages()), cropBox: true);
    }

    /**
     * Seiten, auf denen nichts zu sehen ist: Ihr Bild hat durchgehend eine Farbe.
     * Ein Scan einer leeren Seite gehört wegen seines Rauschens nicht dazu.
     *
     * @return list<int>|null Seitennummern (1-basiert); null, wenn sich nicht rastern lässt
     */
    public static function blankPages(string $inputPath): ?array {
        $tempDir = TempPath::directory('blank_pages');
        try {
            $files = self::renderPages($inputPath, $tempDir, dpi: self::BLANK_CHECK_DPI);
            $blank = [];
            foreach ($files as $index => $file) {
                $image = imagecreatefrompng($file);
                if ($image === false) {
                    return self::logErrorAndReturn(null, 'Seitenbild nicht lesbar', ['path' => $inputPath, 'page' => $index + 1]);
                }
                if (self::hasSingleColor($image)) {
                    $blank[] = $index + 1;
                }
            }

            return $files === [] ? null : $blank;
        } finally {
            Folder::delete($tempDir, true);
        }
    }

    private static function hasSingleColor(GdImage $image): bool {
        $width = imagesx($image);
        $height = imagesy($image);
        $color = imagecolorat($image, 0, 0);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if (imagecolorat($image, $x, $y) !== $color) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Gibt Seiten als Bilder aus, je Seite eine Datei.
     *
     * Seit 0.32.1 bekommt kein Bild mehr als {@see RasterLimit::maxPixels()}
     * Pixel: Wäre eine Seite des Bereichs mit $dpi größer (gemessen an der
     * größeren von MediaBox und CropBox), läuft der ganze Bereich mit
     * entsprechend geringerer Auflösung; sind die Seitenmaße nicht lesbar,
     * wird nichts gerastert. Ebenso ein Bereich über {@see RasterLimit::maxPages()}
     * Seiten: in kleineren Bereichen nacheinander aufrufen.
     *
     * @param string $outputDir Verzeichnis (wird angelegt)
     * @param string $format png oder jpeg
     * @param int $dpi Auflösung (12-600)
     * @param int $firstPage Erste Seite (1-basiert)
     * @param int $lastPage Letzte Seite (0 = bis zur letzten)
     * @param int $quality JPEG-Qualität 1-100
     * @param bool $cropBox Nur die sichtbare Seite (CropBox) rastern, seit 0.32.1; Vorgabe wie
     *                      bisher die MediaBox, deren Koordinaten auch die Wortboxen nutzen
     * @return list<string> Pfade in Seitenreihenfolge, leer bei Fehler
     */
    public static function renderPages(string $inputPath, string $outputDir, string $format = 'png', int $dpi = 150, int $firstPage = 1, int $lastPage = 0, int $quality = 85, bool $cropBox = false): array {
        $format = strtolower($format) === 'jpg' ? 'jpeg' : strtolower($format);
        if (!in_array($format, ['png', 'jpeg'], true)) {
            self::logError('Bildformat muss png oder jpeg sein', ['format' => $format]);
            return [];
        }
        if (!PDFHelper::isValidPdf($inputPath)) {
            self::logError('Ungültige PDF-Datei', ['path' => $inputPath]);
            return [];
        }

        $count = PDFHelper::getPageCount($inputPath);
        $firstPage = max(1, $firstPage);
        $lastPage = $lastPage < 1 || $lastPage > $count ? $count : $lastPage;
        if ($count < 1 || $firstPage > $lastPage) {
            self::logError('Seitenbereich liegt außerhalb der Datei', ['first' => $firstPage, 'last' => $lastPage, 'pages' => $count]);
            return [];
        }

        $executable = 'pdftoppm-range-' . $format;
        $config = Config::getInstance();
        if (!$config->isExecutableAvailable($executable)) {
            self::logError('pdftoppm ist nicht konfiguriert oder nicht verfügbar', ['executable' => $executable]);
            return [];
        }

        // Pixelgrenze: eine übergroße MediaBox hinter einer A4-CropBox kostete sonst Gigabytes
        $rasterDpi = RasterLimit::dpiFor($inputPath, max(12, min(600, $dpi)), $firstPage, $lastPage, $reason);
        if ($rasterDpi === null) {
            self::logError('Seiten werden nicht gerastert', ['path' => $inputPath, 'first' => $firstPage, 'last' => $lastPage, 'reason' => $reason]);
            return [];
        }

        $expected = $lastPage - $firstPage + 1;

        // pdftoppm nummeriert mit führenden Nullen in der Breite der Seitenzahl
        return StagedOutput::writeFiles($outputDir, static function (string $work) use ($config, $executable, $inputPath, $rasterDpi, $firstPage, $lastPage, $quality, $cropBox, $expected): ?int {
            $exitCode = PageRasterizer::run(
                $inputPath,
                $rasterDpi,
                $firstPage,
                $lastPage,
                static fn (int $first, int $last): ?string => $config->buildCommand($executable, [
                    '[DPI]' => RasterLimit::format($rasterDpi),
                    '[FIRST]' => (string) $first,
                    '[LAST]' => (string) $last,
                    '[QUALITY]' => (string) max(1, min(100, $quality)),
                    '[PDF-FILE]' => $inputPath,
                    '[OUTPUT-PREFIX]' => $work . '/page',
                ], $cropBox ? ['-cropbox'] : []),
                $messages
            );
            if ($exitCode === null) {
                self::logError('Konnte pdftoppm-Befehl nicht erstellen');
                return null;
            }
            if ($exitCode !== 0) {
                self::logError('pdftoppm fehlgeschlagen', ['returnCode' => $exitCode, 'output' => $messages]);
                return null;
            }

            return $expected;
        });
    }

    /**
     * Prüft ob die Seitenoperationen verfügbar sind (mutool konfiguriert).
     */
    public static function isAvailable(): bool {
        return Config::getInstance()->isExecutableAvailable('mutool-page-arrange');
    }

    /**
     * Textform einer Folge für page-arrange.js: "3:90,1,0,2:180" (0 = leere Seite).
     *
     * @param list<array{page: int, rotate?: int}> $sequence
     */
    public static function sequenceToString(array $sequence): ?string {
        if ($sequence === []) {
            self::logError('Die Seitenfolge ist leer');
            return null;
        }

        $items = [];
        foreach ($sequence as $entry) {
            $page = $entry['page'];
            $rotate = $entry['rotate'] ?? 0;
            if ($page < 0) {
                self::logError('Seitennummer darf nicht negativ sein (0 = leere Seite)', ['entry' => $entry]);
                return null;
            }
            if ($rotate % 90 !== 0) {
                self::logError('Drehung muss ein Vielfaches von 90 sein', ['entry' => $entry]);
                return null;
            }
            $rotate = (($rotate % 360) + 360) % 360;
            $items[] = $rotate === 0 ? (string) $page : $page . ':' . $rotate;
        }

        return implode(',', $items);
    }

    /**
     * Ruft ein MuPDF-Skript aus data/mupdf auf; die letzte Ausgabezeile ist
     * eine Zahl (Seiten oder Blätter des Ergebnisses). Die Ausgabedatei kommt
     * über {@see StagedOutput} an ihren Platz, scheitert das Skript, bleibt
     * das Ziel unberührt. Für die Helfer dieses Pakets, nicht für Aufrufer von
     * außen.
     *
     * @param array<string, string|list<string>> $replacements
     * @param float|null $timeout Zeitgrenze in Sekunden; null = nach Größe von [INPUT] ({@see ToolTimeout::forSize()})
     * @param list<PdfToolNote>|null $notes Hinweise des Skripts (Zeilen "note <kennung>") und
     *        {@see PdfToolNote::DamagedSource}, wenn MuPDF verlorenen Inhalt meldet
     * @param-out list<PdfToolNote> $notes
     * @param array<string>|null $lines Ausgabezeilen eines gelungenen Laufs
     * @param-out array<string> $lines
     * @param bool|null $written ob dieser Lauf die Ausgabedatei geschrieben hat; manche Skripte
     *        lassen es, wenn nichts zu tun war
     * @param-out bool $written
     */
    public static function runScript(string $executable, string $script, array $replacements, ?float $timeout = null, ?array &$notes = null, ?array &$lines = null, ?bool &$written = null): ?int {
        $notes = [];
        $lines = [];
        $written = false;
        $outputPath = $replacements['[OUTPUT]'] ?? '-';
        // "-": nur Antwortzeilen; ein Ordner nimmt je Teil eine Datei auf, ihn räumt der Aufrufer
        if (!is_string($outputPath) || in_array($outputPath, ['', '-'], true) || Folder::exists($outputPath)) {
            return self::executeScript($executable, $script, $replacements, $timeout, $notes, $lines);
        }

        $result = null;
        $produced = false;
        $written = StagedOutput::write($outputPath, static function (string $work) use ($executable, $script, $replacements, $timeout, &$notes, &$lines, &$result, &$produced): bool {
            $result = self::executeScript($executable, $script, ['[OUTPUT]' => $work] + $replacements, $timeout, $notes, $lines);

            return $produced = $result !== null && File::exists($work);
        });

        // Fertig, aber nicht ans Ziel gekommen: kein Ergebnis
        return $produced && !$written ? null : $result;
    }

    /**
     * Hinweise aus der Ausgabe eines Skripts; unbekannte Kennungen fallen weg.
     *
     * @param array<int, string> $output
     * @return list<PdfToolNote>
     */
    private static function notesFrom(array $output): array {
        $notes = [];
        foreach ($output as $line) {
            $note = str_starts_with($line, 'note ') ? PdfToolNote::tryFrom(trim(substr($line, 5))) : null;
            if ($note !== null && !in_array($note, $notes, true)) {
                $notes[] = $note;
            }
        }
        if (!in_array(PdfToolNote::DamagedSource, $notes, true) && PDFDamageHelper::reported($output)) {
            $notes[] = PdfToolNote::DamagedSource;
        }

        return $notes;
    }

    /**
     * @param array<string, string|list<string>> $replacements
     * @param list<PdfToolNote>|null $notes
     * @param-out list<PdfToolNote> $notes
     * @param array<string>|null $lines
     * @param-out array<string> $lines
     */
    private static function executeScript(string $executable, string $script, array $replacements, ?float $timeout, ?array &$notes, ?array &$lines): ?int {
        $notes = [];
        $lines = [];
        $config = Config::getInstance();
        if (!$config->isExecutableAvailable($executable)) {
            self::logError('mutool ist nicht konfiguriert oder nicht verfügbar', ['executable' => $executable]);
            return null;
        }

        $command = $config->buildCommand($executable, [
            '[SCRIPT]' => self::scriptPath($script),
            '[LIB]' => self::libraryPath(),
        ] + $replacements);
        if ($command === null) {
            self::logError('Konnte mutool-Befehl nicht erstellen', ['executable' => $executable]);
            return null;
        }

        $output = [];
        $returnCode = 0;
        $timeout ??= ToolTimeout::forSize(self::inputOf($replacements));
        if (!Shell::executeShellCommand($command . ' 2>&1', $output, $returnCode, timeout: $timeout) || $returnCode !== 0) {
            self::logError('MuPDF-Skript fehlgeschlagen', [
                'script' => $script,
                'returnCode' => $returnCode,
                'output' => implode("\n", $output),
            ]);

            // Was der erste Versuch geschrieben hat, darf nicht als Ergebnis des zweiten gelten
            if (is_string($replacements['[OUTPUT]'] ?? null) && File::isFile($replacements['[OUTPUT]'])) {
                File::delete($replacements['[OUTPUT]']);
            }

            return self::retryAfterRewrite($executable, $script, $replacements, $timeout, $notes);
        }

        $result = (int) trim((string) end($output));
        if ($result < 1) {
            self::logError('MuPDF-Skript ohne Ergebnis', ['script' => $script, 'output' => implode("\n", $output)]);
            return null;
        }
        $notes = self::notesFrom($output);
        $lines = $output;

        return $result;
    }

    /**
     * Skripte, deren Eingabe nicht neu geschrieben werden darf: Ghostscript
     * (pdfwrite) uebernimmt eingebettete Dateien nicht - ein Anhang-Skript
     * auf der Kopie verloere die vorhandenen Anhaenge, statt einen
     * hinzuzufuegen.
     */
    private const NO_REWRITE_SCRIPTS = ['pdf-attach.js', 'pdf-check.js', 'page-extras.js'];

    /**
     * Die Eingabedatei eines Skriptaufrufs ([INPUT]); leer, wenn keine genannt ist.
     *
     * @param array<string, string|list<string>> $replacements
     */
    private static function inputOf(array $replacements): string {
        $input = $replacements['[INPUT]'] ?? '';

        return is_string($input) ? $input : '';
    }

    /**
     * Zweiter Versuch auf einer von Ghostscript neu geschriebenen Eingabe:
     * MuPDF 1.19 (Ubuntu 22.04) liest manche PDFlib-Dateien mit Nachtraegen
     * nicht ("object was not found in its object stream"), 1.25 schon;
     * Ghostscript loest Objektstroeme und Nachtraege auf, die Seitengeometrie
     * bleibt. Gilt fuer jedes Skript mit [INPUT] ausser {@see NO_REWRITE_SCRIPTS};
     * ein zweites Scheitern bleibt ein Scheitern.
     *
     * @param array<string, string|list<string>> $replacements
     * @param list<PdfToolNote> $notes
     */
    private static function retryAfterRewrite(string $executable, string $script, array $replacements, ?float $timeout, array &$notes): ?int {
        $input = self::inputOf($replacements);
        $config = Config::getInstance();
        if ($input === '' || !File::exists($input) || in_array($script, self::NO_REWRITE_SCRIPTS, true) || !$config->isExecutableAvailable('gs-rewrite')) {
            return null;
        }
        $rewritten = TempPath::file('mupdf_rewrite', 'pdf');
        try {
            $output = [];
            $returnCode = 0;
            $ok = ConfinedTool::execute('gs-rewrite', ['[INPUT]' => $input, '[OUTPUT]' => $rewritten], $output, $returnCode, ToolTimeout::forSize($input), mergeStderr: true);
            if ($ok !== true || $returnCode !== 0 || !File::exists($rewritten)) {
                self::logError('Neu schreiben mit Ghostscript fehlgeschlagen', ['script' => $script, 'returnCode' => $returnCode]);
                return null;
            }

            $command = $config->buildCommand($executable, [
                '[SCRIPT]' => self::scriptPath($script),
                '[LIB]' => self::libraryPath(),
                '[INPUT]' => $rewritten,
            ] + $replacements);
            $output = [];
            if ($command === null || !Shell::executeShellCommand($command . ' 2>&1', $output, $returnCode, timeout: $timeout) || $returnCode !== 0) {
                self::logError('MuPDF-Skript auch auf der neu geschriebenen Datei fehlgeschlagen', ['script' => $script, 'returnCode' => $returnCode, 'output' => implode("\n", $output)]);
                return null;
            }
            $result = (int) trim((string) end($output));
            if ($result < 1) {
                return null;
            }
            $notes = [...self::notesFrom($output), PdfToolNote::SourceRewritten];
            self::logWarning('MuPDF-Skript erst nach Neuschreiben mit Ghostscript moeglich (mutool las die Datei nicht)', ['script' => $script, 'input' => $input]);

            return $result;
        } finally {
            if (File::exists($rewritten)) {
                File::delete($rewritten);
            }
        }
    }
}
