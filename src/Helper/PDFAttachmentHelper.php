<?php
/*
 * Created on   : Sat Oct 18 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFAttachmentHelper.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\{Platform, Shell};
use ERRORToolkit\Traits\ErrorLog;
use PDFToolkit\Config\Config;
use PDFToolkit\Enums\AttachmentFailure;

/**
 * Eingebettete Dateien (Anhänge, EmbeddedFiles) einer PDF: auflisten und
 * herauslösen über pdfdetach (poppler), einbetten über data/mupdf/pdf-attach.js.
 * Die Rechnungs-XML einer ZUGFeRD-PDF liest {@see \PDFToolkit\Readers\ZugferdReader};
 * dieser Helfer behandelt Anhänge jeder Art.
 */
final class PDFAttachmentHelper {
    use ErrorLog;

    /** Längster Anhangsname in Bytes, den die Namensliste trägt */
    public const MAX_NAME_LENGTH = 200;

    /** Katalogschlüssel: pdfdetach -save <Nummer> -o <Datei> ({@see extractOne()}). */
    public const SAVE_ONE_COMMAND = 'pdfdetach-save';

    /**
     * Namen der eingebetteten Dateien in der Reihenfolge der Datei.
     *
     * @return list<string> leer, wenn es keine gibt oder pdfdetach fehlt
     */
    public static function list(string $pdfPath): array {
        return self::names($pdfPath) ?? [];
    }

    /**
     * @return list<string>|null null, wenn sich die Anhänge nicht auflisten ließen
     */
    private static function names(string $pdfPath): ?array {
        $config = Config::getInstance();
        if (!$config->isExecutableAvailable('pdfdetach-list')) {
            self::logError('pdfdetach ist nicht konfiguriert oder nicht verfügbar');
            return null;
        }
        $command = $config->buildCommand('pdfdetach-list', ['[PDF-FILE]' => $pdfPath]);
        if ($command === null) {
            self::logError('Konnte pdfdetach-Befehl nicht erstellen');
            return null;
        }

        $output = [];
        $returnCode = 0;
        if (!Shell::executeShellCommand($command . ' 2>&1', $output, $returnCode, timeout: ToolTimeout::PROBE) || $returnCode !== 0) {
            self::logError('pdfdetach -list fehlgeschlagen', ['returnCode' => $returnCode, 'output' => implode("\n", $output)]);
            return null;
        }

        return self::parseList($output);
    }

    /**
     * Namen aus der Ausgabe von `pdfdetach -list` ("2 embedded files", dann je
     * Zeile "1: name.ext"). Nur die jeweils nächste Nummer zählt: ein Name mit
     * Zeilenumbruch darf keine Einträge vortäuschen, die Stelle in der Liste
     * bleibt die Nummer für {@see extractOne()}.
     *
     * @internal
     * @param list<string> $lines
     * @return list<string>
     */
    public static function parseList(array $lines): array {
        $names = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*(\d+):(?:\s(.*))?$/', $line, $m) === 1 && (int) $m[1] === count($names) + 1) {
                $names[] = $m[2] ?? '';
            }
        }

        return $names;
    }

    /**
     * Löst alle eingebetteten Dateien in einen Ordner, jede nach ihrer Nummer
     * ({@see extractOne()}) als "attachment-001.bin", "attachment-002.bin", ...
     * Der eingebettete Name stammt aus der PDF und bestimmt keinen Pfad; er
     * steht an derselben Stelle in {@see list()}. Seit 0.44.0 dürfen alle
     * zusammen höchstens {@see AttachmentLimit::maxBytes()} belegen.
     *
     * @param AttachmentFailure|null $failure Referenz: warum das Ergebnis leer ist; null = es gibt keine Anhänge
     * @param-out AttachmentFailure|null $failure
     * @return list<string> Pfade in der Reihenfolge der Datei; leer ohne Anhänge oder
     *                      wenn sich einer nicht lösen ließ (dann bleibt keine Datei zurück)
     */
    public static function extractAll(string $pdfPath, string $outputDir, ?AttachmentFailure &$failure = null): array {
        $names = self::names($pdfPath);
        $failure = $names === null ? AttachmentFailure::Unreadable : null;
        if ($names === null || $names === []) {
            return [];
        }

        Folder::create($outputDir, 0700);
        $files = [];
        $remaining = AttachmentLimit::maxBytes();
        foreach (array_keys($names) as $index) {
            if ($index > 0) {
                $remaining -= File::size($files[$index - 1]);
            }
            $files[] = $path = sprintf('%s/attachment-%03d.bin', $outputDir, $index + 1);
            if (!self::extractOne($pdfPath, $index + 1, $path, $remaining, $failure)) {
                foreach (array_filter($files, File::exists(...)) as $written) {
                    File::delete($written);
                }

                return [];
            }
        }

        self::logInfo('Anhänge aus PDF gelöst', ['input' => $pdfPath, 'attachments' => count($files)]);

        return $files;
    }

    /**
     * Sichert einen eingebetteten Anhang nach seiner Nummer (1 = erster Eintrag
     * von {@see list()}) unter $targetPath (`pdfdetach -save <Nummer> -o <Datei>`):
     * den Ausgabepfad bestimmt der Aufrufer, der eingebettete Name - aus der PDF,
     * also vom Ersteller der Datei - berührt das Dateisystem nie. Anders als
     * `pdfdetach -saveall` hängt das nicht an popplers eigenem Schutz gegen
     * Pfadanteile im Namen (erst ab 24.03, und nur ein Präfixvergleich).
     *
     * @param int|null $maxBytes Höchstgröße der entpackten Datei; null = {@see AttachmentLimit::maxBytes()} (seit 0.44.0)
     * @param AttachmentFailure|null $failure Referenz: Grund, wenn die Datei fehlt, sonst null
     * @param-out AttachmentFailure|null $failure
     * @return bool true, wenn die Datei danach unter $targetPath liegt (seit 0.34.0); eine
     *              zu große oder unvollständige bleibt nicht liegen
     */
    public static function extractOne(string $pdfPath, int $number, string $targetPath, ?int $maxBytes = null, ?AttachmentFailure &$failure = null): bool {
        $failure = AttachmentFailure::Unreadable;
        $maxBytes ??= AttachmentLimit::maxBytes();
        $command = Config::getInstance()->buildCommand(self::SAVE_ONE_COMMAND, ['[NUMBER]' => (string) $number, '[OUTPUT-FILE]' => $targetPath, '[PDF-FILE]' => $pdfPath]);
        if ($command === null) {
            self::logError(self::SAVE_ONE_COMMAND . ' ist nicht konfiguriert');
            return false;
        }

        $existed = File::exists($targetPath);
        $output = [];
        $returnCode = 0;
        // Der Rückgabewert wird hier ausgewertet: An der Größengrenze beendet der Kernel pdfdetach
        $ran = Shell::executeShellCommand(AttachmentLimit::shellPrefix($maxBytes) . $command . ' 2>&1', $output, $returnCode, expectedResultCode: null, timeout: ToolTimeout::forSize($pdfPath));
        clearstatcache(true, $targetPath);
        $written = File::exists($targetPath);

        if ($written && File::size($targetPath) > $maxBytes) {
            $failure = AttachmentFailure::TooLarge;
            self::logError("Anhang {$number} ist entpackt größer als {$maxBytes} Bytes und wird nicht entnommen", ['path' => $pdfPath]);
            File::delete($targetPath);
            return false;
        }
        if (!$ran || $returnCode !== 0) {
            self::logError("pdfdetach für Anhang {$number} fehlgeschlagen (Exit {$returnCode}): " . implode(' ', array_slice($output, -3)));
            if ($written && !$existed) {
                File::delete($targetPath);
            }
            return false;
        }
        if ($written) {
            $failure = null;
        }

        return $written;
    }

    /**
     * Bettet Dateien ein; ein Anhang gleichen Namens wird ersetzt, andere bleiben.
     *
     * @param list<array{path: string, name: string, mime?: string, description?: string}> $files
     * @return int|null Zahl der Anhänge in der Datei danach, null bei Fehler
     */
    public static function attach(string $inputPath, string $outputPath, array $files): ?int {
        if (!PDFHelper::isValidPdf($inputPath)) {
            self::logError('Ungültige PDF-Datei', ['path' => $inputPath]);
            return null;
        }
        $lines = [];
        foreach ($files as $file) {
            $path = $file['path'];
            $name = self::cleanName($file['name']);
            if ($path === '' || !File::exists($path)) {
                self::logError('Anzuhängende Datei fehlt', ['path' => $path]);
                return null;
            }
            if ($name === '') {
                self::logError('Anhang ohne Namen', ['path' => $path]);
                return null;
            }
            $mime = self::cleanField((string) ($file['mime'] ?? ''));
            if ($mime !== '' && preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $mime) !== 1) {
                $mime = '';
            }
            $lines[] = $path . "\t" . $name . "\t" . $mime . "\t" . self::cleanField((string) ($file['description'] ?? ''));
        }
        if ($lines === []) {
            self::logError('Keine Datei zum Einbetten');
            return null;
        }

        $dir = Platform::getTempDirectory() . '/pdfattach_' . bin2hex(random_bytes(8));
        Folder::create($dir, 0700);
        $dataFile = $dir . '/files.txt';

        try {
            File::write($dataFile, implode("\n", $lines) . "\n");

            $count = PDFPageHelper::runScript('mutool-pdf-attach', 'pdf-attach.js', [
                '[INPUT]' => $inputPath,
                '[OUTPUT]' => $outputPath,
                '[DATA-FILE]' => $dataFile,
            ], ToolTimeout::forSize($inputPath, ...array_map(static fn (array $f): string => (string) $f['path'], $files)), written: $written);
        } finally {
            Folder::delete($dir, true);
        }
        if ($count === null || !$written) {
            return null;
        }

        self::logInfo('Dateien in PDF eingebettet', ['input' => $inputPath, 'attached' => count($lines), 'total' => $count]);

        return $count;
    }

    /** pdfdetach konfiguriert und vorhanden (Auflisten und Herauslösen, seit 0.34.0 auch je Nummer)? */
    public static function isAvailable(): bool {
        $config = Config::getInstance();

        return $config->isExecutableAvailable('pdfdetach-list') && $config->isExecutableAvailable(self::SAVE_ONE_COMMAND);
    }

    /** mutool für das Einbetten konfiguriert und vorhanden? */
    public static function isAttachAvailable(): bool {
        return Config::getInstance()->isExecutableAvailable('mutool-pdf-attach');
    }

    /**
     * Anhangsname ohne Pfadanteile, Tabulatoren und Zeilenumbrüche; gekürzt.
     */
    public static function cleanName(string $name): string {
        // Anzeigename, kein Dateisystempfad: Umlaute und Leerzeichen bleiben,
        // Pfadanteile und Steuerzeichen fallen weg
        $clean = File::sanitizeDisplayName(trim((string) preg_replace('/[\r\n\t]+/', ' ', $name)), 1000, '');
        $clean = trim(str_replace(['/', '\\'], '_', $clean));
        if (strlen($clean) > self::MAX_NAME_LENGTH) {
            // Endung behalten, den Stamm zeichenweise kuerzen (Umlaute sind mehrere Bytes)
            $extension = File::extension($clean);
            $suffix = $extension === '' ? '' : '.' . $extension;
            $base = File::filename($clean, false);
            while ($base !== '' && strlen($base) + strlen($suffix) > self::MAX_NAME_LENGTH) {
                $base = mb_substr($base, 0, mb_strlen($base) - 1);
            }
            $clean = $base . $suffix;
        }

        return $clean;
    }

    private static function cleanField(string $value): string {
        return trim((string) preg_replace('/[\r\n\t]+/', ' ', $value));
    }
}
