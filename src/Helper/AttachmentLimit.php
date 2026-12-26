<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AttachmentLimit.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use PDFToolkit\Config\Config;

/**
 * Größengrenzen für eingebettete Dateien (seit 0.44.0).
 *
 * Anhänge liegen komprimiert in der PDF: 300 KB Datei ergeben 300 MB auf der
 * Platte, und wer den Inhalt danach in den Speicher liest, beendet den Prozess,
 * bevor er aufräumen kann. Die Größe steht vorher nirgends verlässlich;
 * begrenzt wird deshalb, was pdfdetach schreiben darf.
 *
 * Zwei Werte, weil Platte und Speicher verschieden viel vertragen: Dateien aus
 * {@see PDFAttachmentHelper} und Inhalte, die
 * {@see \PDFToolkit\Readers\ZugferdReader} als Zeichenkette liefert.
 *
 * Konfiguration: `PDFSettings.attachment_max_bytes` und
 * `PDFSettings.attachment_max_content_bytes`, für einen Prozess vorrangig
 * {@see configure()}.
 */
final class AttachmentLimit {
    use ErrorLog;

    /** Vorgabe für Dateien: 256 MiB, je Anhang und zusammen je Lauf über alle Anhänge */
    public const int DEFAULT_MAX_BYTES = 268_435_456;

    /** Vorgabe für Inhalte im Speicher: 20 MiB, passt mit einer Kopie in memory_limit 128M */
    public const int DEFAULT_MAX_CONTENT_BYTES = 20_971_520;

    private static ?int $configuredMaxBytes = null;
    private static ?int $configuredMaxContentBytes = null;

    /**
     * Setzt die Grenzen für diesen Prozess, vorrangig vor der Konfiguration; null
     * kehrt zu ihr zurück.
     *
     * @throws InvalidArgumentException bei einer Grenze unter 1
     */
    public static function configure(?int $maxBytes = null, ?int $maxContentBytes = null): void {
        if (($maxBytes ?? 1) < 1 || ($maxContentBytes ?? 1) < 1) {
            self::logErrorAndThrow(InvalidArgumentException::class, 'Die Größengrenze für Anhänge muss mindestens 1 Byte sein.');
        }
        self::$configuredMaxBytes = $maxBytes;
        self::$configuredMaxContentBytes = $maxContentBytes;
    }

    /**
     * Setzt die Einstellung aus configure() zurück (Tests).
     */
    public static function reset(): void {
        self::configure();
    }

    /** Höchstgröße einer Datei in Bytes. */
    public static function maxBytes(): int {
        return self::$configuredMaxBytes ?? Config::getInstance()->positiveInt('attachment_max_bytes', self::DEFAULT_MAX_BYTES);
    }

    /** Höchstgröße eines Inhalts in Bytes, der in den Speicher gelesen wird. */
    public static function maxContentBytes(): int {
        return self::$configuredMaxContentBytes ?? Config::getInstance()->positiveInt('attachment_max_content_bytes', self::DEFAULT_MAX_CONTENT_BYTES);
    }

    /**
     * Vorsatz für ein sh-Kommando, dessen Ausgabedatei nicht größer als $maxBytes
     * werden soll. Die Grenze liegt bis zu zwei Blöcke darüber: Eine abgebrochene
     * Datei ist dadurch immer größer als erlaubt und von einer vollständigen zu
     * unterscheiden, auch wenn das Werkzeug den Abbruch nicht meldet. Unter
     * Windows leer, dort zählt nur die Größe danach.
     */
    public static function shellPrefix(int $maxBytes): string {
        // POSIX zählt in Blöcken von 512 Bytes; ohne -c 0 schriebe der Abbruch einen Speicherauszug
        return PHP_OS_FAMILY === 'Windows' ? '' : 'ulimit -c 0 2>/dev/null; ulimit -f ' . (intdiv($maxBytes, 512) + 1) . ' 2>/dev/null; ';
    }
}
