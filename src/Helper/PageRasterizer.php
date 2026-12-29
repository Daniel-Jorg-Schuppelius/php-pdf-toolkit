<?php
/*
 * Created on   : Tue Dec 29 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PageRasterizer.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use Closure;
use CommonToolkit\Helper\FileSystem\{File, Folder};
use Throwable;

/**
 * Rastert die Seiten einer PDF in mehreren Abschnitten gleichzeitig (seit 0.47.0).
 *
 * pdftoppm rechnet auf einem Kern, der größte Teil der Zeit geht in das Packen der
 * PNG-Bilder. Ein Farbscan mit 40 Seiten brauchte in einem Lauf 52 s, je Seite ein
 * Prozess auf 8 Threads 11 s (gemessen 29.12.2026, 300 dpi, poppler 25.03).
 *
 * Die Bilder sind dieselben wie aus einem Lauf, auch ihre Namen: pdftoppm richtet
 * die Breite der Nummer nach der Seitenzahl der PDF, nicht nach dem Abschnitt.
 */
final class PageRasterizer {
    /**
     * Abschnitte je Prozess. Mehrere, weil Seiten verschieden lange brauchen; nicht
     * je Seite einer, weil jeder Prozess die PDF neu öffnet (rund 0,05 s).
     */
    private const int SPANS_PER_PROCESS = 4;

    /** Zeichen der Meldungen: Zu einer beschädigten PDF schreibt pdftoppm sonst Tausende Zeilen ins Protokoll */
    private const int MAX_MESSAGES = 1000;

    /**
     * Führt den Befehl für jeden Abschnitt aus. Gleichzeitig laufen höchstens
     * {@see ParallelShell::limit()} Prozesse und nur so viele, wie
     * {@see RasterLimit::parallelPages()} für die größte Seite zulässt.
     *
     * @param float $dpi Auflösung des Laufs aus {@see RasterLimit::dpiFor()}
     * @param Closure(int, int): ?string $command Befehl für die Seiten von bis; null = nicht konfiguriert
     * @param string|null $messages Referenz: Meldungen des ersten gescheiterten Abschnitts, sonst leer
     * @param-out string $messages
     * @return int|null 0 = alle Abschnitte fertig, sonst der Exit-Code des ersten
     *                  gescheiterten; null, wenn der Befehl nicht konfiguriert ist
     */
    public static function run(string $pdfPath, float $dpi, int $firstPage, int $lastPage, Closure $command, ?string &$messages = null): ?int {
        $messages = '';
        $pages = $lastPage - $firstPage + 1;
        $processes = min($pages, ParallelShell::limit());
        if ($processes > 1) {
            $processes = min($processes, RasterLimit::parallelPages($pdfPath, $dpi, $firstPage, $lastPage));
        }

        // Neben den Bildern dürfte nichts liegen: Aufrufer zählen die Dateien ihres Ordners
        try {
            $logDir = TempPath::directory('pdf_raster');
        } catch (Throwable $e) {
            $messages = $e->getMessage();

            return -1;
        }
        try {
            $commands = [];
            $size = $processes > 1 ? max(1, intdiv($pages, $processes * self::SPANS_PER_PROCESS)) : $pages;
            for ($first = $firstPage; $first <= $lastPage; $first += $size) {
                $span = $command($first, min($lastPage, $first + $size - 1));
                if ($span === null) {
                    return null;
                }
                $commands[$first] = $span . ' 2>' . escapeshellarg("{$logDir}/{$first}");
            }

            $exitCodes = ParallelShell::run($commands, $processes, ToolTimeout::forRendering($pdfPath, $size));
            foreach (array_keys($commands) as $first) {
                $exitCode = $exitCodes[$first] ?? -1;
                if ($exitCode !== 0) {
                    $messages = mb_strimwidth(trim(File::tryRead("{$logDir}/{$first}") ?? ''), 0, self::MAX_MESSAGES, '...');

                    return $exitCode;
                }
            }

            return 0;
        } finally {
            Folder::delete($logDir, true);
        }
    }
}
