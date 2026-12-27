<?php

/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CommandPlaceholdersTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Config;

use CommonToolkit\Helper\Data\JsonHelper;
use CommonToolkit\Helper\FileSystem\{File, Folder};
use ReflectionClass;
use Tests\Contracts\BaseTestCase;

/**
 * Ein Platzhalter ohne Wert geht wörtlich an das Programm: "[OUTPUT]" wäre dann ein
 * Dateiname. Was ein Aufruf nicht braucht, übergibt er als leeren Wert, dann entfällt es.
 */
final class CommandPlaceholdersTest extends BaseTestCase {
    /** Aufrufe mit dem Namen der Vorlage als erstem Argument => Platzhalter, die sie selbst füllen */
    private const array BUILDERS = [
        'buildCommand' => [],
        'buildJavaCommand' => [],
        'commandArguments' => [],
        'execute' => [],
        'runScript' => ['[SCRIPT]', '[LIB]'],
        'writeWithGhostscript' => ['[INPUT]', '[OUTPUT]'],
    ];

    public function test_callers_fill_every_placeholder_of_their_template(): void {
        $root = dirname(__DIR__, 2);
        $templates = $this->templates($root . '/config/executables.json');
        $checked = [];
        $missing = [];
        foreach (Folder::findByPattern($root . '/src', '*.php', true) as $file) {
            $name = 'PDFToolkit' . strtr(substr($file, strlen($root . '/src'), -4), '/', '\\');
            if (!class_exists($name)) {
                // Bootstrap-Dateien und Schnittstellen
                continue;
            }
            $class = new ReflectionClass($name);
            $lines = explode("\n", File::read($file));
            foreach ($class->getMethods() as $method) {
                if ($method->getFileName() !== $file) {
                    continue;
                }
                $body = implode("\n", array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
                foreach ($this->builtTemplates($body, $class) as [$builder, $template]) {
                    if (!isset($templates[$template])) {
                        continue;
                    }
                    $checked[$template] = true;
                    preg_match_all("/'(\[[A-Z-]+\])'/", $body, $named);
                    $left = array_diff($templates[$template], $named[1], self::BUILDERS[$builder]);
                    if ($left !== []) {
                        $missing[] = "{$class->getShortName()}::{$method->getName()}() {$template}: " . implode(' ', $left);
                    }
                }
            }
        }

        $this->assertSame([], $missing);
        $this->assertGreaterThan(30, count($checked), 'Aufrufe werden nicht mehr erkannt');
    }

    /**
     * @param ReflectionClass<object> $class
     * @return list<array{string, string}> Aufruf und Vorlage, soweit der Name fest im Quelltext steht
     */
    private function builtTemplates(string $body, ReflectionClass $class): array {
        preg_match_all('/\b(' . implode('|', array_keys(self::BUILDERS)) . ")\(\s*(?:'([a-z0-9-]+)'|self::([A-Z_]+))/", $body, $calls, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $found = [];
        foreach ($calls as $call) {
            $template = isset($call[3]) ? $class->getConstant($call[3]) : $call[2];
            if (is_string($template)) {
                $found[] = [$call[1], $template];
            }
        }

        return $found;
    }

    /** @return array<string, list<string>> Vorlage => Platzhalter */
    private function templates(string $path): array {
        $config = JsonHelper::decode(File::read($path));
        $this->assertIsArray($config);
        $templates = [];
        foreach ([...$config['shellExecutables'], ...$config['javaExecutables']] as $name => $executable) {
            preg_match_all('/\[[A-Z-]+\]/', implode(' ', $executable['arguments'] ?? []), $matches);
            $templates[$name] = array_values(array_unique($matches[0]));
        }

        return $templates;
    }
}
