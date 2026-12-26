<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFDocument.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Entities;

use CommonToolkit\Builders\HTMLDocumentBuilder;
use CommonToolkit\Entities\HTML\Document;
use PDFToolkit\Enums\PDFReaderType;

/**
 * Value Object für ein verarbeitetes PDF-Dokument.
 *
 * Enthält den extrahierten Text, Informationen über den verwendeten Reader
 * und Metadaten.
 */
final readonly class PDFDocument {
    /** Metadaten-Schlüssel: keine Texterkennung lief durch ({@see ocrFailed()}) */
    public const META_OCR_FAILED = 'ocrFailed';

    /** Metadaten-Schlüssel: Seiten, deren Text aus der Texterkennung stammt, neben Seiten mit Textebene */
    public const string META_OCR_PAGES = 'ocrPages';

    /** Metadaten-Schlüssel: Seiten, die sich nicht lesen ließen ({@see unreadPages()}) */
    public const string META_UNREAD_PAGES = 'unreadPages';

    /**
     * @param array<string, mixed> $metadata
     * @param array<string, array{text: ?string, isScanned: bool}> $alternatives
     */
    public function __construct(
        /** Der extrahierte Text (null wenn Extraktion fehlgeschlagen) */
        public ?string $text,
        /** Reader-Typ, der den Text extrahiert hat */
        public ?PDFReaderType $reader,
        /** Ob OCR verwendet wurde (gescanntes Dokument) */
        public bool $isScanned,
        /** Absoluter Pfad zur Quelldatei */
        public string $sourcePath,
        /** Zusätzliche Metadaten */
        public array $metadata = [],
        /** Alternative Ergebnisse von anderen Readern [PDFReaderType->value => ['text' => string, 'isScanned' => bool]] */
        public array $alternatives = []
    ) {}

    /**
     * Prüft ob die Extraktion erfolgreich war.
     *
     * @phpstan-assert-if-true !null $this->text
     */
    public function hasText(): bool {
        return $this->text !== null && trim($this->text) !== '';
    }

    /**
     * Ob der Text fehlt, weil die Texterkennung gescheitert ist (Zeitgrenze,
     * abgebrochener Prozess, übersprungene Seite, kein OCR-Programm). Fehlt der
     * Text sonst, ist das Dokument gelesen worden und trägt keine Schrift. Fehlen
     * nur einzelne Seiten, nennt sie {@see unreadPages()}.
     */
    public function ocrFailed(): bool {
        return !$this->hasText() && $this->getMeta(self::META_OCR_FAILED) === true;
    }

    /**
     * Seiten ohne Textebene, an denen die Texterkennung scheiterte, während der
     * Text der übrigen vorliegt (seit 0.44.0): Der Text ist dann unvollständig.
     * Eine leere Seite gehört nicht dazu.
     *
     * @return list<int> Seitennummern (1-basiert), leer bei vollständigem Text
     */
    public function unreadPages(): array {
        $pages = $this->getMeta(self::META_UNREAD_PAGES);

        return is_array($pages) ? array_values(array_filter($pages, is_int(...))) : [];
    }

    /**
     * Seiten, deren Text aus der Texterkennung stammt, während die übrigen eine
     * Textebene tragen (seit 0.45.0). Leer auch, wenn die Texterkennung das ganze
     * Dokument las: Dann ist nur isScanned gesetzt.
     *
     * @return list<int> Seitennummern (1-basiert)
     */
    public function ocrPages(): array {
        $pages = $this->getMeta(self::META_OCR_PAGES);

        return is_array($pages) ? array_values(array_filter($pages, is_int(...))) : [];
    }

    /**
     * Gibt den Text zurück oder einen Fallback-Wert.
     */
    public function getTextOrDefault(string $default = ''): string {
        return $this->hasText() ? $this->text : $default;
    }

    /**
     * Gibt die Anzahl der extrahierten Zeichen zurück.
     */
    public function getTextLength(): int {
        return $this->text !== null ? mb_strlen($this->text) : 0;
    }

    /**
     * Gibt die Anzahl der Zeilen im extrahierten Text zurück.
     */
    public function getLineCount(): int {
        if ($this->text === null) {
            return 0;
        }
        // CRLF, CR und LF je als ein Zeilenende - ohne PCRE, das hier nichts
        // gewinnt und an seiner Grenze false liefern kann.
        return count(explode("\n", str_replace(["\r\n", "\r"], "\n", $this->text)));
    }

    /**
     * Prüft ob ein bestimmter Metadaten-Schlüssel existiert.
     */
    public function hasMeta(string $key): bool {
        return isset($this->metadata[$key]);
    }

    /**
     * Gibt einen Metadaten-Wert zurück.
     */
    public function getMeta(string $key, mixed $default = null): mixed {
        return $this->metadata[$key] ?? $default;
    }

    /**
     * Erstellt eine neue Instanz mit zusätzlichen Metadaten.
     *
     * @param array<string, mixed> $additionalMetadata
     */
    public function withMetadata(array $additionalMetadata): self {
        return new self(
            $this->text,
            $this->reader,
            $this->isScanned,
            $this->sourcePath,
            array_merge($this->metadata, $additionalMetadata),
            $this->alternatives
        );
    }

    /**
     * Prüft ob alternative Ergebnisse vorhanden sind.
     */
    public function hasAlternatives(): bool {
        return count($this->alternatives) > 0;
    }

    /**
     * Gibt die Reader-Typen aller Reader zurück, die Ergebnisse geliefert haben.
     *
     * @return PDFReaderType[]
     */
    public function getAvailableReaders(): array {
        $readers = [];

        if ($this->reader !== null) {
            $readers[] = $this->reader;
        }

        foreach (array_keys($this->alternatives) as $readerValue) {
            $type = PDFReaderType::tryFrom($readerValue);
            if ($type !== null && !in_array($type, $readers, true)) {
                $readers[] = $type;
            }
        }

        return $readers;
    }

    /**
     * Gibt den Text eines bestimmten Readers zurück.
     *
     * @param PDFReaderType $readerType Reader-Typ
     * @return string|null Text oder null wenn nicht vorhanden
     */
    public function getTextByReader(PDFReaderType $readerType): ?string {
        if ($this->reader === $readerType) {
            return $this->text;
        }
        return $this->alternatives[$readerType->value]['text'] ?? null;
    }

    /**
     * Prüft ob ein bestimmter Reader OCR verwendet hat.
     */
    public function isScannedByReader(PDFReaderType $readerType): bool {
        if ($this->reader === $readerType) {
            return $this->isScanned;
        }
        return $this->alternatives[$readerType->value]['isScanned'] ?? false;
    }

    /**
     * Gibt das beste Ergebnis basierend auf Textlänge zurück.
     * Nützlich wenn verschiedene OCR-Reader unterschiedliche Qualität liefern.
     *
     * @return array{text: string, reader: PDFReaderType, isScanned: bool}|null
     */
    public function getBestResult(): ?array {
        $best = null;
        $bestLength = 0;

        // Primäres Ergebnis
        if ($this->text !== null && $this->reader !== null) {
            $best = [
                'text' => $this->text,
                'reader' => $this->reader,
                'isScanned' => $this->isScanned,
            ];
            $bestLength = mb_strlen($this->text);
        }

        // Alternative Ergebnisse prüfen
        foreach ($this->alternatives as $readerValue => $data) {
            $length = mb_strlen($data['text'] ?? '');
            if ($length > $bestLength) {
                $type = PDFReaderType::tryFrom($readerValue);
                if ($type !== null) {
                    $best = [
                        'text' => $data['text'],
                        'reader' => $type,
                        'isScanned' => $data['isScanned'],
                    ];
                    $bestLength = $length;
                }
            }
        }

        return $best;
    }

    /**
     * Konvertiert den extrahierten Text in ein HTML-Dokument.
     *
     * Nutzt den HTMLDocumentBuilder für strukturierte HTML-Ausgabe.
     * Nützlich für die Anzeige oder Weiterverarbeitung des Textes.
     *
     * @param string|null $title Optionaler Titel (Standard: Dateiname)
     * @param string|null $css Optionales Inline-CSS
     * @return Document HTML-Dokument
     */
    public function getTextAsHtml(?string $title = null, ?string $css = null): Document {
        $title = $title ?? basename($this->sourcePath);

        $builder = HTMLDocumentBuilder::create($title)
            ->meta('generator', 'PHP PDF Toolkit')
            ->meta('source', basename($this->sourcePath));

        // Reader-Info als Meta-Tag
        if ($this->reader !== null) {
            $builder->meta('pdf-reader', $this->reader->value);
        }

        // Standard-CSS für lesbare Darstellung
        $defaultCss = <<<'CSS'
body {
    font-family: 'DejaVu Sans', Arial, Helvetica, sans-serif;
    font-size: 12pt;
    line-height: 1.6;
    max-width: 800px;
    margin: 0 auto;
    padding: 20px;
    color: #333;
}
pre {
    white-space: pre-wrap;
    word-wrap: break-word;
    font-family: inherit;
    margin: 0;
}
.scanned-notice {
    background: #fff3cd;
    border: 1px solid #ffc107;
    padding: 10px;
    margin-bottom: 20px;
    border-radius: 4px;
}
CSS;

        $builder->addInlineStyle($css ?? $defaultCss);

        // Hinweis wenn OCR verwendet wurde
        if ($this->isScanned) {
            $builder->div('Dieses Dokument wurde mittels OCR verarbeitet. Der Text kann Erkennungsfehler enthalten.', ['class' => 'scanned-notice']);
        }

        // Text als pre-formatierter Block (behält Formatierung)
        if ($this->text !== null) {
            $builder->pre($this->text);
        } else {
            $builder->p('Kein Text verfügbar.', ['style' => 'color: #999; font-style: italic;']);
        }

        return $builder->build();
    }

    /**
     * Rendert den Text als HTML-String.
     *
     * @param string|null $title Optionaler Titel
     * @param string|null $css Optionales Inline-CSS
     * @param bool $pretty Pretty-Print HTML
     * @return string HTML-String
     */
    public function renderAsHtml(?string $title = null, ?string $css = null, bool $pretty = true): string {
        return $this->getTextAsHtml($title, $css)->render($pretty);
    }

    /**
     * Erstellt eine neue Instanz mit zusätzlichen alternativen Ergebnissen.
     *
     * @param array<string, array{text: ?string, isScanned: bool}> $additionalAlternatives
     */
    public function withAlternatives(array $additionalAlternatives): self {
        return new self(
            $this->text,
            $this->reader,
            $this->isScanned,
            $this->sourcePath,
            $this->metadata,
            array_merge($this->alternatives, $additionalAlternatives)
        );
    }

    /**
     * Das Dokument als Array, ohne den Pfad der Quelle: Wer Lesungen ablegt
     * (Prüfbestand, Fehlerauszug), legt nicht den Namen der Datei mit ab.
     * {@see fromArray()} setzt einen Pfad wieder ein.
     *
     * @return array{text: ?string, reader: ?string, isScanned: bool, metadata: array<string, mixed>, alternatives: array<string, array{text: ?string, isScanned: bool}>}
     */
    public function toArray(): array {
        return [
            'text' => $this->text,
            'reader' => $this->reader?->value,
            'isScanned' => $this->isScanned,
            'metadata' => $this->metadata,
            'alternatives' => $this->alternatives,
        ];
    }

    /**
     * Gegenstück zu {@see toArray()}. Ein unbekannter Reader wird zu null, wie
     * bei einem Ergebnis ohne Reader.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, string $sourcePath): self {
        $alternatives = [];
        foreach (is_array($data['alternatives'] ?? null) ? $data['alternatives'] : [] as $reader => $alternative) {
            if (!is_array($alternative)) {
                continue;
            }
            $alternatives[(string) $reader] = [
                'text' => isset($alternative['text']) ? (string) $alternative['text'] : null,
                'isScanned' => (bool) ($alternative['isScanned'] ?? false),
            ];
        }

        return new self(
            text: isset($data['text']) ? (string) $data['text'] : null,
            reader: is_string($data['reader'] ?? null) ? PDFReaderType::tryFrom($data['reader']) : null,
            isScanned: (bool) ($data['isScanned'] ?? false),
            sourcePath: $sourcePath,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            alternatives: $alternatives,
        );
    }
}
