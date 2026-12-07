<?php
/*
 * Created on   : Mon Dec 07 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Type1GlyphNames.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use InvalidArgumentException;

/**
 * Glyphnamen eines Type-1-Schriftprogramms lesen und umbenennen.
 *
 * Die PDF/A-Schriften aus tc-font-mirror nennen drei Glyphen anders als die
 * WinAnsi-Kodierung, unter der TCPDF sie einbettet: `ssharp`, `middot` und
 * `micro` statt `germandbls`, `periodcentered` und `mu`. Ein Prüfer sucht den
 * Namen der Kodierung im Schriftprogramm, findet ihn nicht und meldet das
 * Zeichen als fehlend (veraPDF, PDF/A-3b 6.2.11.4.1 und 6.2.11.5).
 *
 * Ein Schriftprogramm besteht aus einem Klartextteil (mit der eingebauten
 * Kodierung) und einem eexec-verschlüsselten Teil (mit den Zeichenprogrammen).
 */
final class Type1GlyphNames {
    /**
     * Name im Schriftprogramm, dazu der Name der WinAnsi-Kodierung (Codes 223, 183, 181).
     *
     * @var array<string, string>
     */
    public const WIN_ANSI_ALIASES = [
        'ssharp' => 'germandbls',
        'middot' => 'periodcentered',
        'micro' => 'mu',
    ];

    private const EEXEC_KEY = 55665;

    /**
     * @return list<string> Namen der Zeichenprogramme
     */
    public static function names(string $program, int $clearLength): array {
        preg_match_all('~/([A-Za-z0-9_.]+) \d+ (?:RD|-\|) ~', self::crypt(substr($program, $clearLength), false), $matches);

        return $matches[1];
    }

    /**
     * Benennt Glyphen um, im verschlüsselten Teil und in der eingebauten
     * Kodierung. Ein Paar entfällt, wenn der alte Name fehlt oder es den neuen
     * schon gibt.
     *
     * @param array<string, string> $aliases alter Name als Schlüssel, neuer Name als Wert
     * @return array{program: string, clear: int, encrypted: int, renamed: list<string>}
     */
    public static function rename(string $program, int $clearLength, array $aliases = self::WIN_ANSI_ALIASES): array {
        if ($clearLength <= 0 || $clearLength >= strlen($program)) {
            throw new InvalidArgumentException('Klartextlänge passt nicht zum Schriftprogramm');
        }
        $clear = substr($program, 0, $clearLength);
        $plain = self::crypt(substr($program, $clearLength), false);
        $existing = self::names($program, $clearLength);

        $renamed = [];
        foreach ($aliases as $from => $to) {
            if (!in_array($from, $existing, true) || in_array($to, $existing, true)) {
                continue;
            }
            // Nur der Kopf eines Zeichenprogramms; die Bytes dahinter sind binär
            $plain = preg_replace('~/' . preg_quote($from, '~') . '( \d+ (?:RD|-\|) )~', '/' . $to . '$1', $plain, 1, $count);
            if ($plain === null || $count !== 1) {
                throw new InvalidArgumentException("Zeichenprogramm {$from} nicht eindeutig");
            }
            $clear = (string) preg_replace('~(dup \d+ ?)/' . preg_quote($from, '~') . '( put)~', '$1/' . $to . '$2', $clear);
            $renamed[] = $from;
        }

        $encrypted = self::crypt($plain, true);

        return ['program' => $clear . $encrypted, 'clear' => strlen($clear), 'encrypted' => strlen($encrypted), 'renamed' => $renamed];
    }

    /**
     * eexec nach Adobe Type 1 Font Format, Abschnitt 7.2. Die ersten vier
     * Bytes des Klartexts sind Füllung und bleiben beim Rückweg erhalten.
     */
    private static function crypt(string $data, bool $encrypt): string {
        $key = self::EEXEC_KEY;
        $out = '';
        for ($i = 0, $length = strlen($data); $i < $length; $i++) {
            $in = ord($data[$i]);
            $byte = $in ^ ($key >> 8);
            $key = ((($encrypt ? $byte : $in) + $key) * 52845 + 22719) & 0xFFFF;
            $out .= chr($byte);
        }

        return $out;
    }
}
