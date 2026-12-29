<?php
/*
 * Created on   : Thu Nov 12 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : RasterLimit.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\Data\NumberHelper;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use PDFToolkit\Config\Config;
use PDFToolkit\Entities\PageSize;

/**
 * Pixelgrenze der Rasterwege (seit 0.32.1) und ihre Seitengrenze (seit 0.44.0) -
 * die Werte an dieser einen Stelle, wie die Zeitgrenzen in {@see ToolTimeout}.
 *
 * pdfinfo nennt als Seitengröße die CropBox, pdftoppm rastert ohne -cropbox
 * die MediaBox. Eine 1,6-KB-PDF mit A4-CropBox und 9000 x 9000 pt MediaBox
 * bestand deshalb jede Prüfung der Seitengröße und kostete mit 200 dpi
 * 2,4 GB Speicher und 17 s je Seite. Jeder Rasterweg des Pakets fragt vorher
 * hier nach, gemessen an der größeren der beiden Boxen
 * ({@see \PDFToolkit\Entities\PageBoxes::largest()}), egal welche gerastert wird:
 *
 * - pdftoppm (Vorschau, Seitenbilder, Miniaturen, Barcodes, Tesseract-OCR):
 *   {@see dpiFor()} senkt die Auflösung des Laufs so weit, dass keine Seite
 *   mehr als {@see maxPixels()} Pixel bekommt. Seiten unter der Grenze
 *   behalten die verlangte Auflösung.
 * - OCRmyPDF wählt die Auflösung selbst (mindestens {@see OCRMYPDF_DPI} für
 *   Seiten mit Text oder Vektorinhalt) und rastert die MediaBox mit Ghostscript:
 *   {@see fits()} weist Dateien mit zu großen Seiten vorher ab.
 *
 * Sind die Seitenmaße nicht lesbar, wird nicht gerastert.
 *
 * Eine PDF von 200 KB kann 20.000 leere Seiten tragen; jede kostet ein Seitenbild
 * im Temp-Ordner und einen Tesseract-Lauf. Mehr als {@see maxPages()} Seiten auf
 * einmal werden deshalb abgelehnt, nicht gekürzt: Ein stiller Schnitt sähe aus wie
 * das ganze Dokument. Wer einen Seitenbereich angibt, für den zählt nur dieser.
 *
 * Konfiguration: `PDFSettings.raster_max_pixels` (Pixel je Seite) und
 * `PDFSettings.raster_max_pages`, für einen Prozess vorrangig {@see configure()}
 * und {@see configureMaxPages()}.
 */
final class RasterLimit {
    use ErrorLog;

    /**
     * Vorgabe: 150 Megapixel je Seite. A0 mit 300 dpi (139 MP) und A1 mit den
     * 400 dpi von OCRmyPDF (124 MP) passen; pdftoppm braucht an der Grenze rund
     * 0,6 GB (gemessen 12.11.2026, poppler 25.03: knapp 4 Byte je Pixel).
     */
    public const DEFAULT_MAX_PIXELS = 150_000_000;

    /** Auflösung, mit der OCRmyPDF Seiten mit Text oder Vektorinhalt mindestens rastert (VECTOR_PAGE_DPI). */
    public const OCRMYPDF_DPI = 400.0;

    /**
     * Darunter wird nicht gerastert: Eine Seite, die selbst mit 1 dpi über der
     * Grenze läge, misst Hunderte Meter je Kante - das ist kein Dokument.
     */
    public const MIN_DPI = 1.0;

    /**
     * Vorgabe: 1000 Seiten je Lauf. Mit den Fristen aus {@see ToolTimeout} (10 s je
     * Seite) reicht das Rastern noch unter dessen Obergrenze von 4 Stunden.
     */
    public const int DEFAULT_MAX_PAGES = 1000;

    /** Pixelgrenze aus configure(), vorrangig vor der Konfiguration */
    private static ?int $configuredMaxPixels = null;

    /** Seitengrenze aus configureMaxPages(), vorrangig vor der Konfiguration */
    private static ?int $configuredMaxPages = null;

    /**
     * Setzt die Pixelgrenze für diesen Prozess, vorrangig vor
     * `PDFSettings.raster_max_pixels`; null kehrt zur Konfiguration zurück.
     *
     * @throws InvalidArgumentException bei einer Grenze unter 1
     */
    public static function configure(?int $maxPixels): void {
        if ($maxPixels !== null && $maxPixels < 1) {
            self::logErrorAndThrow(InvalidArgumentException::class, 'Die Pixelgrenze zum Rastern muss mindestens 1 sein.');
        }
        self::$configuredMaxPixels = $maxPixels;
    }

    /**
     * Setzt die Seitengrenze für diesen Prozess, vorrangig vor
     * `PDFSettings.raster_max_pages`; null kehrt zur Konfiguration zurück.
     *
     * @throws InvalidArgumentException bei einer Grenze unter 1
     */
    public static function configureMaxPages(?int $maxPages): void {
        if ($maxPages !== null && $maxPages < 1) {
            self::logErrorAndThrow(InvalidArgumentException::class, 'Die Seitengrenze zum Rastern muss mindestens 1 sein.');
        }
        self::$configuredMaxPages = $maxPages;
    }

    /**
     * Setzt die Einstellungen aus configure() und configureMaxPages() zurück (Tests).
     */
    public static function reset(): void {
        self::$configuredMaxPixels = null;
        self::$configuredMaxPages = null;
    }

    /**
     * Höchstzahl Pixel je gerasterter Seite: configure(), sonst
     * `PDFSettings.raster_max_pixels`, sonst {@see DEFAULT_MAX_PIXELS}. Ein
     * unbrauchbarer Konfigurationswert (keine Zahl, unter 1) gilt als Vorgabe -
     * abschalten lässt sich die Grenze nicht, nur anheben.
     */
    public static function maxPixels(): int {
        return self::$configuredMaxPixels ?? Config::getInstance()->positiveInt('raster_max_pixels', self::DEFAULT_MAX_PIXELS);
    }

    /**
     * Höchstzahl Seiten je Raster- oder OCR-Lauf: configureMaxPages(), sonst
     * `PDFSettings.raster_max_pages`, sonst {@see DEFAULT_MAX_PAGES}; für
     * unbrauchbare Werte gilt dasselbe wie bei {@see maxPixels()}.
     */
    public static function maxPages(): int {
        return self::$configuredMaxPages ?? Config::getInstance()->positiveInt('raster_max_pages', self::DEFAULT_MAX_PAGES);
    }

    /**
     * Grund, einen Lauf über $pages Seiten abzulehnen; null, wenn {@see maxPages()} ihn zulässt.
     */
    public static function pageLimitError(string $pdfPath, int $pages): ?string {
        $limit = self::maxPages();
        if ($pages <= $limit) {
            return null;
        }
        $error = "Zu viele Seiten zum Rastern: {$pages}, erlaubt sind {$limit}";

        return self::logErrorAndReturn($error, $error, ['path' => $pdfPath]);
    }

    /**
     * Höchste Auflösung bis $dpi, mit der eine Seite dieser Größe höchstens
     * {@see maxPixels()} Pixel bekommt; auf 0,01 dpi abgerundet. Unter
     * {@see MIN_DPI} (oder bei unbrauchbaren Maßen) null: nicht rastern.
     */
    public static function dpiForSize(PageSize $size, float $dpi): ?float {
        $maxPixels = (float) self::maxPixels();
        if ($dpi <= 0.0 || $size->pixelsAt($dpi) <= $maxPixels) {
            return $dpi;
        }

        $area = $size->widthPt * $size->heightPt;
        if (!is_finite($area) || $area <= 0.0) {
            return null;
        }

        // Fläche in Punkten x (dpi/72)^2 = Pixel; das Aufrunden je Kante holt die Schleife ein
        $reduced = floor(min($dpi, 72.0 * sqrt($maxPixels / $area)) * 100) / 100;
        while ($reduced >= self::MIN_DPI && $size->pixelsAt($reduced) > $maxPixels) {
            $reduced = floor($reduced * 99) / 100;
        }

        return $reduced >= self::MIN_DPI ? $reduced : null;
    }

    /**
     * Auflösung für einen pdftoppm-Lauf über die Seiten $firstPage bis
     * $lastPage: $dpi, wenn jede Seite darunter bleibt, sonst so weit gesenkt,
     * dass die größte passt. Gemessen wird die größere von MediaBox und
     * CropBox - auch wenn mit -cropbox gerastert wird.
     *
     * @param int $lastPage Letzte Seite; 0 = bis zur letzten
     * @param string|null $error Referenz: Grund, wenn nicht gerastert werden darf, sonst null
     * @param-out string|null $error
     * @return float|null null, wenn die Seitenmaße nicht lesbar sind, der Bereich mehr als
     *                    {@see maxPages()} Seiten hat oder eine Seite selbst mit
     *                    {@see MIN_DPI} zu groß wäre - dann nicht rastern
     */
    public static function dpiFor(string $pdfPath, float $dpi, int $firstPage = 1, int $lastPage = 0, ?string &$error = null): ?float {
        $error = null;
        $pages = PDFHelper::getAllPageBoxes($pdfPath, $firstPage, $lastPage);
        if ($pages === []) {
            $error = 'Seitenmaße nicht lesbar, es wird nicht gerastert';

            return self::logErrorAndReturn(null, $error, ['path' => $pdfPath, 'first' => $firstPage, 'last' => $lastPage]);
        }
        $error = self::pageLimitError($pdfPath, count($pages));
        if ($error !== null) {
            return null;
        }

        $result = $dpi;
        foreach ($pages as $page => $boxes) {
            $size = $boxes->largest();
            $pageDpi = self::dpiForSize($size, $result);
            if ($pageDpi === null) {
                $error = 'Seite ist zu groß zum Rastern, es wird nicht gerastert';

                return self::logErrorAndReturn(null, $error, [
                    'path' => $pdfPath,
                    'page' => $page,
                    'widthPt' => $size->widthPt,
                    'heightPt' => $size->heightPt,
                    'maxPixels' => self::maxPixels(),
                ]);
            }
            $result = $pageDpi;
        }

        if ($result < $dpi) {
            self::logWarning('Seite zu groß zum Rastern, Auflösung gesenkt', [
                'path' => $pdfPath,
                'requestedDpi' => $dpi,
                'dpi' => $result,
                'maxPixels' => self::maxPixels(),
            ]);
        }

        return $result;
    }

    /**
     * So viele Seiten des Bereichs dürfen gleichzeitig gerastert werden (seit 0.47.0):
     * Zusammen haben sie höchstens {@see maxPixels()} Pixel, der Speicherbedarf bleibt
     * der einer einzelnen Seite an der Grenze (rund 0,6 GB). A4 mit 300 dpi: 17, A3: 8, A0: 1.
     * Ohne lesbare Seitenmaße 1.
     *
     * @param int $lastPage Letzte Seite; 0 = bis zur letzten
     */
    public static function parallelPages(string $pdfPath, float $dpi, int $firstPage = 1, int $lastPage = 0): int {
        $largest = 0.0;
        foreach (PDFHelper::getAllPageBoxes($pdfPath, $firstPage, $lastPage) as $boxes) {
            $largest = max($largest, $boxes->largest()->pixelsAt($dpi));
        }

        return $largest > 0.0 ? (int) max(1.0, floor(self::maxPixels() / $largest)) : 1;
    }

    /**
     * Bleibt jede Seite (bzw. jede aus $pages) mit $dpi unter der Grenze? Für
     * Werkzeuge, denen sich keine Auflösung vorgeben lässt (OCRmyPDF mit
     * {@see OCRMYPDF_DPI}). Nicht lesbare Seitenmaße zählen als zu groß.
     *
     * @param list<int>|null $pages Seiten (1-basiert); null = alle
     */
    public static function fits(string $pdfPath, float $dpi, ?array $pages = null): bool {
        $boxes = PDFHelper::getAllPageBoxes($pdfPath);
        if ($boxes === []) {
            return self::logErrorAndReturn(false, 'Seitenmaße nicht lesbar, es wird nicht gerastert', ['path' => $pdfPath]);
        }

        $maxPixels = (float) self::maxPixels();
        foreach ($pages ?? array_keys($boxes) as $page) {
            if (!isset($boxes[$page])) {
                continue; // Seite gibt es nicht: rastert auch niemand
            }
            $size = $boxes[$page]->largest();
            if ($size->pixelsAt($dpi) > $maxPixels) {
                return self::logErrorAndReturn(false, 'Seite ist zu groß zum Rastern', [
                    'path' => $pdfPath,
                    'page' => $page,
                    'dpi' => $dpi,
                    'widthPt' => $size->widthPt,
                    'heightPt' => $size->heightPt,
                    'maxPixels' => self::maxPixels(),
                ]);
            }
        }

        return true;
    }

    /**
     * Wert für den Platzhalter [DPI]: ganze Zahlen wie bisher ("300"), eine
     * gesenkte Auflösung mit bis zu zwei Nachkommastellen ("97.53");
     * pdftoppm liest -r als Gleitkommazahl.
     */
    public static function format(float $dpi): string {
        if (floor($dpi) === $dpi) {
            return (string) (int) $dpi;
        }

        return NumberHelper::toUSFormat($dpi, trimTrailingZeros: true);
    }
}
