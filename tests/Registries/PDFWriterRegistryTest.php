<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFWriterRegistryTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Registries;

use ERRORToolkit\LoggerRegistry;
use InvalidArgumentException;
use PDFToolkit\Contracts\PDFWriterInterface;
use PDFToolkit\Entities\PDFContent;
use PDFToolkit\Enums\PDFWriterType;
use PDFToolkit\Registries\PDFWriterRegistry;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\{AbstractLogger, LogLevel};
use Tests\Contracts\BaseTestCase;

final class PDFWriterRegistryTest extends BaseTestCase {
    private PDFWriterRegistry $registry;

    protected function setUp(): void {
        PDFWriterRegistry::resetInstance();
        $this->registry = PDFWriterRegistry::getInstance();
    }

    public function test_singleton_returns_same_instance(): void {
        $instance1 = PDFWriterRegistry::getInstance();
        $instance2 = PDFWriterRegistry::getInstance();

        $this->assertSame($instance1, $instance2);
    }

    public function test_registry_loads_writers(): void {
        $writers = $this->registry->getWriters();

        $this->assertNotEmpty($writers);
        $this->assertGreaterThanOrEqual(3, count($writers));
    }

    /**
     * Die Registry waehlt je nach Server den ersten verfuegbaren Schreiber
     * ihrer Liste. Wer PDFs ueber die Registry erzeugt, verlaesst sich auf
     * jeden davon als Rueckfall - keiner der eingebauten Schreiber ist deshalb
     * veraltet, solange er in der Liste steht.
     */
    public function test_eingebaute_schreiber_sind_nicht_veraltet(): void {
        /** @var list<class-string<PDFWriterInterface>> $classes */
        $classes = (new \ReflectionClass(PDFWriterRegistry::class))->getProperty('writerClasses')->getValue();
        $deprecated = array_values(array_filter(
            $classes,
            static fn (string $class): bool => str_contains((string) (new \ReflectionClass($class))->getDocComment(), '@deprecated'),
        ));

        $this->assertEqualsCanonicalizing(array_column(PDFWriterType::cases(), 'value'), array_map(static fn (string $class): string => $class::getType()->value, $classes), 'Jeder Schreiber-Typ steht in der Liste');
        $this->assertSame([], $deprecated);
    }

    public function test_writers_are_sorted_by_priority(): void {
        $writers = $this->registry->getWriters();

        $priorities = array_map(fn ($w) => $w::getPriority(), $writers);
        $sortedPriorities = $priorities;
        sort($sortedPriorities);

        $this->assertEquals($sortedPriorities, $priorities);
    }

    public function test_get_writer_by_name(): void {
        $dompdf = $this->registry->getByType(PDFWriterType::Dompdf);
        $tcpdf = $this->registry->getByType(PDFWriterType::Tcpdf);
        $wkhtmltopdf = $this->registry->getByType(PDFWriterType::Wkhtmltopdf);

        $this->assertNotNull($dompdf);
        $this->assertNotNull($tcpdf);
        $this->assertNotNull($wkhtmltopdf);

        $this->assertSame(PDFWriterType::Dompdf, $dompdf::getType());
        $this->assertSame(PDFWriterType::Tcpdf, $tcpdf::getType());
        $this->assertSame(PDFWriterType::Wkhtmltopdf, $wkhtmltopdf::getType());
    }

    /**
     * Ein Inhalt mit Rechnungs-XML ist eine E-Rechnung: Ohne eingebettete XML wäre das
     * Ergebnis ein Bild der Rechnung, gleich welcher Schreiber gewünscht ist.
     */
    public function test_invoice_xml_ends_up_in_the_file(): void {
        $content = PDFContent::fromHtml('<p>Rechnung</p>', ['invoice_xml' => '<x/>']);
        $path = sys_get_temp_dir() . '/registry_zugferd_' . uniqid() . '.pdf';

        try {
            foreach ([PDFWriterType::Zugferd, null, PDFWriterType::Dompdf] as $preferred) {
                $name = $preferred->value ?? 'ohne Wunsch';

                $this->assertTrue($this->registry->createPdf($content, $path, [], $preferred), $name);
                $this->assertStringContainsString('factur-x.xml', (string) file_get_contents($path), $name);
                $this->assertStringContainsString('factur-x.xml', (string) $this->registry->createPdfString($content, [], $preferred), $name);
            }
        } finally {
            @unlink($path);
        }
    }

    /** Scheitert die E-Rechnung, übernimmt kein Schreiber, der sie nicht einbettet. */
    public function test_failed_invoice_is_not_replaced_by_a_plain_pdf(): void {
        $content = PDFContent::fromHtml('<p>Rechnung</p>', ['invoice_xml' => '<x/>']);
        $path = sys_get_temp_dir() . '/registry_zugferd_' . uniqid() . '.pdf';
        $options = ['zugferd_profile' => 'unbekannt'];

        $this->assertFalse($this->registry->createPdf($content, $path, $options));
        $this->assertFileDoesNotExist($path);
        $this->assertNull($this->registry->createPdfString($content, $options));
    }

    public function test_zugferd_without_invoice_xml_fails(): void {
        $content = PDFContent::fromHtml('<p>Rechnung</p>');
        $path = sys_get_temp_dir() . '/registry_zugferd_' . uniqid() . '.pdf';

        $this->assertFalse($this->registry->createPdf($content, $path, [], PDFWriterType::Zugferd));
        $this->assertFileDoesNotExist($path);
        $this->assertNull($this->registry->createPdfString($content, [], PDFWriterType::Zugferd));
    }

    /** Ein anderer Schreiber setzt das Dokument womöglich anders; der Ersatz steht deshalb im Protokoll. */
    public function test_replacing_the_preferred_writer_is_logged_as_a_warning(): void {
        if ($this->registry->getByType(PDFWriterType::Wkhtmltopdf)?->isAvailable() === true) {
            $this->markTestSkipped('wkhtmltopdf ist installiert');
        }
        $warnings = [];
        LoggerRegistry::setLogger(new class($warnings) extends AbstractLogger {
            /** @param list<string> $warnings */
            public function __construct(private array &$warnings) {}

            public function log($level, string|\Stringable $message, array $context = []): void {
                if ($level === LogLevel::WARNING) {
                    $this->warnings[] = $message . ' ' . json_encode($context);
                }
            }
        });

        try {
            $this->assertNotNull($this->registry->createPdfString(PDFContent::fromHtml('<p>Test</p>'), [], PDFWriterType::Wkhtmltopdf));
        } finally {
            LoggerRegistry::resetLogger();
        }

        $this->assertCount(1, $warnings, implode("\n", $warnings));
        $this->assertStringContainsString('wkhtmltopdf', $warnings[0]);
    }

    public function test_get_writer_info(): void {
        $info = $this->registry->getWriterInfo();

        $this->assertNotEmpty($info);

        foreach ($info as $writerInfo) {
            $this->assertArrayHasKey('name', $writerInfo);
            $this->assertArrayHasKey('priority', $writerInfo);
            $this->assertArrayHasKey('available', $writerInfo);
            $this->assertArrayHasKey('supportsHtml', $writerInfo);
            $this->assertArrayHasKey('supportsText', $writerInfo);
        }
    }

    public function test_pdf_content_from_html(): void {
        $html = '<h1>Test</h1><p>Content</p>';
        $content = PDFContent::fromHtml($html, ['title' => 'Test PDF']);

        $this->assertTrue($content->isHtml());
        $this->assertFalse($content->isText());
        $this->assertFalse($content->isFile());
        $this->assertEquals($html, $content->content);
        $this->assertEquals('Test PDF', $content->getTitle());
    }

    public function test_pdf_content_from_text(): void {
        $text = "Line 1\nLine 2\nLine 3";
        $content = PDFContent::fromText($text);

        $this->assertFalse($content->isHtml());
        $this->assertTrue($content->isText());
        $this->assertFalse($content->isFile());
        $this->assertEquals($text, $content->content);
    }

    public function test_pdf_content_get_as_html_from_text(): void {
        $text = "Hello World";
        $content = PDFContent::fromText($text);

        $html = $content->getAsHtml();

        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('Hello World', $html);
    }

    public function test_pdf_content_with_metadata(): void {
        $content = PDFContent::fromHtml('<p>Test</p>', [
            'title' => 'My Title',
            'author' => 'Test Author',
            'subject' => 'Test Subject',
        ]);

        $this->assertEquals('My Title', $content->getTitle());
        $this->assertEquals('Test Author', $content->getAuthor());
        $this->assertEquals('Test Subject', $content->getSubject());
    }

    public function test_pdf_content_with_additional_metadata(): void {
        $content = PDFContent::fromHtml('<p>Test</p>', ['title' => 'Original']);
        $updated = $content->withMetadata(['author' => 'New Author']);

        $this->assertEquals('Original', $updated->getTitle());
        $this->assertEquals('New Author', $updated->getAuthor());
    }

    public function test_pdf_content_from_non_existent_file_throws(): void {
        $this->expectException(InvalidArgumentException::class);

        PDFContent::fromFile('/nonexistent/file.html');
    }

    #[Group('integration')]
    public function test_create_pdf_with_available_writer(): void {
        if (!$this->registry->hasAvailableWriter()) {
            $this->markTestSkipped('No PDF writer available');
        }

        $content = PDFContent::fromHtml('<h1>Test</h1><p>Integration test</p>');
        $outputPath = sys_get_temp_dir() . '/test_output_' . uniqid() . '.pdf';

        try {
            $result = $this->registry->createPdf($content, $outputPath);

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);

            // PDF-Signatur prüfen
            $pdfContent = (string) file_get_contents($outputPath);
            $this->assertStringStartsWith('%PDF-', $pdfContent);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    public function test_html_to_pdf_shortcut(): void {
        if (!$this->registry->hasAvailableWriter()) {
            $this->markTestSkipped('No PDF writer available');
        }

        $outputPath = sys_get_temp_dir() . '/test_html_' . uniqid() . '.pdf';

        try {
            $result = $this->registry->htmlToPdf(
                '<h1>Hello World</h1>',
                $outputPath
            );

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    #[Group('integration')]
    public function test_text_to_pdf_shortcut(): void {
        if (!$this->registry->hasAvailableWriter()) {
            $this->markTestSkipped('No PDF writer available');
        }

        $outputPath = sys_get_temp_dir() . '/test_text_' . uniqid() . '.pdf';

        try {
            $result = $this->registry->textToPdf(
                "Line 1\nLine 2\nLine 3",
                $outputPath
            );

            $this->assertTrue($result);
            $this->assertFileExists($outputPath);
        } finally {
            @unlink($outputPath);
        }
    }

    /** An einer Tabellenzeile außerhalb einer Tabelle scheitert Dompdf, TCPDF übernimmt. */
    public function test_rueckfall_auf_tcpdf_bettet_keine_lokalen_bilder_ein(): void {
        $file = 'var/rueckfall-' . bin2hex(random_bytes(6)) . '.png';
        if (!is_dir('var')) {
            mkdir('var');
        }
        $image = imagecreatetruecolor(60, 40);
        imagepng($image, $file);
        $html = '<html><body><div style="display:table-row"><table><tr style="display:inline"><td style="display:table">x</td></tr></table></div><img src="' . realpath($file) . '"></body></html>';

        try {
            $this->assertNull($this->registry->getByType(PDFWriterType::Dompdf)?->createPdfString(PDFContent::fromHtml($html)), 'Voraussetzung: Dompdf scheitert');

            $pdf = $this->registry->createPdfString(PDFContent::fromHtml($html));

            $this->assertNotNull($pdf);
            $this->assertStringNotContainsString('/Subtype /Image', $pdf);
        } finally {
            unlink($file);
        }
    }
}
