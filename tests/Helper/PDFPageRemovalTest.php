<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFPageRemovalTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Enums\PdfToolNote;
use PDFToolkit\Helper\{PDFPageHelper, PDFSecurityHelper};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Entfernte Seiten sind wirklich weg (Nachscan 25.12.2026 N6-01) und die
 * übrigen behalten Lesezeichen, Verknüpfungen und Struktur (N6-09). Der
 * Nachweis läuft an der geschriebenen Datei: rohe Bytes und alle entpackten
 * Ströme, nicht am Rückgabewert.
 */
final class PDFPageRemovalTest extends BaseTestCase {
    /** Alles, was auf eine Seite zeigen kann */
    private const ALL = ['outline', 'dests', 'links', 'struct', 'form', 'xfa', 'note', 'shared-resources', 'nested-tree', 'beads', 'openaction'];

    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        if (!PDFPageHelper::isAvailable()) {
            $this->markTestSkipped('mutool (mutool-page-arrange) nicht verfügbar');
        }
        $this->dir = sys_get_temp_dir() . '/pdf-removal-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void {
        if (isset($this->dir) && is_dir($this->dir)) {
            PdfProbe::removeDir($this->dir);
        }
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function references(): iterable {
        yield 'ohne Verweise' => [[]];
        foreach (self::ALL as $feature) {
            yield $feature => [[$feature]];
        }
        yield 'Seiten ohne Typ' => [['untyped', 'outline', 'links']];
        yield 'alles zusammen' => [self::ALL];
    }

    /**
     * @param list<string> $features
     */
    #[DataProvider('references')]
    public function test_a_removed_page_leaves_nothing_behind(array $features): void {
        $source = PagesProbe::build($this->dir . '/quelle.pdf', $features);
        $this->assertTrue(PagesProbe::carries($source, PagesProbe::SECRET), 'Probe ohne den Text der Seite 2');
        $output = $this->dir . '/ohne-2.pdf';

        $pages = PDFPageHelper::arrange($source, $output, [['page' => 3], ['page' => 1, 'rotate' => 90]], $notes);

        $this->assertSame(2, $pages);
        $this->assertSame([], $notes);
        $this->assertStringContainsString('Seite 3 sichtbar', PdfProbe::pageText($output, 1));
        $this->assertStringContainsString('Seite 1 sichtbar', PdfProbe::pageText($output, 2));
        $this->assertSame(0, PagesProbe::strayPages($output), 'Seitenobjekt neben dem Seitenbaum');
        $this->assertFalse(PagesProbe::carries($output), 'Inhalt der entfernten Seite steht noch in der Datei');
    }

    public function test_removal_reaches_into_object_streams(): void {
        $source = PagesProbe::withObjectStreams(PagesProbe::build($this->dir . '/quelle.pdf', self::ALL), $this->dir . '/objektstroeme.pdf');
        if ($source === null) {
            $this->markTestSkipped('qpdf nicht verfügbar');
        }
        $this->assertStringContainsString('/ObjStm', (string) file_get_contents($source));
        $this->assertStringNotContainsString(PagesProbe::MARK, (string) file_get_contents($source));
        $this->assertTrue(PagesProbe::carries($source));

        $output = $this->dir . '/ohne-2.pdf';
        $this->assertSame(2, PDFPageHelper::arrange($source, $output, [['page' => 1], ['page' => 3]], $notes));
        $this->assertSame([], $notes);
        $this->assertFalse(PagesProbe::carries($output));
        $this->assertSame(0, PagesProbe::strayPages($output));
    }

    public function test_removal_works_on_an_owner_protected_file(): void {
        if (!PDFSecurityHelper::isAvailable()) {
            $this->markTestSkipped('Schützen nicht verfügbar');
        }
        $plain = PagesProbe::build($this->dir . '/quelle.pdf', self::ALL);
        $source = $this->dir . '/geschuetzt.pdf';
        $this->assertTrue(PDFSecurityHelper::encrypt($plain, $source, '', 'besitzer-kennwort'));

        $output = $this->dir . '/ohne-2.pdf';
        $this->assertSame(2, PDFPageHelper::arrange($source, $output, [['page' => 1], ['page' => 3]], $notes));
        $this->assertSame([], $notes);
        $this->assertSame(0, PagesProbe::strayPages($output));
        $this->assertStringContainsString('Seite 3 sichtbar', PdfProbe::pageText($output, 2));
        // Entschlüsselt nachsehen: in der geschützten Datei stünde der Text nie offen
        $open = $this->dir . '/offen.pdf';
        shell_exec(sprintf('mutool clean -p %s %s %s 2>&1', escapeshellarg('besitzer-kennwort'), escapeshellarg($output), escapeshellarg($open)));
        $this->assertFileExists($open);
        $this->assertFalse(PagesProbe::carries($open));
    }

    public function test_outline_links_and_fields_still_work_after_removal(): void {
        $source = PagesProbe::build($this->dir . '/quelle.pdf', ['outline', 'links', 'form', 'dests', 'struct']);
        $output = $this->dir . '/ohne-2.pdf';
        $this->assertSame(2, PDFPageHelper::arrange($source, $output, [['page' => 3], ['page' => 1]]));

        $first = $this->pageObject($output, 1);
        $second = $this->pageObject($output, 2);
        $outline = PdfProbe::outline($output);
        $this->assertStringContainsString('Kapitel 1', $outline);
        $this->assertStringContainsString('Kapitel 3', $outline);
        // Der Unterpunkt der entfernten Seite zeigt auf Seite 3 und rückt auf
        $this->assertStringContainsString('Unterpunkt', $outline);
        $this->assertStringContainsString("/Dest[$second 0 R", $this->grep($output, 'Kapitel 1'));
        $this->assertStringContainsString("/Dest[$first 0 R", $this->grep($output, 'Kapitel 3'));
        // Seite 3 verwies auf Seite 1, Seite 1 auf die entfernte
        $this->assertStringContainsString("[$second 0 R/Fit]", $this->grep($output, '(weiter)'));
        // Das gemeinsame Feld bleibt mit der Fläche auf Seite 1
        $this->assertStringContainsString('/T(feld1)', $this->grep($output, '(feld1)'));
        $this->assertStringContainsString('/T(beide)', $this->grep($output, '(beide)'));
        $this->assertSame('', $this->grep($output, '(feld2)'));
        $this->assertStringContainsString('Wortlaut 3', $this->grep($output, 'Wortlaut 3'));
    }

    /**
     * Drehen und Umordnen ohne Wegfall lassen das Dokument, wie es ist: jede
     * Seite bleibt dasselbe Objekt, alle Ziele gelten weiter.
     */
    public function test_rotation_keeps_destinations_and_structure(): void {
        $source = PagesProbe::build($this->dir . '/quelle.pdf', self::ALL);
        $output = $this->dir . '/gedreht.pdf';
        $this->assertSame(3, PDFPageHelper::rotate($source, $output, 90));

        $this->assertSame(0, PagesProbe::strayPages($output));
        $this->assertTrue(PagesProbe::carries($output, PagesProbe::SECRET));
        $pages = array_map(fn (int $page): int => $this->pageObject($output, $page), [1, 2, 3]);
        foreach ([1 => 'Kapitel 1', 2 => PagesProbe::MARK . ' Kapitel', 3 => 'Kapitel 3'] as $page => $title) {
            $this->assertStringContainsString("/Dest[{$pages[$page - 1]} 0 R", $this->grep($output, "($title)"));
        }
        foreach (['XFA', 'StructTreeRoot', 'Threads', 'OpenAction', 'AcroForm'] as $key) {
            $this->assertMatchesRegularExpression("#/$key\\b#", PdfProbe::object($output, 'trailer/Root'), $key);
        }
    }

    public function test_a_page_used_twice_stays_while_another_goes(): void {
        $source = PagesProbe::build($this->dir . '/quelle.pdf', self::ALL);
        $output = $this->dir . '/doppelt.pdf';
        $this->assertSame(4, PDFPageHelper::arrange($source, $output, [['page' => 1], ['page' => 1, 'rotate' => 180], ['page' => 0], ['page' => 3]], $notes));
        $this->assertSame([], $notes);
        $this->assertSame(0, PagesProbe::strayPages($output));
        $this->assertFalse(PagesProbe::carries($output));
        $this->assertStringContainsString('Seite 1 sichtbar', PdfProbe::pageText($output, 2));
        $this->assertSame([0, 180], [PdfProbe::pageRotation($output, 1), PdfProbe::pageRotation($output, 2)]);
        $this->assertSame('', trim(PdfProbe::pageText($output, 3)));
    }

    /**
     * Benutzt eine verbliebene Seite den Inhaltsstrom der entfernten mit,
     * bleibt er: Was zu sehen bleibt, ist nicht entfernt worden.
     */
    public function test_shared_content_of_a_kept_page_stays(): void {
        $source = PagesProbe::build($this->dir . '/quelle.pdf', []);
        $raw = (string) file_get_contents($source);
        preg_match_all('#/Contents (\d+) 0 R#', $raw, $m);
        $same = strlen($m[1][1]) === strlen($m[1][2]) ? str_replace("/Contents {$m[1][2]} 0 R", "/Contents {$m[1][1]} 0 R", $raw) : null;
        $this->assertIsString($same);
        file_put_contents($source, $same);

        $output = $this->dir . '/ohne-2.pdf';
        $this->assertSame(2, PDFPageHelper::arrange($source, $output, [['page' => 1], ['page' => 3]]));
        $this->assertStringContainsString(PagesProbe::SECRET, PdfProbe::pageText($output, 2));
    }

    /** Namen nur aus Ziffern: Das Bild der verbliebenen Seite darf nicht mit weggeräumt werden */
    public function test_shared_images_named_with_digits_survive(): void {
        $source = PagesProbe::digitNames($this->dir . '/ziffern.pdf');
        $output = $this->dir . '/ohne-2.pdf';
        $this->assertSame(1, PDFPageHelper::arrange($source, $output, [['page' => 1]], $notes));
        $this->assertStringContainsString('Bild eins', PdfProbe::pageText($output, 1));
        // Einzeln herausnehmen geht nicht: Entweder ist das andere Bild weg oder der Hinweis steht da
        $this->assertContains($notes, [[], [PdfToolNote::SharedResources]]);
        $this->assertSame($notes !== [], PagesProbe::carries($output, 'Bild zwei'));
    }

    public function test_a_failed_script_leaves_no_output(): void {
        $source = PagesProbe::build($this->dir . '/quelle.pdf', []);
        $older = $this->dir . '/aelter.pdf';
        file_put_contents($older, 'vorhandene Datei');

        $this->assertNull(PDFPageHelper::arrange($source, $older, [['page' => 9]]));
        $this->assertStringEqualsFile($older, 'vorhandene Datei');
    }

    private function pageObject(string $pdf, int $page): int {
        preg_match('/^\s*page \d+ = (\d+) 0 R/m', (string) shell_exec(sprintf('mutool show %s pages 2>/dev/null | sed -n %dp', escapeshellarg($pdf), $page)), $m);

        return (int) ($m[1] ?? 0);
    }

    /** Alle Objekte, deren Text die Zeichenfolge enthält */
    private function grep(string $pdf, string $text): string {
        $lines = explode("\n", (string) shell_exec(sprintf('mutool show %s grep 2>/dev/null', escapeshellarg($pdf))));

        // Leerraum um Klammern und Namen schreibt jede MuPDF-Version anders
        return preg_replace('/\s*([\[\]\/()<>])\s*/', '$1', implode("\n", array_filter($lines, static fn (string $line): bool => str_contains($line, $text)))) ?? '';
    }
}
