<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AttachmentPdf.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use RuntimeException;

/**
 * Einseitige PDF mit eingebetteten Dateien unter beliebigen, auch bösartigen
 * Namen - PDFAttachmentHelper::attach() bereinigte sie.
 */
final class AttachmentPdf {
    /** @param list<array{0: string, 1: string, 2?: string}> $files Name, Inhalt und Filter des Datenstroms je Anhang */
    public static function write(string $path, array $files): string {
        $names = '';
        $objects = [];
        foreach ($files as $index => $file) {
            [$name, $content] = $file;
            $string = preg_match('/^[\x20-\x7e]*$/', $name) === 1
                ? '(' . addcslashes($name, '\\()') . ')'
                : '<FEFF' . strtoupper(bin2hex(mb_convert_encoding($name, 'UTF-16BE', 'UTF-8'))) . '>';
            $spec = 4 + 2 * $index;
            $names .= "{$string} {$spec} 0 R ";
            $objects[] = "<</Type/Filespec/F{$string}/UF{$string}/EF<</F " . ($spec + 1) . ' 0 R>>>>';
            $objects[] = '<</Type/EmbeddedFile/Length ' . strlen($content) . (isset($file[2]) ? "/Filter{$file[2]}" : '') . ">>stream\n{$content}\nendstream";
        }
        array_unshift(
            $objects,
            "<</Type/Catalog/Pages 2 0 R/Names<</EmbeddedFiles<</Names[{$names}]>>>>>>",
            '<</Type/Pages/Count 1/Kids[3 0 R]>>',
            '<</Type/Page/MediaBox[0 0 200 200]/Parent 2 0 R>>',
        );

        $pdf = "%PDF-1.7\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer<</Size ' . (count($objects) + 1) . "/Root 1 0 R>>\nstartxref\n{$xref}\n%%EOF";
        file_put_contents($path, $pdf);

        return $path;
    }

    /**
     * Anhang aus Nullbytes, doppelt komprimiert: entpackt $megabytes MiB, in der PDF wenige Hundert Bytes.
     *
     * @return array{0: string, 1: string, 2: string} Eintrag für {@see write()}
     */
    public static function bomb(string $name, int $megabytes): array {
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        if ($deflate === false) {
            throw new RuntimeException('zlib nicht verfügbar');
        }
        $stream = '';
        for ($i = 0; $i < $megabytes; $i++) {
            $stream .= deflate_add($deflate, str_repeat("\0", 1_048_576), ZLIB_NO_FLUSH);
        }
        $stream .= deflate_add($deflate, '', ZLIB_FINISH);

        return [$name, (string) gzcompress($stream, 9), '[/FlateDecode/FlateDecode]'];
    }
}
