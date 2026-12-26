<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : WkhtmltopdfWriter.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Writers;

use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\Helper\Shell;
use ERRORToolkit\Traits\ErrorLog;
use PDFToolkit\Config\Config;
use PDFToolkit\Contracts\PDFWriterInterface;
use PDFToolkit\Entities\PDFContent;
use PDFToolkit\Enums\PDFWriterType;
use PDFToolkit\Helper\{PDFHelper, StagedOutput, TempPath, ToolTimeout};

/**
 * PDF-Writer basierend auf wkhtmltopdf.
 *
 * Externes Tool für hochqualitative HTML-zu-PDF-Konvertierung.
 * Verwendet WebKit-Rendering, beste CSS-Unterstützung.
 *
 * Der Aufruf laeuft immer mit --disable-local-file-access und - sofern nicht
 * ausdruecklich anders verlangt - ohne JavaScript (Scan 03.12.2026, S4-11) und
 * ohne Netz: Ein <iframe> auf eine interne Adresse stuende sonst lesbar in der
 * PDF. Optionen:
 * - 'chroot' (Pfad oder Liste, dieselbe Option wie bei den anderen Writern) und
 *   'allow_local_paths' (Liste): Verzeichnisse, aus denen das HTML Bilder und
 *   Schriften laden darf; data:-URIs gehen immer
 * - 'remote_enabled' (Vorgabe false wie bei Dompdf): http(s)-Quellen laden
 * - 'disable_javascript' (Vorgabe true)
 *
 * wkhtmltopdf wird seit 2023 nicht mehr gepflegt; neue Aufrufer nehmen Dompdf
 * oder TCPDF.
 *
 * Die Pfadauflösung wird vollständig durch das ConfigToolkit erledigt,
 * das automatisch im System-PATH sucht und den Pfad validiert.
 */
final class WkhtmltopdfWriter implements PDFWriterInterface {
    use ErrorLog;

    /** Rechner selbst, Port 1 (tcpmux): dort nimmt niemand an, jeder Abruf scheitert sofort */
    private const string DEAD_PROXY = 'http://127.0.0.1:1';

    /**
     * @var array<string, mixed>|null
     */
    private ?array $executableConfig = null;

    public function __construct() {
        $this->executableConfig = Config::getInstance()->getConfig('shellExecutables', 'wkhtmltopdf');
    }

    public static function getType(): PDFWriterType {
        return PDFWriterType::Wkhtmltopdf;
    }

    public static function getPriority(): int {
        return PDFWriterType::Wkhtmltopdf->getPriority();
    }

    public static function supportsHtml(): bool {
        return PDFWriterType::Wkhtmltopdf->supportsHtml();
    }

    public static function supportsText(): bool {
        return PDFWriterType::Wkhtmltopdf->supportsText();
    }

    public function isAvailable(): bool {
        return $this->getExecutablePath() !== null;
    }

    public function canHandle(PDFContent $content): bool {
        return $this->isAvailable();
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createPdf(PDFContent $content, string $outputPath, array $options = []): bool {
        if (!$this->isAvailable()) {
            $this->logError('wkhtmltopdf is not available');
            return false;
        }

        $tempHtml = null;
        try {
            $html = $content->getAsHtml();

            // Temporäre HTML-Datei exklusiv anlegen (0600, nicht vorhersagbar)
            $tempHtml = TempPath::file('pdf', 'html');
            File::write($tempHtml, $html);

            if (!StagedOutput::write($outputPath, fn (string $work): bool => $this->render($tempHtml, $work, $content, $options))) {
                return false;
            }

            $this->logDebug('PDF created successfully', ['path' => $outputPath]);
            return true;
        } catch (\Throwable $e) {
            $this->logError('wkhtmltopdf error: ' . $e->getMessage(), [
                'exception' => get_class($e),
            ]);
            return false;
        } finally {
            if ($tempHtml !== null) {
                File::delete($tempHtml);
            }
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function render(string $inputPath, string $outputPath, PDFContent $content, array $options): bool {
        $command = $this->buildCommand($inputPath, $outputPath, $content, $options);

        $this->logDebug('Executing wkhtmltopdf', ['command' => $command]);

        $output = [];
        $resultCode = 0;
        if (Shell::executeShellCommand($command, $output, $resultCode, timeout: ToolTimeout::forSize($inputPath))) {
            return true;
        }
        $context = ['returnCode' => $resultCode, 'output' => implode("\n", $output)];
        // Für ein gesperrtes <iframe> oder <link> endet wkhtmltopdf mit 1, obwohl die PDF fertig ist
        if (!self::allowsNetwork($options) && $resultCode === 1 && str_contains($context['output'], 'due to network error') && PDFHelper::isValidPdf($outputPath)) {
            $this->logWarning('Netzquellen im HTML wurden nicht geladen (Option remote_enabled)', $context);

            return true;
        }
        $this->logError('wkhtmltopdf failed', $context);

        return false;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function allowsNetwork(array $options): bool {
        return (bool) ($options['remote_enabled'] ?? false);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createPdfString(PDFContent $content, array $options = []): ?string {
        // Temporäre Ausgabedatei, exklusiv angelegt (0600); wkhtmltopdf überschreibt sie
        $tempOutput = TempPath::file('pdf', 'pdf');

        if (!$this->createPdf($content, $tempOutput, $options)) {
            File::tryDelete($tempOutput);
            return null;
        }

        $pdfContent = File::read($tempOutput);
        File::delete($tempOutput);

        return $pdfContent;
    }

    /**
     * Baut den wkhtmltopdf-Befehl zusammen.
     *
     * @param array<string, mixed> $options
     */
    private function buildCommand(string $inputPath, string $outputPath, PDFContent $content, array $options): string {
        $executable = escapeshellarg($this->getExecutablePath() ?? 'wkhtmltopdf');
        $args = [];

        // Seitengröße
        $args[] = '--page-size ' . escapeshellarg($options['paper_size'] ?? 'A4');

        // Ausrichtung
        $orientation = $options['orientation'] ?? 'portrait';
        if ($orientation === 'landscape' || $orientation === 'L') {
            $args[] = '--orientation Landscape';
        }

        // Ränder
        $margins = $options['margins'] ?? [];
        if (isset($margins['top'])) {
            $args[] = '--margin-top ' . escapeshellarg((string) $margins['top']);
        }
        if (isset($margins['bottom'])) {
            $args[] = '--margin-bottom ' . escapeshellarg((string) $margins['bottom']);
        }
        if (isset($margins['left'])) {
            $args[] = '--margin-left ' . escapeshellarg((string) $margins['left']);
        }
        if (isset($margins['right'])) {
            $args[] = '--margin-right ' . escapeshellarg((string) $margins['right']);
        }

        // Metadaten
        if ($title = $content->getTitle()) {
            $args[] = '--title ' . escapeshellarg($title);
        }

        // Encoding
        $args[] = '--encoding UTF-8';

        // Zusätzliche Optionen
        if ($options['grayscale'] ?? false) {
            $args[] = '--grayscale';
        }
        if ($options['lowquality'] ?? false) {
            $args[] = '--lowquality';
        }
        if (isset($options['dpi'])) {
            $args[] = '--dpi ' . (int) $options['dpi'];
        }
        if (isset($options['zoom'])) {
            $args[] = '--zoom ' . (float) $options['zoom'];
        }

        // Das HTML kann aus fremden Dokumenten stammen: keine lokalen Dateien
        // (file://, <img src="/etc/...">) und kein JavaScript. wkhtmltopdf sperrt
        // lokale Dateien erst ab 0.12.6 von sich aus; hier steht es fest. Wer Bilder
        // oder Schriften von der Platte braucht, nennt die Verzeichnisse in 'chroot'
        // oder 'allow_local_paths'; JavaScript nur mit 'disable_javascript' => false.
        $args[] = '--disable-local-file-access';
        foreach ([...(array) ($options['chroot'] ?? []), ...(array) ($options['allow_local_paths'] ?? [])] as $allowed) {
            if (is_string($allowed) && $allowed !== '') {
                $args[] = '--allow ' . escapeshellarg($allowed);
            }
        }
        if ($options['disable_javascript'] ?? true) {
            $args[] = '--disable-javascript';
        }
        // Einen Schalter gegen Netzabrufe hat wkhtmltopdf nicht. Der Proxy gilt für alle
        // Hosts, auch localhost, und übersteuert http_proxy; Namen löst dann nur er auf.
        if (!self::allowsNetwork($options)) {
            $args[] = '--proxy ' . self::DEAD_PROXY;
            $args[] = '--load-error-handling ignore';
            $args[] = '--load-media-error-handling ignore';
        }

        // Quiet-Modus
        $args[] = '--quiet';

        return sprintf(
            '%s %s %s %s',
            $executable,
            implode(' ', $args),
            escapeshellarg($inputPath),
            escapeshellarg($outputPath)
        );
    }

    /**
     * Gibt den Pfad zum wkhtmltopdf-Executable zurück.
     *
     * Der Pfad wird vom ConfigToolkit automatisch aufgelöst.
     * Wenn das Executable nicht gefunden wurde, ist path = null.
     */
    private function getExecutablePath(): ?string {
        return $this->executableConfig['path'] ?? null;
    }
}
