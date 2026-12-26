<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : StagedOutput.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use ERRORToolkit\Traits\ErrorLog;
use Throwable;

/**
 * Ausgabedatei eines Werkzeugs: im Temp-Ordner gebaut, erst das gültige
 * Ergebnis kommt an sein Ziel.
 *
 * Schriebe das Werkzeug selbst dorthin, bliebe nach einem Abbruch eine halbe
 * Datei liegen, eine vorhandene Datei wäre verloren (auch die Quelle, wenn sie
 * das Ziel ist), und eine alte zählte als Ergebnis eines Laufs, der nichts
 * geschrieben hat.
 *
 * Das letzte Stück geht über eine Datei neben dem Ziel und Umbenennen: Reicht
 * der Platz nicht, bleibt die vorhandene Datei, wie sie war.
 */
final class StagedOutput {
    use ErrorLog;

    /**
     * Lässt $build in eine leere Arbeitsdatei schreiben und bringt sie an ihr Ziel.
     *
     * @param callable(string): bool $build bekommt den Pfad der noch nicht vorhandenen
     *        Arbeitsdatei; false = kein Ergebnis, das Ziel bleibt unberührt
     * @return bool true, wenn $outputPath das Ergebnis dieses Aufrufs enthält
     */
    public static function write(string $outputPath, callable $build): bool {
        $directory = TempPath::directory('pdf_output');
        try {
            $extension = File::extension($outputPath);
            $work = $directory . '/ausgabe' . ($extension === '' ? '' : '.' . $extension);

            return $build($work) && self::deliver($work, $outputPath);
        } finally {
            Folder::delete($directory, true);
        }
    }

    /**
     * Wie {@see write()} für ein Werkzeug, das mehrere Dateien schreibt: Es
     * bekommt einen leeren Ordner innerhalb von $outputDir, erst der
     * vollständige Satz rückt heraus. Andere Dateien in $outputDir zählen
     * nicht dazu, gleichnamige werden ersetzt.
     *
     * @param string $outputDir wird angelegt
     * @param callable(string): ?int $build bekommt den Ordner; Zahl der Dateien, die er
     *        danach enthalten muss, null = kein Ergebnis
     * @return list<string> Pfade nach Namen sortiert, leer bei Fehler
     */
    public static function writeFiles(string $outputDir, callable $build): array {
        Folder::create($outputDir);
        $outputDir = Folder::getRealPath($outputDir);
        // Im Ziel statt im Temp-Ordner: Umbenennen kostet auch bei tausend Seitenbildern nichts
        $directory = Folder::createTemp('.pdf_output_', 0700, $outputDir);
        $written = [];
        try {
            $expected = $build($directory);
            if ($expected === null) {
                return [];
            }
            $files = Folder::findByPattern($directory, '*');
            if (count($files) !== $expected) {
                return self::logErrorAndReturn([], 'Werkzeug hat nicht alle Dateien geschrieben', ['expected' => $expected, 'written' => count($files)]);
            }
            sort($files, SORT_NATURAL);
            foreach ($files as $file) {
                $target = $outputDir . '/' . File::filename($file);
                if (!File::tryRename($file, $target)) {
                    array_map(File::tryDelete(...), $written);

                    return self::logErrorAndReturn([], 'Ausgabe ließ sich nicht ans Ziel schreiben', ['output' => $target]);
                }
                $written[] = $target;
            }

            return $written;
        } finally {
            Folder::delete($directory, true);
        }
    }

    /**
     * Kopiert ein fertiges Ergebnis ans Ziel; $file bleibt liegen.
     *
     * @return bool false, wenn $file fehlt oder leer ist oder das Ziel sich nicht schreiben lässt
     */
    public static function deliver(string $file, string $outputPath): bool {
        clearstatcache(true, $file);
        if ((File::trySize($file) ?? 0) === 0) {
            self::logError('Werkzeug hat keine Ausgabe geschrieben', ['output' => $outputPath]);
            return false;
        }
        // Umbenennen ersetzte einen Link statt der Datei, auf die er zeigt
        $target = File::isLink($outputPath) && File::exists($outputPath) ? File::getRealPath($outputPath) : $outputPath;
        if (File::exists($target) && !File::isFile($target)) {
            // Gerät oder Pipe: Umbenennen setzte eine Datei an seine Stelle
            return File::copyStream($file, $target);
        }

        $exists = File::isFile($target);
        $directory = File::directory($target);
        if ($exists && !Folder::isWritable($directory, false)) {
            // Hier entsteht keine zweite Datei: Es bleibt nur, die vorhandene zu überschreiben
            $written = self::copy($file, $target);

            return $written || self::logErrorAndReturn(false, 'Ausgabe ließ sich nicht ans Ziel schreiben', ['output' => $target]);
        }

        $beside = null;
        try {
            // Rechte der vorhandenen Datei, sonst die eines Werkzeugs, das selbst schreibt
            $permissions = $exists ? (int) File::permissions($target, false) : 0666 & ~umask();
            $beside = File::createTemp('', '.pdf_output_', null, $permissions, $directory);
            if (self::copy($file, $beside) && File::tryRename($beside, $target)) {
                $beside = null;

                return true;
            }
        } catch (Throwable $e) {
            self::logDebug('Keine Datei neben dem Ziel anlegbar: ' . $e->getMessage(), ['output' => $target]);
        } finally {
            if ($beside !== null) {
                File::tryDelete($beside);
            }
        }

        return self::logErrorAndReturn(false, 'Ausgabe ließ sich nicht ans Ziel schreiben', ['output' => $target]);
    }

    /**
     * Kopiert und zählt nach: Auf einem vollen Datenträger endet das Schreiben ohne Fehler zu früh.
     */
    private static function copy(string $file, string $target): bool {
        if (!File::copyStream($file, $target)) {
            return false;
        }
        clearstatcache(true, $target);

        return File::trySize($target) === File::trySize($file);
    }
}
