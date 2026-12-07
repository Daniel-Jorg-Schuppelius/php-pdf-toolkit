<?php
/*
 * Created on   : Mon Dec 07 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Type1GlyphNamesTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use InvalidArgumentException;
use PDFToolkit\Helper\{FontDataHelper, Type1GlyphNames};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Die PDF/A-Textschriften werden unter WinAnsi eingebettet: jedes Zeichen der
 * Kodierung braucht im Schriftprogramm eine Glyphe mit genau diesem Namen,
 * sonst besteht ein ZUGFeRD-PDF die PDF/A-Prüfung nicht.
 */
final class Type1GlyphNamesTest extends BaseTestCase {
    /** @return array<string, array{string}> */
    public static function textFonts(): array {
        $fonts = [];
        foreach (glob(FontDataHelper::getLocalFontPath() . '/pdfa/*.json') ?: [] as $path) {
            $definition = json_decode((string) file_get_contents($path), true);
            if (($definition['type'] ?? null) === 'Type1' && ($definition['enc'] ?? null) === 'cp1252') {
                $fonts[basename($path, '.json')] = [$path];
            }
        }

        return $fonts;
    }

    public function test_alle_textschriften_werden_geprueft(): void {
        $this->assertCount(12, self::textFonts(), 'Courier, Helvetica und Times in je vier Schnitten');
    }

    #[DataProvider('textFonts')]
    public function test_schrift_traegt_die_namen_der_winansi_kodierung(string $definitionPath): void {
        [$program, $definition] = self::load($definitionPath);

        $this->assertSame(strlen($program), $definition['size1'] + $definition['size2'], 'Die Längen der Definition passen zum Schriftprogramm');
        $names = Type1GlyphNames::names($program, $definition['size1']);
        foreach (Type1GlyphNames::WIN_ANSI_ALIASES as $alias => $name) {
            $this->assertContains($name, $names);
            $this->assertNotContains($alias, $names);
        }
        $clear = substr($program, 0, $definition['size1']);
        $this->assertStringContainsString('dup 223/germandbls put', $clear);
        $this->assertStringContainsString('dup 183/periodcentered put', $clear);
        $this->assertStringContainsString('dup 181/mu put', $clear);
    }

    public function test_umbenennen_ist_umkehrbar_und_laesst_den_rest_unberuehrt(): void {
        [$program, $definition] = self::load(FontDataHelper::getLocalFontPath() . '/pdfa/pdfahelvetica.json');

        $back = Type1GlyphNames::rename($program, $definition['size1'], array_flip(Type1GlyphNames::WIN_ANSI_ALIASES));
        $this->assertSame(['germandbls', 'periodcentered', 'mu'], $back['renamed']);
        $this->assertContains('ssharp', Type1GlyphNames::names($back['program'], $back['clear']));

        $again = Type1GlyphNames::rename($back['program'], $back['clear']);
        $this->assertSame($program, $again['program'], 'Hin und zurück ergibt dieselben Bytes');
        $this->assertSame($definition['size1'], $again['clear']);
        $this->assertSame($definition['size2'], $again['encrypted']);
    }

    public function test_zweiter_lauf_aendert_nichts(): void {
        [$program, $definition] = self::load(FontDataHelper::getLocalFontPath() . '/pdfa/pdfahelvetica.json');

        $result = Type1GlyphNames::rename($program, $definition['size1']);
        $this->assertSame([], $result['renamed']);
        $this->assertSame($program, $result['program']);
    }

    public function test_falsche_klartextlaenge_wird_abgewiesen(): void {
        $this->expectException(InvalidArgumentException::class);
        Type1GlyphNames::rename('abc', 3);
    }

    /** @return array{string, array{size1: int, size2: int}} */
    private static function load(string $definitionPath): array {
        $definition = json_decode((string) file_get_contents($definitionPath), true);
        $program = gzuncompress((string) file_get_contents(dirname($definitionPath) . '/' . $definition['file']));

        return [(string) $program, $definition];
    }
}
