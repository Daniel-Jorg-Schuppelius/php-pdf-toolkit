<?php
/*
 * Created on   : Fri Dec 18 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFReadings.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Entities;

/**
 * Was ein {@see \PDFToolkit\Helper\PDFTextProvider} von einer Datei gelesen
 * hat: Texte je Variante, Dokumente je Satz von Optionen, Wortboxen und die
 * Statistik der Glyphen-Ebenen. Ein leeres Ergebnis steht als null mit drin,
 * denn auch "nichts gelesen" entscheidet über den weiteren Weg eines Lesers.
 *
 * Ohne Pfad: Mitschnitt und Wiedergabe (Prüfbestand) legen den Namen der Datei
 * nicht ab.
 */
final readonly class PDFReadings {
    /**
     * @param array<string, ?string> $texts Variante => Text
     * @param array<string, PDFDocument> $documents Schlüssel der Optionen => Dokument
     * @param list<WordBox>|null $wordBoxes null, wenn keine Wortboxen gelesen wurden
     * @param array{glyphsSeen: int, glyphsMapped: int, consistency: float, learnCoverage: float, spaceChar: ?string}|null $cipherMapStats {@see \PDFToolkit\Helper\PDFTextProvider::cipherMapStats()}
     * @param array{glyphs: int, unnamed: int, unnamedShare: float, pages?: int, unreliablePages?: list<int>}|null $glyphLayerStats {@see \PDFToolkit\Helper\PDFTextProvider::glyphLayerStats()}
     */
    public function __construct(
        public array $texts = [],
        public array $documents = [],
        public ?array $wordBoxes = null,
        public ?array $cipherMapStats = null,
        public ?array $glyphLayerStats = null,
    ) {}

    public function isEmpty(): bool {
        return $this->texts === [] && $this->documents === [] && $this->wordBoxes === null;
    }

    /**
     * Für JSON: Dokumente und Wortboxen als Arrays, ohne Pfad. Beim Schreiben
     * JSON_PRESERVE_ZERO_FRACTION setzen, sonst wird ein Anteil 0.0 zu 0.
     *
     * @return array{texts: array<string, ?string>, documents: array<string, array<string, mixed>>, wordBoxes: list<array<string, mixed>>|null, cipherMapStats: array{glyphsSeen: int, glyphsMapped: int, consistency: float, learnCoverage: float, spaceChar: ?string}|null, glyphLayerStats: array{glyphs: int, unnamed: int, unnamedShare: float, pages?: int, unreliablePages?: list<int>}|null}
     */
    public function toArray(): array {
        return [
            'texts' => $this->texts,
            'documents' => array_map(static fn (PDFDocument $document): array => $document->toArray(), $this->documents),
            'wordBoxes' => $this->wordBoxes === null ? null : array_map(static fn (WordBox $box): array => $box->toArray(), $this->wordBoxes),
            'cipherMapStats' => $this->cipherMapStats,
            'glyphLayerStats' => $this->glyphLayerStats,
        ];
    }

    /**
     * Gegenstück zu {@see toArray()}; die Dokumente bekommen $sourcePath.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, string $sourcePath): self {
        $texts = [];
        foreach (is_array($data['texts'] ?? null) ? $data['texts'] : [] as $variant => $text) {
            $texts[(string) $variant] = is_string($text) ? $text : null;
        }
        $documents = [];
        foreach (is_array($data['documents'] ?? null) ? $data['documents'] : [] as $key => $document) {
            if (is_array($document)) {
                $documents[(string) $key] = PDFDocument::fromArray($document, $sourcePath);
            }
        }
        $wordBoxes = null;
        if (is_array($data['wordBoxes'] ?? null)) {
            $wordBoxes = array_values(array_map(static fn (array $box): WordBox => WordBox::fromArray($box), array_filter($data['wordBoxes'], 'is_array')));
        }

        return new self(
            texts: $texts,
            documents: $documents,
            wordBoxes: $wordBoxes,
            cipherMapStats: self::cipherMapStatsFrom($data['cipherMapStats'] ?? null),
            glyphLayerStats: self::glyphLayerStatsFrom($data['glyphLayerStats'] ?? null),
        );
    }

    /**
     * Statistik der Cipher-Map aus einem Mitschnitt; unvollständig = keine.
     *
     * @return array{glyphsSeen: int, glyphsMapped: int, consistency: float, learnCoverage: float, spaceChar: ?string}|null
     */
    private static function cipherMapStatsFrom(mixed $data): ?array {
        if (!is_array($data)) {
            return null;
        }
        foreach (['glyphsSeen', 'glyphsMapped', 'consistency', 'learnCoverage'] as $key) {
            if (!is_numeric($data[$key] ?? null)) {
                return null;
            }
        }

        return [
            'glyphsSeen' => (int) $data['glyphsSeen'],
            'glyphsMapped' => (int) $data['glyphsMapped'],
            'consistency' => (float) $data['consistency'],
            'learnCoverage' => (float) $data['learnCoverage'],
            'spaceChar' => is_string($data['spaceChar'] ?? null) ? $data['spaceChar'] : null,
        ];
    }

    /**
     * Statistik der Glyphennamen-Ebene aus einem Mitschnitt; unvollständig = keine.
     * Die Seitenangaben fehlen in älteren Mitschnitten und bleiben dann weg.
     *
     * @return array{glyphs: int, unnamed: int, unnamedShare: float, pages?: int, unreliablePages?: list<int>}|null
     */
    private static function glyphLayerStatsFrom(mixed $data): ?array {
        if (!is_array($data)) {
            return null;
        }
        foreach (['glyphs', 'unnamed', 'unnamedShare'] as $key) {
            if (!is_numeric($data[$key] ?? null)) {
                return null;
            }
        }

        $stats = [
            'glyphs' => (int) $data['glyphs'],
            'unnamed' => (int) $data['unnamed'],
            'unnamedShare' => (float) $data['unnamedShare'],
        ];
        if (is_numeric($data['pages'] ?? null)) {
            $stats['pages'] = (int) $data['pages'];
        }
        if (is_array($data['unreliablePages'] ?? null)) {
            $stats['unreliablePages'] = array_values(array_map(intval(...), array_filter($data['unreliablePages'], is_numeric(...))));
        }

        return $stats;
    }
}
