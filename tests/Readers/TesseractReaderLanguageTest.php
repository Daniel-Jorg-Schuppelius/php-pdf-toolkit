<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TesseractReaderLanguageTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Readers;

use PDFToolkit\Helper\TesseractDataHelper;
use Symfony\Component\Process\Process;
use Tests\Contracts\BaseTestCase;
use Tests\Helper\PdfProbe;

/**
 * Sprachdatenverzeichnis je Sprachangabe statt einmal für die Vorgabesprache,
 * und keine ungeprüfte Angabe an `tesseract -l` (Scan 25.12.2026, T2-16).
 */
final class TesseractReaderLanguageTest extends BaseTestCase {
    private string $workDir = '';
    private string|false $systemPrefix = false;

    protected function setUp(): void {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/pdftk-sprache-' . bin2hex(random_bytes(6));
        foreach (['daten' => ['deu', 'eng', 'osd'], 'system' => ['ukr', 'chi_sim']] as $directory => $languages) {
            mkdir($this->workDir . '/' . $directory, 0755, true);
            foreach ($languages as $language) {
                file_put_contents($this->workDir . "/{$directory}/{$language}.traineddata", 'Attrappe');
            }
            TesseractDataHelper::ensureConfigs($this->workDir . '/' . $directory);
        }
        $this->systemPrefix = getenv('TESSDATA_PREFIX');
        putenv('TESSDATA_PREFIX=' . $this->workDir . '/system');
        TesseractDataHelper::reset();
        TesseractDataHelper::configure($this->workDir . '/daten', false);
    }

    protected function tearDown(): void {
        putenv($this->systemPrefix === false ? 'TESSDATA_PREFIX' : 'TESSDATA_PREFIX=' . $this->systemPrefix);
        TesseractDataHelper::reset();
        PdfProbe::removeDir($this->workDir);
        parent::tearDown();
    }

    public function test_verzeichnis_traegt_alle_sprachen_der_angabe(): void {
        $this->assertSame($this->workDir . '/daten', TesseractDataHelper::dataPathFor('deu+eng'));
        $this->assertSame($this->workDir . '/system', TesseractDataHelper::dataPathFor('ukr'));
        $this->assertSame($this->workDir . '/system', TesseractDataHelper::dataPathFor('chi_sim'));
        // Nirgends vollständig: wie bisher das der Vorgabesprache, Tesseract liest mit deu und eng
        $this->assertSame($this->workDir . '/daten', TesseractDataHelper::dataPathFor('ukr+deu+eng'));
    }

    public function test_nur_unterstuetzte_oder_installierte_sprachen_sind_lesbar(): void {
        foreach (['deu', 'deu+eng', ' eng + fra ', 'ukr', 'chi_sim', 'chi_sim+eng'] as $language) {
            $this->assertTrue(TesseractDataHelper::isReadableLanguage($language), $language);
        }
        foreach (['', '+', 'xyz', 'deu+xyz', '../system/chi_sim', "'eng' '-c' 'tessedit_write_images=1'", 'deu;id'] as $language) {
            $this->assertFalse(TesseractDataHelper::isReadableLanguage($language), $language);
        }
        // Für Aufrufer, die Kundenangaben prüfen, bleibt es bei der Liste und den lokalen Modellen
        $this->assertFalse(TesseractDataHelper::isSupportedLanguage('chi_sim'));
    }

    public function test_reader_waehlt_das_verzeichnis_je_sprache_und_lehnt_anderes_ab(): void {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('Die Attrappen sind sh-Skripte, das Bild kommt aus GD.');
        }
        mkdir($this->workDir . '/bin');
        foreach (['mogrify' => 'exit 0', 'tesseract' => '[ -n "$2" ] && printf "%s -l %s" "$TESSDATA_PREFIX" "$4" > "$2.txt"; exit 0'] as $program => $body) {
            file_put_contents($this->workDir . '/bin/' . $program, "#!/bin/sh\n{$body}\n");
            chmod($this->workDir . '/bin/' . $program, 0700);
        }
        $image = imagecreatetruecolor(20, 20);
        imagepng($image, $this->workDir . '/bild.png');

        $process = new Process(
            [PHP_BINARY, dirname(__DIR__) . '/scripts/ocr_language_probe.php', $this->workDir . '/bild.png', $this->workDir . '/daten', 'deu+eng', 'ukr', '../system/chi_sim', "'eng' '-c' 'x=1'"],
            null,
            ['PATH' => $this->workDir . '/bin' . PATH_SEPARATOR . (getenv('PATH') ?: '/usr/bin:/bin'), 'TESSDATA_PREFIX' => $this->workDir . '/system'],
            null,
            60.0,
        );
        $process->run();
        $lines = preg_split('/\R/', trim($process->getOutput())) ?: [];

        $this->assertSame([
            'deu+eng' => $this->workDir . '/daten -l deu+eng',
            'ukr' => $this->workDir . '/system -l ukr',
            '../system/chi_sim' => null,
            "'eng' '-c' 'x=1'" => null,
        ], json_decode((string) end($lines), true), $process->getOutput() . $process->getErrorOutput());
    }
}
