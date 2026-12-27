<?php
/*
 * Created on   : Sun Dec 27 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ocrmypdf_jobs_probe.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

// Eigener Prozess für ConfinedToolTest: Eine nachgeladene Konfiguration bleibt im Prozess.
// Aufruf: php ocrmypdf_jobs_probe.php <Ordner mit executables.json>; letzte Zeile = Argumente je Aufruf als JSON
require __DIR__ . '/../../vendor/autoload.php';

use PDFToolkit\Config\Config;
use PDFToolkit\Helper\{ConfinedTool, ParallelShell};

$arguments = static function (string $executable): string {
    $output = [];
    $returnCode = 0;
    ConfinedTool::execute($executable, ['[LANG]' => 'deu'], $output, $returnCode);

    return implode("\n", $output);
};

Config::getInstance()->reload($_SERVER['argv'][1]);
$without = $arguments('probe-ocrmypdf');
ParallelShell::configure(3);

echo "\n", json_encode(['without' => $without, 'ocrmypdf' => $arguments('probe-ocrmypdf'), 'gs' => $arguments('probe-gs')]), "\n";
