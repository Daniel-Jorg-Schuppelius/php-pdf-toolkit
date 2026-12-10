<?php
/*
 * Created on   : Wed Dec 09 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LigatureRepairTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Helper\LigatureRepair;
use PHPUnit\Framework\TestCase;

/**
 * Ligaturen, die pdftotext ans Seitenende stellt, kommen zurueck ins Wort.
 * Die Zeilen sind dem Aufbau eines App-Exports nachgebildet (Datum, Name,
 * Betrag; darunter Zweck), die Inhalte sind erfunden.
 */
class LigatureRepairTest extends TestCase {
    private const LAYOUT = "   01.02.2026     Softwareso                                -4,17\n"
        . "                  Einmalige Au adung fuer das Konto\n"
        . "   02.02.2026     Lu post AG                              -120,00\n"
        . "                  Lastschrift vom 01.02.2026\n"
        . "ft\n     fl\n          ft\n\f"
        . "   03.02.2026     Muster GmbH                               10,00\n\f";

    private const COMPLETE = "01.02.2026    Softwaresoft            -4,17\n"
        . "Einmalige Aufladung fuer das Konto\n"
        . "02.02.2026    Luftpost AG     -120,00\n"
        . "Lastschrift vom 01.02.2026\n"
        . "03.02.2026    Muster GmbH      10,00";

    public function test_signature_is_the_stray_ligature_before_the_form_feed(): void {
        $this->assertTrue(LigatureRepair::isNeeded(self::LAYOUT));
        $this->assertFalse(LigatureRepair::isNeeded("   Zeile\n   ft lauderdale\n\f"));
        $this->assertFalse(LigatureRepair::isNeeded("ft\n   Zeile danach\n\f"));
    }

    public function test_ligatures_return_into_the_word(): void {
        $lines = explode("\n", LigatureRepair::repair(self::LAYOUT, self::COMPLETE));

        $this->assertSame('   01.02.2026     Softwaresoft                              -4,17', $lines[0]);
        $this->assertSame('                  Einmalige Aufladung fuer das Konto', $lines[1]);
        $this->assertStringContainsString('Luftpost AG', $lines[2]);
    }

    /** Der Betrag bleibt in seiner Spalte: die Ligatur nimmt sich den Platz aus der Luecke davor. */
    public function test_amount_column_stays_aligned(): void {
        $source = explode("\n", self::LAYOUT);
        $lines = explode("\n", LigatureRepair::repair(self::LAYOUT, self::COMPLETE));

        $this->assertSame(strlen($source[0]), strlen($lines[0]));
        $this->assertSame(strlen($source[2]), strlen($lines[2]));
    }

    /** "Lastschrift" ist mit einzelnen Buchstaben gesetzt und vollstaendig - die Zeile bleibt unberuehrt. */
    public function test_intact_lines_and_page_breaks_are_kept(): void {
        $repaired = LigatureRepair::repair(self::LAYOUT, self::COMPLETE);

        $this->assertStringContainsString("\n                  Lastschrift vom 01.02.2026\n", $repaired);
        $this->assertSame(2, substr_count($repaired, "\f"));
        $this->assertDoesNotMatchRegularExpression('/^\s*(?:ft|fl)\s*$/m', $repaired);
    }

    /** Ohne passende vollstaendige Zeile wird nichts geraten. */
    public function test_line_without_counterpart_is_not_guessed(): void {
        $repaired = LigatureRepair::repair("   Hausverwaltung Ho mann\nft\n\f", "Ganz anderer Text mit Luft\n");

        $this->assertStringContainsString('Ho mann', $repaired);
    }
}
