<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFPageExtrasHelper.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\FileSystem\File;
use PDFToolkit\Config\Config;
use PDFToolkit\Enums\PdfToolNote;

/**
 * Was neben dem Seiteninhalt steht: Anmerkungen (Formularfelder, Stempel,
 * Kommentare) und ausgeblendete Ebenen.
 *
 * Werkzeuge, die nur den Inhalt einer Seite übernehmen (mutool merge, FPDI,
 * Seiten als Form einbetten), lassen beides stillschweigend zurück: Ein
 * ausgefülltes Formular sieht danach leer aus, Ausgeblendetes wird sichtbar.
 * Die Helfer dieses Pakets sehen deshalb vorher nach ({@see inspect()}) und
 * bereiten die Datei vor (data/mupdf/page-extras.js). Ohne mutool arbeiten sie
 * wie bisher.
 */
final class PDFPageExtrasHelper {
    /** Zuletzt angesehene Datei: Beim Teilen fragt jeder Teil nach derselben */
    private static ?string $inspectedKey = null;

    /** @var array{pages: int, annotations: int, hiddenLayers: int}|null */
    private static ?array $inspected = null;

    public static function isAvailable(): bool {
        return Config::getInstance()->isExecutableAvailable('mutool-page-extras');
    }

    /**
     * Seiten, Einträge in den Anmerkungslisten und ausgeblendete Ebenen einer
     * PDF; null, wenn mutool fehlt oder die Datei nicht liest.
     *
     * @return array{pages: int, annotations: int, hiddenLayers: int}|null
     */
    public static function inspect(string $path): ?array {
        if (!self::isAvailable() || !File::exists($path)) {
            return null;
        }
        clearstatcache(true, $path);
        $key = $path . '|' . File::size($path) . '|' . File::modifiedTime($path) . '|' . fileinode($path);
        if (self::$inspectedKey === $key) {
            return self::$inspected;
        }

        $pages = PDFPageHelper::runScript('mutool-page-extras', 'page-extras.js', ['[INPUT]' => $path, '[OUTPUT]' => '-', '[ACTION]' => 'inspect'], lines: $lines);
        $found = ['pages' => (int) $pages, 'annotations' => 0, 'hiddenLayers' => 0];
        foreach ($lines as $line) {
            if (preg_match('/^(annots|hidden-layers) (\d+)$/', $line, $match) === 1) {
                $found[$match[1] === 'annots' ? 'annotations' : 'hiddenLayers'] = (int) $match[2];
            }
        }
        self::$inspectedKey = $key;
        self::$inspected = $pages === null ? null : $found;

        return self::$inspected;
    }

    /**
     * Trägt die Datei etwas, das ein Werkzeug nur für Seiteninhalt verliert?
     */
    public static function hasExtras(string $path): bool {
        $found = self::inspect($path);

        return $found !== null && ($found['annotations'] > 0 || $found['hiddenLayers'] > 0);
    }

    /**
     * Legt sichtbare Anmerkungen in den Seiteninhalt und entfernt
     * Ausgeblendetes, für Werkzeuge, die nur den Inhalt übernehmen.
     *
     * @param list<PdfToolNote>|null $notes Hinweise zum Ergebnis
     * @param-out list<PdfToolNote> $notes
     * @return bool|null true = $outputPath geschrieben, false = nichts zu tun, null = gescheitert
     */
    public static function intoContent(string $inputPath, string $outputPath, ?array &$notes = null): ?bool {
        return self::prepare($inputPath, $outputPath, 'content', $notes);
    }

    /**
     * Entfernt den Inhalt ausgeblendeter Ebenen samt der Ebenen.
     *
     * @param list<PdfToolNote>|null $notes Hinweise zum Ergebnis
     * @param-out list<PdfToolNote> $notes
     * @return bool|null true = $outputPath geschrieben, false = nichts zu tun, null = gescheitert
     */
    public static function withoutHiddenLayers(string $inputPath, string $outputPath, ?array &$notes = null): ?bool {
        return self::prepare($inputPath, $outputPath, 'layers', $notes);
    }

    /**
     * @param list<PdfToolNote>|null $notes
     * @param-out list<PdfToolNote> $notes
     */
    private static function prepare(string $inputPath, string $outputPath, string $action, ?array &$notes = null): ?bool {
        $notes = [];
        if (!self::isAvailable()) {
            return null;
        }
        // Das Skript schreibt nur, wenn etwas zu tun war
        if (File::exists($outputPath)) {
            File::delete($outputPath);
        }
        if (PDFPageHelper::runScript('mutool-page-extras', 'page-extras.js', ['[INPUT]' => $inputPath, '[OUTPUT]' => $outputPath, '[ACTION]' => $action], notes: $notes) === null) {
            return null;
        }

        return File::exists($outputPath);
    }
}
