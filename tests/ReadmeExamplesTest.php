<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ReadmeExamplesTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests;

use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/** Die Beispiele der README lassen sich übernehmen: gültiges PHP, vorhandene Klassen und Methoden. */
final class ReadmeExamplesTest extends BaseTestCase {
    /** @return array<string, array{string}> */
    public static function examples(): array {
        preg_match_all('/^```php\n(.*?)^```/ms', (string) file_get_contents(dirname(__DIR__) . '/README.md'), $matches);
        $examples = [];
        foreach ($matches[1] as $number => $code) {
            $examples['Beispiel ' . ($number + 1)] = [$code];
        }

        return $examples;
    }

    #[DataProvider('examples')]
    public function test_example_calls_what_exists(string $code): void {
        $this->assertNotSame([], PhpToken::tokenize("<?php\n" . $code, TOKEN_PARSE));

        preg_match_all('/^use ([\w\\\\]+)\\\\(\w+);$/m', $code, $imports, PREG_SET_ORDER);
        $classes = [];
        foreach ($imports as [, $namespace, $name]) {
            $this->assertTrue(class_exists("{$namespace}\\{$name}") || enum_exists("{$namespace}\\{$name}"), "{$namespace}\\{$name}");
            $classes[$name] = "{$namespace}\\{$name}";
        }

        preg_match_all('/\b([A-Z]\w+)::(\w+)/', $code, $calls, PREG_SET_ORDER);
        foreach ($calls as [$call, $class, $member]) {
            $this->assertArrayHasKey($class, $classes, "{$call}: im Beispiel fehlt die use-Zeile");
            $this->assertTrue(method_exists($classes[$class], $member) || defined("{$classes[$class]}::{$member}"), $call);
        }

        preg_match_all('/(\$\w+) = ([A-Z]\w+)::getInstance\(\);/', $code, $variables, PREG_SET_ORDER);
        foreach ($variables as [, $variable, $class]) {
            preg_match_all('/' . preg_quote($variable, '/') . '->(\w+)\(/', $code, $methods);
            foreach ($methods[1] as $method) {
                $this->assertTrue(method_exists($classes[$class], $method), "{$class}::{$method}()");
            }
        }
    }
}
