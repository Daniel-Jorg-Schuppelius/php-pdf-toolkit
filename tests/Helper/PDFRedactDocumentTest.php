<?php
/*
 * Created on   : Thu Dec 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFRedactDocumentTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Helper\{PDFAttachmentHelper, PDFPageHelper, PDFRedactHelper};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Schwärzen entfernt den Begriff aus dem ganzen Dokument, nicht nur aus dem
 * Seiteninhalt (Scan 03.12.2026 S4-01): je Fundort eine handgeschriebene
 * Probe-PDF ({@see ScrubProbe}), die den Begriff im Seitentext und an genau
 * dieser weiteren Stelle trägt. Geprüft wird an der entpackten Datei
 * (mutool clean -d) und mit dem Nachweis {@see PDFRedactHelper::findRemnants()}.
 */
final class PDFRedactDocumentTest extends BaseTestCase {
    private string $workDir;

    protected function setUp(): void {
        parent::setUp();
        PDFRedactHelper::resetVersionCache();
        PDFRedactHelper::resetEngineCache();
        if (!PDFRedactHelper::toolsAvailable() || !PDFPageHelper::isAvailable() || !PdfProbe::toolsAvailable()) {
            $this->markTestSkipped('mutool (mutool-pdf-redact), pdftotext oder poppler nicht verfügbar');
        }
        if (!PDFRedactHelper::engineWorks()) {
            $this->markTestSkipped('MuPDF ' . (PDFRedactHelper::mutoolVersion() ?? '?') . ' besteht die Schwärzungs-Sonde nicht - Schwärzen ist damit nicht verfügbar');
        }
        $this->workDir = sys_get_temp_dir() . '/pdf-redact-doc-test-' . bin2hex(random_bytes(6));
        mkdir($this->workDir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->workDir) && is_dir($this->workDir)) {
            PdfProbe::removeDir($this->workDir);
        }
    }

    /**
     * Schwärzt die Probe mit dem Begriff, ganze Zeile.
     *
     * @param list<string> $features
     * @param list<int>|null $pages
     * @return array{0: string, 1: string, 2: int|null, 3: array<string, mixed>}
     */
    private function redactProbe(array $features, ?array $pages = null): array {
        $source = ScrubProbe::build($this->workDir . '/quelle.pdf', $features);
        $output = $this->workDir . '/geschwaerzt.pdf';
        $rects = PDFRedactHelper::findText($source, [ScrubProbe::TERM], true, $pages);
        $this->assertNotSame([], $rects, 'Die Probe trägt den Begriff im Seitentext');
        $report = null;
        $count = PDFRedactHelper::redact($source, $output, $rects, [ScrubProbe::TERM], $pages, $report);

        return [$source, $output, $count, $report ?? []];
    }

    /** @return array<string, array{0: string, 1: string}> Fundort -> [Merkmal, Zähler im Bericht] */
    public static function places(): array {
        return [
            'Info-Dictionary' => ['info', 'info'],
            'XMP-Metadaten' => ['xmp', 'metadataRemoved'],
            'Lesezeichen' => ['outline', 'strings'],
            'Lesezeichen in UTF-16BE als Hex-Zeichenkette' => ['outline-utf16', 'strings'],
            'Notiz-Anmerkung (Contents, RC)' => ['note', 'annotations'],
            'Notiz mit Popup' => ['popup', 'annotations'],
            'Link-Ziel (URI, Begriff prozentkodiert)' => ['link', 'annotations'],
            'Benanntes Ziel' => ['dest', 'names'],
            'Formularfeld (Wert, Tooltip, Erscheinungsbild)' => ['field', 'fields'],
            'XFA-Formulardaten' => ['xfa', 'fields'],
            'JavaScript im Namensbaum' => ['javascript', 'names'],
            'Ausgeblendete Ebene im Seiteninhalt' => ['layer', 'layers'],
            'Ausgeblendete Ebene an einem Form-XObject' => ['layer-xobject', 'layers'],
            'Private Anwendungsdaten (PieceInfo)' => ['pieceinfo', 'privateData'],
            'Strukturbaum (ActualText, Alt)' => ['struct', 'strings'],
            'ActualText im Seiteninhalt (BDC)' => ['inline-actualtext', 'rects'],
            'Seitenbeschriftung' => ['pagelabel', 'strings'],
            'Zeichenkette an unbekannter Stelle des Katalogs' => ['custom', 'strings'],
            'Eingebettete Datei (XML im Klartext, Names und AF)' => ['attachment', 'attachments'],
            'Eingebettete Datei (gepackter Strom)' => ['attachment-flate', 'attachments'],
            'Dateianhang-Anmerkung' => ['attachment-annot', 'attachments'],
        ];
    }

    #[DataProvider('places')]
    public function test_term_disappears_from_the_whole_document(string $feature, string $counter): void {
        [$source, $output, $count, $report] = $this->redactProbe([$feature]);

        $this->assertTrue(ScrubProbe::carries($source), 'Die Probe trägt den Begriff');
        $this->assertNotNull($count, 'Schwärzen scheitert: ' . ($report['rejected'] ?? ''));
        $this->assertFileExists($output);
        $this->assertFalse(ScrubProbe::carries($output), "Der Begriff steht nach dem Schwärzen noch in der Datei ($feature)");
        $this->assertSame([], PDFRedactHelper::findRemnants($output, [ScrubProbe::TERM]));
        $this->assertStringContainsString(ScrubProbe::NEUTRAL, PdfProbe::pageText($output, 1), 'Text ohne Treffer bleibt');
        $this->assertNotEmpty($report[$counter], "Der Bericht nennt das Entfernte ($counter)");
    }

    /** Die Miniatur zeigt die Seite, wie sie vor dem Schwärzen war - sie ist nicht durchsuchbar und fällt immer weg. */
    public function test_thumbnail_and_private_data_go_even_without_terms(): void {
        $source = ScrubProbe::build($this->workDir . '/quelle.pdf', ['thumb', 'pieceinfo', 'layer', 'layer-visible']);
        $output = $this->workDir . '/geschwaerzt.pdf';
        $report = null;

        $count = PDFRedactHelper::redact($source, $output, PDFRedactHelper::findText($source, [ScrubProbe::TERM], true), [], null, $report);

        $this->assertSame(1, $count);
        $page = PdfProbe::object($output, 'pages/1');
        $this->assertStringNotContainsString('/Thumb', $page);
        $this->assertStringNotContainsString('/PieceInfo', $page);
        $this->assertSame(1, $report['thumbnails']);
        $this->assertSame(1, $report['privateData']);
        $this->assertSame(1, $report['layers']);
        $expanded = ScrubProbe::expanded($output);
        $this->assertStringNotContainsString('versteckt', $expanded, 'Inhalt der ausgeblendeten Ebene');
        $this->assertStringNotContainsString('(Versteckt)', $expanded, 'die ausgeblendete Ebene selbst');
        $this->assertStringContainsString('(Sichtbar)', $expanded, 'die sichtbare Ebene bleibt');
        $this->assertStringContainsString('Ebene sichtbar', PdfProbe::pageText($output, 1));
    }

    /** Ein Anhang ohne Treffer bleibt; der Bericht nennt nur, was entfernt wurde. */
    public function test_attachment_without_the_term_stays(): void {
        if (!PDFAttachmentHelper::isAvailable()) {
            $this->markTestSkipped('pdfdetach nicht verfügbar');
        }
        [, $output, $count, $report] = $this->redactProbe(['attachment', 'attachment-clean']);

        $this->assertNotNull($count);
        $this->assertSame(['harmlos.txt'], PDFAttachmentHelper::list($output));
        $this->assertSame([['name' => 'daten.xml', 'reason' => 'term']], $report['attachments']);
        $this->assertFalse($report['eInvoice']);
        $this->assertSame([], PDFRedactHelper::findRemnants($output, [ScrubProbe::TERM]));
    }

    /** Ein Inhalt, der sich nicht als Text lesen lässt, zählt vorsichtshalber wie ein Treffer. */
    public function test_unsearchable_attachment_is_removed_and_reported(): void {
        [, $output, $count, $report] = $this->redactProbe(['attachment-binary']);

        $this->assertNotNull($count);
        $this->assertSame([['name' => 'bild.bin', 'reason' => 'unsearchable']], $report['attachments']);
        $expanded = ScrubProbe::expanded($output);
        $this->assertStringNotContainsString('/EmbeddedFile', $expanded);
        $this->assertStringNotContainsString('IHDR', $expanded);
    }

    /**
     * E-Rechnung: Die Rechnungsdatei trägt den Begriff und fällt weg. Die
     * Datei darf sich danach nicht weiter als E-Rechnung / PDF/A-3 ausweisen.
     */
    public function test_einvoice_loses_its_xml_and_its_xmp_marking(): void {
        [$source, $output, $count, $report] = $this->redactProbe(['einvoice']);

        $this->assertStringContainsString('factur-x', ScrubProbe::expanded($source));
        $this->assertNotNull($count);
        $this->assertTrue($report['eInvoice']);
        $this->assertTrue($report['metadataRemoved']);
        $this->assertSame('factur-x.xml', $report['attachments'][0]['name']);
        $expanded = ScrubProbe::expanded($output);
        foreach (['factur-x', 'CrossIndustryInvoice', 'pdfaid', '/EmbeddedFile', '/AF', '/Metadata'] as $marker) {
            $this->assertStringNotContainsString($marker, $expanded, $marker);
        }
        $this->assertSame([], PDFRedactHelper::findRemnants($output, [ScrubProbe::TERM]));
    }

    /**
     * E-Rechnung, deren Rechnungsdatei den Begriff nicht trägt (Entscheidung
     * Daniel 03.12.2026): Wird überhaupt etwas geschwärzt, fällt sie trotzdem
     * heraus - mit Begriff wie bei einer reinen Flächen-Schwärzung. Dort
     * stünde ein geschwärzter Betrag in eigener Schreibweise ("1234.56").
     */
    public function test_einvoice_xml_without_the_term_goes_whenever_something_is_redacted(): void {
        [$source, $output, $count, $report] = $this->redactProbe(['einvoice-clean']);
        $this->assertStringContainsString('<rsm:CrossIndustryInvoice><ram:Name>Muster GmbH</ram:Name><ram:LineTotalAmount>1234.56</ram:LineTotalAmount></rsm:CrossIndustryInvoice>', ScrubProbe::expanded($source), 'Die Rechnungsdatei trägt den Begriff nicht');

        $this->assertNotNull($count, 'Schwärzen scheitert: ' . ($report['rejected'] ?? ''));
        $this->assertSame([['name' => 'factur-x.xml', 'reason' => 'einvoice']], $report['attachments']);
        $this->assertTrue($report['eInvoice']);
        $this->assertTrue($report['metadataRemoved']);
        $this->assertNotContains('attachments', $report['places'], 'Kein Fundort - die Datei fällt wegen der Regel');
        $this->assertNoInvoiceLeft($output);
        $this->assertSame([], PDFRedactHelper::findRemnants($output, [ScrubProbe::TERM]));

        // Nur eine Fläche, kein Begriff: ebenso
        $areaOnly = $this->workDir . '/flaeche.pdf';
        $areaReport = null;
        $this->assertSame(1, PDFRedactHelper::redact($source, $areaOnly, [1 => [['x0' => 60.0, 'y0' => 60.0, 'x1' => 300.0, 'y1' => 90.0]]], [], null, $areaReport));
        $this->assertSame([['name' => 'factur-x.xml', 'reason' => 'einvoice']], $areaReport['attachments']);
        $this->assertTrue($areaReport['eInvoice']);
        $this->assertNoInvoiceLeft($areaOnly);
    }

    /** Ohne Fläche und ohne Treffer wird nichts geschwärzt - die E-Rechnung bleibt eine. */
    public function test_einvoice_stays_when_nothing_is_redacted(): void {
        $source = ScrubProbe::build($this->workDir . '/quelle.pdf', ['page-without-term', 'einvoice-clean']);
        $output = $this->workDir . '/unveraendert.pdf';
        $report = null;

        $this->assertSame(0, PDFRedactHelper::redact($source, $output, [], [ScrubProbe::TERM], null, $report));

        $this->assertSame([], $report['attachments']);
        $this->assertFalse($report['eInvoice']);
        $this->assertSame([], $report['places']);
        $expanded = ScrubProbe::expanded($output);
        $this->assertStringContainsString('CrossIndustryInvoice', $expanded);
        $this->assertStringContainsString('factur-x', $expanded);
    }

    private function assertNoInvoiceLeft(string $pdf): void {
        $expanded = ScrubProbe::expanded($pdf);
        foreach (['factur-x', 'CrossIndustryInvoice', 'Muster GmbH', '1234.56', 'pdfaid', '/EmbeddedFile', '/AF', '/Metadata'] as $marker) {
            $this->assertStringNotContainsString($marker, $expanded, $marker);
        }
        if (PDFAttachmentHelper::isAvailable()) {
            $this->assertSame([], PDFAttachmentHelper::list($pdf));
        }
    }

    /** Seitenwahl: Inhalt und Anmerkungen anderer Seiten bleiben, das Dokument (Lesezeichen) wird immer bereinigt. */
    public function test_page_selection_limits_page_content_only(): void {
        [, $output, $count] = $this->redactProbe(['second-page', 'outline'], [1]);

        $this->assertNotNull($count);
        $this->assertStringContainsString(ScrubProbe::TERM, PdfProbe::pageText($output, 2));
        $this->assertStringNotContainsString(ScrubProbe::TERM, PdfProbe::outline($output));
        $this->assertSame([], PDFRedactHelper::findRemnants($output, [ScrubProbe::TERM], [1]));
        $this->assertContains('page-text@page:2', (array) PDFRedactHelper::findRemnants($output, [ScrubProbe::TERM]));
    }

    /**
     * Steht der Begriff im Seiteninhalt außerhalb der Rechtecke, gibt es
     * keine Datei - abgelehnt statt still weniger getan.
     */
    public function test_redaction_is_refused_when_the_term_stays_in_the_page_content(): void {
        $source = ScrubProbe::build($this->workDir . '/quelle.pdf', []);
        $output = $this->workDir . '/geschwaerzt.pdf';
        $report = null;

        $count = PDFRedactHelper::redact($source, $output, [1 => [['x0' => 0.0, 'y0' => 400.0, 'x1' => 100.0, 'y1' => 420.0]]], [ScrubProbe::TERM], null, $report);

        $this->assertNull($count);
        $this->assertFileDoesNotExist($output);
        $this->assertStringContainsString('content@page:1', $report['rejected']);
        $this->assertStringNotContainsString(ScrubProbe::TERM, $report['rejected'], 'Der Grund nennt den Ort, nie den Begriff');
    }

    /**
     * Steht der Begriff nur außerhalb des Seitentexts (Dokumenteigenschaften,
     * Lesezeichen, XMP), findet die Suche kein Rechteck. Das Dokument wird
     * trotzdem bereinigt, statt abzulehnen, als stünde der Begriff nirgends.
     */
    public function test_term_only_outside_the_page_text_is_removed_without_rectangles(): void {
        $source = ScrubProbe::build($this->workDir . '/quelle.pdf', ['page-without-term', 'info', 'outline', 'xmp']);
        $output = $this->workDir . '/geschwaerzt.pdf';
        $this->assertSame([], PDFRedactHelper::findText($source, [ScrubProbe::TERM], true), 'Der Seitentext trägt den Begriff nicht');
        $this->assertTrue(ScrubProbe::carries($source), 'Das übrige Dokument trägt ihn');
        $report = null;

        $count = PDFRedactHelper::redact($source, $output, [], [ScrubProbe::TERM], null, $report);

        $this->assertSame(0, $count, 'Schwärzen scheitert: ' . ($report['rejected'] ?? ''));
        $this->assertFalse(ScrubProbe::carries($output));
        $this->assertSame([], PDFRedactHelper::findRemnants($output, [ScrubProbe::TERM]));
        $this->assertSame(0, $report['rects']);
        $this->assertGreaterThan(0, $report['info']);
        $this->assertTrue($report['metadataRemoved']);
        $this->assertEqualsCanonicalizing(['info', 'outline', 'xmp'], $report['places'], 'Der Bericht nennt die Fundorte');
        $this->assertStringContainsString(ScrubProbe::NEUTRAL, PdfProbe::pageText($output, 1));
    }

    /** Ohne Rechteck, aber mit dem Begriff im Seiteninhalt: abgelehnt - nie eine Datei, deren Seite den Begriff noch zeigt. */
    public function test_redaction_without_rectangles_is_refused_when_the_page_shows_the_term(): void {
        $source = ScrubProbe::build($this->workDir . '/quelle.pdf', ['info']);
        $output = $this->workDir . '/geschwaerzt.pdf';
        $report = null;

        $this->assertNull(PDFRedactHelper::redact($source, $output, [], [ScrubProbe::TERM], null, $report));
        $this->assertFileDoesNotExist($output);
        $this->assertStringContainsString('content@page:1', $report['rejected']);
        $this->assertNull(PDFRedactHelper::redact($source, $output, []), 'Ohne Rechteck und ohne Begriff gibt es nichts zu tun');
    }

    /**
     * Eine Form, die ihre Seite nie zeichnet, sieht kein Textauszug - der
     * Begriff darin lässt sich nicht schwärzen. Auf einer Seite ohne
     * Fundstelle bleibt sie stehen; das Skript lehnt ab. Der zweite Versuch
     * auf der von Ghostscript neu geschriebenen Kopie (dort sind unbenutzte
     * Ressourcen fort) darf gelingen - aber nie darf eine Datei entstehen,
     * die den Begriff noch trägt.
     */
    public function test_text_in_an_undrawn_form_never_survives(): void {
        [$source, $output, $count, $report] = $this->redactProbe(['unused-form']);

        $this->assertContains('content@page:2', (array) PDFRedactHelper::findRemnants($source, [ScrubProbe::TERM]));
        if ($count === null) {
            $this->assertFileDoesNotExist($output);
            $this->assertStringContainsString('content@', $report['rejected']);

            return;
        }
        $this->assertFalse(ScrubProbe::carries($output));
        $this->assertSame([], PDFRedactHelper::findRemnants($output, [ScrubProbe::TERM]));
        $this->assertStringContainsString('Seite ohne Fundstelle', PdfProbe::pageText($output, 2));
    }

    /** @return array<string, array{0: list<string>, 1: string}> */
    public static function remnants(): array {
        return [
            'Info' => [['info'], 'string/Title'],
            'XMP' => [['xmp'], 'metadata/Metadata'],
            'Lesezeichen UTF-16' => [['outline-utf16'], 'string/Title'],
            'Notiz' => [['note'], 'string/Contents'],
            'Link-Ziel' => [['link'], 'string/URI'],
            'Benanntes Ziel' => [['dest'], 'string/Dest'],
            'Formularwert' => [['field'], 'string/V'],
            'XFA' => [['xfa'], 'stream/XFA'],
            'Ausgeblendete Ebene' => [['layer'], 'hidden-layer'],
            'PieceInfo' => [['pieceinfo'], 'private-data/PieceInfo'],
            'Miniatur' => [['thumb'], 'thumbnail'],
            'Strukturbaum' => [['struct'], 'string/ActualText'],
            'ActualText im Seiteninhalt' => [['inline-actualtext'], 'content-property'],
            'Anhang mit Begriff' => [['attachment-flate'], 'attachment-term'],
            'Anhang nicht durchsuchbar' => [['attachment-binary'], 'attachment-unsearchable'],
            'Objekt ohne Verweis' => [['orphan'], 'orphan'],
            'Rechnungsdatei ohne Treffer' => [['einvoice-clean'], 'einvoice'],
            'Kennzeichnung als E-Rechnung' => [['einvoice-clean'], 'einvoice-marking'],
        ];
    }

    /**
     * Der Nachweis scheitert, wenn künstlich ein Rest bleibt: Die Seite wird
     * geschwärzt, das übrige Dokument nicht (Lauf ohne Begriffe) - genau der
     * Stand vor dem Scan vom 03.12.2026.
     *
     * @param list<string> $features
     */
    #[DataProvider('remnants')]
    public function test_proof_fails_when_a_remnant_is_left(array $features, string $kind): void {
        $source = ScrubProbe::build($this->workDir . '/quelle.pdf', $features);
        $output = $this->workDir . '/nur-seite.pdf';
        $rects = PDFRedactHelper::findText($source, [ScrubProbe::TERM], true);
        // pdf-redact.js nach dem Stand vor der Aenderung: nur Rechtecke, kein
        // Begriff. Ebenen, Miniaturen, PieceInfo und die Rechnungsdatei fielen
        // dabei nicht weg - fuer diese Faelle wird die Quelle selbst geprueft.
        $untouched = ['layer', 'pieceinfo', 'thumb', 'orphan', 'field', 'inline-actualtext', 'einvoice-clean'];
        if (array_intersect($features, $untouched) === []) {
            $this->assertNotNull(PDFRedactHelper::redact($source, $output, $rects));
            $this->assertStringNotContainsString(ScrubProbe::TERM, PdfProbe::pageText($output, 1), 'Der Seitentext ist geschwärzt');
        } else {
            $output = $source;
        }

        $remnants = PDFRedactHelper::findRemnants($output, [ScrubProbe::TERM]);

        $this->assertNotNull($remnants);
        $kinds = array_map(static fn (string $remnant): string => (string) preg_replace('/@.*$/', '', $remnant), $remnants);
        $this->assertContains($kind, $kinds, 'Reste: ' . implode(', ', $remnants));
        foreach ($remnants as $remnant) {
            $this->assertStringNotContainsStringIgnoringCase(ScrubProbe::TERM, $remnant, 'Der Nachweis nennt den Ort, nie den Begriff');
        }
    }

    /** Eine Datei mit Nachtrag trägt alte Fassungen - für den Nachweis ein Rest. */
    public function test_proof_fails_on_a_file_with_an_appended_revision(): void {
        [, $output, $count] = $this->redactProbe([]);
        $this->assertNotNull($count);
        $this->assertSame([], PDFRedactHelper::findRemnants($output, [ScrubProbe::TERM]));

        $raw = (string) file_get_contents($output);
        $this->assertSame(1, preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $raw, $m));
        file_put_contents($output, $raw . "% alte Fassung\nstartxref\n" . $m[1] . "\n%%EOF\n");

        $this->assertContains('revisions', (array) PDFRedactHelper::findRemnants($output, [ScrubProbe::TERM]));
    }

    public function test_proof_cannot_run_without_terms_or_file(): void {
        $source = ScrubProbe::build($this->workDir . '/quelle.pdf', []);

        $this->assertNull(PDFRedactHelper::findRemnants($source, ['', '  ']));
        $this->assertNull(PDFRedactHelper::findRemnants($this->workDir . '/fehlt.pdf', [ScrubProbe::TERM]));
    }
}
