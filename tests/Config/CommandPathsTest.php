<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CommandPathsTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Config;

use CommonToolkit\Helper\FileSystem\Folder;
use PDFToolkit\Config\Config;
use PDFToolkit\Helper\{PDFHelper, PDFMergeHelper, PDFSplitHelper};
use ReflectionClassConstant;
use ReflectionMethod;
use Tests\Contracts\BaseTestCase;
use Tests\Helper\PdfProbe;

/**
 * Ein Dateiname darf nicht als Option des Werkzeugs gelesen werden: Wer im
 * Upload-Ordner mit dem Originalnamen arbeitet, übergibt auch "-v".
 */
final class CommandPathsTest extends BaseTestCase {
    /** Platzhalter, deren Wert kein Pfad ist; [FIRST] ist bei qpdf-merge einer, dort sichert ihn der Aufrufer */
    private const array OTHER_PLACEHOLDERS = [
        '[ACTION]', '[ANGLE]', '[BACKGROUND]', '[COLOR]', '[COLUMNS]', '[DESKEW]', '[DPI]', '[FILENAME]', '[FIRST]', '[FIRST-PAGE]', '[FLAVOUR]',
        '[FORMAT]', '[FRAME]', '[GAP-MM]', '[HEIGHT]', '[IMAGE-FILTERS]', '[LANG]', '[LAST]', '[LAST-PAGE]', '[LAYOUT]',
        '[MARGIN-BOTTOM]', '[MARGIN-LEFT]', '[MARGIN-MM]', '[MARGIN-RIGHT]', '[MARGIN-TOP]', '[MAX-FAILURES]', '[MODE]',
        '[MONO-DPI]', '[NUMBER]', '[OPACITY]', '[ORIENTATION]', '[PAGE]', '[PAGE-RANGE]', '[PAGES]', '[PER-SHEET]',
        '[PERMISSIONS]', '[POSITION]', '[POSTSCRIPT]', '[PSM]', '[QUALITY]', '[ROWS]', '[SEQUENCE]', '[SHEET]', '[SIZE]',
        '[START]', '[WHAT]', '[WIDTH]',
    ];

    public function test_option_like_path_becomes_a_relative_path(): void {
        $config = Config::getInstance();

        $this->assertStringEndsWith(" './-v'", (string) $config->buildCommand('pdfinfo', ['[PDF-FILE]' => '-v']));
        $this->assertStringEndsWith(" './@argumente.pdf'", (string) $config->buildCommand('pdfinfo', ['[PDF-FILE]' => '@argumente.pdf']));
        $this->assertStringEndsWith(" './-'", (string) $config->buildCommand('pdfinfo', ['[PDF-FILE]' => '-']));
        $this->assertStringContainsString(" './-a.pdf' 'b.pdf' ", (string) $config->buildCommand('pdfunite', ['[INPUT-FILES]' => ['-a.pdf', 'b.pdf'], '[OUTPUT]' => '/tmp/-c.pdf']));
        $this->assertStringEndsWith(" '/tmp/-c.pdf'", (string) $config->buildCommand('pdfunite', ['[INPUT-FILES]' => ['a.pdf'], '[OUTPUT]' => '/tmp/-c.pdf']));
        $this->assertContains('./-v', $config->commandArguments('pdfimages-list-range', ['[FIRST]' => '1', '[LAST]' => '1', '[PDF-FILE]' => '-v']) ?? []);
    }

    public function test_other_values_keep_their_sign(): void {
        $guard = new ReflectionMethod(Config::class, 'guardPaths');
        $values = ['[PERMISSIONS]' => '-4', '[ANGLE]' => '-45', '[LAST-PAGE]' => '-dLastPage=2', '[DESKEW]' => ['--deskew'], '[OUTPUT]' => '-'];

        $this->assertSame($values, $guard->invoke(null, $values));
    }

    /** Ein neuer Platzhalter wird hier oder in Config::PATH_PLACEHOLDERS eingeordnet. */
    public function test_every_placeholder_is_classified(): void {
        preg_match_all('/\[[A-Z-]+\]/', (string) file_get_contents(dirname(__DIR__, 2) . '/config/executables.json'), $matches);
        $used = array_unique($matches[0]);
        $paths = (new ReflectionClassConstant(Config::class, 'PATH_PLACEHOLDERS'))->getValue();

        $this->assertIsArray($paths);
        $this->assertSame([], array_intersect($paths, self::OTHER_PLACEHOLDERS));
        $this->assertEqualsCanonicalizing($used, [...$paths, ...self::OTHER_PLACEHOLDERS]);
    }

    public function test_tools_read_option_like_names_as_files(): void {
        if (!PdfProbe::toolsAvailable() || !PDFSplitHelper::isPopplerAvailable()) {
            $this->markTestSkipped('Ghostscript oder poppler nicht verfügbar');
        }
        $before = (string) getcwd();
        $dir = Folder::createTemp('option_names_');
        try {
            $pdf = PdfProbe::labelled($this, $dir, 2);
            chdir($dir);
            copy($pdf, '-v');
            copy($pdf, '-sOutputFile=x.pdf');

            $this->assertSame('2', PDFHelper::getMetadata('-v')['Pages'] ?? null);
            $this->assertTrue(PDFMergeHelper::merge(['-v', '-sOutputFile=x.pdf'], '-o.pdf'));
            $this->assertSame(4, PDFHelper::getPageCount('-o.pdf'));
            $this->assertTrue((new ReflectionMethod(PDFSplitHelper::class, 'extractPagesWithPoppler'))->invoke(null, '-v', '-poppler.pdf', [2, 1]));
            $this->assertSame(2, PDFHelper::getPageCount('-poppler.pdf'));
        } finally {
            chdir($before);
            Folder::delete($dir, true);
        }
    }
}
