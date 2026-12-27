<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : staged_output_probe.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Helper\StagedOutput;

// Aufruf: staged_output_probe.php <fertige datei> <ziel>
echo json_encode(['ok' => @StagedOutput::deliver($_SERVER['argv'][1], $_SERVER['argv'][2])], JSON_THROW_ON_ERROR), "\n";
