<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PDFTermSearch.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Helper;

/**
 * Sucht Begriffe in den Wörtern einer Seite für {@see PDFRedactHelper::findText()}:
 * in der Zeile und über den Zeilenumbruch.
 *
 * Fortsetzung einer Zeile ist die nächste im selben Textfluss und das, was in
 * derselben Spalte als Nächstes darunter steht, beides nur aus der Nähe.
 * Getrennt sein darf ein Begriff an seinen Leerzeichen, hinter seinem Binde-
 * oder Schrägstrich und an einem Trennstrich; eine lange Kennung (IBAN,
 * E-Mail-Adresse) an jeder Stelle, weil enge Tabellenzellen sie hart
 * umbrechen. Ein anderes Wort, das ohne Trennstrich mitten im Wort umbricht,
 * ist kein Treffer: "Lang" über "lauf" sind zwei Wörter.
 *
 * @internal
 *
 * @phpstan-type Box array{x0: float, y0: float, x1: float, y1: float}
 * @phpstan-type Word array{text: string, x0: float, y0: float, x1: float, y1: float}
 * @phpstan-type Place array{0: int, 1: int}
 * @phpstan-type Needle array{text: string, cuts: list<int>, hyphenCuts: list<int>}
 * @phpstan-type Run array{words: list<Place>, boxes: list<Box>, text: string, starts: list<int>, ends: array<int, bool>, view: int|null}
 */
final class PDFTermSearch {
    /** Ziffern, ab denen ein Begriff an jeder Stelle umbrechen darf (IBAN, Kontonummer mit Bankleitzahl) */
    private const IDENTIFIER_DIGITS = 10;

    /** Zeichen, ab denen eine E-Mail-Adresse an jeder Stelle umbrechen darf */
    private const ADDRESS_CHARS = 8;

    /** Trennstriche am Zeilenende: Bindestrich, weicher Trennstrich, U+2010, U+2011 */
    private const HYPHENS = '\\-\x{AD}\x{2010}\x{2011}';

    /** So weit unter dem Zeilenende darf die Fortsetzung beginnen (Zeilenhöhen) */
    private const REACH = 2.0;

    /** Was höchstens so weit unter der nächsten Fortsetzung beginnt, kommt ebenso in Frage (Zeilenhöhen) */
    private const SAME_ROW = 0.75;

    /** Lücke, ab der eine Spalte enden kann (Zeilenhöhen) */
    private const COLUMN_GAP = 1.0;

    /** Lücke, ab der sie sicher endet (Zeilenhöhen) */
    private const COLUMN_BREAK = 2.0;

    /** Leserichtungen: Vierteldrehungen im Uhrzeigersinn */
    private const UPRIGHT = 0;
    private const DOWN = 1;
    private const UPSIDE_DOWN = 2;
    private const UP = 3;

    /** @var list<Needle> */
    private array $needles = [];

    /** @param list<string> $terms Suchbegriffe wie eingegeben, leere werden übergangen */
    public function __construct(array $terms) {
        foreach ($terms as $term) {
            $text = PDFRedactHelper::compact($term);
            if ($text !== '') {
                $cuts = self::cuts($term, $text);
                $all = array_keys($cuts + self::innerCuts($text));
                $this->needles[] = ['text' => $text, 'cuts' => self::breaksAnywhere($text) ? $all : array_keys($cuts), 'hyphenCuts' => $all];
            }
        }
    }

    public function isEmpty(): bool {
        return $this->needles === [];
    }

    /**
     * Trefferwörter je Zeile. Gesucht wird, bis nichts mehr hinzukommt: Fällt
     * ein Treffer weg, rücken seine Nachbarn zusammen ("Max" / "Max Mustermann"
     * / "Mustermann"), und der Nachweis läse sie als neuen Treffer.
     *
     * @param list<list<Word>> $lines Zeilen nach ihrer Lage auf der Seite
     * @param list<list<list<Place>>> $flows Textflüsse -> Zeilen in Leserichtung -> Wörter [Zeile, Wort] in $lines
     * @param bool $wholeLine true = mit einem Wort fällt die ganze Zeile
     * @return array<int, array<int, true>> Zeile -> Wörter mit Treffer
     */
    public function hits(array $lines, array $flows = [], bool $wholeLine = false): array {
        $texts = [];
        foreach ($lines as $line => $words) {
            foreach ($words as $index => $word) {
                $texts[$line][$index] = PDFRedactHelper::compact($word['text']);
            }
        }
        $views = self::views($lines, $flows);

        $hits = [];
        do {
            $found = [];
            // Zweite Lesart ohne Trennstriche zwischen Buchstaben
            $readings = [self::runs($lines, $texts, $views, $flows, $hits, false), self::runs($lines, $texts, $views, $flows, $hits, true)];
            if (array_column($readings[0], 'text') === array_column($readings[1], 'text')) {
                array_pop($readings);
            }
            foreach ($readings as $runs) {
                foreach ($this->needles as $needle) {
                    foreach ([...self::matchWithin($runs, $needle), ...self::matchBreaks($runs, $needle)] as [$line, $index]) {
                        $found[$line][$index] = true;
                    }
                }
            }
            foreach ($found as $line => $words) {
                $hits[$line] = ($hits[$line] ?? []) + ($wholeLine ? array_fill_keys(array_keys($lines[$line]), true) : $words);
            }
        } while ($found !== []);

        return $hits;
    }

    /**
     * Stellen des Begriffs, an denen eine Zeile enden kann: seine Leerzeichen,
     * hinter seinen Binde- und Schrägstrichen.
     *
     * @return array<int, true> Byte in der Vergleichsform
     */
    private static function cuts(string $term, string $text): array {
        $cuts = [];
        $words = preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        for ($count = 1; $count < count($words); $count++) {
            $cuts[strlen(PDFRedactHelper::compact(implode(' ', array_slice($words, 0, $count))))] = true;
        }
        if (preg_match_all('#[-/]#', $text, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [, $offset]) {
                $cuts[$offset + 1] = true;
            }
        }
        unset($cuts[0], $cuts[strlen($text)]);

        return $cuts;
    }

    /**
     * Stellen, an denen vor und nach der Trennung genug Zeichen stehen
     * ({@see PDFRedactHelper::BREAK_MIN_CHARS}).
     *
     * @return array<int, true>
     */
    private static function innerCuts(string $text): array {
        $cuts = [];
        $chars = mb_str_split($text);
        $offset = 0;
        foreach ($chars as $index => $char) {
            if ($index >= PDFRedactHelper::BREAK_MIN_CHARS && $index <= count($chars) - PDFRedactHelper::BREAK_MIN_CHARS) {
                $cuts[$offset] = true;
            }
            $offset += strlen($char);
        }

        return $cuts;
    }

    private static function breaksAnywhere(string $text): bool {
        return (int) preg_match_all('/\d/', $text) >= self::IDENTIFIER_DIGITS || (str_contains($text, '@') && mb_strlen($text) >= self::ADDRESS_CHARS);
    }

    /**
     * Die Zeilen der Seite in jeder Leserichtung, die auf ihr vorkommt. Gedrehter
     * Text wird dafür aufgerichtet und neu in Zeilen gelegt.
     *
     * @param list<list<Word>> $lines
     * @param list<list<list<Place>>> $flows
     * @return array<int, list<list<array{0: Place, 1: Box}>>>
     */
    private static function views(array $lines, array $flows): array {
        $views = [self::UPRIGHT => []];
        foreach ($lines as $line => $words) {
            foreach ($words as $index => $word) {
                $views[self::UPRIGHT][$line][] = [[$line, $index], $word];
            }
        }
        $turned = [];
        $unclear = [];
        foreach ($flows as $flow) {
            $single = [];
            foreach ($flow as $places) {
                $direction = self::direction(array_map(static fn (array $place): array => $lines[$place[0]][$place[1]], $places));
                if ($direction === null) {
                    $single[] = $places[0];
                    continue;
                }
                foreach ($direction === self::UPRIGHT ? [] : $places as $place) {
                    $turned[$direction][] = [$place, self::upright($lines[$place[0]][$place[1]], $direction)];
                }
            }
            // Die Zeilen eines Flusses folgen einander: aufwärts gelesen nach rechts, abwärts nach links
            $x = array_map(static fn (array $place): float => $lines[$place[0]][$place[1]]['x0'], $single);
            $directions = $x === [] || min($x) === max($x) ? [] : [$x[0] < $x[count($x) - 1] ? self::UP : self::DOWN];
            foreach ($single as $place) {
                $unclear[] = [$place, $directions];
            }
        }
        $known = array_values(array_intersect([self::DOWN, self::UP], array_keys($turned)));
        foreach ($unclear as [$place, $directions]) {
            foreach ($directions ?: $known ?: [self::DOWN, self::UP] as $direction) {
                $turned[$direction][] = [$place, self::upright($lines[$place[0]][$place[1]], $direction)];
            }
        }
        foreach ($turned as $direction => $words) {
            $rows = PDFRedactHelper::lineIndexes(array_column($words, 1));
            $views[$direction] = array_map(static fn (array $row): array => array_map(static fn (int $index): array => $words[$index], $row), $rows);
        }

        return array_map(array_values(...), $views);
    }

    /**
     * Leserichtung einer Zeile nach der Folge ihrer Wörter; null = ein einzelnes
     * Wort, das hochkant steht: senkrecht, aber wohin ist nicht zu sehen.
     *
     * @param list<Word> $words Zeile von pdftotext
     */
    private static function direction(array $words): ?int {
        $first = $words[0];
        $last = $words[count($words) - 1];
        if (count($words) === 1) {
            return mb_strlen($first['text']) > 1 && 1.5 * ($first['x1'] - $first['x0']) < $first['y1'] - $first['y0'] ? null : self::UPRIGHT;
        }
        if ($last['x1'] <= $first['x0'] && $last['y0'] < $first['y1'] && $first['y0'] < $last['y1']) {
            return self::UPSIDE_DOWN;
        }
        if ($last['x0'] < $first['x1'] && $first['x0'] < $last['x1'] && ($last['y0'] >= $first['y1'] || $last['y1'] <= $first['y0'])) {
            return $last['y0'] >= $first['y1'] ? self::DOWN : self::UP;
        }

        return self::UPRIGHT;
    }

    /**
     * Lage eines Worts, wenn seine Leserichtung nach rechts zeigt.
     *
     * @param Word $word
     * @return Box
     */
    private static function upright(array $word, int $direction): array {
        return match ($direction) {
            self::DOWN => ['x0' => $word['y0'], 'y0' => -$word['x1'], 'x1' => $word['y1'], 'y1' => -$word['x0']],
            self::UP => ['x0' => -$word['y1'], 'y0' => $word['x0'], 'x1' => -$word['y0'], 'y1' => $word['x1']],
            self::UPSIDE_DOWN => ['x0' => -$word['x1'], 'y0' => -$word['y1'], 'x1' => -$word['x0'], 'y1' => -$word['y0']],
            default => $word,
        };
    }

    /**
     * Lesefolgen der Seite: die Zeilen jeder Leserichtung nach ihrer Lage und
     * die Zeilen der Textflüsse, je Fluss mit einer leeren Folge am Ende.
     *
     * @param list<list<Word>> $lines
     * @param array<int, array<int, string>> $texts Vergleichsform je Wort
     * @param array<int, list<list<array{0: Place, 1: Box}>>> $views
     * @param list<list<list<Place>>> $flows
     * @param array<int, array<int, true>> $gone Wörter, die schon Treffer sind
     * @param bool $joined ohne Trennstriche zwischen Buchstaben
     * @return list<Run>
     */
    private static function runs(array $lines, array $texts, array $views, array $flows, array $gone, bool $joined): array {
        $runs = [];
        foreach ($views as $view => $rows) {
            foreach ($rows as $row) {
                $run = self::run($row, $lines, $texts, $gone, $joined, $view);
                if ($run['words'] !== []) {
                    $runs[] = $run;
                }
            }
        }
        foreach ($flows as $flow) {
            foreach ([...$flow, []] as $index => $places) {
                $run = self::run(array_map(static fn (array $place): array => [$place, $lines[$place[0]][$place[1]]], $places), $lines, $texts, $gone, $joined, null);
                if ($run['words'] !== [] || $index === count($flow)) {
                    $runs[] = $run;
                }
            }
        }

        return $runs;
    }

    /**
     * text ist die Folge in der Vergleichsform, starts das erste Byte jedes
     * Worts darin und zuletzt das Ende, ends jedes Wort, mit dem eine Zeile
     * enden kann, und ob ein Trennstrich dahinter steht. view nennt die
     * Leserichtung, in der die Lage gilt; null = Zeile eines Textflusses.
     *
     * @param list<array{0: Place, 1: Box}> $row
     * @param list<list<Word>> $lines
     * @param array<int, array<int, string>> $texts
     * @param array<int, array<int, true>> $gone
     * @return Run
     */
    private static function run(array $row, array $lines, array $texts, array $gone, bool $joined, ?int $view): array {
        $words = $boxes = $plain = [];
        foreach ($row as [$place, $box]) {
            $text = $texts[$place[0]][$place[1]];
            if ($text !== '' && !isset($gone[$place[0]][$place[1]])) {
                $words[] = $place;
                $boxes[] = $box;
                $plain[] = $text;
            }
        }
        $starts = [0];
        $text = '';
        foreach ($joined ? self::withoutHyphens($plain) : $plain as $part) {
            $text .= $part;
            $starts[] = strlen($text);
        }
        $ends = [];
        foreach ($words as $index => [$line, $position]) {
            $hyphenated = self::endsHyphenated($lines[$line][$position]['text']);
            $next = $boxes[$index + 1] ?? null;
            if ($next === null || ($view !== null && ($hyphenated || self::COLUMN_GAP * self::height($boxes[$index]) < $next['x0'] - $boxes[$index]['x1']))) {
                $ends[$index] = $hyphenated;
            }
        }

        return ['words' => $words, 'boxes' => $boxes, 'text' => $text, 'starts' => $starts, 'ends' => $ends, 'view' => $view];
    }

    /**
     * @param list<string> $texts Vergleichsform je Wort
     * @return list<string> ohne Bindestriche zwischen zwei Buchstaben, auch über die Wortgrenze
     */
    private static function withoutHyphens(array $texts): array {
        if (preg_match_all('/(?<=[\p{L}\p{M}])-(?=\p{L})/u', implode('', $texts), $matches, PREG_OFFSET_CAPTURE) < 1) {
            return $texts;
        }
        $hyphens = array_flip(array_column($matches[0], 1));
        $offset = 0;
        $kept = [];
        foreach ($texts as $text) {
            $part = '';
            foreach (str_split($text) as $byte) {
                $part .= isset($hyphens[$offset++]) ? '' : $byte;
            }
            $kept[] = $part;
        }

        return $kept;
    }

    /**
     * Treffer innerhalb einer Lesefolge.
     *
     * @param list<Run> $runs
     * @param Needle $needle
     * @return list<Place>
     */
    private static function matchWithin(array $runs, array $needle): array {
        $places = [];
        $length = strlen($needle['text']);
        foreach ($runs as $run) {
            $offset = 0;
            while (($position = strpos($run['text'], $needle['text'], $offset)) !== false) {
                $offset = $position + $length;
                if (!self::hasMarkAt($run['text'], $offset)) { // "schu" steht nicht in "Schüler"
                    array_push($places, ...self::placesOf($run, $position, $offset));
                }
            }
        }

        return $places;
    }

    /**
     * Treffer über das Ende einer Zeile hinaus.
     *
     * @param list<Run> $runs
     * @param Needle $needle
     * @return list<Place>
     */
    private static function matchBreaks(array $runs, array $needle): array {
        $places = [];
        $known = [];
        foreach ($runs as $index => $run) {
            foreach ($run['ends'] as $end => $hyphenated) {
                $to = $run['starts'][$end + 1];
                $last = $run['text'][$to - 1];
                foreach ($hyphenated ? $needle['hyphenCuts'] : $needle['cuts'] as $cut) {
                    if (!$hyphenated && $needle['text'][$cut - 1] !== $last) {
                        continue;
                    }
                    foreach (self::spellings(substr($needle['text'], 0, $cut), $hyphenated) as $part) {
                        $from = $to - strlen($part);
                        if ($from < 0 || $from === $to || substr_compare($run['text'], $part, $from, $to - $from) !== 0) {
                            continue;
                        }
                        $rest = self::continuation($runs, $index, $end, $needle, $cut, $known);
                        if ($rest !== []) {
                            array_push($places, ...self::placesOf($run, $from, $to), ...$rest);
                        }
                    }
                }
            }
        }

        return $places;
    }

    /**
     * Wörter, in denen der Begriff ab $offset nach diesem Zeilenende weitergeht;
     * leer, wenn er es nirgends tut. Reicht eine Zeile nicht, läuft er über die
     * nächste hinaus.
     *
     * @param list<Run> $runs
     * @param Needle $needle
     * @param array<string, list<Place>> $known schon verfolgte Zeilenenden
     * @return list<Place>
     */
    private static function continuation(array $runs, int $index, int $end, array $needle, int $offset, array &$known): array {
        $key = "$index:$end:$offset";
        if (isset($known[$key])) {
            return $known[$key];
        }
        $places = [];
        $rest = substr($needle['text'], $offset);
        foreach (self::successors($runs, $index, $end) as [$next, $start]) {
            $run = $runs[$next];
            $from = $run['starts'][$start];
            if (substr_compare($run['text'], $rest, $from, strlen($rest)) === 0) {
                if (!self::hasMarkAt($run['text'], $from + strlen($rest))) {
                    array_push($places, ...self::placesOf($run, $from, $from + strlen($rest)));
                }
                continue;
            }
            foreach ($run['ends'] as $lineEnd => $hyphenated) {
                if ($lineEnd < $start) {
                    continue;
                }
                $to = $run['starts'][$lineEnd + 1];
                $whole = substr($run['text'], $from, $to - $from);
                if (strncmp($whole, $rest, max(1, strlen($whole) - 1)) !== 0) {
                    break;
                }
                foreach ($hyphenated ? $needle['hyphenCuts'] : $needle['cuts'] as $cut) {
                    if ($cut > $offset && in_array($whole, self::spellings(substr($needle['text'], $offset, $cut - $offset), $hyphenated), true)) {
                        $further = self::continuation($runs, $next, $lineEnd, $needle, $cut, $known);
                        if ($further !== []) {
                            array_push($places, ...self::placesOf($run, $from, $to), ...$further);
                        }
                    }
                }
            }
        }

        return $known[$key] = $places;
    }

    /**
     * Stellen, an denen es nach einem Zeilenende weitergehen kann.
     *
     * @param list<Run> $runs
     * @return list<array{0: int, 1: int}> Lesefolge, erstes Wort darin
     */
    private static function successors(array $runs, int $index, int $end): array {
        $run = $runs[$index];
        if ($run['view'] === null) {
            return $runs[$index + 1]['words'] !== [] && self::isNear($run['boxes'], $runs[$index + 1]['boxes']) ? [[$index + 1, 0]] : [];
        }

        $word = $run['boxes'][$end];
        $height = self::height($word);
        [$left, $right] = self::columnExtent($run['boxes'], $end, -1);
        $successors = [];
        $below = [];
        for ($next = $index + 1; isset($runs[$next]) && $runs[$next]['view'] === $run['view']; $next++) {
            $boxes = $runs[$next]['boxes'];
            if (self::outline($boxes)['y0'] > $word['y1'] + self::REACH * $height) {
                break;
            }
            foreach ($boxes as $start => $first) {
                if ($start > 0 && self::COLUMN_GAP * $height >= $first['x0'] - $boxes[$start - 1]['x1']) {
                    continue;
                }
                [$from, $to] = self::columnExtent($boxes, $start, 1);
                if ($run['ends'][$end] && $first['x0'] < $word['x1']) {
                    // Nach einem Trennstrich beginnt der Rest links davon, auch in einer schmaleren Spalte
                    $successors[] = [$next, $start];
                } elseif ($from < $right && $left < $to && $first['y0'] > ($word['y0'] + $word['y1']) / 2) {
                    $below[] = ['at' => [$next, $start], 'top' => $first['y0']];
                }
            }
        }
        $nearest = $below === [] ? 0.0 : min(array_column($below, 'top'));
        foreach ($below as $candidate) {
            if ($candidate['top'] <= $nearest + self::SAME_ROW * $height) {
                $successors[] = $candidate['at'];
            }
        }

        return $successors;
    }

    /**
     * Liegen zwei Zeilen höchstens {@see REACH} Zeilenhöhen auseinander? Die
     * Höhe ist die schmale Seite, denn die Zeile kann senkrecht stehen.
     *
     * @param list<Box> $row
     * @param list<Box> $next
     */
    private static function isNear(array $row, array $next): bool {
        [$a, $b] = [self::outline($row), self::outline($next)];
        $gap = max($b['x0'] - $a['x1'], $a['x0'] - $b['x1'], $b['y0'] - $a['y1'], $a['y0'] - $b['y1']);

        return $gap <= self::REACH * max(min($a['x1'] - $a['x0'], self::height($a)), min($b['x1'] - $b['x0'], self::height($b)));
    }

    /**
     * Breite der Spalte, die an diesem Wort endet ($step -1) oder beginnt ($step 1).
     *
     * @param list<Box> $boxes
     * @return array{0: float, 1: float}
     */
    private static function columnExtent(array $boxes, int $index, int $step): array {
        $word = $boxes[$index];
        $extent = [$word['x0'], $word['x1']];
        for ($index += $step; isset($boxes[$index]); $index += $step) {
            $gap = $step > 0 ? $boxes[$index]['x0'] - $extent[1] : $extent[0] - $boxes[$index]['x1'];
            if ($gap > self::COLUMN_BREAK * self::height($word)) {
                break;
            }
            $extent = [min($extent[0], $boxes[$index]['x0']), max($extent[1], $boxes[$index]['x1'])];
        }

        return $extent;
    }

    /**
     * Schreibweisen eines Teils vor der Trennung: Der Trennstrich steht
     * zusätzlich da oder ist der Bindestrich des Begriffs selbst
     * ("Muster-Mann"), den ein weicher Trennstrich ersetzen kann.
     *
     * @return list<string>
     */
    private static function spellings(string $part, bool $hyphenated): array {
        if (!$hyphenated) {
            return [$part];
        }

        return str_ends_with($part, '-') ? [$part, substr($part, 0, -1)] : [$part . '-', $part];
    }

    /**
     * Wörter, zu denen die Zeichen gehören.
     *
     * @param Run $run
     * @param int $from erstes Byte
     * @param int $to erstes Byte dahinter
     * @return list<Place>
     */
    private static function placesOf(array $run, int $from, int $to): array {
        $places = [];
        foreach ($run['words'] as $index => $place) {
            if ($run['starts'][$index + 1] > $from && $run['starts'][$index] < $to) {
                $places[] = $place;
            }
        }

        return $places;
    }

    /** Endet das Wort auf einen Trennstrich hinter einem Buchstaben? */
    private static function endsHyphenated(string $text): bool {
        return preg_match('/[\p{L}\p{M}][' . self::HYPHENS . ']$/u', $text) === 1;
    }

    /** Akzent, der zum Buchstaben davor gehört (U+0300 bis U+036F, wie isMarkCode() in scrub-lib.js) */
    private static function hasMarkAt(string $text, int $offset): bool {
        return preg_match('/\G[\x{300}-\x{36F}]/u', $text, $match, 0, $offset) === 1;
    }

    /**
     * @param list<Box> $boxes
     * @return Box
     */
    private static function outline(array $boxes): array {
        $outline = ['x0' => INF, 'y0' => INF, 'x1' => -INF, 'y1' => -INF];
        foreach ($boxes as $box) {
            $outline = ['x0' => min($outline['x0'], $box['x0']), 'y0' => min($outline['y0'], $box['y0']), 'x1' => max($outline['x1'], $box['x1']), 'y1' => max($outline['y1'], $box['y1'])];
        }

        return $outline;
    }

    /** @param Box $box */
    private static function height(array $box): float {
        return max(0.1, $box['y1'] - $box['y0']);
    }
}
