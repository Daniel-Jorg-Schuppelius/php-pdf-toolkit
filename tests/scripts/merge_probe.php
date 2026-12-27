<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : merge_probe.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Enums\PdfToolNote;
use PDFToolkit\Helper\PDFMergeHelper;

// Aufruf: merge_probe.php <ausgabe> <pdf> <pdf> [...]
$ok = PDFMergeHelper::merge(array_slice($_SERVER['argv'], 2), $_SERVER['argv'][1], $notes);

echo json_encode(['ok' => $ok, 'notes' => array_map(static fn (PdfToolNote $note): string => $note->value, $notes)], JSON_THROW_ON_ERROR), "\n";
