<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PdfToolNote.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Enums;

/**
 * Hinweise der PDF-Werkzeuge: Das Ergebnis liegt vor, aber etwas daran ist
 * anders, als der Aufruf erwarten lässt. Die Helfer liefern sie über einen
 * optionalen Referenzparameter ($notes); die MuPDF-Skripte melden sie als
 * Zeile "note <kennung>".
 */
enum PdfToolNote: string {
    /** Entfernte Seiten teilten sich Ressourcen mit verbliebenen, die sich nicht prüfen ließen */
    case SharedResources = 'shared-resources';

    /** Abgeschnittener Inhalt steht unsichtbar noch in der Datei */
    case CutContentRemains = 'cut-content-remains';

    /** Die Quelle ist schadhaft: Seiteninhalt fehlte schon oder ging beim Lesen verloren */
    case DamagedSource = 'damaged-source';

    /** Die Quelle ließ sich erst lesen, nachdem Ghostscript sie neu geschrieben hatte */
    case SourceRewritten = 'source-rewritten';

    /** Formularfelder, Stempel und Kommentare stehen jetzt fest im Seiteninhalt */
    case AnnotationsFlattened = 'annotations-flattened';

    /** Formularfelder, Stempel oder Kommentare fehlen im Ergebnis */
    case AnnotationsLost = 'annotations-lost';

    /** Inhalte ausgeblendeter Ebenen sind nicht mehr in der Datei */
    case HiddenLayersRemoved = 'hidden-layers-removed';

    /** Der Stempeltext enthält Zeichen, die die Stempelschrift nicht kennt */
    case CharactersReplaced = 'characters-replaced';

    /** Der Quelle fehlen eingebettete Schriften; die Kennzeichnung als PDF/A trifft dann nicht zu */
    case FontsNotEmbedded = 'fonts-not-embedded';

    public function description(): string {
        return match ($this) {
            self::SharedResources => 'Bilder und Formen entfernter Seiten können noch in der Datei stehen: Sie teilten sich ihre Ressourcen mit verbliebenen Seiten, und deren Inhalt war nicht auswertbar.',
            self::CutContentRemains => 'Abgeschnittener Inhalt ist nur ausgeblendet und kann noch in der Datei stehen. Wer die Datei bearbeitet, kann ihn wieder sichtbar machen.',
            self::DamagedSource => 'Die Datei ist beschädigt (zum Beispiel nicht vollständig heruntergeladen): Auf einzelnen Seiten können Inhalte fehlen. Bitte mit dem Original vergleichen.',
            self::SourceRewritten => 'Die Datei ließ sich erst nach einem Neuschreiben verarbeiten; Formularfelder, Ebenen oder Anhänge können dabei verloren gegangen sein.',
            self::AnnotationsFlattened => 'Ausgefüllte Formularfelder, Stempel und Kommentare stehen jetzt fest auf der Seite und lassen sich nicht mehr ändern.',
            self::AnnotationsLost => 'Formularfelder, Stempel oder Kommentare der Quelle ließen sich nicht übernehmen. Bitte mit dem Original vergleichen.',
            self::HiddenLayersRemoved => 'Ausgeblendete Ebenen der Quelle wurden nicht übernommen.',
            self::CharactersReplaced => 'Einige Zeichen des Texts kennt die Stempelschrift nicht, auf der Seite steht dort ein Fragezeichen.',
            self::FontsNotEmbedded => 'Der Quelle fehlen eingebettete Schriften. Das Ergebnis ist als PDF/A gekennzeichnet, erfüllt die Norm aber nicht, und Prüfprogramme können es ablehnen.',
        };
    }
}
