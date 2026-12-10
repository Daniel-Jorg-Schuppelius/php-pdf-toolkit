<?php
/*
 * Created on   : Wed Dec 09 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LigatureRepair.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

/**
 * Setzt Ligaturen wieder ein, die pdftotext aus dem Wort genommen hat.
 *
 * Hintergrund: PDFs aus iOS/Quartz setzen "ft", "fl", "tt" als eine Glyphe
 * mit ActualText. pdftotext (Poppler 25) stellt diesen Text nicht an die
 * Stelle der Glyphe, sondern ans Seitenende - im Wort bleibt ein Loch
 * ("Microso" statt "Microsoft", "Au adung" statt "Aufladung"), vor dem
 * Seitenvorschub stehen die Ligaturen je auf einer eigenen Zeile.
 *
 * Die Glyphennamen-Ebene ({@see GlyphNameLayer}) liest dieselbe Datei
 * vollstaendig, haelt aber die Spalten nicht buendig. Deshalb wird nicht der
 * Text getauscht, sondern Zeile fuer Zeile nur das Fehlende eingesetzt: Eine
 * Layoutzeile wird repariert, wenn es eine vollstaendige Zeile gibt, die sich
 * von ihr ausschliesslich durch Ligaturen unterscheidet. Alles andere bleibt,
 * wie pdftotext es geliefert hat.
 */
final class LigatureRepair {
    /** Ligaturen, laengste zuerst. */
    private const TOKENS = ['ffi', 'ffl', 'ff', 'fi', 'fl', 'ft', 'tt', 'fj', 'tf', 'fb', 'fh', 'fk'];

    private const TOKEN_ALTERNATION = 'ffi|ffl|ff|fi|fl|ft|tt|fj|tf|fb|fh|fk';

    /** Alleinstehende Ligatur-Zeilen unmittelbar vor dem Seitenvorschub (oder Textende). */
    private const STRAY_LINES_RE = '/^[ \t]*(?:' . self::TOKEN_ALTERNATION . ')[ \t]*(?:\R|\z)(?=(?:[ \t]*(?:' . self::TOKEN_ALTERNATION . ')[ \t]*(?:\R|\z))*(?:\f|\z))/mu';

    /**
     * Traegt der Layouttext die Spur versetzter Ligaturen?
     */
    public static function isNeeded(string $layoutText): bool {
        return preg_match('/^[ \t]*(?:' . self::TOKEN_ALTERNATION . ')[ \t]*\R(?=(?:[ \t]*(?:' . self::TOKEN_ALTERNATION . ')[ \t]*\R)*\f)/mu', $layoutText) === 1;
    }

    /**
     * @param string $layoutText Text von pdftotext -layout (mit Seitenvorschueben).
     * @param string $completeText Vollstaendiger Text derselben Datei, zeilenweise (Glyphennamen-Ebene).
     * @return string Layouttext mit eingesetzten Ligaturen, ohne die versetzten Zeilen am Seitenende.
     */
    public static function repair(string $layoutText, string $completeText): string {
        $candidates = [];
        foreach (preg_split('/\R/u', $completeText) ?: [] as $complete) {
            if (preg_match('/' . self::TOKEN_ALTERNATION . '/', $complete) !== 1) {
                continue;
            }
            $candidates[self::key($complete)][] = $complete;
        }
        if ($candidates === []) {
            return $layoutText;
        }

        $text = preg_replace(self::STRAY_LINES_RE, '', $layoutText) ?? $layoutText;
        $lines = explode("\n", $text);
        foreach ($lines as $index => $line) {
            $key = self::key($line);
            if ($key === '' || !isset($candidates[$key])) {
                continue;
            }
            foreach ($candidates[$key] as $complete) {
                $repaired = self::align($line, $complete);
                if ($repaired !== null) {
                    $lines[$index] = $repaired;
                    break;
                }
            }
        }

        return implode("\n", $lines);
    }

    /** Vergleichsschluessel: nur Buchstaben und Ziffern, ohne jede Ligatur. */
    private static function key(string $line): string {
        $compact = preg_replace('/[^\p{L}\p{N}]+/u', '', $line) ?? '';

        return str_replace(self::TOKENS, '', $compact);
    }

    /**
     * Legt die Layoutzeile ueber die vollstaendige Zeile und setzt ein, was
     * fehlt. null, wenn sich die Zeilen nicht nur durch Ligaturen unterscheiden
     * oder nichts fehlt.
     */
    private static function align(string $line, string $complete): ?string {
        $source = mb_str_split($line);
        $target = mb_str_split($complete);
        $sourceLength = count($source);
        $targetLength = count($target);
        /** @var list<string> $out */
        $out = [];
        $t = 0;
        $inserted = 0;
        // Zeichen, um die die Zeile gewachsen ist - wird an der naechsten
        // breiten Luecke wieder eingespart, damit die Spalten stehen bleiben.
        $debt = 0;

        $s = 0;
        while ($s < $sourceLength) {
            if (self::isBlank($source[$s])) {
                $run = 1;
                while ($s + $run < $sourceLength && self::isBlank($source[$s + $run])) {
                    $run++;
                }
                $keep = $run;
                if ($debt > 0 && $run >= $debt + 2) {
                    $keep = $run - $debt;
                    $debt = 0;
                }
                array_push($out, ...array_slice($source, $s, $keep));
                $s += $run;
                continue;
            }

            $gap = false;
            while ($t < $targetLength && self::isBlank($target[$t])) {
                $t++;
                $gap = true;
            }
            if ($t < $targetLength && self::same($source[$s], $target[$t])) {
                $out[] = $source[$s];
                $s++;
                $t++;
                continue;
            }

            // Die vollstaendige Zeile traegt hier eine Ligatur, die der Quelle fehlt.
            $token = self::tokenAt($target, $t);
            if ($token === null) {
                return null;
            }
            $t += strlen($token);
            $debt = max(0, $debt + self::insert($out, $token, attach: !$gap && $t > strlen($token), wordContinues: $t < $targetLength && !self::isBlank($target[$t])));
            $inserted++;
        }

        // Ligatur am Zeilenende ("Microso" am Ende einer Zweckzeile)
        $gap = false;
        while ($t < $targetLength) {
            if (self::isBlank($target[$t])) {
                $t++;
                $gap = true;
                continue;
            }
            $token = self::tokenAt($target, $t);
            if ($token === null) {
                return null;
            }
            $t += strlen($token);
            self::insert($out, $token, attach: !$gap, wordContinues: false);
            $gap = false;
            $inserted++;
        }

        return $inserted > 0 ? implode('', $out) : null;
    }

    /**
     * Setzt die Ligatur ans Ende von $out.
     *
     * @param list<string> $out
     * @param bool $attach Die Ligatur gehoert zum Wort davor: Sie rueckt vor den
     *                     Leerraum, den die Quelle an dieser Stelle schon traegt.
     * @param bool $wordContinues Nach der Ligatur geht dasselbe Wort weiter: Der
     *                     Leerraum davor ist das Loch von pdftotext und entfaellt.
     * @return int Um so viele Zeichen ist die Zeile gewachsen (negativ: geschrumpft).
     */
    private static function insert(array &$out, string $token, bool $attach, bool $wordContinues): int {
        $length = strlen($token);
        if (!$attach) {
            array_push($out, ...str_split($token));

            return $length;
        }

        $blanks = [];
        while ($out !== [] && self::isBlank($out[array_key_last($out)])) {
            array_unshift($blanks, array_pop($out));
        }
        array_push($out, ...str_split($token));
        if ($wordContinues) {
            return $length - count($blanks);
        }
        // Wortende: Leerraum bleibt, gibt aber die Breite der Ligatur ab
        $keep = $blanks === [] ? 0 : max(1, count($blanks) - $length);
        array_push($out, ...array_slice($blanks, count($blanks) - $keep));

        return $length - (count($blanks) - $keep);
    }

    /**
     * @param list<string> $chars
     */
    private static function tokenAt(array $chars, int $offset): ?string {
        foreach (self::TOKENS as $token) {
            if (implode('', array_slice($chars, $offset, strlen($token))) === $token) {
                return $token;
            }
        }

        return null;
    }

    private static function isBlank(string $char): bool {
        return $char === ' ' || $char === "\t" || $char === "\f" || $char === "\r";
    }

    /** Gleich, oder beide Satzzeichen (die Glyphennamen-Ebene faltet Striche und Anfuehrungen). */
    private static function same(string $a, string $b): bool {
        return $a === $b || (preg_match('/^[^\p{L}\p{N}]$/u', $a) === 1 && preg_match('/^[^\p{L}\p{N}]$/u', $b) === 1);
    }
}
