<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : split_probe.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Helper\PDFSplitHelper;

// Aufruf: split_probe.php <pdf> <ordner>
echo json_encode(array_map('basename', PDFSplitHelper::splitToPages($_SERVER['argv'][1], $_SERVER['argv'][2])), JSON_THROW_ON_ERROR), "\n";
