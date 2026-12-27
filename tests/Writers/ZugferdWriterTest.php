<?php
/*
 * Created on   : Sat Jun 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ZugferdWriterTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Writers;

use PDFToolkit\Entities\PDFContent;
use PDFToolkit\Enums\{PDFWriterType, PdfToolNote};
use PDFToolkit\Helper\{PDFAComplianceHelper, PDFAttachmentHelper, PDFHelper, PDFOptimizeHelper};
use PDFToolkit\Readers\ZugferdReader;
use PDFToolkit\Writers\{DompdfWriter, ZugferdWriter};
use PHPUnit\Framework\Attributes\{DataProvider, Group};
use RuntimeException;
use TCPDF;
use Tests\Contracts\BaseTestCase;
use Tests\Helper\PdfProbe;

final class ZugferdWriterTest extends BaseTestCase {
    private ZugferdWriter $writer;
    private string $tempDir;

    protected function setUp(): void {
        parent::setUp();
        $this->writer = new ZugferdWriter;
        $this->tempDir = sys_get_temp_dir();
    }

    public function test_get_type(): void {
        $this->assertSame(PDFWriterType::Zugferd, ZugferdWriter::getType());
    }

    public function test_is_available_returns_bool(): void {
        $this->assertSame(class_exists(TCPDF::class), $this->writer->isAvailable());
    }

    public function test_can_handle_requires_invoice_xml(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        // Ohne invoice_xml-Meta darf der Writer nicht greifen.
        $plain = PDFContent::fromHtml('<p>Test</p>');
        $this->assertFalse($this->writer->canHandle($plain));

        $withXml = PDFContent::fromHtml('<p>Rechnung</p>', ['invoice_xml' => '<x/>']);
        $this->assertTrue($this->writer->canHandle($withXml));
    }

    public function test_create_pdf_string_returns_null_without_xml(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $content = PDFContent::fromHtml('<p>Kein XML</p>');
        $this->assertNull($this->writer->createPdfString($content));
    }

    /**
     * Default-Dateiname der eingebetteten XML muss der spec-konforme
     * Factur-X-Name 'factur-x.xml' sein (ZUGFeRD 2.1/2.2 = Factur-X 1.0),
     * nicht der Legacy-Name 'zugferd-invoice.xml'.
     */
    #[Group('integration')]
    public function test_default_embedded_filename_is_factur_x(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $content = PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->sampleInvoiceXml()]);

        // TCPDF-Engine erzwingen (kein FPDI/Dompdf nötig, deterministisch).
        $pdf = $this->writer->createPdfString($content, ['render_engine' => ZugferdWriter::ENGINE_TCPDF]);

        $this->assertNotNull($pdf);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('factur-x.xml', $pdf, 'Embedded XML should use the canonical Factur-X filename');
        $this->assertStringNotContainsString('zugferd-invoice.xml', $pdf);
    }

    /**
     * Unter PHP-FPM ist das Arbeitsverzeichnis `public/`; TCPDF 7 muss das sRGB-Profil
     * der tc-lib-pdf trotzdem lesen dürfen (bootstrap_tcpdf_paths.php).
     */
    public function test_pdfa_output_does_not_depend_on_working_directory(): void {
        if (!$this->writer->isAvailable() || !class_exists(\Com\Tecnick\Pdf\Tcpdf::class)) {
            $this->markTestSkipped('TCPDF 7 is not available');
        }

        $cwd = (string) getcwd();
        $foreign = $this->tempDir . '/pdf-toolkit-cwd-' . uniqid();
        mkdir($foreign);
        chdir($foreign);
        try {
            $content = PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->sampleInvoiceXml()]);
            $pdf = $this->writer->createPdfString($content, ['render_engine' => ZugferdWriter::ENGINE_TCPDF]);
        } finally {
            chdir($cwd);
            rmdir($foreign);
        }

        $this->assertNotNull($pdf);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('factur-x.xml', $pdf);
    }

    /**
     * Explizit gesetzter invoice_filename überschreibt den Default.
     */
    #[Group('integration')]
    public function test_invoice_filename_option_overrides_default(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $content = PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->sampleInvoiceXml()]);

        $pdf = $this->writer->createPdfString($content, [
            'render_engine' => ZugferdWriter::ENGINE_TCPDF,
            'invoice_filename' => ZugferdWriter::INVOICE_FILENAME_ZUGFERD_LEGACY,
        ]);

        $this->assertNotNull($pdf);
        $this->assertStringContainsString('zugferd-invoice.xml', $pdf);
    }

    /**
     * createPdf schreibt erfolgreich eine gültige PDF-Datei.
     */
    #[Group('integration')]
    public function test_create_pdf_writes_file(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $content = PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->sampleInvoiceXml()]);
        $outputPath = $this->tempDir . '/zugferd_test_' . uniqid() . '.pdf';

        try {
            $ok = $this->writer->createPdf($content, $outputPath, ['render_engine' => ZugferdWriter::ENGINE_TCPDF]);

            $this->assertTrue($ok);
            $this->assertFileExists($outputPath);
            $this->assertGreaterThan(0, filesize($outputPath));
            $this->assertStringStartsWith('%PDF-', (string) file_get_contents($outputPath));
        } finally {
            @unlink($outputPath);
        }
    }

    /**
     * Atomares Schreiben: schlägt die PDF-Erzeugung fehl (kein XML),
     * darf eine bereits existierende Zieldatei NICHT zerstört/truncatet werden.
     */
    public function test_create_pdf_does_not_truncate_target_on_failure(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $outputPath = $this->tempDir . '/zugferd_existing_' . uniqid() . '.pdf';
        $sentinel = 'EXISTING-CONTENT-MUST-SURVIVE';
        file_put_contents($outputPath, $sentinel);

        try {
            // Ohne invoice_xml liefert createPdfString null -> createPdf gibt false zurück,
            // ohne die existierende Datei anzufassen.
            $content = PDFContent::fromHtml('<p>kein XML</p>');
            $ok = $this->writer->createPdf($content, $outputPath);

            $this->assertFalse($ok);
            $this->assertFileExists($outputPath);
            $this->assertSame($sentinel, file_get_contents($outputPath), 'Existing target file must remain intact on failure');
        } finally {
            @unlink($outputPath);
        }
    }

    /**
     * Weitere Dateien (rechnungsbegründende Unterlagen) liegen neben der
     * Rechnungs-XML im PDF/A-3: Beziehung Supplement, MIME als Subtype,
     * beide im /AF-Array des Katalogs.
     */
    #[Group('integration')]
    public function test_attachments_are_embedded_as_supplement(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $content = PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->sampleInvoiceXml()]);
        $pdf = $this->writer->createPdfString($content, [
            'render_engine' => ZugferdWriter::ENGINE_TCPDF,
            'attachments' => [
                ['name' => 'nachweis-1.pdf', 'content' => "%PDF-1.4\n% Leistungsnachweis\n", 'mime' => 'application/pdf', 'description' => 'Leistungsnachweis Oktober 2026'],
                ['name' => 'nachweis-2.csv', 'content' => "datum;minuten\n2026-10-02;90\n", 'mime' => 'text/csv'],
            ],
        ]);

        $this->assertNotNull($pdf);
        $this->assertStringContainsString('nachweis-1.pdf', $pdf);
        $this->assertStringContainsString('nachweis-2.csv', $pdf);
        $this->assertSame(1, substr_count($pdf, '/AFRelationship /Alternative'), 'Only the invoice XML is the alternative representation');
        $this->assertSame(2, substr_count($pdf, '/AFRelationship /Supplement'));
        $this->assertStringContainsString('/Subtype /application#2Fpdf', $pdf);
        $this->assertStringContainsString('/Subtype /text#2Fcsv', $pdf);
        $this->assertMatchesRegularExpression('#/AF \[ \d+ 0 R \d+ 0 R \d+ 0 R \]#', $pdf, 'Catalog /AF must list invoice and both attachments');
    }

    /**
     * Ein PDF-Leser (pdfdetach) findet Rechnung und Unterlagen und liefert
     * den Inhalt unverändert zurück.
     */
    #[Group('integration')]
    public function test_attachments_are_readable_with_pdfdetach(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }
        if (!PDFAttachmentHelper::isAvailable()) {
            $this->markTestSkipped('pdfdetach is not available');
        }

        $outputPath = $this->tempDir . '/zugferd_attach_' . uniqid() . '.pdf';
        $extractDir = $this->tempDir . '/zugferd_attach_' . uniqid();
        mkdir($extractDir);

        try {
            $content = PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->sampleInvoiceXml()]);
            $ok = $this->writer->createPdf($content, $outputPath, [
                'render_engine' => ZugferdWriter::ENGINE_TCPDF,
                'attachments' => [['name' => 'nachweis-1.csv', 'content' => "datum;minuten\n2026-10-02;90\n", 'mime' => 'text/csv']],
            ]);
            $this->assertTrue($ok);

            $names = PDFAttachmentHelper::list($outputPath);
            $this->assertSame(['factur-x.xml', 'nachweis-1.csv'], $names);

            // extractAll() schreibt in der Reihenfolge von list(), nie unter dem eingebetteten Namen
            $files = array_combine($names, PDFAttachmentHelper::extractAll($outputPath, $extractDir));
            $this->assertSame("datum;minuten\n2026-10-02;90\n", file_get_contents($files['nachweis-1.csv']));
        } finally {
            @unlink($outputPath);
            foreach (glob($extractDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($extractDir);
        }
    }

    /**
     * Name der Rechnungs-XML, doppelte Namen ohne Rücksicht auf die
     * Schreibweise und leere Inhalte werden übersprungen; eine unbekannte
     * Beziehung fällt auf Supplement zurück.
     */
    #[Group('integration')]
    public function test_invalid_attachments_are_skipped(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $content = PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->sampleInvoiceXml()]);
        $pdf = $this->writer->createPdfString($content, [
            'render_engine' => ZugferdWriter::ENGINE_TCPDF,
            'attachments' => [
                ['name' => 'FACTUR-X.XML', 'content' => '<x/>', 'mime' => 'text/xml'],
                ['name' => 'stunden.csv', 'content' => "a;b\n", 'mime' => 'text/csv', 'relationship' => 'Foo'],
                ['name' => 'STUNDEN.csv', 'content' => "c;d\n", 'mime' => 'text/csv'],
                ['name' => 'leer.pdf', 'content' => ''],
                'kein-array',
            ],
        ]);

        $this->assertNotNull($pdf);
        $this->assertStringNotContainsString('FACTUR-X.XML', $pdf);
        $this->assertStringContainsString('stunden.csv', $pdf);
        $this->assertStringNotContainsString('STUNDEN.csv', $pdf);
        $this->assertStringNotContainsString('leer.pdf', $pdf);
        $this->assertSame(1, substr_count($pdf, '/AFRelationship /Supplement'));
    }

    /**
     * Die Rechnungs-XML wird im XMP als Factur-X erklärt: Dateiname, Version
     * und die Stufe aus 'zugferd_profile'.
     */
    #[Group('integration')]
    public function test_invoice_is_declared_in_the_xmp_metadata(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $content = PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->sampleInvoiceXml()]);
        $pdf = $this->writer->createPdfString($content, ['render_engine' => ZugferdWriter::ENGINE_TCPDF, 'zugferd_profile' => ZugferdWriter::LEVEL_EXTENDED]);

        $this->assertNotNull($pdf);
        $this->assertStringContainsString('xmlns:fx="urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#"', $pdf);
        $this->assertStringContainsString('<fx:DocumentFileName>factur-x.xml</fx:DocumentFileName>', $pdf);
        $this->assertStringContainsString('<fx:ConformanceLevel>EXTENDED</fx:ConformanceLevel>', $pdf);
    }

    /**
     * Ohne Option nennt das XMP die Stufe der Rechnungs-XML (Kennung im
     * GuidelineSpecifiedDocumentContextParameter), nicht pauschal EN 16931.
     *
     * @return array<string, array{string, string, 2?: string}>
     */
    public static function guidelines(): array {
        return [
            'Factur-X MINIMUM' => ['urn:factur-x.eu:1p0:minimum', 'MINIMUM'],
            'Factur-X BASIC WL' => ['urn:factur-x.eu:1p0:basicwl', 'BASIC WL'],
            'Factur-X BASIC' => ['urn:cen.eu:en16931:2017#compliant#urn:factur-x.eu:1p0:basic', 'BASIC'],
            'EN 16931' => ['urn:cen.eu:en16931:2017', 'EN 16931'],
            'Factur-X EXTENDED' => ['urn:cen.eu:en16931:2017#conformant#urn:factur-x.eu:1p0:extended', 'EXTENDED'],
            'ZUGFeRD 1 COMFORT' => ['urn:ferd:CrossIndustryDocument:invoice:1p0:comfort', 'COMFORT', 'ZUGFeRD-invoice.xml'],
            'Order-X EXTENDED' => ['urn:order-x.eu:1p0:extended', 'EXTENDED', 'order-x.xml'],
            'XRechnung als factur-x.xml' => ['urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0', 'EN 16931'],
            'XRechnung als xrechnung.xml' => ['urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0', 'XRECHNUNG', 'xrechnung.xml'],
            'unbekannte Kennung' => ['urn:example:eigenes-profil', 'EN 16931'],
        ];
    }

    #[DataProvider('guidelines')]
    public function test_level_follows_the_invoice_xml(string $guideline, string $level, string $filename = 'factur-x.xml'): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }

        $pdf = $this->writer->createPdfString(PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->invoiceXmlWithGuideline($guideline)]), ['invoice_filename' => $filename]);

        $this->assertSame($level, $this->declaredConformance((string) $pdf));
    }

    /** Die ausdrückliche Stufe geht vor, in jeder Schreibweise, die nur Leerzeichen und Großschreibung betrifft. */
    public function test_given_level_wins_over_the_invoice_xml(): void {
        if (!$this->writer->isAvailable()) {
            $this->markTestSkipped('TCPDF is not available');
        }
        $content = PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->invoiceXmlWithGuideline('urn:factur-x.eu:1p0:minimum')]);

        $this->assertSame('EN 16931', $this->declaredConformance((string) $this->writer->createPdfString($content, ['zugferd_profile' => 'en16931'])));
        $this->assertSame('BASIC WL', $this->declaredConformance((string) $this->writer->createPdfString($content, ['zugferd_profile' => 'Basic WL'])));
    }

    /** Ohne gültige Stufe fehlten die Factur-X-Angaben im XMP, Prüfer fänden keine E-Rechnung. */
    public function test_unknown_level_is_an_error(): void {
        $dir = $this->importWorkDir();
        try {
            $content = PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->sampleInvoiceXml()]);
            $source = PdfProbe::labelled($this, $dir, 1);
            foreach (['FOO', 'BASIC-WL', '', ['EXTENDED']] as $level) {
                $options = ['zugferd_profile' => $level];

                $this->assertNull($this->writer->createPdfString($content, $options));
                $this->assertFalse($this->writer->createPdf($content, $dir . '/out.pdf', $options));
                $this->assertNull($this->writer->embedIntoPdf($source, $this->sampleInvoiceXml(), $options));
            }
            $this->assertFileDoesNotExist($dir . '/out.pdf');
        } finally {
            PdfProbe::removeDir($dir);
        }
    }

    /**
     * Ist die Engine von TCPDF 7 nicht erreichbar (engine() ist nicht öffentlich und kann sich ändern),
     * bliebe nur EmbedFileFromString(); das vertauscht dort Name und Inhalt der Rechnung.
     */
    public function test_unreachable_engine_is_an_error(): void {
        if (!$this->writer->isAvailable() || !class_exists(\Com\Tecnick\Pdf\Tcpdf::class)) {
            $this->markTestSkipped('TCPDF 7 is not available');
        }
        $pdf = new class('P', 'mm', 'A4', true, 'UTF-8', false, 3) extends \TCPDF {
            public bool $locked = false;

            /** Weist nur den Zugriff von außen ab, der eigene über EmbedFileFromString() gelänge. */
            protected function engine(): \Com\Tecnick\Pdf\Tcpdf {
                if ($this->locked) {
                    $this->locked = false;
                    throw new \LogicException('Nicht erreichbar');
                }

                return parent::engine();
            }
        };
        $pdf->locked = true;

        $this->expectException(RuntimeException::class);
        (new \ReflectionMethod($this->writer, 'embedInvoiceXml'))->invoke($this->writer, $pdf, $this->sampleInvoiceXml(), ['zugferd_profile' => 'EN 16931'], false);
    }

    /**
     * Wer Dompdf ausdrücklich verlangt, bekommt dessen Satz auch unter TCPDF 7:
     * Die Engine übernimmt die Seiten. TCPDF kennt position:absolute nicht.
     */
    #[Group('integration')]
    public function test_requested_dompdf_engine_renders_the_page(): void {
        $dir = $this->importWorkDir();
        try {
            $html = '<style>@page { margin: 0 } body { font-family: "DejaVu Sans" } #tief { position: absolute; top: 200mm; left: 20mm }</style><p>Kopf</p><div id="tief">Fusszeile</div>';
            $content = PDFContent::fromHtml($html, ['invoice_xml' => $this->sampleInvoiceXml(), 'title' => 'Rechnung RE-2026-0001']);

            $pdf = $this->writer->createPdfString($content, ['render_engine' => ZugferdWriter::ENGINE_DOMPDF]);

            $this->assertNotNull($pdf);
            file_put_contents($dir . '/out.pdf', $pdf);
            $bbox = (string) shell_exec('pdftotext -bbox ' . escapeshellarg($dir . '/out.pdf') . ' -');
            $this->assertTrue(preg_match('/yMin="([\d.]+)"[^>]*>Fusszeile</', $bbox, $m) === 1, $bbox);
            $this->assertEqualsWithDelta(200 / 25.4 * 72, (float) $m[1], 15.0);
            $this->assertStringContainsString('Rechnung RE-2026-0001', $pdf);
            $this->assertSame(['filename' => 'factur-x.xml', 'xml' => $this->sampleInvoiceXml()], (new ZugferdReader)->extractInvoice($dir . '/out.pdf'));
            if (PDFAComplianceHelper::supportsLevel('3b')) {
                $result = PDFAComplianceHelper::verify($dir . '/out.pdf', '3b');
                $this->assertTrue($result?->compliant, json_encode($result?->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
            }
        } finally {
            PdfProbe::removeDir($dir);
        }
    }

    /**
     * Die Seiten kommen unverändert aus der Quelle, ihre fehlenden Schriften auch: Die
     * Kennzeichnung als PDF/A-3 trifft dann nicht zu, und der Aufrufer erfährt es.
     */
    #[Group('integration')]
    public function test_embed_into_pdf_reports_fonts_missing_in_the_source(): void {
        $dir = $this->importWorkDir();
        try {
            foreach (['Helvetica' => [PdfToolNote::FontsNotEmbedded], 'DejaVu Sans' => []] as $font => $expected) {
                $source = "{$dir}/quelle.pdf";
                file_put_contents($source, (string) (new DompdfWriter)->createPdfString(PDFContent::fromHtml("<p style=\"font-family: '{$font}'\">Rechnung 4711</p>")));

                $notes = null;
                $pdf = $this->writer->embedIntoPdf($source, $this->sampleInvoiceXml(), [], $notes);

                $this->assertNotNull($pdf, $font);
                $this->assertSame($expected, $notes, $font);
                if (PDFAComplianceHelper::supportsLevel('3b')) {
                    file_put_contents($dir . '/out.pdf', $pdf);
                    $this->assertSame($expected === [], PDFAComplianceHelper::verify($dir . '/out.pdf', '3b')?->compliant, $font);
                }
            }
        } finally {
            PdfProbe::removeDir($dir);
        }
    }

    /**
     * PDF/A-3b laut veraPDF auf beiden Wegen mit PDF-Beilage: Erzeugung über
     * createPdfString() und Ergänzung einer ZUGFeRD-PDF über embedIntoPdf().
     * Die Ergänzung übernimmt Seiten unverändert, bleibt also nur mit einer
     * konformen Quelle konform (fehlende Schriften liefert sie nicht nach).
     * Läuft dort, wo veraPDF installiert ist (CI über install-dependencies.sh).
     */
    #[Group('integration')]
    public function test_zugferd_output_with_pdf_attachment_is_pdfa3b(): void {
        if (!$this->writer->isAvailable() || !PDFAComplianceHelper::supportsLevel('3b')) {
            $this->markTestSkipped('TCPDF oder veraPDF nicht verfügbar');
        }
        $dir = $this->importWorkDir();
        try {
            $attachment = [
                'name' => 'nachweis.pdf',
                'content' => (string) file_get_contents(PdfProbe::labelled($this, $dir, 1)),
                'mime' => 'application/pdf',
                'description' => 'Leistungsnachweis',
            ];
            $generated = $this->writer->createPdfString(
                PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->sampleInvoiceXml()]),
                ['render_engine' => ZugferdWriter::ENGINE_TCPDF, 'attachments' => [$attachment]]
            );
            $this->assertNotNull($generated);
            file_put_contents($dir . '/source.pdf', $generated);
            $outputs = [
                'generated' => $generated,
                'augmented' => $this->writer->embedIntoPdf($dir . '/source.pdf', $this->sampleInvoiceXml(), [
                    'attachments' => [['name' => 'nachweis-2.csv', 'content' => "datum;minuten\n2026-10-02;90\n", 'mime' => 'text/csv']],
                ]),
            ];

            foreach ($outputs as $kind => $pdf) {
                $this->assertNotNull($pdf, $kind);
                $path = "{$dir}/{$kind}.pdf";
                file_put_contents($path, $pdf);
                $result = PDFAComplianceHelper::verify($path, '3b');
                $this->assertNotNull($result, $kind);
                $this->assertSame('3b', $result->declaredLevel, $kind);
                $this->assertTrue($result->compliant, $kind . ': ' . json_encode($result->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        } finally {
            PdfProbe::removeDir($dir);
        }
    }

    /**
     * Ein vorhandenes PDF wird mit neuer Rechnungs-XML neu geschrieben: Seiten
     * und Text bleiben, die bisherige Rechnung und ihre Anhänge weichen den
     * neuen, keine Büroklammer kommt auf die Seite.
     */
    #[Group('integration')]
    public function test_embed_into_pdf_keeps_pages_and_replaces_the_invoice(): void {
        $dir = $this->importWorkDir();
        try {
            $source = PdfProbe::labelled($this, $dir, 2);
            $first = $this->writer->embedIntoPdf($source, $this->sampleInvoiceXml(), [
                'attachments' => [['name' => 'alt.csv', 'content' => "a;b\n", 'mime' => 'text/csv']],
            ]);
            $this->assertNotNull($first);
            file_put_contents($dir . '/first.pdf', $first);

            $newXml = str_replace('RE-2026-0001', 'RE-2026-0002', $this->sampleInvoiceXml());
            $second = $this->writer->embedIntoPdf($dir . '/first.pdf', $newXml, [
                'zugferd_profile' => ZugferdWriter::LEVEL_EN16931,
                'title' => 'Rechnung RE-2026-0002',
                'attachments' => [['name' => 'nachweis.csv', 'content' => "datum;minuten\n2026-10-02;90\n", 'mime' => 'text/csv', 'description' => 'Leistungsnachweis']],
            ]);
            $this->assertNotNull($second);
            file_put_contents($dir . '/second.pdf', $second);

            $this->assertSame(2, PDFHelper::getPageCount($dir . '/second.pdf'));
            $text = (string) shell_exec('pdftotext ' . escapeshellarg($dir . '/second.pdf') . ' -');
            $this->assertStringContainsString('P1-R1C1', $text);
            $this->assertStringContainsString('P2-R5C2', $text);

            $this->assertSame(['factur-x.xml', 'nachweis.csv'], PDFAttachmentHelper::list($dir . '/second.pdf'));
            $this->assertSame(['filename' => 'factur-x.xml', 'xml' => $newXml], (new ZugferdReader)->extractInvoice($dir . '/second.pdf'));

            $this->assertSame(1, substr_count($second, '/AFRelationship /Alternative'));
            $this->assertSame(1, substr_count($second, '/AFRelationship /Supplement'));
            $this->assertStringContainsString('<fx:ConformanceLevel>EN 16931</fx:ConformanceLevel>', $second);
            $this->assertStringContainsString('<pdfaid:part>3</pdfaid:part>', $second);
            $this->assertStringNotContainsString('/FileAttachment', $second, 'Pages stay as they were');
            $this->assertStringContainsString('Rechnung RE-2026-0002', $second);
        } finally {
            PdfProbe::removeDir($dir);
        }
    }

    /**
     * Name und Stufe der Rechnung folgen den Optionen, etwa für eine
     * XRechnung im ZUGFeRD-Profil XRECHNUNG.
     */
    #[Group('integration')]
    public function test_embed_into_pdf_uses_the_given_invoice_filename_and_level(): void {
        $dir = $this->importWorkDir();
        try {
            $source = PdfProbe::labelled($this, $dir, 1);
            $pdf = $this->writer->embedIntoPdf($source, $this->sampleInvoiceXml(), ['invoice_filename' => 'xrechnung.xml', 'zugferd_profile' => 'XRECHNUNG']);

            $this->assertNotNull($pdf);
            $this->assertStringContainsString('<fx:DocumentFileName>xrechnung.xml</fx:DocumentFileName>', $pdf);
            $this->assertStringContainsString('<fx:ConformanceLevel>XRECHNUNG</fx:ConformanceLevel>', $pdf);
            file_put_contents($dir . '/out.pdf', $pdf);
            $this->assertSame(['xrechnung.xml'], PDFAttachmentHelper::list($dir . '/out.pdf'));
        } finally {
            PdfProbe::removeDir($dir);
        }
    }

    /**
     * Die übernommenen Seiten sehen aus wie vorher, auch eine gedrehte (/Rotate 90).
     */
    #[Group('integration')]
    public function test_embed_into_pdf_renders_the_pages_as_before(): void {
        $dir = $this->importWorkDir();
        if (trim((string) shell_exec('command -v qpdf')) === '' || trim((string) shell_exec('command -v pdftoppm')) === '') {
            PdfProbe::removeDir($dir);
            $this->markTestSkipped('qpdf or pdftoppm is not available');
        }
        try {
            exec(sprintf('qpdf --rotate=+90:1 %s %s 2>&1', escapeshellarg(PdfProbe::labelled($this, $dir, 2)), escapeshellarg($dir . '/rotated.pdf')), $output, $code);
            $this->assertSame(0, $code, implode("\n", $output));

            $pdf = $this->writer->embedIntoPdf($dir . '/rotated.pdf', $this->sampleInvoiceXml());
            $this->assertNotNull($pdf);
            file_put_contents($dir . '/out.pdf', $pdf);

            foreach ([1, 2] as $page) {
                $this->assertSame($this->renderGray($dir . '/rotated.pdf', $page), $this->renderGray($dir . '/out.pdf', $page), "Page {$page}");
            }
        } finally {
            PdfProbe::removeDir($dir);
        }
    }

    /**
     * Querverweise und Objekte in komprimierten Strömen (PDF 1.5) liest der Import direkt.
     */
    #[Group('integration')]
    public function test_embed_into_pdf_reads_object_streams(): void {
        $dir = $this->importWorkDir();
        if (trim((string) shell_exec('command -v qpdf')) === '') {
            PdfProbe::removeDir($dir);
            $this->markTestSkipped('qpdf is not available');
        }
        try {
            $source = PdfProbe::labelled($this, $dir, 2);
            exec(sprintf('qpdf --object-streams=generate %s %s 2>&1', escapeshellarg($source), escapeshellarg($dir . '/objstm.pdf')), $output, $code);
            $this->assertSame(0, $code, implode("\n", $output));
            $this->assertStringContainsString('/ObjStm', (string) file_get_contents($dir . '/objstm.pdf'));

            $pdf = $this->writer->embedIntoPdf($dir . '/objstm.pdf', $this->sampleInvoiceXml());
            $this->assertNotNull($pdf);
            file_put_contents($dir . '/out.pdf', $pdf);
            $this->assertSame(2, PDFHelper::getPageCount($dir . '/out.pdf'));
            $this->assertSame(['factur-x.xml'], PDFAttachmentHelper::list($dir . '/out.pdf'));
        } finally {
            PdfProbe::removeDir($dir);
        }
    }

    /**
     * Scheitert der Import an den Querverweisen, bereinigt mutool die Datei
     * und der zweite Versuch gelingt.
     */
    #[Group('integration')]
    public function test_embed_into_pdf_repairs_a_broken_cross_reference(): void {
        $dir = $this->importWorkDir();
        if (!PDFOptimizeHelper::isCleanAvailable()) {
            PdfProbe::removeDir($dir);
            $this->markTestSkipped('mutool (mutool-clean-repair) is not available');
        }
        try {
            $source = PdfProbe::labelled($this, $dir, 2);
            $broken = (string) preg_replace('/startxref\s+\d+/', "startxref\n999999", (string) file_get_contents($source));
            file_put_contents($dir . '/broken.pdf', $broken);

            $pdf = $this->writer->embedIntoPdf($dir . '/broken.pdf', $this->sampleInvoiceXml());
            $this->assertNotNull($pdf);
            file_put_contents($dir . '/out.pdf', $pdf);
            $this->assertSame(2, PDFHelper::getPageCount($dir . '/out.pdf'));
        } finally {
            PdfProbe::removeDir($dir);
        }
    }

    #[Group('integration')]
    public function test_embed_into_pdf_returns_null_without_source_or_xml(): void {
        if (!$this->writer->isImportAvailable()) {
            $this->markTestSkipped('No PDF import available');
        }

        $this->assertNull($this->writer->embedIntoPdf('/nonexistent/rechnung.pdf', $this->sampleInvoiceXml()));

        $dir = $this->importWorkDir();
        try {
            $this->assertNull($this->writer->embedIntoPdf(PdfProbe::labelled($this, $dir, 1), '  '));
        } finally {
            PdfProbe::removeDir($dir);
        }
    }

    /**
     * Eine echte PDF und eine ZUGFeRD-PDF als Beilage: Die Engine legt sie im
     * PDF/A-3-Modus roh ab, ihre "N 0 obj"-Zeilen dürfen die Querverweise
     * nicht verbiegen - auf beiden Wegen.
     *
     * @return array<string, array{string, string}>
     */
    public static function pdfAttachments(): array {
        return [
            'TCPDF-PDF, createPdfString' => ['plain', 'create'],
            'TCPDF-PDF, embedIntoPdf' => ['plain', 'import'],
            'ZUGFeRD-PDF, createPdfString' => ['zugferd', 'create'],
            'ZUGFeRD-PDF, embedIntoPdf' => ['zugferd', 'import'],
        ];
    }

    #[DataProvider('pdfAttachments')]
    #[Group('integration')]
    public function test_pdf_attachment_keeps_the_file_readable(string $attachmentKind, string $way): void {
        $dir = $this->importWorkDir();
        if (trim((string) shell_exec('command -v qpdf')) === '') {
            PdfProbe::removeDir($dir);
            $this->markTestSkipped('qpdf is not available');
        }
        try {
            $attachment = $attachmentKind === 'plain' ? $this->tcpdfDocument(2) : $this->zugferdDocument();
            $this->assertMatchesRegularExpression('/\n\d+ 0 obj\n/', $attachment, 'Precondition: the attachment carries object headers');
            $options = ['attachments' => [['name' => 'beilage.pdf', 'content' => $attachment, 'mime' => 'application/pdf']]];

            if ($way === 'create') {
                $pdf = $this->writer->createPdfString(PDFContent::fromHtml('<h1>Rechnung</h1>', ['invoice_xml' => $this->sampleInvoiceXml()]), $options + ['render_engine' => ZugferdWriter::ENGINE_TCPDF]);
                $pages = 1;
            } else {
                $pdf = $this->writer->embedIntoPdf(PdfProbe::labelled($this, $dir, 2), $this->sampleInvoiceXml(), $options);
                $pages = 2;
            }
            $this->assertNotNull($pdf);
            $path = $dir . '/out.pdf';
            file_put_contents($path, $pdf);

            $this->assertSame($pages, PDFHelper::getPageCount($path));
            $this->assertSame((string) $pages, trim((string) shell_exec('qpdf --show-npages ' . escapeshellarg($path) . ' 2>&1')));
            exec('qpdf --check ' . escapeshellarg($path) . ' 2>&1', $check, $code);
            $this->assertSame(0, $code, implode("\n", $check));
            $this->assertStringNotContainsString('WARNING', implode("\n", $check));

            $this->assertSame(['beilage.pdf', 'factur-x.xml'], PDFAttachmentHelper::list($path));
            $reader = new ZugferdReader;
            $this->assertSame($attachment, $reader->extractAttachment($path, 'beilage.pdf'), 'Attachment comes back byte for byte');
            $this->assertSame(['filename' => 'factur-x.xml', 'xml' => $this->sampleInvoiceXml()], $reader->extractInvoice($path));
        } finally {
            PdfProbe::removeDir($dir);
        }
    }

    private function tcpdfDocument(int $pages): string {
        $pdf = new \TCPDF;
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        for ($page = 1; $page <= $pages; $page++) {
            $pdf->AddPage();
            $pdf->Write(5, "Leistungsnachweis, Seite {$page}");
        }

        return (string) $pdf->Output('', 'S');
    }

    private function zugferdDocument(): string {
        $pdf = $this->writer->createPdfString(PDFContent::fromHtml('<h1>Vorgängerrechnung</h1>', ['invoice_xml' => $this->sampleInvoiceXml()]), [
            'render_engine' => ZugferdWriter::ENGINE_TCPDF,
            'attachments' => [['name' => 'nachweis.pdf', 'content' => $this->tcpdfDocument(1), 'mime' => 'application/pdf']],
        ]);
        $this->assertNotNull($pdf);

        return $pdf;
    }

    /**
     * Graustufenbild einer Seite (PGM). pdftoppm schreibt nicht auf stdout, daher über eine Datei neben dem PDF.
     */
    private function renderGray(string $pdf, int $page): string {
        $root = $pdf . '.p' . $page;
        exec(sprintf('pdftoppm -r 30 -gray -singlefile -f %d -l %d %s %s 2>&1', $page, $page, escapeshellarg($pdf), escapeshellarg($root)), $output, $code);
        $this->assertSame(0, $code, implode("\n", $output));
        $image = (string) file_get_contents($root . '.pgm');
        unlink($root . '.pgm');
        $this->assertStringStartsWith('P5', $image, "Page {$page} of {$pdf} was not rendered");

        return $image;
    }

    private function importWorkDir(): string {
        if (!$this->writer->isImportAvailable()) {
            $this->markTestSkipped('No PDF import available');
        }
        if (!PdfProbe::toolsAvailable() || !PDFAttachmentHelper::isAvailable()) {
            $this->markTestSkipped('gs, pdftotext, pdfinfo or pdfdetach is not available');
        }
        $dir = $this->tempDir . '/zugferd_import_' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);

        return $dir;
    }

    private function declaredConformance(string $pdf): ?string {
        return preg_match('~<(?:fx|zf):ConformanceLevel>([^<]*)<~', $pdf, $m) === 1 ? $m[1] : null;
    }

    private function invoiceXmlWithGuideline(string $guideline): string {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100" xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100">'
            . "<rsm:ExchangedDocumentContext><ram:GuidelineSpecifiedDocumentContextParameter><ram:ID>{$guideline}</ram:ID></ram:GuidelineSpecifiedDocumentContextParameter></rsm:ExchangedDocumentContext>"
            . '<rsm:ExchangedDocument><ram:ID>RE-2026-0001</ram:ID></rsm:ExchangedDocument>'
            . '</rsm:CrossIndustryInvoice>';
    }

    private function sampleInvoiceXml(): string {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100">'
            . '<rsm:ExchangedDocument><ram:ID>RE-2026-0001</ram:ID></rsm:ExchangedDocument>'
            . '</rsm:CrossIndustryInvoice>';
    }
}
