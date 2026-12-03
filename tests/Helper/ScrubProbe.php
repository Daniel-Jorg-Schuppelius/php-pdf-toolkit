<?php
/*
 * Created on   : Thu Dec 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ScrubProbe.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

/**
 * Handgeschriebene Probe-PDFs für Schwärzen und Bereinigen: eine Seite mit
 * dem Suchbegriff im Seitentext und - je nach gewünschtem Fundort - an einer
 * weiteren Stelle des Dokuments (Scan 03.12.2026 S4-01/S4-02). Ohne Werkzeug
 * erzeugt, damit jeder Fundort genau so in der Datei steht, wie er gemeint
 * ist; kein Kundenbeleg.
 *
 * Fundorte ({@see build()}):
 *  info, xmp, outline, outline-utf16, note, popup, link, dest, field, xfa,
 *  javascript, layer, layer-xobject, layer-visible, pieceinfo, thumb, struct,
 *  inline-actualtext, pagelabel, custom, attachment, attachment-flate,
 *  attachment-clean, attachment-binary, attachment-annot, einvoice, orphan,
 *  unused-form, second-page, page-without-term (die sichtbare Zeile trägt den
 *  Begriff nicht - er steht dann nur an den weiteren Fundorten),
 *  einvoice-clean (E-Rechnung, deren Rechnungsdatei den Begriff nicht trägt)
 */
final class ScrubProbe {
    public const TERM = 'GEHEIMWORT';

    /** Sichtbare Zeile mit dem Begriff */
    public const VISIBLE = 'Kontoauszug GEHEIMWORT Seite';

    /** Sichtbare Zeile ohne den Begriff - sie muss jede Bearbeitung überstehen */
    public const NEUTRAL = 'Zeile ohne Treffer';

    /** @var array<int, string> */
    private array $objects = [];

    private int $next = 1;

    /**
     * @param list<string> $features Fundorte, siehe Klassenkommentar
     */
    public static function build(string $path, array $features, string $term = self::TERM): string {
        $probe = new self;
        file_put_contents($path, $probe->document(array_flip($features), $term));

        return $path;
    }

    /**
     * Die Datei mit entpackten Strömen als Text (mutool clean -d): Was hier
     * nicht steht, steht in keinem Objekt und keinem Strom der Datei.
     */
    public static function expanded(string $pdf): string {
        $target = $pdf . '.expanded-' . bin2hex(random_bytes(4));
        exec(sprintf('mutool clean -d %s %s 2>&1', escapeshellarg($pdf), escapeshellarg($target)));
        $content = is_file($target) ? (string) file_get_contents($target) : '';
        if (is_file($target)) {
            unlink($target);
        }

        return $content;
    }

    /**
     * Steht der Begriff in der entpackten Datei - als Bytes, in UTF-16BE oder
     * als Hex-Zeichenkette einer der beiden Schreibweisen?
     */
    public static function carries(string $pdf, string $term = self::TERM): bool {
        $content = self::expanded($pdf);
        if ($content === '') {
            return true;
        }
        $utf16 = mb_convert_encoding($term, 'UTF-16BE', 'UTF-8');
        foreach ([$term, $utf16] as $needle) {
            if (stripos($content, $needle) !== false || stripos($content, bin2hex($needle)) !== false) {
                return true;
            }
        }

        return false;
    }

    private function add(string $body): int {
        $number = $this->next++;
        $this->objects[$number] = $body;

        return $number;
    }

    private function reserve(): int {
        return $this->next++;
    }

    private function stream(string $dict, string $data): string {
        return sprintf("<< %s /Length %d >>\nstream\n%s\nendstream", $dict, strlen($data), $data);
    }

    private static function literal(string $text): string {
        return '(' . addcslashes($text, "()\\") . ')';
    }

    /** UTF-16BE mit Marke als Hex-Zeichenkette */
    private static function hex16(string $text): string {
        return '<FEFF' . strtoupper(bin2hex(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'))) . '>';
    }

    /**
     * @param array<string, int> $with
     */
    private function document(array $with, string $term): string {
        $has = static fn (string $feature): bool => isset($with[$feature]);
        $catalogId = $this->reserve();
        $pagesId = $this->reserve();
        $pageId = $this->reserve();
        $fontId = $this->add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');

        $catalog = ['/Type /Catalog', "/Pages $pagesId 0 R"];
        $names = [];
        $annots = [];
        $pageExtra = [];
        $resources = ["/Font << /F1 $fontId 0 R >>"];
        $properties = [];
        $xobjects = [];
        // Jede Zeile setzt ihre Lage mit Tm: MuPDF 1.21 verschiebt nach einer
        // Schwaerzung Text, der in einem neuen BT nur mit Td gesetzt ist
        $visible = $has('page-without-term') ? str_replace(self::TERM . ' ', '', self::VISIBLE) : str_replace(self::TERM, $term, self::VISIBLE);
        $content = sprintf("BT /F1 14 Tf 1 0 0 1 72 760 Tm (%s) Tj ET\nq BT /F1 14 Tf 1 0 0 1 72 700 Tm (%s) Tj ET Q\n", $visible, self::NEUTRAL);
        $trailer = '';

        if ($has('info')) {
            $infoId = $this->add(sprintf('<< /Title %s /Subject %s /Author (Niemand) /Producer (Probe) >>', self::literal("Titel $term"), self::literal("Betreff $term")));
            $trailer .= " /Info $infoId 0 R";
        }
        $xmpEinvoice = $has('einvoice') || $has('einvoice-clean')
            ? '<rdf:Description rdf:about="" xmlns:fx="urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#"><fx:DocumentType>INVOICE</fx:DocumentType><fx:DocumentFileName>factur-x.xml</fx:DocumentFileName><fx:Version>1.0</fx:Version><fx:ConformanceLevel>EN 16931</fx:ConformanceLevel></rdf:Description>'
            . '<rdf:Description rdf:about="" xmlns:pdfaid="http://www.aiim.org/pdfa/ns/id/"><pdfaid:part>3</pdfaid:part><pdfaid:conformance>B</pdfaid:conformance></rdf:Description>'
            : '';
        if ($has('xmp') || $has('einvoice') || $has('einvoice-clean')) {
            $title = $has('xmp') ? "XMP $term" : 'Rechnung';
            $xmp = '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
                . '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title><rdf:Alt><rdf:li xml:lang="x-default">' . $title . '</rdf:li></rdf:Alt></dc:title></rdf:Description>'
                . $xmpEinvoice . '</rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
            $catalog[] = '/Metadata ' . $this->add($this->stream('/Type /Metadata /Subtype /XML', $xmp)) . ' 0 R';
        }
        if ($has('outline') || $has('outline-utf16')) {
            $outlinesId = $this->reserve();
            $itemId = $this->reserve();
            $title = $has('outline-utf16') ? self::hex16("Büchung $term") : self::literal("Buchung $term");
            $this->objects[$itemId] = "<< /Title $title /Parent $outlinesId 0 R /Dest [$pageId 0 R /Fit] >>";
            $this->objects[$outlinesId] = "<< /Type /Outlines /First $itemId 0 R /Last $itemId 0 R /Count 1 >>";
            $catalog[] = "/Outlines $outlinesId 0 R";
        }
        if ($has('note') || $has('popup')) {
            $noteId = $this->reserve();
            $popup = '';
            if ($has('popup')) {
                $popupId = $this->add("<< /Type /Annot /Subtype /Popup /Rect [300 400 500 500] /Parent $noteId 0 R >>");
                $popup = " /Popup $popupId 0 R";
                $annots[] = "$popupId 0 R";
            }
            // weit weg von der sichtbaren Fundstelle: die Schwaerzung der Zeile trifft sie nicht
            $this->objects[$noteId] = sprintf(
                '<< /Type /Annot /Subtype /Text /Rect [400 300 420 320] /Contents %s /T %s /RC %s%s >>',
                self::literal("Notiz $term Kommentar"),
                self::literal('Pruefer'),
                self::literal("<body><p>Notiz $term</p></body>"),
                $popup,
            );
            $annots[] = "$noteId 0 R";
        }
        if ($has('link')) {
            $annots[] = $this->add(sprintf('<< /Type /Annot /Subtype /Link /Rect [72 400 200 420] /Border [0 0 0] /A << /S /URI /URI %s >> >>', self::literal('https://example.org/konto?name=' . rawurlencode($term)))) . ' 0 R';
        }
        if ($has('dest')) {
            $names[] = sprintf('/Dests << /Names [%s [%d 0 R /Fit]] >>', self::literal("Ziel-$term"), $pageId);
            $annots[] = $this->add(sprintf('<< /Type /Annot /Subtype /Link /Rect [72 380 200 395] /Border [0 0 0] /Dest %s >>', self::literal("Ziel-$term"))) . ' 0 R';
        }
        $acroForm = [];
        if ($has('field')) {
            $apId = $this->add($this->stream(
                "/Type /XObject /Subtype /Form /BBox [0 0 250 30] /Resources << /Font << /F1 $fontId 0 R >> >>",
                sprintf('BT /F1 12 Tf 1 0 0 1 2 10 Tm (%s) Tj ET', "Wert $term"),
            ));
            $fieldId = $this->add(sprintf(
                '<< /Type /Annot /Subtype /Widget /FT /Tx /T (kunde) /TU %s /V %s /DA (/F1 12 Tf 0 g) /Rect [50 250 300 280] /P %d 0 R /F 4 /AP << /N %d 0 R >> >>',
                self::literal("Hinweis $term"),
                self::literal("Wert $term"),
                $pageId,
                $apId,
            ));
            $annots[] = "$fieldId 0 R";
            $acroForm[] = "/Fields [$fieldId 0 R] /DA (/F1 12 Tf 0 g) /DR << /Font << /F1 $fontId 0 R >> >>";
        }
        if ($has('xfa')) {
            $xfaId = $this->add($this->stream('', "<xfa:datasets xmlns:xfa=\"http://www.xfa.org/schema/xfa-data/1.0/\"><xfa:data><kunde>$term</kunde></xfa:data></xfa:datasets>"));
            $acroForm[] = ($has('field') ? '' : '/Fields [] ') . "/XFA [(datasets) $xfaId 0 R]";
        }
        if ($acroForm !== []) {
            $catalog[] = '/AcroForm << ' . implode(' ', $acroForm) . ' >>';
        }
        if ($has('javascript')) {
            $names[] = sprintf('/JavaScript << /Names [(init) << /S /JavaScript /JS %s >>] >>', self::literal("var kunde = '$term';"));
        }
        $ocgs = [];
        $off = [];
        if ($has('layer')) {
            $ocgId = $this->add('<< /Type /OCG /Name (Versteckt) >>');
            $ocgs[] = "$ocgId 0 R";
            $off[] = "$ocgId 0 R";
            $properties[] = "/MC0 $ocgId 0 R";
            $content .= sprintf("/OC /MC0 BDC\nBT /F1 12 Tf 1 0 0 1 72 500 Tm (%s) Tj ET\nEMC\n", "Ebene $term versteckt");
        }
        if ($has('layer-xobject')) {
            $ocgId = $this->add('<< /Type /OCG /Name (Stempel) >>');
            $ocgs[] = "$ocgId 0 R";
            $off[] = "$ocgId 0 R";
            $formId = $this->add($this->stream(
                "/Type /XObject /Subtype /Form /BBox [0 0 300 30] /OC $ocgId 0 R /Resources << /Font << /F1 $fontId 0 R >> >>",
                sprintf('BT /F1 12 Tf 1 0 0 1 2 10 Tm (%s) Tj ET', "Form $term versteckt"),
            ));
            $xobjects[] = "/Fm0 $formId 0 R";
            $content .= "q 1 0 0 1 72 450 cm /Fm0 Do Q\n";
        }
        if ($has('layer-visible')) {
            $ocgId = $this->add('<< /Type /OCG /Name (Sichtbar) >>');
            $ocgs[] = "$ocgId 0 R";
            $properties[] = "/MC1 $ocgId 0 R";
            $content .= "/OC /MC1 BDC\nBT /F1 12 Tf 1 0 0 1 72 600 Tm (Ebene sichtbar) Tj ET\nEMC\n";
        }
        if ($ocgs !== []) {
            $catalog[] = sprintf('/OCProperties << /OCGs [%1$s] /D << /Order [%1$s]%2$s >> >>', implode(' ', $ocgs), $off === [] ? '' : ' /OFF [' . implode(' ', $off) . ']');
        }
        if ($has('pieceinfo')) {
            $privateId = $this->add($this->stream('', "Entwurf der Anwendung: $term"));
            $pageExtra[] = "/PieceInfo << /Probe << /LastModified (D:20261203120000) /Private << /Kunde " . self::literal($term) . " /Daten $privateId 0 R >> >> >>";
        }
        if ($has('thumb')) {
            $pageExtra[] = '/Thumb ' . $this->add($this->stream('/Type /XObject /Subtype /Image /Width 1 /Height 1 /ColorSpace /DeviceGray /BitsPerComponent 8', "\x80")) . ' 0 R';
        }
        if ($has('struct')) {
            $structId = $this->reserve();
            $elemId = $this->add(sprintf('<< /Type /StructElem /S /P /P %d 0 R /Pg %d 0 R /K 0 /ActualText %s /Alt %s >>', $structId, $pageId, self::literal("Struktur $term"), self::hex16("Alt $term")));
            $this->objects[$structId] = "<< /Type /StructTreeRoot /K [$elemId 0 R] >>";
            $catalog[] = "/StructTreeRoot $structId 0 R /MarkInfo << /Marked true >>";
        }
        if ($has('inline-actualtext')) {
            $content .= sprintf("/Span << /ActualText %s >> BDC\nBT /F1 12 Tf 1 0 0 1 72 560 Tm (Kurzform) Tj ET\nEMC\n", self::literal("Langform $term"));
        }
        if ($has('pagelabel')) {
            $catalog[] = sprintf('/PageLabels << /Nums [0 << /P %s >>] >>', self::literal("$term-"));
        }
        if ($has('custom')) {
            $catalog[] = '/Vermerk ' . self::literal("Akte $term");
        }
        $embedded = [];
        $associated = [];
        $attach = function (string $name, string $data, string $streamDict = '', string $description = 'Anlage') use (&$embedded, &$associated): int {
            $streamId = $this->add($this->stream('/Type /EmbeddedFile' . ($streamDict === '' ? '' : ' ' . $streamDict), $data));
            $specId = $this->add(sprintf('<< /Type /Filespec /F %1$s /UF %1$s /Desc %2$s /EF << /F %3$d 0 R /UF %3$d 0 R >> /AFRelationship /Data >>', self::literal($name), self::literal($description), $streamId));
            $embedded[$name] = $specId;
            $associated[] = "$specId 0 R";

            return $specId;
        };
        if ($has('attachment')) {
            $attach('daten.xml', "<rsm><iban>$term</iban></rsm>");
        }
        if ($has('attachment-flate')) {
            $attach('gepackt.xml', (string) gzcompress("<rsm><name>$term</name></rsm>"), '/Filter /FlateDecode');
        }
        if ($has('attachment-clean')) {
            $attach('harmlos.txt', "Nur ein Vermerk ohne den Begriff.\n");
        }
        if ($has('attachment-binary')) {
            $attach('bild.bin', "\x89PNG\x0d\x0a\x1a\x0a\x00\x00\x00\x0dIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x00\x00\x00\x00");
        }
        if ($has('einvoice')) {
            $attach('factur-x.xml', "<rsm:CrossIndustryInvoice><ram:IBANID>$term</ram:IBANID></rsm:CrossIndustryInvoice>", '/Subtype /text#2Fxml', 'Factur-X Rechnung');
        }
        if ($has('einvoice-clean')) {
            $attach('factur-x.xml', '<rsm:CrossIndustryInvoice><ram:Name>Muster GmbH</ram:Name><ram:LineTotalAmount>1234.56</ram:LineTotalAmount></rsm:CrossIndustryInvoice>', '/Subtype /text#2Fxml', 'Factur-X Rechnung');
        }
        if ($has('attachment-annot')) {
            $streamId = $this->add($this->stream('/Type /EmbeddedFile', "Notizdatei mit $term\n"));
            $specId = $this->add(sprintf('<< /Type /Filespec /F (notiz.txt) /EF << /F %d 0 R >> >>', $streamId));
            $annots[] = $this->add("<< /Type /Annot /Subtype /FileAttachment /Rect [500 700 520 720] /FS $specId 0 R /Contents (Anlage) >>") . ' 0 R';
        }
        if ($embedded !== []) {
            ksort($embedded);
            $pairs = [];
            foreach ($embedded as $name => $specId) {
                $pairs[] = self::literal($name) . " $specId 0 R";
            }
            $names[] = '/EmbeddedFiles << /Names [' . implode(' ', $pairs) . '] >>';
            $catalog[] = '/AF [' . implode(' ', $associated) . ']';
        }
        if ($has('orphan')) {
            // Objekt ohne Verweis: so sieht der Rest einer unvollstaendigen Speicherung aus
            $this->add('<< /Title ' . self::literal("Alt $term") . ' >>');
        }
        if ($names !== []) {
            $catalog[] = '/Names << ' . implode(' ', $names) . ' >>';
        }

        if ($properties !== []) {
            $resources[] = '/Properties << ' . implode(' ', $properties) . ' >>';
        }
        if ($xobjects !== []) {
            $resources[] = '/XObject << ' . implode(' ', $xobjects) . ' >>';
        }
        $contentId = $this->add($this->stream('', rtrim($content, "\n")));
        $this->objects[$pageId] = sprintf(
            '<< /Type /Page /Parent %d 0 R /MediaBox [0 0 595 842] /Resources << %s >> /Contents %d 0 R%s%s >>',
            $pagesId,
            implode(' ', $resources),
            $contentId,
            $annots === [] ? '' : ' /Annots [' . implode(' ', $annots) . ']',
            $pageExtra === [] ? '' : ' ' . implode(' ', $pageExtra),
        );
        $kids = ["$pageId 0 R"];
        if ($has('unused-form')) {
            // Seite ohne sichtbaren Treffer, deren Ressourcen eine Form mit dem
            // Begriff fuehren, die nie gezeichnet wird: kein Textauszug sieht sie,
            // und ohne Schwaerzung auf der Seite raeumt MuPDF sie nicht weg
            $formId = $this->add($this->stream(
                "/Type /XObject /Subtype /Form /BBox [0 0 300 30] /Resources << /Font << /F1 $fontId 0 R >> >>",
                sprintf('BT /F1 12 Tf 1 0 0 1 2 10 Tm (%s) Tj ET', "Entwurf $term"),
            ));
            $plainContent = $this->add($this->stream('', 'BT /F1 14 Tf 1 0 0 1 72 760 Tm (Seite ohne Fundstelle) Tj ET'));
            $kids[] = $this->add(sprintf('<< /Type /Page /Parent %d 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 %d 0 R >> /XObject << /Fm9 %d 0 R >> >> /Contents %d 0 R >>', $pagesId, $fontId, $formId, $plainContent)) . ' 0 R';
        }
        if ($has('second-page')) {
            $secondContent = $this->add($this->stream('', sprintf('BT /F1 14 Tf 1 0 0 1 72 760 Tm (%s) Tj ET', "Zweite Seite $term bleibt")));
            $kids[] = $this->add(sprintf('<< /Type /Page /Parent %d 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 %d 0 R >> >> /Contents %d 0 R >>', $pagesId, $fontId, $secondContent)) . ' 0 R';
        }
        $this->objects[$pagesId] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', $kids), count($kids));
        $this->objects[$catalogId] = '<< ' . implode(' ', $catalog) . ' >>';
        ksort($this->objects);

        $pdf = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($this->objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "$number 0 obj\n$object\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= sprintf("xref\n0 %d\n0000000000 65535 f \n", count($this->objects) + 1);
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . sprintf("trailer\n<< /Size %d /Root %d 0 R%s >>\nstartxref\n%d\n%%%%EOF\n", count($this->objects) + 1, $catalogId, $trailer, $xref);
    }
}
