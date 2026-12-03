<?php
/*
 * Created on   : Thu Dec 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ConfigListReplacementsTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use PDFToolkit\Config\Config;
use Tests\Contracts\BaseTestCase;

/**
 * Listen als Platzhalterwert (Scan 03.12.2026, S4-07): ein Argument je Element,
 * ohne Deutung des Inhalts. Der Name eines PDF-Anhangs stammt aus dem Dokument;
 * sieht er wie eine gequotete Tokenfolge aus, darf er trotzdem nur EIN Argument
 * von pdfdetach werden.
 */
final class ConfigListReplacementsTest extends BaseTestCase {
    /** Sieht aus wie drei fertig gequotete Argumente, ist aber EIN Anhangname. */
    private const LOOKALIKE = "'a' '-o' '/tmp/elsewhere'";

    public function test_attachment_name_that_looks_quoted_stays_one_argument(): void {
        $command = Config::getInstance()->buildCommand('pdfdetach-savefile', [
            '[FILENAME]' => [self::LOOKALIKE],
            '[OUTPUT-FILE]' => '/tmp/out.xml',
            '[PDF-FILE]' => '/tmp/in.pdf',
        ]);
        if ($command === null) {
            $this->markTestSkipped('pdfdetach ist nicht verfuegbar');
        }

        $this->assertStringContainsString(' ' . escapeshellarg(self::LOOKALIKE) . ' ', $command);
        $this->assertStringNotContainsString(' ' . self::LOOKALIKE . ' ', $command);
    }

    public function test_list_becomes_one_argument_per_element(): void {
        $files = ['/tmp/a b.png', "/tmp/o'brien.png", self::LOOKALIKE];
        $command = Config::getInstance()->buildCommand('pdfdetach-savefile', [
            '[FILENAME]' => $files,
            '[OUTPUT-FILE]' => '/tmp/out.xml',
            '[PDF-FILE]' => '/tmp/in.pdf',
        ]);
        if ($command === null) {
            $this->markTestSkipped('pdfdetach ist nicht verfuegbar');
        }

        $this->assertStringContainsString(' ' . implode(' ', array_map('escapeshellarg', $files)) . ' ', $command);
    }
}
