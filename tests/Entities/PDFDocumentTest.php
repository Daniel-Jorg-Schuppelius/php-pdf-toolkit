<?php
/*
 * Created on   : Fri Dec 04 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFDocumentTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Entities;

use PDFToolkit\Entities\PDFDocument;
use PDFToolkit\Enums\PDFReaderType;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\{BaseTestCase, PcreLimitProbe};

final class PDFDocumentTest extends BaseTestCase {
    use PcreLimitProbe;

    /** @return array<string, array{0: ?string, 1: int}> */
    public static function lineCounts(): array {
        return [
            'ohne Text' => [null, 0],
            'leer' => ['', 1],
            'eine Zeile' => ['Kontoauszug', 1],
            'LF' => ["a\nb\nc", 3],
            'CRLF zaehlt einmal' => ["a\r\nb", 2],
            'CR allein' => ["a\rb", 2],
            'gemischt' => ["a\r\nb\rc\nd", 4],
            'Zeilenende am Schluss' => ["a\n", 2],
            'Leerzeilen' => ["a\n\n\r\n\rb", 5],
        ];
    }

    #[DataProvider('lineCounts')]
    public function test_zeilen_zaehlen(?string $text, int $expected): void {
        $this->assertSame($expected, $this->document($text)->getLineCount());
    }

    /**
     * Die Zaehlung haengt nicht an PCRE: unter erschoepfter Grenze lieferte
     * preg_split() false und count(false) einen TypeError.
     */
    public function test_zeilen_zaehlen_haengt_nicht_an_pcre(): void {
        $probe = $this->underExhaustedPcreLimit('line-count');

        $this->assertNull($probe['class'], (string) $probe['message']);
        $this->assertSame(4, $probe['result']);
    }

    public function test_als_array_ohne_pfad_und_zurueck(): void {
        $document = new PDFDocument(
            text: "Kontoauszug\nSaldo 1,00",
            reader: PDFReaderType::Pdftotext,
            isScanned: false,
            sourcePath: '/kunde/geheim/auszug.pdf',
            metadata: ['selectiveOcr' => true, 'lowQualityPages' => [2]],
            alternatives: [PDFReaderType::Tesseract->value => ['text' => 'Kontoauszug', 'isScanned' => true]],
        );

        $array = $document->toArray();
        $this->assertArrayNotHasKey('sourcePath', $array);
        $this->assertStringNotContainsString('geheim', json_encode($array, JSON_THROW_ON_ERROR));

        $back = PDFDocument::fromArray(json_decode(json_encode($array, JSON_THROW_ON_ERROR), true), '/platzhalter.pdf');
        $this->assertSame('/platzhalter.pdf', $back->sourcePath);
        $this->assertSame($document->text, $back->text);
        $this->assertSame(PDFReaderType::Pdftotext, $back->reader);
        $this->assertSame($document->metadata, $back->metadata);
        $this->assertSame($document->alternatives, $back->alternatives);
        $this->assertSame($document->getBestResult(), $back->getBestResult());
    }

    public function test_unbekannter_reader_wird_null(): void {
        $back = PDFDocument::fromArray(['text' => 'x', 'reader' => 'gibt-es-nicht', 'isScanned' => true], '/p.pdf');

        $this->assertNull($back->reader);
        $this->assertTrue($back->isScanned);
        $this->assertSame([], $back->alternatives);
    }

    private function document(?string $text): PDFDocument {
        return new PDFDocument($text, null, false, '/pfad/beleg.pdf');
    }
}
