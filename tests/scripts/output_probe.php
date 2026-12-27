<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : output_probe.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Enums\PdfDecryptResult;
use PDFToolkit\Helper\{PDFCropHelper, PDFMergeHelper, PDFMetadataHelper, PDFOcrHelper, PDFOptimizeHelper, PDFPageHelper, PDFSanitizeHelper, PDFSecurityHelper, PDFSplitHelper};

// Aufruf: output_probe.php <quelle.pdf> <ordner>
// Lässt jede Methode, die eine PDF schreibt, einmal auf ein vorhandenes und einmal auf ein neues Ziel los
[, $source, $directory] = $_SERVER['argv'];

$writers = [
    'cropToBox' => static fn (string $out): bool => PDFCropHelper::cropToBox($source, $out, 0, 0, 200, 200),
    'resizeToFit' => static fn (string $out): bool => PDFCropHelper::resizeToFit($source, $out, 200, 200),
    'flatten' => static fn (string $out): bool => PDFSanitizeHelper::flatten($source, $out),
    'sanitize' => static fn (string $out): bool => PDFSanitizeHelper::sanitize($source, $out, PDFSanitizeHelper::REMOVALS) !== null,
    'encrypt' => static fn (string $out): bool => PDFSecurityHelper::encrypt($source, $out, 'geheim'),
    'decrypt' => static fn (string $out): bool => PDFSecurityHelper::decrypt($source, $out) === PdfDecryptResult::Ok,
    'merge' => static fn (string $out): bool => PDFMergeHelper::merge([$source, $source], $out),
    'extractPages' => static fn (string $out): bool => PDFSplitHelper::extractPages($source, $out, 1, 1),
    'arrange' => static fn (string $out): bool => PDFPageHelper::arrange($source, $out, [['page' => 1]]) !== null,
    'removeHiddenContent' => static fn (string $out): bool => PDFCropHelper::removeHiddenContent($source, $out) !== null,
    'metadata' => static fn (string $out): bool => PDFMetadataHelper::clear($source, $out),
    'compress' => static fn (string $out): bool => PDFOptimizeHelper::compress($source, $out) !== null,
    'lossless' => static fn (string $out): bool => PDFOptimizeHelper::compress($source, $out, PDFOptimizeHelper::LEVEL_LOSSLESS) !== null,
    'custom' => static fn (string $out): bool => PDFOptimizeHelper::compress($source, $out, PDFOptimizeHelper::LEVEL_CUSTOM, 72, 50) !== null,
    'clean' => static fn (string $out): bool => PDFOptimizeHelper::clean($source, $out),
    'toPdfA' => static fn (string $out): bool => PDFOptimizeHelper::toPdfA($source, $out),
    'makeSearchable' => static fn (string $out): bool => PDFOcrHelper::makeSearchable($source, $out, language: 'eng'),
];

$seen = [];
foreach ($writers as $name => $write) {
    file_put_contents("{$directory}/alt-{$name}.pdf", 'alt');
    $ok = $write("{$directory}/alt-{$name}.pdf");
    $kept = @file_get_contents("{$directory}/alt-{$name}.pdf") === 'alt';
    $okNew = $write("{$directory}/neu-{$name}.pdf");
    $seen[$name] = ['ok' => $ok || $okNew, 'kept' => $kept, 'left' => file_exists("{$directory}/neu-{$name}.pdf")];
}

echo json_encode($seen, JSON_THROW_ON_ERROR), "\n";
