<?php
/**
 * Subprozess-Probe fuer Config::reload() unter open_basedir.
 *
 * Die Konfiguration wird geladen, bevor open_basedir auf das Projekt, die
 * Abhaengigkeiten und das Konfigurationsverzeichnis eingeschraenkt wird. Liegen
 * alle JSON-Treffer des Verzeichnisses (Verweise) ausserhalb, liefert glob()
 * false statt einer Liste.
 *
 * Aufruf: php config_reload_probe.php <konfigurationsverzeichnis>
 * Ausgabe: eine JSON-Zeile mit class und message der Ausnahme (oder null).
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PDFToolkit\Config\Config;

$dir = $argv[1] ?? '';
$config = Config::getInstance();

$root = (string) realpath(dirname(__DIR__, 2));
$allowed = [$dir, $root];
foreach (glob($root . '/vendor/*/*') ?: [] as $package) {
    $allowed[] = dirname((string) realpath($package), 2);
}
ini_set('open_basedir', implode(PATH_SEPARATOR, array_unique($allowed)));

$result = ['class' => null, 'message' => null];
try {
    $config->reload($dir);
} catch (Throwable $e) {
    $result = ['class' => $e::class, 'message' => $e->getMessage()];
}

echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
