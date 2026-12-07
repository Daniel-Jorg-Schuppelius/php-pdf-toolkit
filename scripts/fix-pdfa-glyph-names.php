#!/usr/bin/env php
<?php
/*
 * Created on   : Mon Dec 07 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : fix-pdfa-glyph-names.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

/*
 * Benennt in den PDF/A-Textschriften die Glyphen um, die anders heissen als in
 * der WinAnsi-Kodierung (Type1GlyphNames). Nach jedem Neuerzeugen der Gruppe
 * pdfa aus tc-font-mirror ausfuehren (data/fonts/README.md); ein zweiter Lauf
 * aendert nichts.
 *
 * Aufruf: php scripts/fix-pdfa-glyph-names.php [Verzeichnis]
 */

use CommonToolkit\Helper\FileSystem\File;
use PDFToolkit\Helper\{FontDataHelper, Type1GlyphNames};

require dirname(__DIR__) . '/vendor/autoload.php';

$directory = $argv[1] ?? FontDataHelper::getLocalFontPath() . '/' . FontDataHelper::GROUP_PDFA;
$changed = 0;
foreach (glob($directory . '/*.json') ?: [] as $definitionPath) {
    $json = File::read($definitionPath);
    $definition = json_decode($json, true);
    // Symbol und ZapfDingbats haben eine eigene Kodierung
    if (!is_array($definition) || ($definition['type'] ?? null) !== 'Type1' || ($definition['enc'] ?? null) !== 'cp1252') {
        continue;
    }
    $programPath = $directory . '/' . $definition['file'];
    $program = gzuncompress(File::read($programPath));
    if ($program === false || strlen($program) !== $definition['size1'] + $definition['size2']) {
        fwrite(STDERR, basename($programPath) . ": Laengen passen nicht zur Definition\n");
        exit(1);
    }

    $result = Type1GlyphNames::rename($program, $definition['size1']);
    if ($result['renamed'] === []) {
        continue;
    }
    // Nur die beiden Laengen ersetzen, der Rest der Definition bleibt byteweise gleich
    $json = preg_replace(['~"size1":\d+~', '~"size2":\d+~'], ['"size1":' . $result['clear'], '"size2":' . $result['encrypted']], $json, 1);
    File::write($programPath, (string) gzcompress($result['program'], 9));
    File::write($definitionPath, (string) $json);
    echo basename($definitionPath) . ': ' . implode(', ', $result['renamed']) . "\n";
    $changed++;
}
echo "{$changed} Schrift(en) geaendert\n";
