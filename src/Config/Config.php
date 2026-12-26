<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Config.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Config;

use CommonToolkit\Entities\Executables\{JavaExecutable, ShellExecutable};
use CommonToolkit\Helper\FileSystem\Folder;
use CommonToolkit\Helper\{Platform, Shell};
use ConfigToolkit\CommandBuilder;
use ConfigToolkit\Contracts\Abstracts\ConfigAbstract;
use ERRORToolkit\Enums\LogType;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;

/**
 * Konfigurationsklasse für das PDF-Toolkit.
 *
 * Erweitert die abstrakte Konfiguration und stellt
 * typisierte Executables für PDF-Operationen bereit.
 */
final class Config extends ConfigAbstract {
    /** Platzhalter aus config/executables.json, an deren Stelle ein Pfad oder eine Liste von Pfaden steht */
    private const array PATH_PLACEHOLDERS = [
        '[DATA-FILE]', '[FILES]', '[IMAGE]', '[IMAGES]', '[INPUT]', '[INPUT-FILES]', '[LIB]',
        '[OUTPUT]', '[OUTPUT-FILE]', '[OUTPUT-PATTERN]', '[OUTPUT-PREFIX]', '[OWNER-PASSWORD-FILE]', '[PARAMS-FILE]',
        '[PDF-FILE]', '[ROOT]', '[SCRIPT]', '[SIDECAR]', '[TEXT-FILE]', '[TRACE-FILE]', '[USER-PASSWORD-FILE]',
    ];

    /** Ob der installierte CommandBuilder Listen als Platzhalterwert annimmt (null = noch nicht geprueft). */
    private static ?bool $builderTakesLists = null;

    /**
     * Signatur spiegelt ConfigAbstract::__construct(). Der frühere
     * Logger-Parameter entfiel: er wurde nirgends genutzt und stand als
     * Parameter #2 an der Stelle von $throwOnError, was die Elternsignatur
     * verletzte. Logger setzen: Config::setLogger() vor dem ersten Zugriff.
     */
    protected function __construct(?string $configDir = null, bool $throwOnError = true) {
        $configDir = $configDir ?? static::getDefaultConfigDir();

        if (!Folder::exists($configDir)) {
            self::logErrorAndThrow(InvalidArgumentException::class, "Invalid config directory: $configDir");
        }

        parent::__construct($configDir, $throwOnError);

        // Die Java-Laufzeit wird nicht in der eigenen Config dupliziert, sondern
        // aus dem Common-Toolkit bezogen: dessen Executable-Konfiguration (java,
        // java-program) wird in den prozessweit geteilten ConfigLoader geladen.
        Shell::getConfiguredExecutables();
    }

    protected static function getDefaultConfigDir(): string {
        return __DIR__ . '/../../config';
    }

    protected static function getProjectName(): string {
        return 'php-pdf-toolkit';
    }

    // getInstance() wird bewusst NICHT überschrieben: php-config-toolkit hat
    // die Instanzhaltung in v0.4.6 von static::$instance auf static::$instances
    // (je Klasse) umgestellt. Eine eigene Implementierung wäre an genau eine
    // der beiden Varianten gebunden und bräche mit der anderen — das
    // Constraint des common-toolkit lässt ^0.4.3 zu. Die Elternklasse macht es
    // in jeder Version richtig.
    //
    // Der frühere Logger-Parameter entfällt damit; er wurde nirgends genutzt.
    // Logger setzen: Config::setLogger($logger) vor dem ersten getInstance().

    /**
     * Alias für resetInstance() zur Rückwärtskompatibilität.
     */
    public static function reset(): void {
        static::resetInstance();
    }

    /**
     * Laedt die Konfiguration neu, auf Wunsch zuerst alle JSON-Dateien aus
     * $configDir.
     *
     * @throws RuntimeException wenn glob() das Verzeichnis nicht lesen kann
     *                          (etwa alle Treffer ausserhalb von open_basedir)
     */
    public function reload(?string $configDir = null): void {
        if (!empty($configDir) && Folder::exists($configDir)) {
            // @phpstan-ignore commonToolkit.preferHelper (Folder::findByPattern() meldet einen gesperrten Ordner als leer, hier ist er ein Fehler)
            $files = glob($configDir . '/*.json');
            if ($files === false) {
                throw new RuntimeException("Konfigurationsverzeichnis nicht lesbar: {$configDir}");
            }
            $this->configLoader->loadConfigFiles($files, true);
        }
        $this->configLoader->reload();
        $this->commandBuilder = new CommandBuilder($this->configLoader);
    }

    /**
     * Grenzwert aus `PDFSettings`. Ein unbrauchbarer Wert (keine Zahl, unter 1) gilt
     * als Vorgabe: Eine Grenze lässt sich anheben, nicht durch einen Tippfehler abschalten.
     */
    public function positiveInt(string $key, int $default): int {
        $configured = $this->getConfig('PDFSettings', $key);
        if ($configured === null) {
            return $default;
        }
        if (!is_numeric($configured) || (int) $configured < 1) {
            self::logWarning("PDFSettings.{$key} ist keine positive Zahl, es gilt die Vorgabe", ['value' => $configured, 'default' => $default]);
            return $default;
        }

        return (int) $configured;
    }

    // ----------------------------------------------------------
    //          Kommandos
    // ----------------------------------------------------------

    /**
     * Baut einen Shell-Befehl mit ersetzten Platzhaltern.
     *
     * Ein Wert darf eine Liste sein: Sie steht fuer mehrere Argumente an einem
     * Platzhalter, jedes Element wird einzeln escaped und nie am Inhalt gedeutet.
     * Werte aus Dokumenten (z. B. der Name eines Anhangs) gehoeren als Liste mit
     * einem Element hinein - eine Zeichenkette, die wie eine gequotete Tokenfolge
     * aussieht ('a' '-o' '/pfad'), uebernaehme der CommandBuilder sonst unveraendert
     * als mehrere Argumente (Scan 03.12.2026, S4-07).
     *
     * @param array<string, string|list<string>> $replacements
     * @param list<string> $extraArgs
     */
    public function buildCommand(string $name, array $replacements = [], array $extraArgs = []): ?string {
        return parent::buildCommand($name, self::listReplacements(self::guardPaths($replacements)), $extraArgs);
    }

    /**
     * Baut einen Java-Befehl (java -jar ...) mit ersetzten Platzhaltern; Listen wie
     * bei {@see buildCommand()}.
     *
     * @param array<string, string|list<string>> $replacements
     * @param list<string> $extraArgs
     */
    public function buildJavaCommand(string $name, array $replacements = [], array $extraArgs = []): ?string {
        return parent::buildJavaCommand($name, self::listReplacements(self::guardPaths($replacements)), $extraArgs);
    }

    /**
     * Programm und Argumente eines Shell-Werkzeugs mit ersetzten Platzhaltern als
     * Liste für {@see \CommonToolkit\Helper\Shell::run()}, das ohne Shell auskommt.
     *
     * @param array<string, string> $replacements
     * @return list<string>|null null, wenn das Werkzeug nicht konfiguriert ist
     */
    public function commandArguments(string $name, array $replacements = []): ?array {
        $config = self::getExecutable($name);
        $path = $config['path'] ?? null;
        if (!is_string($path) || $path === '') {
            return self::logErrorAndReturn(null, 'Werkzeug ist nicht konfiguriert', ['executable' => $name]);
        }
        foreach (array_intersect(array_keys($replacements), self::PATH_PLACEHOLDERS) as $placeholder) {
            $replacements[$placeholder] = self::guardPath($placeholder, $replacements[$placeholder]);
        }
        $arguments = [$path];
        foreach ((array) ($config['arguments'] ?? []) as $argument) {
            $argument = (string) $argument;
            $arguments[] = $replacements[$argument] ?? strtr($argument, $replacements);
        }

        return $arguments;
    }

    /**
     * Ein relativer Dateiname, der mit "-" oder "@" beginnt, wäre für das Werkzeug
     * eine Option bzw. eine Datei mit Optionen (gs, qpdf): Aus "-v" wird "./-v".
     */
    public static function pathArgument(string $path): string {
        return str_starts_with($path, '-') || str_starts_with($path, '@') ? './' . $path : $path;
    }

    /**
     * Wendet {@see pathArgument()} auf alle Platzhalter an, die für einen Pfad stehen.
     *
     * @param array<string, string|list<string>> $replacements
     * @return array<string, string|list<string>>
     */
    private static function guardPaths(array $replacements): array {
        foreach (array_intersect(array_keys($replacements), self::PATH_PLACEHOLDERS) as $placeholder) {
            $value = $replacements[$placeholder];
            $replacements[$placeholder] = is_array($value)
                ? array_map(static fn (string $path): string => self::guardPath($placeholder, $path), $value)
                : self::guardPath($placeholder, $value);
        }

        return $replacements;
    }

    private static function guardPath(string $placeholder, string $path): string {
        // "-" als Ausgabe ist die Standardausgabe
        return $path === '-' && $placeholder === '[OUTPUT]' ? $path : self::pathArgument($path);
    }

    /**
     * Reicht Listenwerte an den CommandBuilder durch, sofern er sie kennt (config-toolkit
     * mit strengem Modus). Ein aelterer CommandBuilder bekommt stattdessen die einzeln
     * escapte Folge als Zeichenkette - er uebernimmt sie unveraendert, das Ergebnis ist
     * dasselbe: ein Argument je Listenelement. Der Rueckgabetyp bleibt offen, weil die
     * angenommenen Werte von der installierten Fassung abhaengen.
     *
     * @param array<string, string|list<string>> $replacements
     * @return array<string, mixed>
     */
    private static function listReplacements(array $replacements): array {
        // Reflection statt method_exists(): die Antwort haengt von der installierten
        // Fassung ab und darf von der statischen Analyse nicht vorweggenommen werden.
        self::$builderTakesLists ??= (new ReflectionClass(CommandBuilder::class))->hasMethod('setStrictMode');
        if (self::$builderTakesLists) {
            return $replacements;
        }

        foreach ($replacements as $placeholder => $value) {
            if (is_array($value)) {
                $replacements[$placeholder] = implode(' ', array_map(static fn ($element): string => escapeshellarg((string) $element), $value));
            }
        }

        return $replacements;
    }

    // ----------------------------------------------------------
    //          Allgemeine Methoden für Config-Zugriff
    // ----------------------------------------------------------

    /**
     * Statische Methode um ein Executable zu holen.
     *
     * @param string $name Name des Executables
     * @return array<string, mixed>|null Die Executable-Konfiguration oder null
     */
    public static function getExecutable(string $name): ?array {
        $instance = self::getInstance();
        $raw = $instance->configLoader->get('shellExecutables', null, []);
        return $raw[$name] ?? null;
    }

    // ----------------------------------------------------------
    //          Typisierte Executables
    // ----------------------------------------------------------

    /**
     * Lädt alle Java-Executables aus der Konfiguration.
     *
     * @return array<string, JavaExecutable>
     */
    public function getJavaExecutables(): array {
        return $this->loadExecutableInstances('javaExecutables', JavaExecutable::class);
    }

    /**
     * Lädt alle Shell-Executables aus der Konfiguration.
     *
     * @return array<string, ShellExecutable>
     */
    public function getShellExecutables(): array {
        return $this->loadExecutableInstances('shellExecutables', ShellExecutable::class);
    }

    /**
     * Holt ein bestimmtes Shell-Executable.
     */
    public function getShellExecutable(string $name): ?ShellExecutable {
        $executables = $this->getShellExecutables();
        return $executables[$name] ?? null;
    }

    /**
     * Holt ein bestimmtes Java-Executable.
     */
    public function getJavaExecutable(string $name): ?JavaExecutable {
        $executables = $this->getJavaExecutables();
        return $executables[$name] ?? null;
    }

    /**
     * Holt den Pfad eines Shell-Executables mit Fallback.
     *
     * @param string $name Name des Executables
     * @param string|null $fallback Fallback-Pfad wenn nicht konfiguriert
     * @return string Der konfigurierte Pfad oder Fallback
     */
    public function getExecutablePathWithFallback(string $name, ?string $fallback = null): string {
        // Versuche den Pfad über die Parent-Methode
        $path = parent::getExecutablePath($name);
        if ($path !== null) {
            return $path;
        }

        // Fallback: Prüfe ob Tool im PATH verfügbar ist
        if ($fallback === null) {
            // Nutze den Namen direkt als letzten Ausweg (die Shell sucht dann selbst)
            return Platform::findExecutable($name) ?? $name;
        }

        return $fallback;
    }

    /**
     * Holt den Pfad eines Java-Executables (JAR).
     */
    public function getJavaExecutablePath(string $name, ?string $fallback = null): string {
        $raw = $this->configLoader->get('javaExecutables', null, []);
        if (isset($raw[$name]) && is_array($raw[$name]) && isset($raw[$name]['path'])) {
            return $raw[$name]['path'];
        }
        return $fallback ?? '';
    }

    /**
     * Hilfsmethode um Executable-Instanzen zu laden.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return array<string, T>
     */
    private function loadExecutableInstances(string $section, string $class): array {
        $raw = $this->configLoader->get($section, null, []);
        $result = [];

        foreach ($raw as $key => $config) {
            if ($config instanceof $class) {
                $result[$key] = $config;
            } elseif (is_array($config)) {
                $result[$key] = new $class($config);
            }
        }

        return $result;
    }

    // ----------------------------------------------------------
    //          Projekt-spezifische Logging-Methoden
    // ----------------------------------------------------------

    /**
     * Gibt den Log-Typ als Enum zurück.
     */
    public function getLogTypeEnum(): LogType {
        return LogType::fromString(parent::getLogType());
    }

    protected static function getComposerFilePath(): string {
        return __DIR__ . '/../../composer.json';
    }

    protected static function getVersionFilePath(): string {
        return __DIR__ . '/../../VERSION';
    }
}
