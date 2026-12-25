<?php
/*
 * Created on   : Thu Aug 20 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : StationeryOverlayWriter.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Writers;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use ERRORToolkit\Traits\ErrorLog;
use PDFToolkit\Enums\PdfToolNote;
use PDFToolkit\Helper\{FpdiPageSize, PDFOptimizeHelper, PDFPageExtrasHelper, TempPath};
use RuntimeException;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\PdfParserException;
use Throwable;

/**
 * Legt einen Firmenbogen (Briefpapier) als PDF UNTER die Seiten eines
 * bereits erzeugten Inhalts-PDFs — erste Seite und Folgeseiten getrennt.
 *
 * **Warum kein Rasterbild:** Der naheliegende Weg ist, den Bogen zu rastern
 * und als Bild in den HTML-Renderer zu hängen. Das kostet die Vektor-Schärfe
 * (Logo und Feinlinien werden bei jeder Druckauflösung sichtbar weich), bläht
 * die Datei um ein Vielfaches auf und macht Text im Bogen unauffindbar. Der
 * Overlay-Weg behält den Originalbogen als Vektor.
 *
 * **Warum der FPDF-Adapter von FPDI und nicht der TCPDF-Adapter:** FPDIs
 * TCPDF-Adapter greift auf TCPDF-6-Interna zu (`_out()`), die im
 * TCPDF-7-Rewrite entfallen sind — mit dem hier gepinnten TCPDF ≥ 7 bricht er
 * zur Laufzeit ab (dieselbe Einschränkung dokumentiert
 * {@see ZugferdWriter::isFpdiAvailable()}). Der FPDF-Adapter ist davon nicht
 * betroffen; er kostet die zusätzliche Abhängigkeit `setasign/fpdf` (MIT,
 * reines PHP) und kann genau das, was hier gebraucht wird: Seiten importieren
 * und stapeln. Eigene Inhalte erzeugt dieser Writer nicht.
 *
 * **Warum kein {@see \PDFToolkit\Contracts\PDFWriterInterface}:** Dieser
 * Vertrag beschreibt die Umwandlung von {@see \PDFToolkit\Entities\PDFContent}
 * in ein PDF und die Fallback-Kette der Registry. Hier wird nichts
 * konvertiert — ein fertiges PDF wird nachbearbeitet. Ein `canHandle()` auf
 * PDFContent wäre eine Lüge, und der Writer würde in einer Kette landen, in
 * die er nicht gehört.
 *
 * Reihenfolge im Ausgabedokument: erst der Bogen, dann die Inhaltsseite.
 * Das setzt voraus, dass die Inhaltsseite KEINEN deckenden Hintergrund malt —
 * bei dompdf/wkhtmltopdf ohne gesetzte `background-color` ist das der Fall.
 *
 * FPDI übernimmt nur den Seiteninhalt: Ausgefüllte Formularfelder, Stempel und
 * Kommentare kommen deshalb vorher in den Inhalt, ausgeblendete Ebenen fallen
 * weg ({@see PDFPageExtrasHelper::intoContent()}). Kann der freie FPDI-Parser
 * eine Datei nicht lesen (komprimierte Querverweise ab PDF 1.5), schreibt
 * {@see PDFOptimizeHelper::clean()} sie neu.
 */
final class StationeryOverlayWriter {
    use ErrorLog;

    /**
     * Bogen unter ein Inhalts-PDF legen (Dateipfade).
     *
     * @param string      $contentPath    Fertiges Inhalts-PDF.
     * @param string      $outputPath     Zielpfad.
     * @param string|null $firstPath      Bogen für die ERSTE Seite (null = keiner).
     * @param string|null $followingPath  Bogen für Folgeseiten (null = wie erste Seite;
     *                                    ausdrücklich '' = Folgeseiten ohne Bogen).
     * @param list<PdfToolNote>|null $notes Hinweise zum Inhalt (eingebrannte Felder, entfernte Ebenen)
     * @param-out list<PdfToolNote> $notes
     * @return bool false auch, wenn eine genannte Bogendatei fehlt
     */
    public function overlay(string $contentPath, string $outputPath, ?string $firstPath, ?string $followingPath = null, ?array &$notes = null): bool {
        $written = $this->compose($contentPath, $firstPath, $followingPath, static function (Fpdi $pdf) use ($outputPath): bool {
            $pdf->Output($outputPath, 'F');

            return is_file($outputPath) && filesize($outputPath) > 0;
        }, $notes);

        return $written === true;
    }

    /**
     * Wie {@see overlay()}, liefert das Ergebnis als String.
     *
     * @param list<PdfToolNote>|null $notes Hinweise zum Inhalt
     * @param-out list<PdfToolNote> $notes
     */
    public function overlayToString(string $contentPath, ?string $firstPath, ?string $followingPath = null, ?array &$notes = null): ?string {
        return $this->compose($contentPath, $firstPath, $followingPath, static fn (Fpdi $pdf): string => $pdf->Output('', 'S'), $notes);
    }

    /**
     * Bogen unter ein Inhalts-PDF legen, alles als Roh-Bytes. Legt die
     * Eingaben in temporäre Dateien ab — FPDI liest ausschließlich aus
     * Dateien bzw. Streams.
     *
     * @param list<PdfToolNote>|null $notes Hinweise zum Inhalt
     * @param-out list<PdfToolNote> $notes
     */
    public function overlayBytes(string $contentPdf, ?string $firstPdf, ?string $followingPdf = null, ?array &$notes = null): ?string {
        $notes = [];
        $temps = [];
        try {
            $contentPath = $this->toTempFile($contentPdf, $temps);
            if ($contentPath === null) {
                return null;
            }

            $firstPath = $firstPdf === null || $firstPdf === '' ? $firstPdf : $this->toTempFile($firstPdf, $temps);
            $followingPath = $followingPdf === null || $followingPdf === '' ? $followingPdf : $this->toTempFile($followingPdf, $temps);

            return $this->overlayToString($contentPath, $firstPath, $followingPath, $notes);
        } finally {
            foreach ($temps as $path) {
                @unlink($path);
            }
        }
    }

    /**
     * FPDI kann Seiten importieren? (Ohne die Bibliothek gibt es keinen
     * Overlay — der Aufrufer fällt dann auf seinen bisherigen Weg zurück.)
     */
    public function isAvailable(): bool {
        return class_exists(Fpdi::class);
    }

    /**
     * Bereitet die Dateien vor, baut das Dokument und gibt es an $output; null
     * bei Fehler. FPDI liest die Quellen erst beim Schreiben ganz, deshalb
     * leben die Arbeitskopien bis dahin.
     *
     * @template T
     * @param callable(Fpdi): T $output
     * @param list<PdfToolNote>|null $notes
     * @param-out list<PdfToolNote> $notes
     * @return T|null
     */
    private function compose(string $contentPath, ?string $firstPath, ?string $followingPath, callable $output, ?array &$notes): mixed {
        $notes = [];
        if (!$this->isAvailable()) {
            $this->logError('FPDI is not available — stationery overlay skipped.');

            return null;
        }
        // Ein genannter Bogen, den es nicht gibt, ist ein Fehler: Sonst ginge
        // der Beleg ohne Briefkopf hinaus und gälte als gelungen
        foreach (['Content' => $contentPath, 'Stationery' => $firstPath, 'Following stationery' => $followingPath] as $role => $path) {
            if ($path !== null && $path !== '' && !File::isFile($path)) {
                $this->logError($role . ' PDF not found: ' . $path);

                return null;
            }
        }
        $directory = null;

        try {
            $directory = TempPath::directory('stationery');
            $files = [];
            $fileNotes = [];
            foreach ([$contentPath, $firstPath, $followingPath] as $index => $path) {
                $files[$index] = $path === null || $path === '' ? $path : $this->withContentOnly($path, "{$directory}/{$index}.pdf", $fileNotes);
                if ($index === 0) {
                    $notes = $fileNotes;
                }
            }

            try {
                return $output($this->build((string) $files[0], $files[1], $files[2]));
            } catch (PdfParserException $e) {
                $this->logInfo('PDF-Import gescheitert, bereinige die Dateien und versuche es erneut', ['error' => $e->getMessage()]);
            }
            foreach ($files as $index => $path) {
                $cleaned = "{$directory}/{$index}-neu.pdf";
                if ($path !== null && $path !== '' && PDFOptimizeHelper::isCleanAvailable() && PDFOptimizeHelper::clean($path, $cleaned)) {
                    $files[$index] = $cleaned;
                }
            }

            return $output($this->build((string) $files[0], $files[1], $files[2]));
        } catch (Throwable $e) {
            $this->logError('Stationery overlay failed: ' . $e->getMessage(), ['exception' => get_class($e)]);

            return null;
        } finally {
            if ($directory !== null) {
                Folder::delete($directory, true);
            }
        }
    }

    /**
     * Die Datei selbst oder eine Kopie, in deren Seiteninhalt steht, was FPDI
     * sonst zurückließe.
     *
     * @param list<PdfToolNote>|null $notes
     * @param-out list<PdfToolNote> $notes
     * @throws RuntimeException wenn ausgeblendete Ebenen sichtbar würden
     */
    private function withContentOnly(string $path, string $copy, ?array &$notes): string {
        $notes = [];

        $extras = PDFPageExtrasHelper::inspect($path);
        if ($extras === null || $extras['annotations'] + $extras['hiddenLayers'] === 0) {
            return $path;
        }
        $written = PDFPageExtrasHelper::intoContent($path, $copy, $notes);
        if ($written === null) {
            if ($extras['hiddenLayers'] > 0) {
                throw new RuntimeException('Ausgeblendete Ebenen ließen sich nicht entfernen, sie würden sichtbar');
            }
            $notes = [PdfToolNote::AnnotationsLost];
        }

        return $written === true ? $copy : $path;
    }

    /**
     * Baut das Ergebnisdokument.
     *
     * @throws Throwable wenn FPDI eine der Dateien nicht lesen kann
     */
    private function build(string $contentPath, ?string $firstPath, ?string $followingPath): Fpdi {
        // null = Folgeseiten erben den Bogen der ersten Seite; '' = bewusst
        // keiner. Die Unterscheidung ist fachlich: „nur Seite 1 auf
        // Briefpapier" ist ein üblicher Wunsch und darf nicht dasselbe
        // bedeuten wie „nichts angegeben".
        $followingPath ??= $firstPath;

        // FPDF-Adapter: Einheit mm, Seitengröße kommt je Seite aus dem
        // Inhalts-PDF (AddPage unten).
        $pdf = new Fpdi('P', 'mm', 'A4');
        $pdf->SetAutoPageBreak(false, 0);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetCompression(true);

        // Bögen ZUERST importieren: importPage() bezieht sich immer auf
        // die zuletzt via setSourceFile() geöffnete Datei.
        $firstTemplate = $this->importSingle($pdf, $firstPath);
        $followingTemplate = $followingPath === $firstPath
            ? $firstTemplate
            : $this->importSingle($pdf, $followingPath);

        $pageCount = $pdf->setSourceFile($contentPath);
        for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
            $contentTemplate = $pdf->importPage($pageNo);
            $size = FpdiPageSize::of($pdf, $contentTemplate, $pageNo);

            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);

            $stationery = $pageNo === 1 ? $firstTemplate : $followingTemplate;
            if ($stationery !== null) {
                // Der Bogen wird auf die Seitengröße des Inhalts gezogen:
                // ein A4-Bogen unter einer A4-Seite ist deckungsgleich,
                // eine Abweichung wäre ein Konfigurationsfehler, den ein
                // stiller Versatz nur verschleiern würde.
                $pdf->useTemplate($stationery, 0, 0, $size['width'], $size['height']);
            }

            $pdf->useTemplate($contentTemplate, 0, 0, $size['width'], $size['height']);
        }

        return $pdf;
    }

    /** Erste Seite einer Bogendatei importieren; null, wenn keiner gewünscht ist. */
    private function importSingle(Fpdi $pdf, ?string $path): mixed {
        if ($path === null || $path === '') {
            return null;
        }

        $pdf->setSourceFile($path);

        return $pdf->importPage(1);
    }

    /**
     * @param list<string> $temps
     */
    private function toTempFile(string $bytes, array &$temps): ?string {
        // Exklusiv angelegt (0600, nicht vorhersagbar). FPDI erwartet die
        // .pdf-Endung nicht zwingend, TCPDF-Fehlermeldungen werden mit ihr aber lesbar.
        try {
            $path = TempPath::file('stationery', 'pdf');
        } catch (Throwable $e) {
            $this->logError('Could not create a temporary file for the stationery overlay: ' . $e->getMessage());

            return null;
        }
        $temps[] = $path;
        file_put_contents($path, $bytes);

        return $path;
    }
}
