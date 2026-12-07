#!/usr/bin/env php
<?php
/*
 * Created on   : Thu Dec 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : install-tessdata.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

/*
 * Stellt Tesseract-Sprachdaten in einem Datenverzeichnis bereit (Deploy, CI).
 *
 * Geladen wird vom festen Commit des tessdata-Repos, jede Datei wird gegen
 * data/tesseract/checksums.json geprueft (Groesse und SHA-256). Zur Laufzeit
 * laedt das Toolkit nur in das konfigurierte Verzeichnis
 * (PDFSettings/tesseract_data_path) und nur, solange PDFSettings/tesseract_download
 * nicht abgeschaltet ist - auf Servern: hier bereitstellen, dort abschalten.
 */

use PDFToolkit\Helper\TesseractDataHelper;

$autoload = null;
foreach ([dirname(__DIR__) . '/vendor/autoload.php', dirname(__DIR__, 3) . '/autoload.php'] as $candidate) {
    if (is_file($candidate)) {
        $autoload = $candidate;
        break;
    }
}
if ($autoload === null) {
    fwrite(STDERR, "vendor/autoload.php nicht gefunden - zuerst composer install\n");
    exit(2);
}
require $autoload;

$path = null;
$languages = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--path=')) {
        $path = substr($arg, 7);
    } elseif (str_starts_with($arg, '--lang=')) {
        $languages = substr($arg, 7);
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Verwendung:\n"
            . "  php scripts/install-tessdata.php [--path=VERZEICHNIS] [--lang=deu+eng]\n\n"
            . "  --path  Zielverzeichnis; Vorgabe: PDFSettings/tesseract_data_path, sonst data/tesseract des Pakets\n"
            . "  --lang  Sprachen mit + getrennt; Vorgabe: deu+eng (osd kommt immer dazu)\n"
            . '          bekannt: ' . implode(', ', TesseractDataHelper::SUPPORTED_LANGUAGES) . "\n";
        exit(0);
    } else {
        fwrite(STDERR, "Unbekanntes Argument: $arg (--help zeigt die Verwendung)\n");
        exit(2);
    }
}

$path = $path !== null && $path !== '' ? rtrim($path, '/') : (TesseractDataHelper::configuredDataPath() ?? TesseractDataHelper::getLocalDataPath());
if ($languages !== null && !TesseractDataHelper::isSupportedLanguage($languages, $path)) {
    fwrite(STDERR, "Sprachangabe nicht unterstuetzt: $languages\n");
    exit(2);
}

$ok = TesseractDataHelper::ensureTrainedData($path, $languages) && TesseractDataHelper::ensureConfigs($path);
if (!$ok) {
    fwrite(STDERR, "Sprachdaten unvollstaendig in $path - Einzelheiten im Log\n");
    exit(1);
}

echo 'Sprachdaten bereit in ' . $path . ': ' . implode(', ', array_map('basename', glob($path . '/*.traineddata') ?: [])) . "\n";
exit(0);
