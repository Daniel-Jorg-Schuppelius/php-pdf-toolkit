<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : barcode_probe.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Helper\BarcodeHelper;

// Aufruf: barcode_probe.php <pdf> [seiten]
$pages = isset($_SERVER['argv'][2]) ? array_map('intval', explode(',', $_SERVER['argv'][2])) : null;
$codes = BarcodeHelper::scanPages($_SERVER['argv'][1], $pages, failedPages: $failed);

echo json_encode(['pages' => array_keys($codes), 'failed' => $failed], JSON_THROW_ON_ERROR), "\n";
