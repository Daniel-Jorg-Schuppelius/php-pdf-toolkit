<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ComposerRequirementsTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests;

use CommonToolkit\Helper\Data\JsonHelper;
use CommonToolkit\Helper\FileSystem\{File, Folder};
use PhpToken;
use ReflectionClass;
use ReflectionFunction;
use Tests\Contracts\BaseTestCase;

/**
 * Was der Quelltext direkt benutzt, steht in composer.json: Sonst installiert
 * Composer das Paket auf einem PHP ohne die Erweiterung, und erst der Aufruf bricht ab.
 */
final class ComposerRequirementsTest extends BaseTestCase {
    /** In jedem PHP enthalten bzw. als Vorgabe eingeschaltet; posix und tc-lib-pdf fragt der Quelltext vor dem Gebrauch ab */
    private const array NOT_DECLARED = ['core', 'date', 'filter', 'hash', 'json', 'pcre', 'posix', 'random', 'reflection', 'spl', 'standard', 'tecnickcom/tc-lib-pdf'];

    public function test_used_extensions_and_packages_are_required(): void {
        $root = dirname(__DIR__);
        $require = JsonHelper::decode(File::read($root . '/composer.json'))['require'] ?? [];
        $this->assertIsArray($require);
        $namespaces = $this->packageNamespaces($root);

        $missing = [];
        foreach (Folder::findByPattern($root . '/src', '*.php', true) as $file) {
            foreach ($this->usedNames(File::read($file)) as $name) {
                $owner = $this->owner($name, $namespaces);
                if ($owner !== null && !isset($require[$owner]) && !in_array(str_replace('ext-', '', $owner), self::NOT_DECLARED, true)) {
                    $missing[$owner] = $name . ' in ' . basename($file);
                }
            }
        }

        $this->assertSame([], $missing);
    }

    /** @return list<string> aufgerufene Funktionen (mit Klammern) und genannte Klassen */
    private function usedNames(string $code): array {
        $names = [];
        $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn (PhpToken $token): bool => !$token->isIgnorable()));
        foreach ($tokens as $i => $token) {
            $called = ($tokens[$i + 1]->text ?? '') === '(';
            $member = isset($tokens[$i - 1]) && $tokens[$i - 1]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW]);
            if ($called && !$member && $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
                $names[] = ltrim($token->text, '\\') . '()';
            } elseif ($token->is(T_NAME_FULLY_QUALIFIED)) {
                $names[] = ltrim($token->text, '\\');
            }
        }
        preg_match_all('/^use (?!function|const)([^;{]+)(?:\{([^}]+)\})?;/m', $code, $uses, PREG_SET_ORDER);
        foreach ($uses as $use) {
            foreach (explode(',', $use[2] ?? '') as $part) {
                $names[] = trim(preg_replace('/ as .*$/', '', trim($use[1]) . trim($part)) ?? '');
            }
        }

        return array_values(array_unique($names));
    }

    /** @param array<string, string> $namespaces */
    private function owner(string $name, array $namespaces): ?string {
        foreach ($namespaces as $namespace => $package) {
            if (str_starts_with($name, $namespace)) {
                return $package;
            }
        }
        $extension = null;
        if (str_ends_with($name, '()')) {
            $function = substr($name, 0, -2);
            $extension = function_exists($function) ? (new ReflectionFunction($function))->getExtensionName() : null;
        } elseif (class_exists($name) || interface_exists($name)) {
            $extension = (new ReflectionClass($name))->getExtensionName();
        }

        return is_string($extension) && $extension !== '' ? 'ext-' . strtolower($extension) : null;
    }

    /** @return array<string, string> Namensraum => Paket */
    private function packageNamespaces(string $root): array {
        $installed = JsonHelper::decode(File::read($root . '/vendor/composer/installed.json'))['packages'] ?? [];
        $this->assertIsArray($installed);
        $namespaces = [];
        foreach ($installed as $package) {
            foreach (array_keys($package['autoload']['psr-4'] ?? []) as $namespace) {
                $namespaces[(string) $namespace] = (string) $package['name'];
            }
        }
        krsort($namespaces);

        return $namespaces;
    }
}
