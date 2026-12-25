<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFDamageHelper.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use PDFToolkit\Config\Config;
use PDFToolkit\Enums\PdfToolNote;

/**
 * Erkennt schadhafte PDFs (abgebrochener Download, beschädigter Anhang).
 *
 * Ghostscript und MuPDF arbeiten über kaputte Stellen hinweg und enden mit
 * Rückgabewert 0; dass Seiteninhalt fehlt, steht nur in ihrer Ausgabe (oder
 * nirgends, `mutool clean`). {@see reported()} liest diese Zeilen,
 * {@see inspect()} liest jede Seite einmal mit data/mupdf/pdf-check.js.
 */
final class PDFDamageHelper {
    /**
     * Meldungen, nach denen Seiteninhalt fehlen kann. Reine Formfehler
     * ("repaired or ignored", fehlendes endobj, neu gebaute Querverweise)
     * zählen nicht: Daran geht nichts verloren.
     */
    private const LOSS = [
        // Ghostscript; die zweite Zeile der Meldung "Output may be incorrect." steht auch hinter Harmlosem
        '/\*\*\*\* Error: Page drawing error occurred/i',
        '/\*\*\*\* Error: (?:Couldn.t get page info|page not found)/i',
        // MuPDF
        '/zlib error/i',
        '/premature end of data in/i',
        '/content stream is not a stream/i',
        '/non-page object in page tree/i',
        '/object out of range/i',
    ];

    public static function isAvailable(): bool {
        return Config::getInstance()->isExecutableAvailable('mutool-pdf-check');
    }

    /**
     * Meldet ein Werkzeug (Ghostscript, MuPDF), dass Inhalt fehlen kann?
     *
     * @param array<string> $output Ausgabezeilen samt Fehlerausgabe
     */
    public static function reported(array $output): bool {
        foreach ($output as $line) {
            foreach (self::LOSS as $pattern) {
                if (preg_match($pattern, $line) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Liest jede Seite einmal.
     *
     * @return array{pages: int, marks: int, damaged: bool}|null Seitenzahl laut Datei, gezeichnete
     *         Zeichen, Bilder und Linien, Schaden; null, wenn MuPDF die Datei nicht lesen kann
     */
    public static function inspect(string $path): ?array {
        $output = [];
        $pages = PDFPageHelper::runScript('mutool-pdf-check', 'pdf-check.js', ['[INPUT]' => $path], ToolTimeout::forSize($path), $notes, $output);
        if ($pages === null) {
            return null;
        }
        $marks = 0;
        foreach ($output as $line) {
            if (str_starts_with($line, 'marks ')) {
                $marks = (int) substr($line, 6);
            }
        }

        return ['pages' => $pages, 'marks' => $marks, 'damaged' => in_array(PdfToolNote::DamagedSource, $notes, true)];
    }
}
