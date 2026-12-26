<?php
/*
 * Created on   : Sat Oct 18 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFSanitizeHelper.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use ERRORToolkit\Traits\ErrorLog;
use PDFToolkit\Config\Config;
use PDFToolkit\Enums\PdfToolNote;

/**
 * PDF bereinigen, bevor sie das Haus verlässt: Formularfelder und
 * Anmerkungen einbrennen (Ghostscript, {@see flatten()}) oder Anmerkungen,
 * Verknüpfungen, Formulare, JavaScript, eingebettete Dateien, private
 * Anwendungsdaten, ausgeblendete Ebenen und Lesezeichen entfernen
 * (data/mupdf/pdf-sanitize.js, {@see sanitize()}). Metadaten entfernt
 * {@see PDFMetadataHelper::clear()}.
 */
final class PDFSanitizeHelper {
    use ErrorLog;

    /** Kommentare, Stempel, Markierungen (nicht: Verknüpfungen, Felder, Dateianhänge) */
    public const REMOVE_ANNOTATIONS = 'annots';
    /** Verknüpfungen */
    public const REMOVE_LINKS = 'links';
    /** Formularfelder samt AcroForm, XFA und Signaturen; ohne vorheriges Einbrennen verschwinden die Werte */
    public const REMOVE_FORMS = 'forms';
    /** JavaScript, wo immer es hängt (Dokument, Lesezeichen, Folgeaktionen, Medien, XFA), und die AA-Aktionen an Dokument, Seiten, Anmerkungen, Feldern */
    public const REMOVE_JAVASCRIPT = 'javascript';
    /** Eingebettete Dateien, wo immer sie hängen: Names/EmbeddedFiles, Dateianhang-Anmerkungen, /AF (E-Rechnung, PDF/A-3), Mappe */
    public const REMOVE_ATTACHMENTS = 'attachments';
    /** Private Anwendungsdaten (PieceInfo) und Seitenminiaturen (Thumb) - Metadaten, die {@see PDFMetadataHelper::clear()} nicht erreicht */
    public const REMOVE_PRIVATE_DATA = 'private';
    /** Inhalte ausgeblendeter Ebenen (Optional Content) samt der Ebenen; sichtbare Ebenen bleiben */
    public const REMOVE_HIDDEN_LAYERS = 'layers';
    /** Lesezeichen */
    public const REMOVE_OUTLINE = 'outline';

    /**
     * Die fünf Schritte, die es seit ADR-0037 gibt. "Alles" im Sinn der
     * Aufrufer bleibt diese Liste; die später hinzugekommenen Schritte
     * ({@see EXTENDED_REMOVALS}) nennt der Aufrufer ausdrücklich.
     */
    public const REMOVALS = [self::REMOVE_ANNOTATIONS, self::REMOVE_LINKS, self::REMOVE_FORMS, self::REMOVE_JAVASCRIPT, self::REMOVE_ATTACHMENTS];

    /** Schritte seit dem Scan vom 03.12.2026 (S4-02) */
    public const EXTENDED_REMOVALS = [self::REMOVE_PRIVATE_DATA, self::REMOVE_HIDDEN_LAYERS, self::REMOVE_OUTLINE];

    /**
     * Brennt Formularfelder und Anmerkungen in den Seiteninhalt ein
     * (Ghostscript pdfwrite ohne PreserveAnnots): Was der Leser sieht, bleibt
     * sichtbar, ist aber nicht mehr änderbar. Text bleibt Text.
     */
    public static function flatten(string $inputPath, string $outputPath): bool {
        if (!PDFHelper::isValidPdf($inputPath)) {
            self::logError('Ungültige PDF-Datei', ['path' => $inputPath]);
            return false;
        }
        $config = Config::getInstance();
        if (!$config->isExecutableAvailable('gs-flatten')) {
            self::logError('Ghostscript ist nicht konfiguriert oder nicht verfügbar (gs-flatten)');
            return false;
        }
        $written = StagedOutput::write($outputPath, static function (string $work) use ($inputPath): bool {
            $output = [];
            $returnCode = 0;
            $ok = ConfinedTool::execute('gs-flatten', ['[INPUT]' => $inputPath, '[OUTPUT]' => $work], $output, $returnCode, ToolTimeout::forSize($inputPath), mergeStderr: true);
            if ($ok === null) {
                self::logError('Konnte gs-flatten-Befehl nicht erstellen');
                return false;
            }
            if (!$ok || $returnCode !== 0) {
                self::logError('Ghostscript (Einbrennen) fehlgeschlagen', ['returnCode' => $returnCode, 'output' => implode("\n", $output)]);
                return false;
            }

            return true;
        });
        if (!$written) {
            return false;
        }

        self::logInfo('PDF-Formulare und Anmerkungen eingebrannt', ['input' => $inputPath]);

        return true;
    }

    /**
     * Entfernt die genannten Bestandteile; der Seiteninhalt bleibt.
     *
     * Entfernt heißt: nicht mehr in der Datei. Das Skript löst auch die
     * Verweise aus Strukturbaum, Elternfeldern und Antworten und sieht danach
     * jedes Objekt der geschriebenen Datei an; steht noch etwas davon darin,
     * ist das Ergebnis null und die Ausgabe verworfen.
     *
     * @param list<string> $removals Werte aus {@see REMOVALS} und {@see EXTENDED_REMOVALS}
     * @param list<PdfToolNote>|null $notes Hinweise zum Ergebnis
     * @param-out list<PdfToolNote> $notes
     * @return int|null Seitenzahl der Datei, null bei Fehler
     */
    public static function sanitize(string $inputPath, string $outputPath, array $removals, ?array &$notes = null): ?int {
        $notes = [];
        if (!PDFHelper::isValidPdf($inputPath)) {
            self::logError('Ungültige PDF-Datei', ['path' => $inputPath]);
            return null;
        }
        $what = [];
        foreach ($removals as $removal) {
            if (!in_array($removal, self::REMOVALS, true) && !in_array($removal, self::EXTENDED_REMOVALS, true)) {
                self::logError('Unbekannter Bereinigungsschritt', ['removal' => $removal]);
                return null;
            }
            $what[$removal] = true;
        }
        if ($what === []) {
            self::logError('Nichts zu bereinigen');
            return null;
        }

        $pages = PDFPageHelper::runScript('mutool-pdf-sanitize', 'pdf-sanitize.js', [
            '[INPUT]' => $inputPath,
            '[OUTPUT]' => $outputPath,
            '[WHAT]' => implode(',', array_keys($what)),
        ], notes: $notes, written: $written);
        if ($pages === null || !$written) {
            return null;
        }

        self::logInfo('PDF bereinigt', ['input' => $inputPath, 'removed' => array_keys($what), 'pages' => $pages]);

        return $pages;
    }

    public static function isAvailable(): bool {
        return Config::getInstance()->isExecutableAvailable('mutool-pdf-sanitize');
    }

    public static function isFlattenAvailable(): bool {
        return Config::getInstance()->isExecutableAvailable('gs-flatten');
    }
}
