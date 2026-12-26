<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ZugferdReader.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Readers;

use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\Shell;
use ERRORToolkit\Traits\ErrorLog;
use PDFToolkit\Config\Config;
use PDFToolkit\Enums\AttachmentFailure;
use PDFToolkit\Helper\{AttachmentLimit, PDFAttachmentHelper, TempPath, ToolTimeout};

/**
 * Reader für ZUGFeRD/Factur-X PDFs.
 *
 * Extrahiert die eingebettete XML-Rechnung aus PDF/A-3 Dokumenten.
 *
 * HINWEIS: Diese Klasse implementiert NICHT das PDFReaderInterface,
 * da sie für einen anderen Zweck konzipiert ist:
 * - PDFReaderInterface: Extrahiert lesbaren TEXT aus PDFs
 * - ZugferdReader: Extrahiert strukturierte XML-DATEN (E-Rechnungen)
 *
 * Unterstützte Formate:
 * - ZUGFeRD 1.0/2.0/2.1/2.2 (DE)
 * - Factur-X 1.0 (FR/EU)
 *
 * Sucht nach folgenden eingebetteten Dateien:
 * - factur-x.xml (Factur-X Standard)
 * - zugferd-invoice.xml (ZUGFeRD 2.x)
 * - ZUGFeRD-invoice.xml (ZUGFeRD 1.0)
 *
 * Inhalte über {@see AttachmentLimit::maxContentBytes()} liest er nicht (seit 0.44.0);
 * das Ergebnis ist dann null, der Grund steht im Referenzparameter $failure.
 *
 * @see https://www.ferd-net.de/zugferd
 * @see https://fnfe-mpe.org/factur-x/
 */
final class ZugferdReader {
    use ErrorLog;

    /** Bekannte ZUGFeRD/Factur-X Dateinamen */
    private const INVOICE_FILENAMES = [
        'factur-x.xml',
        'zugferd-invoice.xml',
        'ZUGFeRD-invoice.xml',
        'xrechnung.xml',
    ];

    /** Ausgabename des entnommenen Anhangs im Arbeitsverzeichnis, gleich welchen Namen er trägt */
    private const OUTPUT_NAME = 'attachment.xml';

    private Config $config;
    private ?bool $available = null;

    public function __construct() {
        $this->config = Config::getInstance();
    }

    /**
     * Prüft ob das Tool zum Extrahieren von PDF-Attachments verfügbar ist.
     */
    public function isAvailable(): bool {
        if ($this->available !== null) {
            return $this->available;
        }

        // Nur pdfdetach (poppler): pdftk entpackt ausschließlich unter den eingebetteten
        // Namen, und seine dump_data-Ausgabe nennt Anhänge gar nicht
        $this->available = $this->config->buildCommand('pdfdetach-list', ['[PDF-FILE]' => '/test']) !== null
            && $this->config->buildCommand(PDFAttachmentHelper::SAVE_ONE_COMMAND, ['[NUMBER]' => '1', '[OUTPUT-FILE]' => '/test', '[PDF-FILE]' => '/test']) !== null;

        return $this->available;
    }

    /**
     * Prüft ob die PDF-Datei eine ZUGFeRD/Factur-X Rechnung enthält: am
     * bekannten Dateinamen, sonst am Inhalt einer XML-Anlage - dieselbe Regel
     * wie {@see extractInvoice()}, damit beide dasselbe erkennen.
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @return bool True wenn eine eingebettete Rechnung gefunden wurde
     */
    public function isZugferdPdf(string $pdfPath): bool {
        $attachments = $this->numberedAttachments($pdfPath);

        foreach ($attachments as $filename) {
            if ($this->isInvoiceFile($filename)) {
                return true;
            }
        }

        // Wie extractInvoice(): eine Rechnung unter fremdem Namen zählt am Inhalt
        return $this->invoiceByContent($pdfPath, $attachments) !== null;
    }

    /**
     * Extrahiert die XML-Rechnung aus einer ZUGFeRD/Factur-X PDF.
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @param AttachmentFailure|null $failure Referenz: wie bei {@see extractInvoice()}
     * @param-out AttachmentFailure|null $failure
     * @return string|null XML-Inhalt oder null wenn keine Rechnung gefunden
     */
    public function extractInvoiceXml(string $pdfPath, ?AttachmentFailure &$failure = null): ?string {
        return $this->extractInvoice($pdfPath, $failure)['xml'] ?? null;
    }

    /**
     * Wie {@see extractInvoiceXml()}, dazu der Name der eingebetteten Datei —
     * wer das PDF neu schreibt, behält ihn (factur-x.xml, xrechnung.xml, ...).
     *
     * @param AttachmentFailure|null $failure Referenz: Grund, wenn ohne Rechnung eine Anlage blieb, die
     *                                        eine sein könnte, sich aber nicht lesen ließ; sonst null
     * @param-out AttachmentFailure|null $failure
     * @return array{filename: string, xml: string}|null
     */
    public function extractInvoice(string $pdfPath, ?AttachmentFailure &$failure = null): ?array {
        $failure = null;
        if (!File::exists($pdfPath)) {
            $this->logError('PDF file not found', ['path' => $pdfPath]);
            return null;
        }

        $attachments = $this->numberedAttachments($pdfPath);

        foreach (self::INVOICE_FILENAMES as $invoiceFilename) {
            foreach (array_keys($attachments, $invoiceFilename, true) as $number) {
                $xml = $this->extractByNumber($pdfPath, $number, $failure);
                if ($xml !== null) {
                    $this->logDebug('Extracted ZUGFeRD XML', [
                        'pdf' => $pdfPath,
                        'filename' => $invoiceFilename,
                        'size' => strlen($xml),
                    ]);
                    return ['filename' => $invoiceFilename, 'xml' => $xml];
                }
            }
        }

        $invoice = $this->invoiceByContent($pdfPath, $attachments, $failure);
        if ($invoice === null) {
            $this->logDebug('No ZUGFeRD/Factur-X XML found in PDF', ['path' => $pdfPath]);
        }

        return $invoice;
    }

    /**
     * Erste XML-Anlage, deren Inhalt nach einer E-Rechnung aussieht.
     *
     * @param array<int, string> $attachments {@see numberedAttachments()}
     * @param AttachmentFailure|null $failure Referenz: wie bei {@see extractInvoice()}
     * @param-out AttachmentFailure|null $failure
     * @return array{filename: string, xml: string}|null
     */
    private function invoiceByContent(string $pdfPath, array $attachments, ?AttachmentFailure &$failure = null): ?array {
        $failure = null;
        foreach ($attachments as $number => $filename) {
            if (str_ends_with(strtolower($filename), '.xml')) {
                $xml = $this->extractByNumber($pdfPath, $number, $unread);
                $failure = $unread ?? $failure;
                if ($xml !== null && $this->looksLikeInvoiceXml($xml)) {
                    $failure = null;
                    $this->logDebug('Extracted XML attachment as invoice', [
                        'pdf' => $pdfPath,
                        'filename' => $filename,
                    ]);
                    return ['filename' => $filename, 'xml' => $xml];
                }
            }
        }

        return null;
    }

    /**
     * Listet alle eingebetteten Dateien (Attachments) in der PDF auf, in der
     * Reihenfolge der Datei und ohne Leerraum am Rand der Namen.
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @return list<string> Liste der Dateinamen
     */
    public function listAttachments(string $pdfPath): array {
        return array_values($this->numberedAttachments($pdfPath));
    }

    /**
     * Namen der Anhänge unter ihrer Nummer (1 = erster Anhang); namenlose fehlen.
     *
     * @return array<int, string>
     */
    private function numberedAttachments(string $pdfPath): array {
        if (!$this->isAvailable()) {
            $this->logError('No PDF attachment tool available (pdfdetach required)');
            return [];
        }

        $command = $this->config->buildCommand('pdfdetach-list', ['[PDF-FILE]' => $pdfPath]);
        if ($command === null) {
            return [];
        }

        $output = [];
        $returnCode = 0;
        Shell::executeShellCommand($command, $output, $returnCode, timeout: ToolTimeout::PROBE);

        if ($returnCode !== 0) {
            return [];
        }

        $attachments = [];
        foreach (PDFAttachmentHelper::parseList($output) as $index => $name) {
            if (trim($name) !== '') {
                $attachments[$index + 1] = trim($name);
            }
        }

        return $attachments;
    }

    /**
     * Extrahiert eine spezifische eingebettete Datei aus der PDF; tragen mehrere
     * denselben Namen, die erste.
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @param string $filename Name der eingebetteten Datei
     * @param AttachmentFailure|null $failure Referenz: Grund, wenn der Inhalt fehlt, sonst null
     * @param-out AttachmentFailure|null $failure
     * @return string|null Dateiinhalt oder null bei Fehler
     */
    public function extractAttachment(string $pdfPath, string $filename, ?AttachmentFailure &$failure = null): ?string {
        $failure = AttachmentFailure::Unreadable;
        if (!$this->isAvailable()) {
            return null;
        }

        $number = array_search(trim($filename), $this->numberedAttachments($pdfPath), true);

        return $number === false ? null : $this->extractByNumber($pdfPath, $number, $failure);
    }

    /**
     * Inhalt des Anhangs mit dieser Nummer (1 = erster Eintrag der Liste).
     *
     * Entnommen wird nach der Nummer unter einem festen Namen: Der Anhangname
     * stammt aus dem Dokument und darf keinen Pfad bestimmen. `pdfdetach -saveall`
     * schriebe ALLE Anhänge unter ihren Namen - "../x" landet mit poppler vor
     * 24.03 neben dem Arbeitsverzeichnis (Scan 25.12.2026, T2-04).
     *
     * @param AttachmentFailure|null $failure Referenz: Grund, wenn der Inhalt fehlt, sonst null
     * @param-out AttachmentFailure|null $failure
     */
    private function extractByNumber(string $pdfPath, int $number, ?AttachmentFailure &$failure = null): ?string {
        // Privates Arbeitsverzeichnis: der Anhang ist Dokumentinhalt
        $tempDir = TempPath::directory('zugferd');

        try {
            $outputPath = $tempDir . '/' . self::OUTPUT_NAME;

            return PDFAttachmentHelper::extractOne($pdfPath, $number, $outputPath, AttachmentLimit::maxContentBytes(), $failure) ? File::read($outputPath) : null;
        } finally {
            Folder::delete($tempDir, true);
        }
    }

    /**
     * Prüft ob der Dateiname eine bekannte Rechnungs-XML ist.
     */
    private function isInvoiceFile(string $filename): bool {
        $lower = strtolower($filename);

        foreach (self::INVOICE_FILENAMES as $known) {
            if (strtolower($known) === $lower) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prüft ob XML-Inhalt nach einer E-Rechnung aussieht.
     */
    private function looksLikeInvoiceXml(string $xml): bool {
        // UTF-16 und UTF-32 setzen Nullbytes zwischen die Zeichen: ohne sie
        // stehen die Namen wieder als ASCII da, gleich in welcher Bytefolge
        $xml = str_replace("\0", '', $xml);

        // Schneller Check auf bekannte Namespaces/Root-Elemente
        return str_contains($xml, 'CrossIndustryInvoice')
            || str_contains($xml, 'urn:un:unece:uncefact')
            || str_contains($xml, 'Invoice xmlns')
            || str_contains($xml, 'ubl:Invoice')
            || str_contains($xml, 'CreditNote xmlns');
    }
}
