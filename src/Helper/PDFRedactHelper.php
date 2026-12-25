<?php
/*
 * Created on   : Sat Oct 18 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFRedactHelper.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

use CommonToolkit\Helper\Data\StringHelper;
use CommonToolkit\Helper\FileSystem\{File, Folder};
use CommonToolkit\Helper\{Platform, Shell};
use ERRORToolkit\Traits\ErrorLog;
use Normalizer;
use PDFToolkit\Config\Config;

/**
 * Bereiche einer PDF schwärzen: Text und Bildpixel unter dem Rechteck werden
 * aus der Datei entfernt, nicht nur überdeckt (MuPDF Redact-Anmerkung und
 * applyRedactions, data/mupdf/pdf-redact.js). Die Fundstellen liefert
 * {@see findText()} aus pdftotext -bbox-layout: je Wort ein Rechteck im
 * Seitenraum der Anzeige (Ursprung oben links, y nach unten, Drehung
 * angewandt), auf Wunsch die ganze Zeile über die Seitenbreite.
 *
 * Bildpixel entfernt MuPDF erst ab 1.19 (Ubuntu 22.04); davor überdeckt die
 * schwarze Fläche das Bild nur, die Daten blieben in der Datei. Deshalb
 * schwärzt {@see redact()} Seiten mit Bildern nur bei einer tauglichen
 * Version und lehnt sonst ab ({@see supportsImages()}).
 *
 * Mit Suchbegriffen verschwindet der Begriff aus dem ganzen Dokument, nicht
 * nur aus dem Seiteninhalt (Scan 03.12.2026 S4-01): Info und XMP,
 * Lesezeichen, Anmerkungen, Link-Ziele, Formularfelder, Strukturbaum,
 * Namensbäume und eingebettete Dateien; ausgeblendete Ebenen, Miniaturen und
 * private Anwendungsdaten fallen immer weg. Was dabei entfernt wurde, steht
 * im Bericht von {@see redact()}. {@see findRemnants()} ist der Nachweis: Er
 * durchsucht die gespeicherte Datei als Ganzes.
 *
 * @phpstan-type RedactReport array{rects: int, layers: int, attachments: list<array{name: string, reason: string}>, eInvoice: bool, metadataRemoved: bool, info: int, annotations: int, fields: int, names: int, strings: int, privateData: int, thumbnails: int, places: list<string>, rejected: string}
 */
final class PDFRedactHelper {
    use ErrorLog;

    /** Erste MuPDF-Version, die Bildpixel unter einer Schwärzung entfernt (gemessen: 1.17 nicht, 1.19 ja) */
    public const MIN_IMAGE_VERSION = '1.19';

    /** Rand um ein Wort in Punkten, damit Unter- und Oberlängen sicher weg sind */
    public const WORD_PADDING = 1.0;

    /** Rand über und unter einer ganzen Zeile in Punkten */
    public const LINE_PADDING = 1.5;

    /** Kleinste senkrechte Toleranz in Punkten, innerhalb derer Wörter eine Zeile bilden */
    public const LINE_TOLERANCE = 3.0;

    private static ?string $mutoolVersion = null;

    private static ?bool $engineWorks = null;

    /** Zeichen, die ein Begriff vor und nach einer Trennung am Zeilenende mindestens behält */
    public const BREAK_MIN_CHARS = 2;

    /** Trennstriche am Zeilenende: Bindestrich, weicher Trennstrich, U+2010, U+2011 */
    private const HYPHENS = '\\-\x{AD}\x{2010}\x{2011}';

    /**
     * Fundstellen der Suchbegriffe je Seite. Verglichen wird ohne Rücksicht
     * auf Groß-/Kleinschreibung, Leerraum und Unicode-Schreibweise
     * ({@see compact()}); ein Trennstrich zwischen zwei Buchstaben zählt nicht
     * ("Muster-mann"), ein am Zeilenende getrenntes Wort wird mit der nächsten
     * Zeile zusammen gelesen. Sonst darf ein Begriff mehrere Wörter umfassen,
     * aber keine Zeile überschreiten.
     *
     * Die Rechtecke liegen im Seitenraum der Anzeige ({@see redact()}). Gesucht
     * wird in der ganzen MediaBox: Text außerhalb der sichtbaren Seite wird
     * mitgeschwärzt, seine Koordinaten sind dann negativ oder größer als die Seite.
     *
     * @param list<string> $terms Suchbegriffe, leere werden übergangen
     * @param bool $wholeLine true = die ganze Zeile über die Seitenbreite statt nur der Wörter
     * @param list<int>|null $pages Seiten (1-basiert); null = alle
     * @return array<int, list<array{x0: float, y0: float, x1: float, y1: float}>> Seite -> Rechtecke
     */
    public static function findText(string $pdfPath, array $terms, bool $wholeLine = false, ?array $pages = null): array {
        $needles = [];
        foreach ($terms as $term) {
            $needle = self::normalize((string) $term);
            if ($needle !== '') {
                $needles[] = $needle;
            }
        }
        if ($needles === []) {
            self::logError('Kein Suchbegriff angegeben');
            return [];
        }

        $needles = array_values(array_filter(array_map(self::compact(...), $needles), static fn (string $needle): bool => $needle !== ''));

        $found = [];
        foreach (self::pageLines($pdfPath, $pages) as $pageNumber => $page) {
            $hits = self::matchBreaks($page['lines'], $needles);
            foreach ($page['lines'] as $index => $line) {
                foreach (self::lineRects($line, self::matchLine($line, $needles) + ($hits[$index] ?? []), $wholeLine, $page['width']) as $rect) {
                    // Aus der MediaBox (pdftotext) in die sichtbare Seite
                    $found[$pageNumber][] = [
                        'x0' => $rect['x0'] - $page['cropLeft'],
                        'y0' => $rect['y0'] - $page['cropTop'],
                        'x1' => $rect['x1'] - $page['cropLeft'],
                        'y1' => $rect['y1'] - $page['cropTop'],
                    ];
                }
            }
        }

        return $found;
    }

    /**
     * Schwärzt die Rechtecke und schreibt die Datei neu. Sie liegen im
     * Seitenraum der Anzeige: Ursprung oben links in der CropBox, y nach unten,
     * Drehung angewandt, Einheiten der Seite (eine UserUnit ist nicht
     * eingerechnet) - wie {@see findText()} sie liefert und
     * {@see PDFHelper::getPageSize()} die Seite misst. Inhalte ausgeblendeter
     * Ebenen, Seitenminiaturen und private Anwendungsdaten (PieceInfo) werden
     * immer entfernt.
     *
     * Ohne $terms gibt es keinen Nachweis: Was unter den Rechtecken stand,
     * kennt das Werkzeug nicht. Selbst bestimmte Rechtecke muss der Aufrufer
     * am Ergebnis prüfen.
     *
     * Mit $terms wird der Begriff zusätzlich aus dem ganzen Dokument entfernt
     * (data/mupdf/pdf-redact.js): Info- und XMP-Metadaten, Anmerkungen und
     * Formularfelder mit Treffer, Link-Ziele, benannte Ziele, Lesezeichen,
     * Strukturbaum, eingebettete Dateien mit Treffer. Eine eingebettete Datei,
     * deren Inhalt sich nicht als Text lesen lässt, zählt vorsichtshalber wie
     * ein Treffer. Lässt sich der Begriff an einer Stelle nicht entfernen,
     * entsteht keine Datei; $report['rejected'] nennt den Grund.
     *
     * Mit $terms dürfen die Rechtecke fehlen: Der Begriff steht dann nur
     * außerhalb des Seitentexts (etwa nur in den Dokumenteigenschaften), und
     * nur das übrige Dokument wird bereinigt. Steht er doch im Seiteninhalt,
     * wird abgelehnt wie oben.
     *
     * $report (nach dem Lauf):
     *  - rects, layers, info, annotations, fields, names, strings,
     *    privateData, thumbnails: Zahl des jeweils Entfernten
     *  - attachments: list<array{name: string, reason: string}> entfernte
     *    eingebettete Dateien; reason = term (Begriff im Namen oder Inhalt),
     *    unsearchable (Inhalt nicht durchsuchbar), einvoice (Rechnungsdatei
     *    einer E-Rechnung, fällt beim Schwärzen immer heraus) oder rewrite
     *    (beim Neuschreiben einer von MuPDF nicht lesbaren Datei verloren)
     *  - eInvoice: die Rechnungsdatei einer E-Rechnung (ZUGFeRD, Factur-X,
     *    XRechnung) wurde entfernt - die Datei ist keine E-Rechnung mehr.
     *    Wird überhaupt etwas geschwärzt (ein Rechteck oder ein Treffer im
     *    Dokument), fällt sie immer heraus, auch ohne Treffer darin
     *    (Entscheidung Daniel 03.12.2026): Beträge und Namen stehen dort in
     *    eigener Schreibweise, die keine Suche sicher findet
     *  - places: wo der Begriff außerhalb des Seiteninhalts stand und
     *    entfernt wurde - info, xmp, outline, annotations, form, names,
     *    links, javascript, structure, pagelabel, attachments, other
     *  - metadataRemoved: die XMP-Metadaten wurden entfernt
     *  - rejected: Grund einer Ablehnung, sonst ''
     *
     * @param array<int, list<array{x0: float, y0: float, x1: float, y1: float}>> $rects Seite (1-basiert) -> Rechtecke
     * @param list<string> $terms Suchbegriffe, die aus dem ganzen Dokument verschwinden sollen
     * @param list<int>|null $pages Seiten, deren Inhalt und Anmerkungen bereinigt werden; null = alle
     * @param array<string, mixed>|null $report Bericht des Laufs
     * @param-out RedactReport $report
     * @return int|null Zahl der geschwärzten Rechtecke (0 ohne Rechtecke), null bei Fehler
     */
    public static function redact(string $inputPath, string $outputPath, array $rects, array $terms = [], ?array $pages = null, ?array &$report = null): ?int {
        $report = self::emptyReport();
        if (!PDFHelper::isValidPdf($inputPath)) {
            self::logError('Ungültige PDF-Datei', ['path' => $inputPath]);
            return null;
        }
        $pageCount = PDFHelper::getPageCount($inputPath);
        $lines = [];
        foreach ($rects as $page => $list) {
            $page = (int) $page;
            if ($page < 1 || $page > $pageCount) {
                self::logError('Schwärzung auf einer Seite, die es nicht gibt', ['page' => $page, 'pages' => $pageCount]);
                return null;
            }
            foreach ($list as $rect) {
                $x0 = min((float) $rect['x0'], (float) $rect['x1']);
                $x1 = max((float) $rect['x0'], (float) $rect['x1']);
                $y0 = min((float) $rect['y0'], (float) $rect['y1']);
                $y1 = max((float) $rect['y0'], (float) $rect['y1']);
                if ($x1 <= $x0 || $y1 <= $y0) {
                    self::logError('Leeres Rechteck', ['page' => $page, 'rect' => $rect]);
                    return null;
                }
                $lines[] = implode("\t", [$page, self::number($x0), self::number($y0), self::number($x1), self::number($y1)]);
            }
        }
        // Ohne Rechteck nur mit Begriff: Dann trägt allein das übrige Dokument ihn
        if ($lines === [] && self::needles($terms) === []) {
            self::logError('Kein Rechteck zum Schwärzen');
            return null;
        }

        if (!self::supportsImages() && self::hasImages($inputPath, array_map('intval', array_keys($rects)))) {
            self::logError('Diese MuPDF-Version entfernt keine Bildpixel unter einer Schwärzung; ab ' . self::MIN_IMAGE_VERSION . ' nötig', ['version' => self::mutoolVersion()]);
            return null;
        }
        if (!self::engineWorks()) {
            self::logError('Schwärzen nicht verfügbar: diese MuPDF-Version lässt Text stehen', ['version' => self::mutoolVersion()]);
            return null;
        }

        $needles = self::needles($terms);
        if ($terms !== [] && $needles === []) {
            self::logError('Kein Suchbegriff angegeben');
            return null;
        }
        foreach ($needles as $needle) {
            $lines[] = "term\t" . $needle;
        }
        if ($pages !== null && $pages !== []) {
            $lines[] = "pages\t" . implode(',', array_map('intval', $pages));
        }

        // Liest mutool die Datei nicht, versucht runScript() es auf einer von
        // Ghostscript neu geschriebenen Kopie (MuPDF 1.19 und PDFlib-Nachtraege).
        // pdfwrite uebernimmt eingebettete Dateien nicht: Was dabei verloren
        // geht, steht danach im Bericht (reason "rewrite").
        $before = $needles === [] ? [] : self::attachmentNames($inputPath);
        $count = self::runRedaction($inputPath, $outputPath, $lines, $report);
        if ($count === null) {
            if ($report['rejected'] !== '') {
                self::logError('Schwärzen abgelehnt', ['reason' => $report['rejected']]);
            }
            return null;
        }
        if ($before !== []) {
            $reported = array_map(static fn (array $a): string => $a['name'], $report['attachments']);
            foreach (array_diff($before, self::attachmentNames($outputPath), $reported) as $lost) {
                $report['attachments'][] = ['name' => $lost, 'reason' => 'rewrite'];
                if (in_array(mb_strtolower($lost), self::EINVOICE_ATTACHMENTS, true)) {
                    $report['eInvoice'] = true;
                }
            }
        }

        self::logInfo('PDF geschwärzt', ['input' => $inputPath, 'rects' => $count, 'pages' => count($rects), 'attachments' => count($report['attachments'])]);

        return $count;
    }

    /**
     * Nachweis nach dem Schwärzen: Stellen, an denen ein Suchbegriff in der
     * gespeicherten Datei noch steht - im Seitentext (pdftotext, wie
     * {@see findText()}) und im ganzen übrigen Dokument
     * (data/mupdf/pdf-redact-verify.js): jede Zeichenkette jedes Objekts in
     * jeder Schreibweise (literal, hex, PDFDocEncoding, UTF-16, UTF-8),
     * entpackte Ströme (XMP, JavaScript, XFA, Inhaltsströme in der Lesart
     * ihrer Schrift, eingebettete Dateien), dazu was den Begriff tragen kann,
     * ohne durchsuchbar zu sein: nicht lesbare eingebettete Dateien,
     * ausgeblendete Ebenen, Miniaturen, private Anwendungsdaten. Eine
     * Rechnungsdatei mit Inhalt ("einvoice") und die XMP-Kennzeichnung als
     * E-Rechnung ("einvoice-marking") zählen ebenfalls - nach dem Schwärzen
     * darf es beides nicht mehr geben ({@see redact()}). Eine Datei
     * mit Nachträgen (mehr als ein Dateiende) gilt ebenfalls als Rest - alte
     * Fassungen stünden noch darin.
     *
     * Die Einträge nennen Art und Ort ("string/Title@obj:12", "page-text@page:3"),
     * nie den Begriff. Eine leere Liste heißt: nichts gefunden. null heißt:
     * die Prüfung konnte nicht laufen - für den Aufrufer wie ein Rest.
     *
     * @param list<string> $terms
     * @param list<int>|null $pages Seiten, deren Inhalt geprüft wird; null = alle
     * @return list<string>|null
     */
    public static function findRemnants(string $pdfPath, array $terms, ?array $pages = null): ?array {
        $needles = self::needles($terms);
        if ($needles === [] || !PDFHelper::isValidPdf($pdfPath) || !self::toolsAvailable()) {
            self::logError('Nachweis nicht möglich: kein Suchbegriff, keine PDF oder Werkzeuge fehlen', ['path' => $pdfPath]);
            return null;
        }

        $remnants = [];
        foreach (array_keys(self::findText($pdfPath, $terms, false, $pages)) as $page) {
            $remnants[] = 'page-text@page:' . $page;
        }

        $raw = File::read($pdfPath);
        if (preg_match_all('/startxref\s+\d+\s+%%EOF/', $raw) > 1) {
            $remnants[] = 'revisions';
        }
        unset($raw);

        $lines = array_map(static fn (string $needle): string => "term\t" . $needle, $needles);
        if ($pages !== null && $pages !== []) {
            $lines[] = "pages\t" . implode(',', array_map('intval', $pages));
        }
        $dir = Platform::getTempDirectory() . '/pdfredact_verify_' . bin2hex(random_bytes(8));
        Folder::create($dir, 0700);
        try {
            $dataFile = $dir . '/terms.txt';
            $reportFile = $dir . '/report.json';
            File::write($dataFile, implode("\n", $lines) . "\n");
            // Bewusst nicht ueber runScript(): Dessen zweiter Versuch liefe auf
            // einer von Ghostscript neu geschriebenen Kopie - geprueft werden
            // muss aber genau die Datei, die ausgeliefert wird.
            $command = Config::getInstance()->buildCommand('mutool-pdf-redact', [
                '[SCRIPT]' => PDFPageHelper::scriptPath('pdf-redact-verify.js'),
                '[LIB]' => PDFPageHelper::libraryPath(),
                '[INPUT]' => $pdfPath,
                '[OUTPUT]' => $reportFile,
                '[DATA-FILE]' => $dataFile,
            ]);
            $output = [];
            $returnCode = 0;
            if ($command === null || !Shell::executeShellCommand($command . ' 2>&1', $output, $returnCode, timeout: ToolTimeout::forSize($pdfPath)) || $returnCode !== 0 || !File::exists($reportFile)) {
                self::logError('Nachweis-Skript fehlgeschlagen', ['returnCode' => $returnCode, 'output' => implode("\n", $output)]);
                return null;
            }
            $decoded = json_decode(File::read($reportFile), true);
            if (!is_array($decoded) || !is_array($decoded['remnants'] ?? null)) {
                self::logError('Nachweis-Skript ohne lesbaren Bericht');
                return null;
            }
            foreach ($decoded['remnants'] as $remnant) {
                $remnants[] = (string) $remnant;
            }
        } finally {
            Folder::delete($dir, true);
        }

        return $remnants;
    }

    /** Namen, unter denen ZUGFeRD, Factur-X und XRechnung ihre Rechnungsdatei einbetten (klein geschrieben) */
    public const EINVOICE_ATTACHMENTS = ['factur-x.xml', 'zugferd-invoice.xml', 'xrechnung.xml'];

    /**
     * @return RedactReport
     */
    private static function emptyReport(): array {
        return [
            'rects' => 0, 'layers' => 0, 'attachments' => [], 'eInvoice' => false, 'metadataRemoved' => false, 'info' => 0,
            'annotations' => 0, 'fields' => 0, 'names' => 0, 'strings' => 0, 'privateData' => 0, 'thumbnails' => 0, 'places' => [], 'rejected' => '',
        ];
    }

    /**
     * Suchbegriffe für die MuPDF-Skripte, ohne leere und doppelte. In ihre
     * Vergleichsform bringen die Skripte sie selbst: zusammengesetzt (NFC), weil
     * sie nur die europäischen Schriften zerlegen.
     *
     * @param array<array-key, mixed> $terms
     * @return list<string>
     */
    private static function needles(array $terms): array {
        $needles = [];
        foreach ($terms as $term) {
            $needle = self::compact((string) $term);
            if ($needle !== '') {
                $text = self::normalize((string) $term);
                $needles[$needle] = Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
            }
        }

        return array_values($needles);
    }

    /** @return list<string> Namen der eingebetteten Dateien; leer auch, wenn pdfdetach fehlt */
    private static function attachmentNames(string $pdfPath): array {
        return PDFAttachmentHelper::isAvailable() ? PDFAttachmentHelper::list($pdfPath) : [];
    }

    /**
     * Liest den Bericht von pdf-redact.js; was fehlt oder die falsche Art hat, bleibt bei der Vorgabe.
     *
     * @return RedactReport
     */
    private static function readReport(string $reportFile): array {
        $report = self::emptyReport();
        if (!File::exists($reportFile)) {
            return $report;
        }
        $decoded = json_decode(File::read($reportFile), true);
        if (!is_array($decoded)) {
            return $report;
        }
        foreach (['rects', 'layers', 'info', 'annotations', 'fields', 'names', 'strings', 'privateData', 'thumbnails'] as $key) {
            if (is_int($decoded[$key] ?? null)) {
                $report[$key] = $decoded[$key];
            }
        }
        foreach (['eInvoice', 'metadataRemoved'] as $key) {
            if (is_bool($decoded[$key] ?? null)) {
                $report[$key] = $decoded[$key];
            }
        }
        if (is_string($decoded['rejected'] ?? null)) {
            $report['rejected'] = $decoded['rejected'];
        }
        foreach (is_array($decoded['places'] ?? null) ? $decoded['places'] : [] as $place) {
            if (is_string($place) && $place !== '') {
                $report['places'][] = $place;
            }
        }
        foreach (is_array($decoded['attachments'] ?? null) ? $decoded['attachments'] : [] as $attachment) {
            if (is_array($attachment) && is_string($attachment['name'] ?? null) && is_string($attachment['reason'] ?? null)) {
                $report['attachments'][] = ['name' => $attachment['name'], 'reason' => $attachment['reason']];
            }
        }

        return $report;
    }

    /**
     * @param list<string> $lines Zeilen der Datendatei von pdf-redact.js
     * @param array<string, mixed> $report
     * @param-out RedactReport $report
     */
    private static function runRedaction(string $inputPath, string $outputPath, array $lines, array &$report = []): ?int {
        $report = self::emptyReport();
        $dir = Platform::getTempDirectory() . '/pdfredact_' . bin2hex(random_bytes(8));
        Folder::create($dir, 0700);
        $dataFile = $dir . '/rects.txt';
        $reportFile = $dir . '/report.json';
        $lines[] = "report\t" . $reportFile;

        try {
            File::write($dataFile, implode("\n", $lines) . "\n");

            $count = PDFPageHelper::runScript('mutool-pdf-redact', 'pdf-redact.js', [
                '[INPUT]' => $inputPath,
                '[OUTPUT]' => $outputPath,
                '[DATA-FILE]' => $dataFile,
            ]);
            $report = self::readReport($reportFile);
        } finally {
            Folder::delete($dir, true);
        }
        if ($count === null || !File::exists($outputPath)) {
            if ($report['rejected'] !== '' && File::exists($outputPath)) {
                File::delete($outputPath);
            }
            return null;
        }
        $report['rejected'] = '';

        // Das Skript meldet 1 + Zahl der Rechtecke (0 Rechtecke sind mit Begriffen erlaubt)
        return $count - 1;
    }

    /**
     * Werkzeuge vorhanden UND die Sonde besteht ({@see engineWorks()}): eine
     * Schwärzung, die Text stehen lässt, darf nie als verfügbar gelten.
     */
    public static function isAvailable(): bool {
        return self::toolsAvailable() && self::engineWorks();
    }

    /** mutool und pdftotext konfiguriert? (ohne Sonde) */
    public static function toolsAvailable(): bool {
        $config = Config::getInstance();

        return $config->isExecutableAvailable('mutool-pdf-redact') && $config->isExecutableAvailable('pdftotext-bbox-layout') && $config->isExecutableAvailable('pdftotext');
    }

    /**
     * Sonde: data/redact-probe.pdf trägt zwei Wörter in einem TJ-Array mit
     * großem Kerning-Sprung, wie Ghostscript und viele Bankauszüge Spalten
     * setzen. MuPDF 1.23 lässt das zweite Wort stehen (gemessen 18.10.2026,
     * Ubuntu 24.04); 1.17, 1.19, 1.21 und 1.25 entfernen beide. Einmal je
     * Prozess gemessen; scheitert die Sonde, ist Schwärzen nicht verfügbar.
     */
    public static function engineWorks(): bool {
        if (self::$engineWorks !== null) {
            return self::$engineWorks;
        }
        if (!self::toolsAvailable()) {
            return self::$engineWorks = false;
        }
        $probe = self::probePath();
        $dir = Platform::getTempDirectory() . '/pdfredact_probe_' . bin2hex(random_bytes(8));
        Folder::create($dir, 0700);
        try {
            $output = $dir . '/probe.pdf';
            $count = self::runRedaction($probe, $output, ['1' . "\t" . '0' . "\t" . '0' . "\t" . '595' . "\t" . '842']);
            $remaining = $count === null ? null : self::plainText($output);
            $works = $remaining !== null && preg_match('/\p{L}/u', $remaining) !== 1;
        } finally {
            Folder::delete($dir, true);
        }
        if (!$works) {
            self::logWarning('Schwärzen nicht verfügbar: die Sonde lässt Text stehen (MuPDF ' . (self::mutoolVersion() ?? 'unbekannt') . ')', ['remaining' => $remaining]);
        }

        return self::$engineWorks = $works;
    }

    /** Pfad der Sonden-PDF */
    public static function probePath(): string {
        return dirname(__DIR__, 2) . '/data/redact-probe.pdf';
    }

    /** Für Tests: gemerkte Sonde vergessen */
    public static function resetEngineCache(): void {
        self::$engineWorks = null;
    }

    /** Text einer PDF (pdftotext); null bei Fehler */
    public static function plainText(string $pdfPath): ?string {
        $config = Config::getInstance();
        $textFile = TempPath::file('pdfredact_text', 'txt');
        try {
            $command = $config->buildCommand('pdftotext', ['[PDF-FILE]' => $pdfPath, '[TEXT-FILE]' => $textFile]);
            if ($command === null) {
                return null;
            }
            $output = [];
            $returnCode = 0;
            if (!Shell::executeShellCommand($command . ' 2>&1', $output, $returnCode, timeout: ToolTimeout::forSize($pdfPath)) || $returnCode !== 0 || !File::exists($textFile)) {
                return null;
            }

            return File::read($textFile);
        } finally {
            if (File::exists($textFile)) {
                File::delete($textFile);
            }
        }
    }

    /** Entfernt die installierte MuPDF-Version Bildpixel unter einer Schwärzung? */
    public static function supportsImages(): bool {
        $version = self::mutoolVersion();

        return $version !== null && version_compare($version, self::MIN_IMAGE_VERSION, '>=');
    }

    /** Version von mutool ("1.25.1"), null wenn nicht lesbar */
    public static function mutoolVersion(): ?string {
        if (self::$mutoolVersion !== null) {
            return self::$mutoolVersion === '' ? null : self::$mutoolVersion;
        }
        $config = Config::getInstance();
        $command = $config->isExecutableAvailable('mutool-version') ? $config->buildCommand('mutool-version', []) : null;
        $output = [];
        $returnCode = 0;
        $version = '';
        if ($command !== null && Shell::executeShellCommand($command . ' 2>&1', $output, $returnCode, timeout: ToolTimeout::PROBE)) {
            if (preg_match('/version\s+(\d+\.\d+(?:\.\d+)?)/', implode("\n", $output), $m) === 1) {
                $version = $m[1];
            }
        }
        self::$mutoolVersion = $version;

        return $version === '' ? null : $version;
    }

    /** Für Tests: gemerkte Version vergessen */
    public static function resetVersionCache(): void {
        self::$mutoolVersion = null;
    }

    /**
     * Tragen die Seiten eingebettete Bilder? (pdfimages -list)
     *
     * @param list<int> $pages
     */
    public static function hasImages(string $pdfPath, array $pages): bool {
        $config = Config::getInstance();
        if ($pages === [] || !$config->isExecutableAvailable('pdfimages-list-range')) {
            return $pages !== [];
        }
        $command = $config->buildCommand('pdfimages-list-range', [
            '[FIRST]' => (string) min($pages),
            '[LAST]' => (string) max($pages),
            '[PDF-FILE]' => $pdfPath,
        ]);
        if ($command === null) {
            return true;
        }
        $output = [];
        $returnCode = 0;
        if (!Shell::executeShellCommand($command . ' 2>&1', $output, $returnCode, timeout: ToolTimeout::PROBE) || $returnCode !== 0) {
            return true;
        }
        $wanted = array_flip($pages);
        foreach ($output as $line) {
            // "   1     0 image     400   300  rgb ..." - Spalte 1 ist die Seite
            if (preg_match('/^\s*(\d+)\s+\d+\s+(image|smask|stencil)\b/', $line, $m) === 1 && isset($wanted[(int) $m[1]])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Zeilen je Seite aus pdftotext -bbox-layout: Wörter mit Rechtecken in der
     * MediaBox, Drehung angewandt (so rastert auch pdftoppm). Breite und Höhe
     * sind die der MediaBox in der Anzeige, cropLeft und cropTop der Abstand der
     * sichtbaren Seite davon. In sie rechnet erst {@see findText()} um.
     *
     * @param list<int>|null $pages
     * @return array<int, array{width: float, height: float, cropLeft: float, cropTop: float, lines: list<list<array{text: string, x0: float, y0: float, x1: float, y1: float}>>}>
     */
    public static function pageLines(string $pdfPath, ?array $pages = null): array {
        if (!PDFHelper::isValidPdf($pdfPath)) {
            self::logError('Ungültige PDF-Datei', ['path' => $pdfPath]);
            return [];
        }
        $config = Config::getInstance();
        if (!$config->isExecutableAvailable('pdftotext-bbox-layout')) {
            self::logError('pdftotext ist nicht konfiguriert oder nicht verfügbar (pdftotext-bbox-layout)');
            return [];
        }
        $pageCount = PDFHelper::getPageCount($pdfPath);
        $first = $pages === null || $pages === [] ? 1 : max(1, min($pages));
        $last = $pages === null || $pages === [] ? $pageCount : min($pageCount, max($pages));
        if ($first > $last) {
            return [];
        }
        $wanted = $pages === null ? null : array_flip($pages);

        $textFile = TempPath::file('pdfredact_bbox', 'html');
        try {
            $command = $config->buildCommand('pdftotext-bbox-layout', [
                '[FIRST]' => (string) $first,
                '[LAST]' => (string) $last,
                '[PDF-FILE]' => $pdfPath,
                '[TEXT-FILE]' => $textFile,
            ]);
            if ($command === null) {
                self::logError('Konnte pdftotext-Befehl nicht erstellen');
                return [];
            }
            $output = [];
            $returnCode = 0;
            if (!Shell::executeShellCommand($command . ' 2>&1', $output, $returnCode, timeout: ToolTimeout::forSize($pdfPath)) || $returnCode !== 0 || !File::exists($textFile)) {
                self::logError('pdftotext -bbox-layout fehlgeschlagen', ['returnCode' => $returnCode, 'output' => implode("\n", $output)]);
                return [];
            }
            $html = File::read($textFile);
        } finally {
            if (File::exists($textFile)) {
                File::delete($textFile);
            }
        }

        // pdftotext nennt Breite und Hoehe ungedreht, die Woerter aber in der
        // Anzeige. Ohne lesbare Boxen bleibt es dabei - ein Versatz fiele beim
        // Schwaerzen im Nachweis auf.
        $boxes = PDFHelper::getAllPageBoxes($pdfPath, $first, $last);
        $result = [];
        foreach (self::parseLayout($html, $first, $wanted) as $page => $layout) {
            $box = $boxes[$page] ?? null;
            $result[$page] = [
                'width' => $box?->mediaBox->displayWidthPt() ?? $layout['width'],
                'height' => $box?->mediaBox->displayHeightPt() ?? $layout['height'],
                'cropLeft' => $box->cropLeftPt ?? 0.0,
                'cropTop' => $box->cropTopPt ?? 0.0,
                'lines' => $layout['lines'],
            ];
        }

        return $result;
    }

    /**
     * Zerlegt die XHTML-Ausgabe von pdftotext -bbox-layout ohne DOM (die
     * Dateien werden bei langen Auszügen groß).
     *
     * @param array<int, int>|null $wanted
     * @return array<int, array{width: float, height: float, lines: list<list<array{text: string, x0: float, y0: float, x1: float, y1: float}>>}>
     */
    public static function parseLayout(string $html, int $firstPage, ?array $wanted = null): array {
        $result = [];
        $pageNumber = $firstPage - 1;
        if (preg_match_all('#<page\s+width="(-?[\d.]+)"\s+height="(-?[\d.]+)">(.*?)</page>#s', $html, $pageMatches, PREG_SET_ORDER) < 1) {
            return [];
        }
        foreach ($pageMatches as $pageMatch) {
            $pageNumber++;
            if ($wanted !== null && !isset($wanted[$pageNumber])) {
                continue;
            }
            // Alle Woerter der Seite; die Bloecke von pdftotext trennen Spalten,
            // eine Buchungszeile liegt aber ueber alle Spalten - Zeilen entstehen
            // deshalb aus der senkrechten Lage ({@see groupLines()}). Koordinaten
            // duerfen negativ sein: eine Ueberschrift, die ueber den Seitenrand
            // ragt, steht bei yMin="-4.3" - und muss trotzdem gefunden werden.
            $words = [];
            if (preg_match_all('#<word\s+xMin="(-?[\d.]+)"\s+yMin="(-?[\d.]+)"\s+xMax="(-?[\d.]+)"\s+yMax="(-?[\d.]+)">(.*?)</word>#s', $pageMatch[3], $wordMatches, PREG_SET_ORDER) > 0) {
                foreach ($wordMatches as $w) {
                    $words[] = [
                        'text' => html_entity_decode($w[5], ENT_QUOTES | ENT_XML1, 'UTF-8'),
                        'x0' => (float) $w[1],
                        'y0' => (float) $w[2],
                        'x1' => (float) $w[3],
                        'y1' => (float) $w[4],
                    ];
                }
            }
            $result[$pageNumber] = ['width' => (float) $pageMatch[1], 'height' => (float) $pageMatch[2], 'lines' => self::groupLines($words)];
        }

        return $result;
    }

    /**
     * Woerter zu Zeilen: Woerter, deren senkrechte Mitte innerhalb der halben
     * Zeilenhoehe (mindestens {@see LINE_TOLERANCE}) der laufenden Zeile liegt,
     * gehoeren dazu; innerhalb der Zeile nach x sortiert.
     *
     * @param list<array{text: string, x0: float, y0: float, x1: float, y1: float}> $words
     * @return list<list<array{text: string, x0: float, y0: float, x1: float, y1: float}>>
     */
    public static function groupLines(array $words): array {
        usort($words, static fn (array $a, array $b): int => ($a['y0'] + $a['y1']) <=> ($b['y0'] + $b['y1']) ?: $a['x0'] <=> $b['x0']);
        $lines = [];
        $current = [];
        $centerSum = 0.0;
        $heightSum = 0.0;
        foreach ($words as $word) {
            $center = ($word['y0'] + $word['y1']) / 2;
            $height = max(0.1, $word['y1'] - $word['y0']);
            if ($current !== []) {
                $n = count($current);
                $tolerance = max(self::LINE_TOLERANCE, ($heightSum / $n) / 2);
                if (abs($center - $centerSum / $n) > $tolerance) {
                    usort($current, static fn (array $a, array $b): int => $a['x0'] <=> $b['x0']);
                    $lines[] = $current;
                    $current = [];
                    $centerSum = 0.0;
                    $heightSum = 0.0;
                }
            }
            $current[] = $word;
            $centerSum += $center;
            $heightSum += $height;
        }
        if ($current !== []) {
            usort($current, static fn (array $a, array $b): int => $a['x0'] <=> $b['x0']);
            $lines[] = $current;
        }

        return $lines;
    }

    /**
     * Text der Wörter in der Vergleichsform mit Zuordnung Zeichen -> Wort.
     * Leerraum zählt nicht, weil pdftotext ihn nicht zuverlässig setzt: gesperrt
     * gesetzte Wörter kommen als Einzelbuchstaben ("K O N T O A U S Z U G"),
     * eine IBAN steht in Vierergruppen oder am Stück - der Mensch sucht, was er
     * liest.
     *
     * @param array<int, array{text: string, x0: float, y0: float, x1: float, y1: float}> $words
     * @return array{0: list<string>, 1: list<int>} Zeichen, Wortindex je Zeichen
     */
    private static function lineChars(array $words): array {
        $chars = [];
        $owner = [];
        foreach ($words as $index => $word) {
            foreach (mb_str_split(self::compact($word['text'])) as $char) {
                $chars[] = $char;
                $owner[] = $index;
            }
        }

        return [$chars, $owner];
    }

    /**
     * Wörter einer Zeile, von denen mindestens ein Zeichen zu einem Treffer gehört.
     *
     * @param list<array{text: string, x0: float, y0: float, x1: float, y1: float}> $words
     * @param list<string> $needles Vergleichsform
     * @return array<int, true>
     */
    private static function matchLine(array $words, array $needles): array {
        [$chars, $owner] = self::lineChars($words);
        $hit = self::hitWords(implode('', $chars), $owner, $needles);

        // Zweite Lesart ohne Trennstriche zwischen Buchstaben
        $joined = [];
        $joinedOwner = [];
        foreach ($chars as $i => $char) {
            if ($char === '-' && preg_match('/^[\p{L}\p{M}]$/u', $chars[$i - 1] ?? '') === 1 && preg_match('/^\p{L}$/u', $chars[$i + 1] ?? '') === 1) {
                continue;
            }
            $joined[] = $char;
            $joinedOwner[] = $owner[$i];
        }

        return count($joined) === count($chars) ? $hit : $hit + self::hitWords(implode('', $joined), $joinedOwner, $needles);
    }

    /**
     * @param list<int> $owner Wortindex je Zeichen
     * @param list<string> $needles Vergleichsform
     * @return array<int, true>
     */
    private static function hitWords(string $text, array $owner, array $needles): array {
        $hit = [];
        foreach ($needles as $needle) {
            $offset = 0;
            $length = mb_strlen($needle);
            while (($position = mb_strpos($text, $needle, $offset)) !== false) {
                $offset = $position + $length;
                if (self::isMark(mb_substr($text, $offset, 1))) {
                    continue; // "schu" steht nicht in "Schüler"
                }
                for ($i = $position; $i < $offset; $i++) {
                    $hit[$owner[$i]] = true;
                }
            }
        }

        return $hit;
    }

    /**
     * Am Zeilenende getrennte Begriffe ("Muster-" / "mann"): Ein Wort endet auf
     * einen Trennstrich, und darunter beginnt in derselben Spalte der Rest.
     *
     * @param list<list<array{text: string, x0: float, y0: float, x1: float, y1: float}>> $lines
     * @param list<string> $needles Vergleichsform
     * @return array<int, array<int, true>> Zeile -> Wörter mit Treffer
     */
    private static function matchBreaks(array $lines, array $needles): array {
        $hits = [];
        foreach ($lines as $index => $words) {
            foreach ($words as $position => $word) {
                if (preg_match('/[\p{L}\p{M}][' . self::HYPHENS . ']$/u', $word['text']) !== 1) {
                    continue;
                }
                [$chars, $owner] = self::lineChars(array_slice($words, 0, $position + 1));
                $before = (string) preg_replace('/-$/', '', implode('', $chars));
                $height = max(0.1, $word['y1'] - $word['y0']);
                for ($next = $index + 1; $next < count($lines); $next++) {
                    $below = $lines[$next];
                    if ($below === [] || min(array_column($below, 'y0')) > $word['y1'] + 2 * $height) {
                        break;
                    }
                    foreach (self::columnStarts($below, $word['x1'], $height) as $start) {
                        [$restChars, $restOwner] = self::lineChars(array_slice($below, $start, null, true));
                        $rest = implode('', $restChars);
                        foreach ($needles as $needle) {
                            foreach (self::breakLengths($needle, $before, $rest) as [$left, $right]) {
                                for ($i = mb_strlen($before) - $left; $i < mb_strlen($before); $i++) {
                                    $hits[$index][$owner[$i]] = true;
                                }
                                for ($i = 0; $i < $right; $i++) {
                                    $hits[$next][$restOwner[$i]] = true;
                                }
                            }
                        }
                    }
                }
            }
        }

        return $hits;
    }

    /**
     * Wörter, mit denen in einer Zeile eine Spalte beginnt und die links vom
     * Ende des getrennten Wortes stehen.
     *
     * @param list<array{text: string, x0: float, y0: float, x1: float, y1: float}> $words
     * @return list<int>
     */
    private static function columnStarts(array $words, float $before, float $gap): array {
        $starts = [];
        foreach ($words as $index => $word) {
            if ($word['x0'] < $before && ($index === 0 || $gap < $word['x0'] - $words[$index - 1]['x1'])) {
                $starts[] = $index;
            }
        }

        return $starts;
    }

    /**
     * Stellen, an denen der Begriff zwischen den beiden Texten getrennt ist.
     * Ein Bindestrich des Begriffs selbst ("Muster-Mann") ist dort der Trennstrich.
     *
     * @return list<array{0: int, 1: int}> Zeichen am Ende von $before, Zeichen am Anfang von $rest
     */
    private static function breakLengths(string $needle, string $before, string $rest): array {
        $lengths = [];
        $total = mb_strlen($needle);
        for ($cut = self::BREAK_MIN_CHARS; $cut <= $total - self::BREAK_MIN_CHARS; $cut++) {
            $left = (string) preg_replace('/-$/', '', mb_substr($needle, 0, $cut));
            $right = mb_substr($needle, $cut);
            if (str_ends_with($before, $left) && str_starts_with($rest, $right) && !self::isMark(mb_substr($rest, mb_strlen($right), 1))) {
                $lengths[] = [mb_strlen($left), mb_strlen($right)];
            }
        }

        return $lengths;
    }

    /** Akzent, der zum Buchstaben davor gehört (U+0300 bis U+036F, wie isMarkCode() in scrub-lib.js) */
    private static function isMark(string $char): bool {
        return $char >= "\u{300}" && $char <= "\u{36F}";
    }

    /**
     * Rechtecke der Trefferwörter einer Zeile.
     *
     * @param list<array{text: string, x0: float, y0: float, x1: float, y1: float}> $words
     * @param array<int, true> $hit Wörter mit Treffer
     * @return list<array{x0: float, y0: float, x1: float, y1: float}>
     */
    private static function lineRects(array $words, array $hit, bool $wholeLine, float $pageWidth): array {
        if ($hit === [] || $words === []) {
            return [];
        }

        $y0 = min(array_map(static fn (array $w): float => $w['y0'], $words));
        $y1 = max(array_map(static fn (array $w): float => $w['y1'], $words));
        if ($wholeLine) {
            return [['x0' => 0.0, 'y0' => max(0.0, $y0 - self::LINE_PADDING), 'x1' => $pageWidth, 'y1' => $y1 + self::LINE_PADDING]];
        }

        // Zusammenhängende Trefferwörter zu einem Rechteck je Lauf
        $rects = [];
        $current = null;
        foreach ($words as $index => $word) {
            if (!isset($hit[$index])) {
                if ($current !== null) {
                    $rects[] = $current;
                    $current = null;
                }
                continue;
            }
            $box = ['x0' => $word['x0'] - self::WORD_PADDING, 'y0' => $word['y0'] - self::WORD_PADDING, 'x1' => $word['x1'] + self::WORD_PADDING, 'y1' => $word['y1'] + self::WORD_PADDING];
            if ($current === null) {
                $current = $box;
            } else {
                $current = ['x0' => min($current['x0'], $box['x0']), 'y0' => min($current['y0'], $box['y0']), 'x1' => max($current['x1'], $box['x1']), 'y1' => max($current['y1'], $box['y1'])];
            }
        }
        if ($current !== null) {
            $rects[] = $current;
        }

        return $rects;
    }

    /** Kleinschreibung, einfache Leerzeichen, ohne Rand */
    public static function normalize(string $text): string {
        $text = StringHelper::normalizeWhitespace($text);

        return trim(mb_strtolower($text));
    }

    /**
     * Die Vergleichsform der Suche: klein, ohne Leerraum, Trennhilfen und
     * Zeichen ohne Breite, in zerlegter Unicode-Schreibweise (NFKD) - "ü" steht
     * in Dateien auch als "u" mit eigenem Akzent, eine Ligatur als ein Zeichen.
     * data/mupdf/scrub-lib.js (compactChar) rechnet genauso; beide Seiten müssen
     * gleich bleiben, sonst übersieht der Nachweis, was die Suche findet.
     */
    public static function compact(string $text): string {
        $decomposed = Normalizer::normalize(self::normalize($text), Normalizer::FORM_KD);
        if (is_string($decomposed)) {
            // Freistehender Akzent ("Müller´s"): ohne Träger hinge er am Buchstaben davor
            $text = (string) preg_replace('/\x20(?=[\x{300}-\x{36F}])/u', "\u{25CC}", $decomposed);
        }
        $text = strtr(self::normalize($text), ["\u{2010}" => '-', "\u{2011}" => '-', "\u{3C2}" => "\u{3C3}"]);

        return (string) preg_replace('/[\s\x{00}\x{AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+/u', '', $text);
    }

    private static function number(float $value): string {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
