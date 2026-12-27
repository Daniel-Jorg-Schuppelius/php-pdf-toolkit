<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PagesProbe.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

/**
 * Handgeschriebene mehrseitige Probe-PDFs für die Seitenwerkzeuge: Seite n
 * trägt "Seite n sichtbar", Seite 2 zusätzlich {@see SECRET}. Je nach
 * gewünschtem Merkmal zeigen Lesezeichen, Strukturbaum, Verknüpfungen, Ziele,
 * Formularfelder ... auf die Seiten; alles, was zu Seite 2 gehört, trägt das
 * Wort VERTRAULICH. Ohne Werkzeug erzeugt, kein Kundenbeleg.
 *
 * Merkmale ({@see build()}):
 *  outline (je Seite ein Lesezeichen, Seite 2 mit einem Unterpunkt auf Seite 3),
 *  dests (benannte Ziele je Seite, Verknüpfung auf Seite 1 nennt das von Seite 2),
 *  links (je Seite eine Verknüpfung auf die nächste), struct (Strukturbaum samt
 *  ParentTree; ein Absatz läuft über Seite 1 und 2), form (ein Feld je Seite, eines
 *  mit Flächen auf Seite 1 und 2), xfa, note (Kommentar je Seite),
 *  shared-resources (alle Formen und Bilder in den geerbten Ressourcen),
 *  nested-tree (Seitenbaum mit Zwischenknoten), beads (Artikelfaden), openaction
 *  (öffnet auf Seite 2), untyped (Seiten ohne /Type)
 */
final class PagesProbe {
    public const SECRET = 'VERTRAULICH Gehalt 12345';

    public const MARK = 'VERTRAULICH';

    /** @var array<int, string> */
    private array $objects = [];

    private int $next = 1;

    /**
     * @param list<string> $features siehe Klassenkommentar
     */
    public static function build(string $path, array $features, int $pages = 3): string {
        $probe = new self;
        file_put_contents($path, $probe->document(array_flip($features), $pages));

        return $path;
    }

    /**
     * Schreibt eine PDF aus fertigen Objekten; Objekt 1 ist der Katalog.
     *
     * @param array<int, string> $objects Objektnummer -> Inhalt; Ströme über {@see stream()}
     */
    public static function write(string $path, array $objects): string {
        $probe = new self;
        $probe->objects = $objects;
        $probe->next = max(0, ...array_keys($objects)) + 1;
        file_put_contents($path, $probe->file(1));

        return $path;
    }

    /**
     * Zwei Seiten mit gemeinsamen Ressourcen, deren Formen nur aus Ziffern
     * bestehende Namen tragen (kommt bei Scannern und Druckertreibern vor).
     * Ältere MuPDF-Skripte finden solche Einträge nicht über ihren Namen.
     */
    public static function digitNames(string $path): string {
        $form = static fn (string $text): string => self::stream('/Type /XObject /Subtype /Form /BBox [0 0 300 40] /Resources << /Font << /F1 5 0 R >> >>', "BT /F1 12 Tf 5 5 Td ($text) Tj ET");

        return self::write($path, [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 /MediaBox [0 0 600 800] /Resources 10 0 R >>',
            3 => '<< /Type /Page /Parent 2 0 R /Contents 6 0 R >>',
            4 => '<< /Type /Page /Parent 2 0 R /Contents 7 0 R >>',
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            6 => self::stream('', 'q 1 0 0 1 50 700 cm /00000014 Do Q q 1 0 0 1 50 100 cm /00000014 Do Q'),
            7 => self::stream('', 'q 1 0 0 1 50 700 cm /00000015 Do Q'),
            8 => $form('Bild eins'),
            9 => $form('Bild zwei'),
            10 => '<< /Font << /F1 5 0 R >> /XObject << /00000014 8 0 R /00000015 9 0 R >> >>',
        ]);
    }

    /** Dieselbe Datei mit Objektströmen, sofern qpdf da ist; sonst null */
    public static function withObjectStreams(string $pdf, string $output): ?string {
        shell_exec(sprintf('qpdf --object-streams=generate --compress-streams=y %s %s 2>&1', escapeshellarg($pdf), escapeshellarg($output)));

        return is_file($output) ? $output : null;
    }

    /**
     * Steht der Text irgendwo in der Datei? Gesucht wird ohne PDF-Werkzeug in
     * den rohen Bytes und in jedem entpackten Strom (damit auch in
     * Objektströmen), als Bytes, in UTF-16BE und als Hex-Zeichenkette - ein
     * Objekt, auf das nichts mehr zeigt, zählt mit.
     */
    public static function carries(string $pdf, string $text = self::MARK): bool {
        $haystack = self::everything($pdf);
        $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
        foreach ([$text, $utf16] as $needle) {
            if (stripos($haystack, $needle) !== false || stripos($haystack, bin2hex($needle)) !== false) {
                return true;
            }
        }

        return false;
    }

    /** Rohe Bytes und alle entpackten Flate-Ströme der Datei */
    public static function everything(string $pdf): string {
        $raw = (string) file_get_contents($pdf);
        $all = $raw;
        $offset = 0;
        while (preg_match('/stream\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $m[0][1] + strlen($m[0][0]);
            $offset = $start;
            if (substr($raw, $m[0][1] - 3, 3) === 'end') {
                continue;
            }
            $end = strpos($raw, 'endstream', $start);
            $inflater = inflate_init(ZLIB_ENCODING_DEFLATE);
            $data = $inflater === false ? false : @inflate_add($inflater, substr($raw, $start, ($end === false ? strlen($raw) : $end) - $start));
            $all .= $data === false ? '' : "\n" . $data;
        }

        return $all;
    }

    /** Zahl der Seitenobjekte in der Datei, die nicht im Seitenbaum stehen */
    public static function strayPages(string $pdf): int {
        $dump = (string) shell_exec(sprintf('mutool show %s grep 2>/dev/null', escapeshellarg($pdf)));

        return preg_match_all('#/Type\s*/Page\b(?!s)#', $dump) - PdfProbe::pageCount($pdf);
    }

    private function add(string $body): int {
        $number = $this->next++;
        $this->objects[$number] = $body;

        return $number;
    }

    private function reserve(): int {
        return $this->next++;
    }

    public static function stream(string $dict, string $data): string {
        return sprintf("<< %s /Length %d >>\nstream\n%s\nendstream", $dict, strlen($data), $data);
    }

    /** "VERTRAULICH ..." für alles, was zu Seite 2 gehört */
    private static function label(string $what, int $page): string {
        return $page === 2 ? self::MARK . " $what" : "$what $page";
    }

    /**
     * @param array<string, int> $with
     */
    private function document(array $with, int $count): string {
        $has = static fn (string $feature): bool => isset($with[$feature]);
        $catalogId = $this->reserve();
        $treeId = $this->reserve();
        $fontId = $this->add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
        $pageIds = [];
        for ($p = 1; $p <= $count; $p++) {
            $pageIds[$p] = $this->reserve();
        }
        $catalog = ['/Type /Catalog', "/Pages $treeId 0 R"];
        $annots = array_fill(1, $count, []);
        $extra = array_fill(1, $count, []);
        $content = [];
        for ($p = 1; $p <= $count; $p++) {
            $content[$p] = sprintf("BT /F1 18 Tf 1 0 0 1 72 760 Tm (Seite %d sichtbar) Tj ET\n", $p);
            if ($p === 2) {
                $content[$p] .= sprintf("BT /F1 18 Tf 1 0 0 1 72 700 Tm (%s) Tj ET\n", self::SECRET);
            }
        }
        $resources = "/Font << /F1 $fontId 0 R >>";

        if ($has('shared-resources')) {
            $forms = [];
            for ($p = 1; $p <= $count; $p++) {
                $id = $this->add(self::stream(
                    "/Type /XObject /Subtype /Form /BBox [0 0 400 40] /Resources << /Font << /F1 $fontId 0 R >> >>",
                    sprintf('BT /F1 14 Tf 1 0 0 1 2 10 Tm (%s) Tj ET', self::label('Stempel', $p)),
                ));
                $forms[] = "/Fm$p $id 0 R";
                $content[$p] .= "q 1 0 0 1 72 600 cm /Fm$p Do Q\n";
            }
            $logo = $this->add(self::stream("/Type /XObject /Subtype /Form /BBox [0 0 200 40] /Resources << /Font << /F1 $fontId 0 R >> >>", 'BT /F1 14 Tf 1 0 0 1 2 10 Tm (Briefkopf) Tj ET'));
            $forms[] = "/Logo $logo 0 R";
            for ($p = 1; $p <= $count; $p++) {
                $content[$p] .= "q 1 0 0 1 72 800 cm /Logo Do Q\n";
            }
            $resources .= ' /XObject << ' . implode(' ', $forms) . ' >>';
        }
        if ($has('outline')) {
            $rootId = $this->reserve();
            $items = [];
            for ($p = 1; $p <= $count; $p++) {
                $items[$p] = $this->reserve();
            }
            $childId = $count >= 3 ? $this->reserve() : 0;
            for ($p = 1; $p <= $count; $p++) {
                $kids = $p === 2 && $childId > 0 ? " /First $childId 0 R /Last $childId 0 R /Count 1" : '';
                $this->objects[$items[$p]] = sprintf(
                    '<< /Title (%s) /Parent %d 0 R%s%s /Dest [%d 0 R /XYZ 0 842 0]%s >>',
                    self::label('Kapitel', $p),
                    $rootId,
                    isset($items[$p - 1]) ? " /Prev {$items[$p - 1]} 0 R" : '',
                    isset($items[$p + 1]) ? " /Next {$items[$p + 1]} 0 R" : '',
                    $pageIds[$p],
                    $kids,
                );
            }
            if ($childId > 0) {
                $this->objects[$childId] = "<< /Title (Unterpunkt) /Parent {$items[2]} 0 R /A << /S /GoTo /D [{$pageIds[3]} 0 R /Fit] >> >>";
            }
            $this->objects[$rootId] = sprintf('<< /Type /Outlines /First %d 0 R /Last %d 0 R /Count %d >>', $items[1], $items[$count], $count + ($childId > 0 ? 1 : 0));
            $catalog[] = "/Outlines $rootId 0 R /PageMode /UseOutlines";
        }
        if ($has('links')) {
            for ($p = 1; $p <= $count; $p++) {
                $target = $pageIds[$p % $count + 1];
                $annots[$p][] = $this->add(sprintf(
                    '<< /Type /Annot /Subtype /Link /Rect [72 %d 200 %d] /Border [0 0 0] /P %d 0 R /Contents (%s) /A << /S /GoTo /D [%d 0 R /Fit] >> >>',
                    500,
                    520,
                    $pageIds[$p],
                    $p % $count + 1 === 2 ? self::MARK . ' siehe dort' : 'weiter',
                    $target,
                ));
            }
        }
        if ($has('dests')) {
            $names = [];
            for ($p = 1; $p <= $count; $p++) {
                $names[] = sprintf('(%s) << /D [%d 0 R /Fit] >>', self::label('Ziel', $p), $pageIds[$p]);
            }
            sort($names);
            $catalog[] = '/Names << /Dests << /Names [' . implode(' ', $names) . '] >> >>';
            $annots[1][] = $this->add(sprintf('<< /Type /Annot /Subtype /Link /Rect [72 470 200 490] /Border [0 0 0] /Dest (%s) >>', self::label('Ziel', 2)));
            $annots[1][] = $this->add(sprintf('<< /Type /Annot /Subtype /Link /Rect [72 440 200 460] /Border [0 0 0] /Dest (%s) >>', self::label('Ziel', $count)));
        }
        if ($has('note')) {
            for ($p = 1; $p <= $count; $p++) {
                $noteId = $this->reserve();
                $popupId = $this->add("<< /Type /Annot /Subtype /Popup /Rect [300 400 500 500] /Parent $noteId 0 R >>");
                $this->objects[$noteId] = sprintf('<< /Type /Annot /Subtype /Text /Rect [400 300 420 320] /P %d 0 R /Contents (%s) /T (Pruefer) /Popup %d 0 R >>', $pageIds[$p], self::label('Notiz', $p), $popupId);
                $annots[$p][] = $noteId;
                $annots[$p][] = $popupId;
            }
        }
        $acro = [];
        if ($has('form')) {
            $fields = [];
            $appearance = fn (string $text): int => $this->add(self::stream(
                "/Type /XObject /Subtype /Form /BBox [0 0 250 30] /Resources << /Font << /F1 $fontId 0 R >> >>",
                sprintf('BT /F1 12 Tf 1 0 0 1 2 10 Tm (%s) Tj ET', $text),
            ));
            for ($p = 1; $p <= $count; $p++) {
                $fieldId = $this->add(sprintf(
                    '<< /Type /Annot /Subtype /Widget /FT /Tx /T (feld%1$d) /V (%2$s) /DA (/F1 12 Tf 0 g) /Rect [50 250 300 280] /P %3$d 0 R /F 4 /AP << /N %4$d 0 R >> >>',
                    $p,
                    self::label('Eintrag', $p),
                    $pageIds[$p],
                    $appearance(self::label('Eintrag', $p)),
                ));
                $annots[$p][] = $fieldId;
                $fields[] = "$fieldId 0 R";
            }
            $parentId = $this->reserve();
            $widgets = [];
            foreach ([1, 2] as $p) {
                $widgets[$p] = $this->add(sprintf('<< /Type /Annot /Subtype /Widget /Parent %d 0 R /Rect [50 200 300 230] /P %d 0 R /F 4 /AP << /N %d 0 R >> >>', $parentId, $pageIds[$p], $appearance('Kunde beide')));
                $annots[$p][] = $widgets[$p];
            }
            $this->objects[$parentId] = sprintf('<< /FT /Tx /T (beide) /V (Kunde beide) /DA (/F1 12 Tf 0 g) /Kids [%d 0 R %d 0 R] >>', $widgets[1], $widgets[2]);
            $fields[] = "$parentId 0 R";
            $acro[] = '/Fields [' . implode(' ', $fields) . "] /CO [{$fields[1]} {$fields[0]}] /DA (/F1 12 Tf 0 g) /DR << /Font << /F1 $fontId 0 R >> >>";
        }
        if ($has('xfa')) {
            $xfaId = $this->add(self::stream('', '<xfa:datasets xmlns:xfa="http://www.xfa.org/schema/xfa-data/1.0/"><feld2>' . self::MARK . ' Eintrag</feld2></xfa:datasets>'));
            $acro[] = ($has('form') ? '' : '/Fields [] ') . "/XFA $xfaId 0 R";
        }
        if ($acro !== []) {
            $catalog[] = '/AcroForm << ' . implode(' ', $acro) . ' >>';
        }
        if ($has('struct')) {
            $treeRoot = $this->reserve();
            $docElem = $this->reserve();
            $parents = $this->reserve();
            $kids = [];
            $nums = [];
            $spanId = $this->reserve();
            for ($p = 1; $p <= $count; $p++) {
                $content[$p] = "/P << /MCID 0 >> BDC\n" . $content[$p] . "EMC\n" . ($p <= 2 ? "/P << /MCID 1 >> BDC BT /F1 10 Tf 1 0 0 1 72 100 Tm (Absatz) Tj ET EMC\n" : '');
                $elemId = $this->reserve();
                $objr = '';
                if ($annots[$p] !== []) {
                    $objr = " << /Type /OBJR /Pg {$pageIds[$p]} 0 R /Obj {$annots[$p][0]} 0 R >>";
                }
                $this->objects[$elemId] = sprintf('<< /Type /StructElem /S /P /P %d 0 R /Pg %d 0 R /K [0%s] /ActualText (%s) /ID (id%d) >>', $docElem, $pageIds[$p], $objr, self::label('Wortlaut', $p), $p);
                $kids[] = "$elemId 0 R";
                $extra[$p][] = '/StructParents ' . ($p - 1);
                $nums[] = sprintf('%d [%d 0 R%s]', $p - 1, $elemId, $p <= 2 ? " $spanId 0 R" : '');
            }
            // Ein Absatz über Seite 1 und 2; sein Wortlaut nennt den Teil von Seite 2 mit
            $this->objects[$spanId] = sprintf('<< /Type /StructElem /S /P /P %d 0 R /Pg %d 0 R /K [1 << /Type /MCR /Pg %d 0 R /MCID 1 >>] /ActualText (Absatz %s) >>', $docElem, $pageIds[1], $pageIds[2], self::MARK);
            $kids[] = "$spanId 0 R";
            $this->objects[$docElem] = sprintf('<< /Type /StructElem /S /Document /P %d 0 R /K [%s] >>', $treeRoot, implode(' ', $kids));
            $this->objects[$parents] = '<< /Nums [' . implode(' ', $nums) . '] >>';
            $this->objects[$treeRoot] = sprintf('<< /Type /StructTreeRoot /K %d 0 R /ParentTree %d 0 R /ParentTreeNextKey %d /IDTree << /Names [(id1) %s (id2) %s] >> >>', $docElem, $parents, $count, $kids[0], $kids[1]);
            $catalog[] = "/StructTreeRoot $treeRoot 0 R /MarkInfo << /Marked true >>";
        }
        if ($has('beads')) {
            $threadId = $this->reserve();
            $beads = [];
            for ($p = 1; $p <= $count; $p++) {
                $beads[$p] = $this->reserve();
            }
            for ($p = 1; $p <= $count; $p++) {
                $this->objects[$beads[$p]] = sprintf('<< /Type /Bead /T %d 0 R /P %d 0 R /R [50 50 500 800] /N %d 0 R /V %d 0 R >>', $threadId, $pageIds[$p], $beads[$p % $count + 1], $beads[($p + $count - 2) % $count + 1]);
                $extra[$p][] = "/B [{$beads[$p]} 0 R]";
            }
            $this->objects[$threadId] = "<< /Type /Thread /F {$beads[1]} 0 R /I << /Title (" . self::MARK . ' Artikel) >> >>';
            $catalog[] = "/Threads [$threadId 0 R]";
        }
        if ($has('openaction')) {
            $catalog[] = "/OpenAction [{$pageIds[2]} 0 R /Fit]";
        }

        $nested = $has('nested-tree');
        $groups = $nested ? array_chunk(range(1, $count), 2) : [range(1, $count)];
        $nodeIds = [];
        foreach ($groups as $group) {
            $nodeId = $nested ? $this->reserve() : $treeId;
            $nodeIds[] = "$nodeId 0 R";
            foreach ($group as $p) {
                $contentId = $this->add(self::stream('', $content[$p]));
                $this->objects[$pageIds[$p]] = sprintf(
                    '<< %s/Parent %d 0 R /Contents %d 0 R%s%s >>',
                    $has('untyped') ? '' : '/Type /Page ',
                    $nodeId,
                    $contentId,
                    $annots[$p] === [] ? '' : ' /Annots [' . implode(' ', array_map(static fn (int $id): string => "$id 0 R", $annots[$p])) . ']',
                    $extra[$p] === [] ? '' : ' ' . implode(' ', $extra[$p]),
                );
            }
            if ($nested) {
                $this->objects[$nodeId] = sprintf('<< /Type /Pages /Parent %d 0 R /Kids [%s] /Count %d /Rotate 0 >>', $treeId, implode(' ', array_map(fn (int $p): string => $pageIds[$p] . ' 0 R', $group)), count($group));
            }
        }
        $this->objects[$treeId] = sprintf(
            '<< /Type /Pages /Kids [%s] /Count %d /MediaBox [0 0 595 842] /Resources << %s >> >>',
            implode(' ', $nested ? $nodeIds : array_map(static fn (int $id): string => "$id 0 R", $pageIds)),
            $count,
            $resources,
        );
        $this->objects[$catalogId] = '<< ' . implode(' ', $catalog) . ' >>';

        return $this->file($catalogId);
    }

    private function file(int $catalogId): string {
        ksort($this->objects);
        $pdf = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($this->objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "$number 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= sprintf("xref\n0 %d\n0000000000 65535 f \n", $this->next);
        for ($number = 1; $number < $this->next; $number++) {
            $pdf .= isset($offsets[$number]) ? sprintf("%010d 00000 n \n", $offsets[$number]) : "0000000000 00000 f \n";
        }

        return $pdf . sprintf("trailer\n<< /Size %d /Root %d 0 R >>\nstartxref\n%d\n%%%%EOF\n", $this->next, $catalogId, $xref);
    }
}
