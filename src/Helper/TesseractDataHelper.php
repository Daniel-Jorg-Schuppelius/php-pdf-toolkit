<?php
/*
 * Created on   : Fri Jan 24 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TesseractDataHelper.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\Data\{JsonHelper, NumberHelper};
use CommonToolkit\Helper\FileSystem\{File, Folder};
use ERRORToolkit\Traits\ErrorLog;
use PDFToolkit\Config\Config;

/**
 * Helper-Klasse für Tesseract OCR Trainingsdaten.
 *
 * Sprachdaten kommen aus dem Datenverzeichnis ({@see DATA_PATH_SETTING}), sonst aus
 * dem Verzeichnis des Pakets (nur lesend), sonst vom System. Nachgeladen wird
 * ausschliesslich in das konfigurierte Datenverzeichnis, von einem festen Commit
 * des tessdata-Repos und nur fuer Dateien, deren Pruefsumme in
 * data/tesseract/checksums.json steht (Scan 03.12.2026, S4-05). In das Verzeichnis
 * des Pakets - auf Servern liegt es unter vendor/ - schreibt zur Laufzeit nichts mehr.
 */
final class TesseractDataHelper {
    use ErrorLog;

    /** Rohdaten-Adresse des tessdata-Repos; dahinter folgen Commit und Dateiname. */
    private const TESSDATA_RAW_URL = 'https://raw.githubusercontent.com/tesseract-ocr/tessdata/';

    /** Tabelle der Pruefsummen im Verzeichnis des Pakets (Commit, Groesse und SHA-256 je Datei). */
    private const CHECKSUM_FILE = 'checksums.json';

    /**
     * Einstellung PDFSettings/tesseract_data_path: Datenverzeichnis fuer Sprachdaten
     * (wird TESSDATA_PREFIX). Nur dorthin wird nachgeladen. Es gehoert an einen Ort,
     * den der Laufzeitnutzer beschreiben darf und der ein Paket-Update uebersteht -
     * nicht nach vendor/.
     */
    public const DATA_PATH_SETTING = 'tesseract_data_path';

    /**
     * Einstellung PDFSettings/tesseract_download (Vorgabe: an): ob fehlende Sprachen zur
     * Laufzeit in das Datenverzeichnis nachgeladen werden. Aus = nur bereitgestellte
     * Sprachen (siehe scripts/install-tessdata.php), eine fehlende wird gemeldet.
     */
    public const DOWNLOAD_SETTING = 'tesseract_download';

    private const DEFAULT_LANGUAGES = ['deu', 'eng'];

    /**
     * Sprachen, die geladen und an Tesseract gegeben werden. Die Angabe kommt
     * auch aus Kundenaufrufen; ohne diese Liste ginge freier Text in Pfade
     * und Download-Adressen. Codes nach tessdata (ISO 639-2 plus Varianten).
     */
    public const SUPPORTED_LANGUAGES = [
        'deu', 'eng', 'fra', 'ita', 'spa', 'nld', 'pol', 'por', 'ces', 'dan', 'swe', 'nor',
        'fin', 'hun', 'ron', 'tur', 'ell', 'rus', 'ukr', 'deu_frak', 'osd',
    ];
    private const REQUIRED_DATA_FILES = ['osd']; // Für Auto-Orientation/Script-Detection

    /**
     * Lokale Modelle: jede `<name>.traineddata` im Datenverzeichnis (mitgeliefert
     * oder `tesseract_data_path`) ist ein gueltiger Sprachcode, auch wenn sie
     * nicht in {@see SUPPORTED_LANGUAGES} steht - etwa ein nachtrainiertes
     * `deu_finetuned`. Solche Modelle werden nie heruntergeladen. Der Name ist
     * auf das beschraenkt, was tessdata selbst vergibt (Kleinbuchstaben,
     * Ziffern, Unterstrich), damit er in Pfade und auf die Kommandozeile darf.
     */
    private const MODEL_NAME_PATTERN = '/^[a-z][a-z0-9_]{1,39}$/';

    /**
     * Einstellung PDFSettings/tesseract_models: Sprachcode => Modellname, als
     * JSON-Objekt ({"deu": "deu_finetuned"}) oder Text ("deu=deu_finetuned").
     * Aufrufer nennen weiter den Sprachcode ("deu+eng"); {@see resolveModels()}
     * setzt das Modell ein, sobald es lokal liegt. Fehlt es, bleibt das
     * Standardmodell (einmal je Prozess im Log).
     */
    public const MODELS_SETTING = 'tesseract_models';

    /** @var array<string, true> Modelle, deren Fehlen schon gemeldet wurde */
    private static array $missingModelsReported = [];

    /** @var array<string, true> Sprachangaben, deren Fehlen schon gemeldet wurde */
    private static array $unavailableReported = [];

    /** @var array<string, true> Sprachangaben, für die gemeldet wurde, dass kein Verzeichnis alle trägt */
    private static array $incompleteReported = [];

    /** Vorrang vor der Konfiguration ({@see configure()}); null = Konfiguration gilt. */
    private static ?string $dataPathOverride = null;
    private static ?bool $downloadOverride = null;

    /** @var array{commit: string, files: array<string, array{size: int, sha256: string}>}|null */
    private static ?array $checksums = null;

    /** @var (callable(string, string): (int|false))|null Ersatz fuer File::download() (Tests) */
    private static $downloader = null;

    /**
     * Was Tesseract neben den Sprachdaten im Datenverzeichnis erwartet:
     * configs/ und tessconfigs/ (Parameterdateien, die als Namen auf der
     * Kommandozeile stehen - ocrmypdf ruft "pdf txt" bzw. "hocr txt" auf)
     * und pdf.ttf (Schrift der PDF-Ausgabe aelterer Versionen). Zeigt
     * TESSDATA_PREFIX auf ein Verzeichnis ohne sie, meldet Tesseract
     * "read_params_file: Can't open pdf" und schreibt kein PDF: ocrmypdf
     * bricht ab oder liefert still eine Ausgabe ohne Textebene.
     */
    private const CONFIG_DIRS = ['configs', 'tessconfigs'];
    private const CONFIG_FILES = ['pdf.ttf'];

    /** Ohne diese vier Dateien gibt es keine PDF-, Text-, hOCR- oder TSV-Ausgabe. */
    private const REQUIRED_CONFIGS = ['configs/pdf', 'configs/txt', 'configs/hocr', 'configs/tsv'];

    /** Uebliche Orte der System-Sprachdaten (Debian/Ubuntu, Quelle, Homebrew). */
    private const SYSTEM_DATA_PATHS = [
        '/usr/share/tesseract-ocr/*/tessdata',
        '/usr/share/tessdata',
        '/usr/local/share/tessdata',
        '/opt/homebrew/share/tessdata',
    ];

    /**
     * Setzt Datenverzeichnis und Nachladen im Programm (Vorrang vor der Konfiguration).
     * null laesst den jeweiligen Wert unveraendert; ein leerer Pfad hebt den Vorrang auf.
     */
    public static function configure(?string $dataPath = null, ?bool $download = null): void {
        if ($dataPath !== null) {
            self::$dataPathOverride = $dataPath === '' ? null : rtrim($dataPath, '/');
        }
        if ($download !== null) {
            self::$downloadOverride = $download;
        }
    }

    /**
     * Setzt Vorrangwerte und Zwischenstaende zurueck (Tests).
     */
    public static function reset(): void {
        self::$dataPathOverride = null;
        self::$downloadOverride = null;
        self::$checksums = null;
        self::$downloader = null;
        self::$unavailableReported = [];
        self::$incompleteReported = [];
        self::$missingModelsReported = [];
    }

    /**
     * Das konfigurierte Datenverzeichnis ({@see DATA_PATH_SETTING}) oder null.
     */
    public static function configuredDataPath(): ?string {
        if (self::$dataPathOverride !== null) {
            return self::$dataPathOverride;
        }
        $configured = (string) (Config::getInstance()->getConfig('PDFSettings', self::DATA_PATH_SETTING) ?? '');

        return $configured === '' ? null : rtrim($configured, '/');
    }

    /**
     * Ob fehlende Sprachen zur Laufzeit nachgeladen werden ({@see DOWNLOAD_SETTING}).
     */
    public static function isDownloadEnabled(): bool {
        if (self::$downloadOverride !== null) {
            return self::$downloadOverride;
        }
        $configured = Config::getInstance()->getConfig('PDFSettings', self::DOWNLOAD_SETTING);

        return $configured === null ? true : filter_var($configured, FILTER_VALIDATE_BOOL);
    }

    /**
     * Ersetzt den Download (Tests): callable(string $url, string $zieldatei): int|false.
     *
     * @internal
     * @param (callable(string, string): (int|false))|null $downloader
     */
    public static function setDownloader(?callable $downloader): void {
        self::$downloader = $downloader;
    }

    /**
     * Commit des tessdata-Repos, von dem nachgeladen wird, und die bekannten Dateien
     * mit Groesse und SHA-256 (data/tesseract/checksums.json). Eine unlesbare oder
     * unvollstaendige Tabelle ergibt eine leere - dann wird nichts geladen.
     *
     * @return array{commit: string, files: array<string, array{size: int, sha256: string}>}
     */
    public static function checksums(): array {
        if (self::$checksums !== null) {
            return self::$checksums;
        }

        $table = ['commit' => '', 'files' => []];
        $path = self::getLocalDataPath() . '/' . self::CHECKSUM_FILE;
        $raw = File::exists($path) ? JsonHelper::tryDecode(File::read($path)) : null;
        if (is_array($raw) && is_string($raw['commit'] ?? null) && preg_match('/^[0-9a-f]{40}$/', $raw['commit']) === 1 && is_array($raw['files'] ?? null)) {
            $table['commit'] = $raw['commit'];
            foreach ($raw['files'] as $name => $entry) {
                if (is_string($name) && is_array($entry) && is_int($entry['size'] ?? null) && is_string($entry['sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $entry['sha256']) === 1) {
                    $table['files'][$name] = ['size' => $entry['size'], 'sha256' => $entry['sha256']];
                }
            }
        } else {
            self::logError('Pruefsummentabelle der Tesseract-Sprachdaten fehlt oder ist unlesbar - es wird nichts nachgeladen', ['path' => $path]);
        }

        return self::$checksums = $table;
    }

    /**
     * Prüft ob traineddata-Dateien im Verzeichnis vorhanden sind.
     */
    public static function hasTrainedData(string $path): bool {
        if (!Folder::exists($path)) {
            return false;
        }
        return Folder::findByPattern($path, '*.traineddata') !== [];
    }

    /**
     * Zerlegt eine Sprachangabe ("deu+eng") in ihre Codes; leer für eine
     * leere Angabe, null, wenn ein Code weder in {@see SUPPORTED_LANGUAGES}
     * steht noch ein lokales Modell ist ({@see isLocalModel()}).
     *
     * @param string|null $directory Zusaetzliches Verzeichnis, in dem lokale
     *                               Modelle liegen duerfen (z. B. das Ziel von
     *                               {@see ensureTrainedData()})
     * @return list<string>|null
     */
    public static function languageCodes(string $language, ?string $directory = null): ?array {
        $codes = self::splitCodes($language);
        if (self::unsupportedCodes($codes, $directory) !== []) {
            self::logError('Nicht unterstützte OCR-Sprache abgelehnt', ['language' => $language]);
            return null;
        }

        return $codes;
    }

    /** @return list<string> */
    private static function splitCodes(string $language): array {
        return array_values(array_unique(array_filter(array_map(trim(...), explode('+', $language)), static fn (string $code): bool => $code !== '')));
    }

    /**
     * @param list<string> $codes
     * @return list<string>
     */
    private static function unsupportedCodes(array $codes, ?string $directory = null): array {
        return array_values(array_filter($codes, static fn (string $code): bool => !in_array($code, self::SUPPORTED_LANGUAGES, true) && !self::isLocalModel($code, $directory)));
    }

    /**
     * Ob diese Angabe an `tesseract -l` gehen darf: jeder Code ist unterstützt,
     * ein lokales Modell oder im System-tessdata installiert (z. B. `chi_sim`).
     * Alles andere scheiterte erst im Lauf - oder zeigte als Pfad ("../x") auf
     * eine Datei außerhalb der Datenverzeichnisse.
     */
    public static function isReadableLanguage(string $language): bool {
        $codes = self::splitCodes($language);

        return $codes !== [] && self::systemHasModels(self::unsupportedCodes($codes));
    }

    /** @param list<string> $codes */
    private static function systemHasModels(array $codes): bool {
        $system = $codes === [] ? null : self::systemDataPath();
        foreach ($codes as $code) {
            if ($system === null || preg_match(self::MODEL_NAME_PATTERN, $code) !== 1 || !File::exists($system . '/' . $code . '.traineddata')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ob eine Sprachangabe ("deu+eng") mindestens einen und nur unterstützte
     * Codes enthält.
     */
    public static function isSupportedLanguage(string $language, ?string $directory = null): bool {
        $codes = self::languageCodes($language, $directory);

        return $codes !== null && $codes !== [];
    }

    /**
     * Ob $code ein lokales Modell ist: gueltiger Name und `<code>.traineddata`
     * in einem Modellverzeichnis ({@see modelDirectories()}, dazu $directory).
     */
    public static function isLocalModel(string $code, ?string $directory = null): bool {
        if (preg_match(self::MODEL_NAME_PATTERN, $code) !== 1) {
            return false;
        }
        foreach (self::modelDirectories($directory) as $dir) {
            if (File::exists($dir . '/' . $code . '.traineddata')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Setzt fuer jeden Sprachcode das konfigurierte Modell ein
     * ({@see MODELS_SETTING}), sofern es lokal liegt: "deu+eng" wird mit
     * {"deu": "deu_finetuned"} zu "deu_finetuned+eng". Ohne Einstellung oder
     * bei ungueltiger Angabe kommt die Angabe unveraendert zurueck. Idempotent:
     * ein Modellname bleibt ein Modellname. Gehoert ueberall dorthin, wo die
     * Sprache an Tesseract geht oder einen Cache-Schluessel bildet - sonst
     * liefert der OCR-Cache nach einem Modellwechsel den alten Text.
     */
    public static function resolveModels(string $language, ?string $directory = null): string {
        $codes = self::splitCodes($language);
        if ($codes === [] || self::unsupportedCodes($codes, $directory) !== []) {
            return $language;
        }

        return implode('+', self::applyModels($codes, self::configuredModels(), $directory));
    }

    /**
     * Ersetzt Sprachcodes durch ihre Modelle, wenn das Modell lokal liegt;
     * ein fehlendes Modell wird einmal gemeldet und der Code behalten.
     *
     * @param list<string> $codes
     * @param array<string, string> $models Sprachcode => Modellname
     * @return list<string>
     */
    public static function applyModels(array $codes, array $models, ?string $directory = null): array {
        if ($models === []) {
            return $codes;
        }

        $resolved = [];
        foreach ($codes as $code) {
            $model = $models[$code] ?? $code;
            if ($model !== $code && !self::isLocalModel($model, $directory)) {
                if (!isset(self::$missingModelsReported[$model])) {
                    self::$missingModelsReported[$model] = true;
                    self::logWarning("OCR-Modell '$model' fuer '$code' liegt in keinem Datenverzeichnis, Standardmodell bleibt", ['directories' => self::modelDirectories($directory)]);
                }
                $model = $code;
            }
            $resolved[] = $model;
        }

        return array_values(array_unique($resolved));
    }

    /**
     * Die konfigurierte Zuordnung Sprachcode => Modellname
     * ({@see MODELS_SETTING}); leer ohne Einstellung.
     *
     * @return array<string, string>
     */
    public static function configuredModels(): array {
        return self::parseModels(Config::getInstance()->getConfig('PDFSettings', self::MODELS_SETTING));
    }

    /**
     * Liest eine Modellzuordnung aus JSON-Objekt ({"deu": "deu_finetuned"})
     * oder Text ("deu=deu_finetuned,eng=eng_best"); Paare mit Namen ausserhalb
     * des Musters fallen weg.
     *
     * @return array<string, string>
     */
    public static function parseModels(mixed $value): array {
        if (is_string($value)) {
            $pairs = [];
            foreach (explode(',', $value) as $pair) {
                if (str_contains($pair, '=')) {
                    [$code, $model] = explode('=', $pair, 2);
                    $pairs[trim($code)] = trim($model);
                }
            }
            $value = $pairs;
        }
        if (!is_array($value)) {
            return [];
        }

        $models = [];
        foreach ($value as $code => $model) {
            if (is_string($code) && is_string($model) && preg_match(self::MODEL_NAME_PATTERN, $code) === 1 && preg_match(self::MODEL_NAME_PATTERN, $model) === 1) {
                $models[$code] = $model;
            }
        }

        return $models;
    }

    /**
     * Verzeichnisse, in denen lokale Modelle liegen duerfen: $directory,
     * das konfigurierte (`tesseract_data_path`), das mitgelieferte.
     *
     * @return list<string>
     */
    public static function modelDirectories(?string $directory = null): array {
        $directories = [];
        if ($directory !== null && $directory !== '') {
            $directories[] = rtrim($directory, '/');
        }
        $configured = self::configuredDataPath();
        if ($configured !== null) {
            $directories[] = $configured;
        }
        $directories[] = self::getLocalDataPath();

        return array_values(array_unique($directories));
    }

    /**
     * Prüft ob eine bestimmte Sprache verfügbar ist.
     */
    public static function hasLanguage(string $path, string $language): bool {
        $languages = self::languageCodes($language, $path);
        if ($languages === null) {
            return false;
        }
        foreach ($languages as $lang) {
            $lang = trim($lang);
            if (!empty($lang) && !File::exists($path . '/' . $lang . '.traineddata')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Stellt Sprachdaten in einem Verzeichnis bereit: was fehlt, wird aus dem
     * Verzeichnis des Pakets kopiert, sonst - sofern erlaubt - vom festen Commit
     * des tessdata-Repos geladen und gegen die Pruefsummentabelle geprueft.
     *
     * Ausdruecklicher Aufruf (Deploy, scripts/install-tessdata.php); zur Laufzeit
     * geht nur {@see getUsableDataPath()} diesen Weg, und nur fuer das konfigurierte
     * Datenverzeichnis.
     *
     * @param string $targetPath Zielverzeichnis für die Trainingsdaten
     * @param string|null $language Sprachen im Format "deu+eng" (null = Standardsprachen)
     * @param bool $allowDownload false: nur kopieren, nichts laden
     * @return bool True wenn alle Daten verfügbar sind
     */
    public static function ensureTrainedData(string $targetPath, ?string $language = null, bool $allowDownload = true): bool {
        // Zu ladende Sprachen ermitteln; nur Codes aus der Positivliste oder lokale Modelle
        $languages = $language !== null ? self::languageCodes($language, $targetPath) : self::DEFAULT_LANGUAGES;
        if ($languages === null) {
            return false;
        }

        // Verzeichnis erstellen falls nicht vorhanden
        if (!Folder::exists($targetPath)) {
            try {
                Folder::create($targetPath, 0755, true);
            } catch (\Throwable $e) {
                self::logError("Konnte Verzeichnis nicht erstellen: $targetPath - " . $e->getMessage());
                return false;
            }
        }

        // osd.traineddata ist Pflicht für Auto-Orientation/Script-Detection
        $languages = array_unique(array_merge(self::REQUIRED_DATA_FILES, $languages));

        $success = true;
        foreach ($languages as $lang) {
            if (empty($lang)) {
                continue;
            }

            $targetFile = $targetPath . '/' . $lang . '.traineddata';

            if (File::exists($targetFile)) {
                self::logDebug("Trainingsdaten bereits vorhanden: $lang");
                continue;
            }

            if (self::copyFromBundled($lang, $targetFile)) {
                continue;
            }

            if (!in_array($lang, self::SUPPORTED_LANGUAGES, true)) {
                // Lokales Modell: keine Download-Quelle, es muss im Zielverzeichnis liegen
                self::logError("Lokales OCR-Modell liegt nicht im Datenverzeichnis und hat keine Download-Quelle: $lang", ['path' => $targetPath]);
                $success = false;
                continue;
            }

            if (!$allowDownload) {
                self::logDebug("Trainingsdaten fehlen und werden nicht nachgeladen: $lang", ['path' => $targetPath]);
                $success = false;
                continue;
            }

            if (!self::downloadTrainedData($lang, $targetFile)) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Kopiert eine Sprachdatei aus dem Verzeichnis des Pakets, falls sie dort liegt
     * (und das Ziel nicht dieses Verzeichnis ist).
     */
    private static function copyFromBundled(string $language, string $targetFile): bool {
        $source = self::getLocalDataPath() . '/' . $language . '.traineddata';
        if (!File::exists($source) || realpath(dirname($source)) === realpath(dirname($targetFile))) {
            return false;
        }

        try {
            File::copy($source, $targetFile);
        } catch (\Throwable $e) {
            self::logWarning("Trainingsdaten konnten nicht kopiert werden: $language - " . $e->getMessage());

            return false;
        }

        return File::exists($targetFile);
    }

    /**
     * Lädt eine einzelne traineddata-Datei vom festen Commit und uebernimmt sie nur,
     * wenn Groesse und SHA-256 zur Tabelle passen. Ohne Tabelleneintrag kein Download.
     */
    private static function downloadTrainedData(string $language, string $targetFile): bool {
        $name = $language . '.traineddata';
        $table = self::checksums();
        $expected = $table['files'][$name] ?? null;
        if ($expected === null || $table['commit'] === '') {
            self::logError("Keine Pruefsumme fuer $name bekannt - kein Download");
            return false;
        }

        $url = self::TESSDATA_RAW_URL . $table['commit'] . '/' . $name;

        self::logInfo("Lade Tesseract-Trainingsdaten herunter: $language von $url");

        // Eigener Name je Versuch: parallele Prozesse ueberschreiben sich nicht
        $tempFile = $targetFile . '.' . bin2hex(random_bytes(6)) . '.part';

        try {
            // Chunk-basierter Download (speichereffizient für große Dateien)
            $bytesDownloaded = self::$downloader !== null ? (self::$downloader)($url, $tempFile) : File::download($url, $tempFile);

            if ($bytesDownloaded === false || !File::exists($tempFile)) {
                self::logError("Download fehlgeschlagen: $language");
                return false;
            }

            $size = File::size($tempFile);
            if ($size !== $expected['size'] || !hash_equals($expected['sha256'], File::hash($tempFile))) {
                self::logError("Heruntergeladene Datei passt nicht zur Pruefsumme, verworfen: $name ($size Bytes)");
                File::delete($tempFile);
                return false;
            }

            // Umbenennen zur Zieldatei (atomar)
            File::rename($tempFile, $targetFile);

            self::logInfo("Trainingsdaten erfolgreich heruntergeladen: $language (" . NumberHelper::formatBytes($size) . ")");
            return true;
        } catch (\Throwable $e) {
            self::logError("Fehler beim Download von $language: " . $e->getMessage());
            return false;
        } finally {
            if (File::exists($tempFile)) {
                File::delete($tempFile);
            }
        }
    }

    /**
     * Gibt den Standard-Pfad für lokale Trainingsdaten zurück.
     */
    public static function getLocalDataPath(): string {
        return dirname(__DIR__, 2) . '/data/tesseract';
    }

    /**
     * Ob ein Datenverzeichnis die Parameterdateien traegt, die Tesseract fuer
     * die PDF-, Text-, hOCR- und TSV-Ausgabe braucht (configs/pdf usw.).
     */
    public static function hasConfigs(string $path): bool {
        foreach (self::REQUIRED_CONFIGS as $relative) {
            if (!File::exists($path . '/' . $relative)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Stellt configs/, tessconfigs/ und pdf.ttf in einem Datenverzeichnis
     * sicher, das als TESSDATA_PREFIX dienen soll. Quelle ist das mitgelieferte
     * Verzeichnis des Toolkits, sonst die System-Sprachdaten; vorhandene
     * Dateien bleiben unangetastet.
     *
     * @return bool true, wenn die Pflichtdateien danach vorhanden sind
     */
    public static function ensureConfigs(string $path): bool {
        if (self::hasConfigs($path)) {
            return true;
        }
        if (!Folder::exists($path)) {
            return false;
        }

        foreach (self::configSources($path) as $source) {
            try {
                self::copyConfigs($source, $path);
            } catch (\Throwable $e) {
                self::logWarning('Tesseract-Konfigurationsdateien konnten nicht kopiert werden', ['from' => $source, 'to' => $path, 'error' => $e->getMessage()]);
            }
            if (self::hasConfigs($path)) {
                self::logDebug("Tesseract-Konfigurationsdateien ergaenzt: $path (aus $source)");

                return true;
            }
        }

        self::logError('Tesseract-Konfigurationsdateien (configs/pdf, configs/txt, configs/hocr, configs/tsv) fehlen, keine Quelle gefunden', ['path' => $path]);

        return false;
    }

    /**
     * Das Datenverzeichnis des installierten Tesseract: TESSDATA_PREFIX der
     * Umgebung, sonst der erste uebliche Installationsort mit configs/pdf
     * (neueste Version zuerst).
     */
    public static function systemDataPath(): ?string {
        $env = getenv('TESSDATA_PREFIX');
        if (is_string($env) && $env !== '' && File::exists(rtrim($env, '/') . '/configs/pdf')) {
            return rtrim($env, '/');
        }

        foreach (self::SYSTEM_DATA_PATHS as $pattern) {
            // @phpstan-ignore commonToolkit.preferHelper (Platzhalter mitten im Pfad, Folder::findByPattern() kennt sie nur am Ende)
            $matches = glob($pattern, GLOB_ONLYDIR) ?: [];
            rsort($matches, SORT_NATURAL);
            foreach ($matches as $dir) {
                if (File::exists($dir . '/configs/pdf')) {
                    return $dir;
                }
            }
        }

        return null;
    }

    /**
     * Quellen fuer die Konfigurationsdateien, in Reihenfolge: das mitgelieferte
     * Verzeichnis (sofern es nicht selbst das Ziel ist), dann das System.
     *
     * @return list<string>
     */
    private static function configSources(string $target): array {
        $sources = [];
        $bundled = self::getLocalDataPath();
        if (realpath($bundled) !== realpath($target) && self::hasConfigs($bundled)) {
            $sources[] = $bundled;
        }
        $system = self::systemDataPath();
        if ($system !== null && realpath($system) !== realpath($target)) {
            $sources[] = $system;
        }

        return $sources;
    }

    private static function copyConfigs(string $source, string $target): void {
        foreach (self::CONFIG_DIRS as $dir) {
            $from = $source . '/' . $dir;
            if (!Folder::exists($from)) {
                continue;
            }
            $to = $target . '/' . $dir;
            if (!Folder::exists($to)) {
                Folder::create($to, 0755, true);
            }
            foreach (Folder::findByPattern($from, '*') as $file) {
                $dest = $to . '/' . basename($file);
                if (File::isFile($file) && !File::exists($dest)) {
                    File::copy($file, $dest);
                }
            }
        }
        foreach (self::CONFIG_FILES as $name) {
            $from = $source . '/' . $name;
            $dest = $target . '/' . $name;
            if (File::exists($from) && !File::exists($dest)) {
                File::copy($from, $dest);
            }
        }
    }

    /** Liefert den Pfad nach Sicherung der Konfigurationsdateien; ein Fehlschlag steht im Log. */
    private static function withConfigs(string $path): string {
        self::ensureConfigs($path);

        return $path;
    }

    /**
     * Das Verzeichnis, das die verlangten Sprachen traegt (wird TESSDATA_PREFIX):
     * zuerst das konfigurierte Datenverzeichnis ({@see DATA_PATH_SETTING}) - nur dort
     * wird Fehlendes bereitgestellt und, sofern eingeschaltet, nachgeladen -, dann
     * das Verzeichnis des Pakets, sofern die Sprachen dort schon liegen. Dorthin
     * schreibt dieser Weg keine Sprachdaten.
     *
     * @param string|null $language Sprachen im Format "deu+eng"
     * @return string|null Pfad zu den Trainingsdaten oder null wenn nicht verfügbar (System-tessdata)
     */
    public static function getUsableDataPath(?string $language = null): ?string {
        $localPath = self::getLocalDataPath();
        $configured = self::configuredDataPath();
        if ($language !== null && self::languageCodes($language) === null) {
            return null;
        }

        // Das Verzeichnis wird zum TESSDATA_PREFIX und muss deshalb auch die
        // Konfigurationsdateien tragen.
        if ($configured !== null && self::ensureTrainedData($configured, $language, self::isDownloadEnabled())) {
            return self::withConfigs($configured);
        }

        if (self::hasTrainedData($localPath) && ($language === null || self::hasLanguage($localPath, $language))) {
            return self::withConfigs($localPath);
        }

        // Fallback: System-Tesseract verwenden
        $key = (string) $language;
        if (!isset(self::$unavailableReported[$key])) {
            self::$unavailableReported[$key] = true;
            self::logWarning(
                'Tesseract-Sprachdaten nicht bereitgestellt, es gelten die Systemdaten'
                    . ($configured === null ? ' (kein Datenverzeichnis ' . self::DATA_PATH_SETTING . ' konfiguriert, nichts wird nachgeladen)' : ''),
                ['language' => $language ?? implode('+', self::DEFAULT_LANGUAGES), 'dataPath' => $configured]
            );
        }

        return null;
    }

    /**
     * TESSDATA_PREFIX für diese Sprachangabe: das Verzeichnis, das alle ihre
     * Sprachen trägt - bereitgestellt ({@see getUsableDataPath()}) oder im System.
     * Trägt keines alle, das der Vorgabesprache (`tesseract_lang`): Tesseract lässt
     * eine fehlende Sprache aus und liest mit den übrigen. null = Tesseract
     * entscheidet selbst.
     */
    public static function dataPathFor(string $language): ?string {
        $codes = self::splitCodes($language);
        $usable = self::unsupportedCodes($codes) === [] ? self::getUsableDataPath($language) : null;
        if ($usable !== null) {
            return $usable;
        }
        if ($codes !== [] && self::systemHasModels($codes)) {
            return self::systemDataPath();
        }

        $path = self::defaultLanguagePath($language);
        if (!isset(self::$incompleteReported[$language])) {
            self::$incompleteReported[$language] = true;
            self::logWarning('Kein Datenverzeichnis trägt alle Sprachen der OCR-Angabe', ['language' => $language, 'used' => $path]);
        }

        return $path;
    }

    /** Verzeichnis der Vorgabesprache, wenn für $language keines vollständig ist */
    private static function defaultLanguagePath(string $language): ?string {
        $default = self::resolveModels((string) (Config::getInstance()->getConfig('PDFSettings', 'tesseract_lang') ?? 'deu+eng'));
        $usable = $default !== $language ? self::getUsableDataPath($default) : null;
        if ($usable !== null) {
            return $usable;
        }
        // Auch unvollständig: configs/ muss dort liegen, sonst schreibt Tesseract kein PDF/hOCR
        $configured = self::configuredDataPath();

        return $configured !== null && Folder::exists($configured) ? self::withConfigs($configured) : null;
    }
}
