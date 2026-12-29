<?php
/*
 * Created on   : Thu Jul 30 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ParallelShell.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\Helper\Shell;

/**
 * Führt mehrere Shell-Kommandos nebenläufig aus.
 *
 * Gedacht für die seitenweise OCR und das Rastern davor ({@see PageRasterizer}):
 * ein Tesseract-Prozess je Seite, mehrere gleichzeitig. Das lohnt erst, seit jeder Prozess auf einen Thread begrenzt
 * ist ({@see \PDFToolkit\Readers\TesseractReader::OMP_SINGLE_THREAD}) — ohne
 * das Limit konkurrieren die Prozesse um dieselben Kerne und der parallele
 * Lauf ist langsamer als der sequentielle (gemessen 2026-07-30: 3:12 gegen
 * 2:45 für sieben Seiten; mit Limit 11,6s).
 *
 * Die Ausführung übernimmt {@see Shell::executeParallel()}: jeder Prozess hat
 * eine Zeitgrenze, nach deren Ablauf sein ganzer Prozessbaum endet.
 */
final class ParallelShell {
    /** Obergrenze gleichzeitiger Prozesse, unabhängig von der Kernzahl. */
    private const MAX_PROCESSES = 16;

    /** Grenze der Anwendung für diesen PHP-Prozess; null = keine */
    private static ?int $configuredLimit = null;

    /**
     * Begrenzt die gleichzeitigen Werkzeugprozesse der Texterkennung und des Rasterns
     * für diesen PHP-Prozess, etwa in einem Worker, der sich den Rechner mit anderen teilt.
     * Gilt für {@see run()} und als `--jobs` für OCRmyPDF, das sonst je Kern
     * einen Prozess startet ({@see ConfinedTool}).
     *
     * @param int|null $maxProcesses null = ohne Grenze der Anwendung; kleiner als 1 zählt als 1
     */
    public static function configure(?int $maxProcesses): void {
        self::$configuredLimit = $maxProcesses === null ? null : max(1, $maxProcesses);
    }

    /** Die mit {@see configure()} gesetzte Grenze, null = keine. */
    public static function configuredLimit(): ?int {
        return self::$configuredLimit;
    }

    /**
     * Führt die Kommandos aus und liefert die Exit-Codes unter denselben Schlüsseln.
     *
     * Die Ausgabe der Prozesse wird verworfen — die Aufrufer lesen ihre
     * Ergebnisse aus Dateien. Ein Kommando, das die Zeitgrenze überschreitet,
     * meldet {@see Shell::EXIT_TIMEOUT}; eines, das nicht startet, -1.
     *
     * @param array<string|int, string> $commands
     * @param int|null $maxParallel null = Kernzahl (auf MAX_PROCESSES begrenzt); nie mehr als {@see configuredLimit()}
     * @param float|null $timeout Zeitgrenze je Kommando in Sekunden; null = {@see ToolTimeout::PAGE}
     * @return array<string|int, int> Exit-Code je Schlüssel
     */
    public static function run(array $commands, ?int $maxParallel = null, ?float $timeout = null): array {
        if ($commands === []) {
            return [];
        }

        return Shell::executeParallel($commands, self::limit($maxParallel), $timeout ?? ToolTimeout::PAGE);
    }

    /**
     * So viele Prozesse laufen in {@see run()} höchstens gleichzeitig (seit 0.47.0).
     *
     * @param int|null $maxParallel null = Kernzahl (auf MAX_PROCESSES begrenzt); nie mehr als {@see configuredLimit()}
     */
    public static function limit(?int $maxParallel = null): int {
        return max(1, min($maxParallel ?? self::cpuCount(), self::$configuredLimit ?? self::MAX_PROCESSES, self::MAX_PROCESSES));
    }

    /**
     * Zahl der nutzbaren CPU-Kerne (Fallback 4, wenn nicht ermittelbar).
     */
    public static function cpuCount(): int {
        $cpuInfo = File::tryRead('/proc/cpuinfo');
        if ($cpuInfo !== null) {
            $cores = preg_match_all('/^processor\s*:/m', $cpuInfo);
            if ($cores > 0) {
                return $cores;
            }
        }

        return 4;
    }
}
