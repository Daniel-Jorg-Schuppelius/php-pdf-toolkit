<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TcpdfWriter.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Writers;

use CommonToolkit\Helper\FileSystem\File;
use ERRORToolkit\Traits\ErrorLog;
use PDFToolkit\Contracts\PDFWriterInterface;
use PDFToolkit\Entities\PDFContent;
use PDFToolkit\Enums\PDFWriterType;
use TCPDF;

/**
 * PDF-Writer basierend auf TCPDF.
 *
 * Programmatische PDF-Erstellung mit reinem PHP.
 * Sehr flexibel, unterstützt komplexe Layouts und Formulare.
 *
 * Lokale Bilddateien aus dem HTML lädt er seit 0.44.0 nur aus den Ordnern der
 * Option 'chroot' (Pfad oder Liste, dieselbe Option wie beim DompdfWriter), ohne
 * sie keine. Vorher hob der Rückfall von Dompdf auf TCPDF dessen Sperre auf.
 */
final class TcpdfWriter implements PDFWriterInterface {
    use ErrorLog;

    public static function getType(): PDFWriterType {
        return PDFWriterType::Tcpdf;
    }

    public static function getPriority(): int {
        return PDFWriterType::Tcpdf->getPriority();
    }

    public static function supportsHtml(): bool {
        return PDFWriterType::Tcpdf->supportsHtml();
    }

    public static function supportsText(): bool {
        return PDFWriterType::Tcpdf->supportsText();
    }

    public function isAvailable(): bool {
        return class_exists(TCPDF::class);
    }

    public function canHandle(PDFContent $content): bool {
        return $this->isAvailable();
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createPdf(PDFContent $content, string $outputPath, array $options = []): bool {
        $pdfString = $this->createPdfString($content, $options);

        if ($pdfString === null) {
            return false;
        }

        try {
            File::write($outputPath, $pdfString);
        } catch (\Throwable $e) {
            $this->logError('Failed to write PDF file', ['path' => $outputPath, 'error' => $e->getMessage()]);
            return false;
        }

        $this->logDebug('PDF created successfully', [
            'path' => $outputPath,
            'size' => strlen($pdfString),
        ]);

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createPdfString(PDFContent $content, array $options = []): ?string {
        if (!$this->isAvailable()) {
            $this->logError('TCPDF is not available');
            return null;
        }

        try {
            $pdf = $this->createTcpdfInstance($content, $options);

            $pdf->AddPage();

            if ($content->isText()) {
                $this->writeText($pdf, $content, $options);
            } else {
                $this->writeHtml($pdf, $content, $options);
            }

            return $pdf->Output('', 'S');
        } catch (\Throwable $e) {
            $this->logError('TCPDF error: ' . $e->getMessage(), [
                'exception' => get_class($e),
                'trace' => $e->getTraceAsString(),
            ]);
            return null;
        }
    }

    /**
     * Erstellt eine konfigurierte TCPDF-Instanz.
     *
     * @param array<string, mixed> $options
     */
    private function createTcpdfInstance(PDFContent $content, array $options): TCPDF {
        $orientation = $options['orientation'] ?? 'P';
        $unit = $options['unit'] ?? 'mm';
        $format = $options['paper_size'] ?? 'A4';

        $pdf = new ConfinedTcpdf($this->imageRoots($options), $orientation, $unit, $format);

        // Metadaten setzen
        if ($title = $content->getTitle()) {
            $pdf->SetTitle($title);
        }
        if ($author = $content->getAuthor()) {
            $pdf->SetAuthor($author);
        }
        if ($subject = $content->getSubject()) {
            $pdf->SetSubject($subject);
        }

        $pdf->SetCreator('PHP PDF Toolkit (TCPDF)');

        // Ränder setzen
        $margins = $options['margins'] ?? ['left' => 15, 'top' => 15, 'right' => 15];
        $pdf->SetMargins($margins['left'], $margins['top'], $margins['right']);
        $pdf->SetAutoPageBreak(true, $margins['bottom'] ?? 15);

        // Header und Footer deaktivieren (kann über Optionen aktiviert werden)
        if (!($options['header'] ?? false)) {
            $pdf->setPrintHeader(false);
        }
        if (!($options['footer'] ?? false)) {
            $pdf->setPrintFooter(false);
        }

        // Schriftart
        $fontFamily = $options['font_family'] ?? 'dejavusans';
        $fontSize = $options['font_size'] ?? 12;
        $pdf->SetFont($fontFamily, '', $fontSize);

        return $pdf;
    }

    /**
     * @param array<string, mixed> $options
     * @return list<string> vorhandene Ordner aus 'chroot', aufgelöst
     */
    private function imageRoots(array $options): array {
        $roots = [];
        foreach ((array) ($options['chroot'] ?? []) as $directory) {
            $root = is_string($directory) && $directory !== '' ? realpath($directory) : false;
            if ($root !== false) {
                $roots[] = $root;
            }
        }

        return $roots;
    }

    /**
     * Schreibt Text in das PDF.
     *
     * @param array<string, mixed> $options
     */
    private function writeText(TCPDF $pdf, PDFContent $content, array $options): void {
        $text = $content->getAsText();
        $pdf->MultiCell(0, 0, $text, 0, 'L', false, 1, null, null, true, 0, false, true, 0, 'T', false);
    }

    /**
     * Schreibt HTML in das PDF.
     *
     * @param array<string, mixed> $options
     */
    private function writeHtml(TCPDF $pdf, PDFContent $content, array $options): void {
        $html = $content->getAsHtml();

        // Extrahiere nur den Body-Inhalt, falls vorhanden
        if (preg_match('/<body[^>]*>(.*?)<\/body>/is', $html, $matches)) {
            $html = $matches[1];
        }

        $pdf->writeHTML($html, true, false, true, false, '');
    }
}
