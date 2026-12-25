// Anmerkungen und Ebenen fuer Werkzeuge, die nur den Seiteninhalt uebernehmen
// (nach lib.js, scrub-lib.js und tree-lib.js laden).
//
// Formularfelder, Stempel und Kommentare stehen nicht im Inhalt einer Seite,
// sondern daneben (/Annots); ob eine Ebene sichtbar ist, steht am Dokument
// (/OCProperties). Wer eine Seite als Form einbettet oder allein herausloest,
// verliert beides: Ausgefuellte Felder fehlen, Ausgeblendetes erscheint
// (Nachscan 25.12.2026 N6-05, N6-11).
// - burnAnnots() legt die sichtbaren Erscheinungsbilder in den Seiteninhalt.
// - prepareContent() entfernt vorher Ausgeblendetes und meldet beides.

// Ausgeblendet (2) oder nicht in der Ansicht (32)
var ANNOT_UNSEEN = 2 | 32;

// Zeigt selbst nichts (Popup) oder nur einen Rahmen um den Text darunter (Link)
var ANNOT_PLAIN = { Popup: 1, Link: 1 };

function annotList(page) {
    var annots = page.get("Annots");
    var list = [];
    if (isMissing(annots) || !annots.isArray()) return list;
    for (var i = 0; i < annots.length; i++) {
        var annot = annots.get(i);
        if (!isMissing(annot) && annot.isDictionary()) list.push(annot);
    }
    return list;
}

function annotFlags(annot) {
    var flags = annot.get("F");
    return isMissing(flags) ? 0 : flags.valueOf();
}

// Erscheinungsbild in der Ansicht: der Strom unter AP/N oder der des
// Zustands (AS); null = keines
function normalAppearance(annot) {
    var ap = annot.get("AP");
    var normal = isMissing(ap) || !ap.isDictionary() ? null : ap.get("N");
    if (isMissing(normal)) return null;
    if (normal.isStream()) return normal;
    var state = namedEntries(normal)[nameOf(annot.get("AS"))];
    return isMissing(state) || !state.isStream() ? null : state;
}

// Muesste ohne Erscheinungsbild etwas zu sehen sein? Felder nur mit Wert:
// leere, Schaltflaechen und unsichtbare Unterschriften zeigen nichts.
function wantsAppearance(annot) {
    if (nameOf(annot.get("Subtype")) !== "Widget") return true;
    var ap = annot.get("AP");
    // Eine Zustandsliste ohne den gewaehlten Zustand: nicht angekreuzt
    if (!isMissing(ap) && ap.isDictionary() && !isMissing(ap.get("N"))) return false;
    var type = nameOf(lookup(annot, "FT"));
    if (type === "Sig") return false;
    if (type === "Btn") {
        var state = nameOf(annot.get("AS"));
        return state !== "" && state !== "Off";
    }
    var value = lookup(annot, "V");
    return !isMissing(value) && !(value.isString() && value.asString() === "");
}

function isSeen(annot, hidden) {
    if (ANNOT_PLAIN[nameOf(annot.get("Subtype"))]) return false;
    if ((annotFlags(annot) & ANNOT_UNSEEN) !== 0) return false;
    if (contentHidden(annot.get("OC"), hidden)) return false;
    var rect = toRect(annot.get("Rect"));
    return rect !== null && rect[2] - rect[0] > 0 && rect[3] - rect[1] > 0;
}

// Sichtbare Anmerkungen einer Seite
function seenAnnots(page, hidden) {
    var list = annotList(page);
    var seen = [];
    for (var i = 0; i < list.length; i++) if (isSeen(list[i], hidden)) seen.push(list[i]);
    return seen;
}

// Setzt den Wert eines Felds neu, damit MuPDF es zeichnet; 1.19 und 1.21 tun
// das nur, wenn er sich dabei aendert
function rewriteValue(widget, setter) {
    var value = widget.getValue();
    widget[setter](value + " ");
    widget[setter](value);
}

// Laesst MuPDF fehlende Erscheinungsbilder zeichnen (Programme, die Felder
// fuellen und das Zeichnen dem Betrachter ueberlassen). Vorhandene bleiben. Die
// JS-Objekte haben kein Gegenstueck zum PDF-Objekt: gleiche Reihenfolge und
// gleiche Anzahl, sonst bleibt es, wie es ist.
function drawMissing(doc, index, page) {
    var widgets = [];
    var others = [];
    var list = annotList(page);
    for (var i = 0; i < list.length; i++) {
        var type = nameOf(list[i].get("Subtype"));
        if (type === "Widget") widgets.push(list[i]);
        else if (!ANNOT_PLAIN[type]) others.push(list[i]);
    }
    function missing(annot) {
        return normalAppearance(annot) === null && wantsAppearance(annot);
    }
    try {
        var view = doc.loadPage(index);
        var viewWidgets = view.getWidgets();
        var viewOthers = view.getAnnotations();
        var w;
        if (viewWidgets.length === widgets.length) {
            for (w = 0; w < widgets.length; w++) {
                if (!missing(widgets[w])) continue;
                var kind = nameOf(lookup(widgets[w], "FT"));
                // Ein Kaestchen ohne Erscheinungsbild kann nur 1.17 zeichnen; ein Umschalten
                // naehme den anderen Versionen auch den Haken
                if (kind === "Btn") continue;
                rewriteValue(viewWidgets[w], kind === "Ch" ? "setChoiceValue" : "setTextValue");
                viewWidgets[w].update();
            }
        }
        if (viewOthers.length === others.length) {
            for (w = 0; w < others.length; w++) {
                if (!missing(others[w])) continue;
                viewOthers[w].setFlags(viewOthers[w].getFlags());
                viewOthers[w].update();
            }
        }
    } catch (e) {
        // Was danach noch fehlt, meldet burnAnnots()
        return;
    }
}

// Lage eines Erscheinungsbilds auf der Seite (PDF 32000-1, 12.5.5): Der
// umschliessende Rahmen von Matrix x BBox wird auf Rect abgebildet. Die
// Matrix der Form ist eingerechnet.
function appearanceMatrix(appearance, rect) {
    var box = toRect(appearance.get("BBox"));
    if (box === null) return null;
    var own = formMatrix(appearance);
    var xs = [], ys = [];
    for (var c = 0; c < 4; c++) {
        var x = box[c & 1 ? 2 : 0], y = box[c & 2 ? 3 : 1];
        xs.push(own[0] * x + own[2] * y + own[4]);
        ys.push(own[1] * x + own[3] * y + own[5]);
    }
    var x0 = Math.min.apply(null, xs), x1 = Math.max.apply(null, xs);
    var y0 = Math.min.apply(null, ys), y1 = Math.max.apply(null, ys);
    if (!(x1 > x0) || !(y1 > y0)) return null;
    var sx = (rect[2] - rect[0]) / (x1 - x0), sy = (rect[3] - rect[1]) / (y1 - y0);
    return multiply(own, [sx, 0, 0, sy, rect[0] - x0 * sx, rect[1] - y0 * sy]);
}

// Legt die sichtbaren Anmerkungen einer Seite in ihren Inhalt und nimmt die
// Liste von der Seite. Liefert { burned, lost }; lost zaehlt sichtbare ohne
// brauchbares Erscheinungsbild.
function burnAnnots(doc, index, page, hidden) {
    var result = { burned: 0, lost: 0 };
    var seen = seenAnnots(page, hidden);
    var i;
    for (i = 0; i < seen.length; i++) {
        if (normalAppearance(seen[i]) === null && wantsAppearance(seen[i])) {
            drawMissing(doc, index, page);
            break;
        }
    }
    var ops = "";
    for (i = 0; i < seen.length; i++) {
        var appearance = normalAppearance(seen[i]);
        if (appearance === null) {
            if (wantsAppearance(seen[i])) result.lost++;
            continue;
        }
        var matrix = appearanceMatrix(appearance, toRect(seen[i].get("Rect")));
        if (matrix === null) continue; // Rahmen ohne Flaeche: nichts zu sehen
        var resources = appearance.get("Resources");
        if (isMissing(resources) && nameOf(seen[i].get("Subtype")) === "Widget") {
            // Ein Feld ohne eigene Ressourcen nimmt die des Formulars
            var form = doc.getTrailer().get("Root").get("AcroForm");
            resources = isMissing(form) || !form.isDictionary() ? null : form.get("DR");
        }
        // Als Kopie ohne Matrix, denn mehrere Anmerkungen teilen sich oft ein
        // Erscheinungsbild; und MuPDF uebersieht beim Zuschneiden bis 1.25 die
        // Matrix einer Form und nimmt sie dann ganz heraus
        try {
            appearance = formCopy(doc, appearance, appearance.readStream(), isMissing(resources) ? null : resources);
        } catch (e) {
            result.lost++; // beschaedigter Strom
            continue;
        }
        appearance.put("Subtype", doc.newName("Form"));
        appearance.delete("Matrix");
        var name = pageResource(doc, page, "XObject", "CKAnnot", appearance);
        ops += "q " + matrix.map(decimal).join(" ") + " cm /" + name + " Do Q\n";
        result.burned++;
    }
    if (result.burned > 0) appendContent(doc, page, ops);
    if (hasKey(page, "Annots")) page.delete("Annots");
    return result;
}

// Bringt die sichtbaren Anmerkungen der Seiten in den Inhalt und gibt die
// Hinweise dazu aus. pages sind alle Seiten in ihrer Reihenfolge, wanted(index)
// waehlt aus (ohne: alle). Liefert, ob sich etwas geaendert hat.
function flattenPages(doc, root, pages, wanted) {
    var hidden = hiddenLayers(root);
    var burned = 0, lost = 0;
    for (var p = 0; p < pages.length; p++) {
        if (wanted && !wanted(p)) continue;
        var result = burnAnnots(doc, p, pages[p], hidden);
        burned += result.burned;
        lost += result.lost;
    }
    if (burned > 0) print("note annotations-flattened");
    if (lost > 0) print("note annotations-lost");
    return burned > 0;
}

// Bereitet ein Dokument fuer ein Werkzeug vor, das nur den Inhalt der Seiten
// uebernimmt: Ausgeblendete Ebenen fallen weg, Anmerkungen kommen in den Inhalt.
function prepareContent(doc, root, pages) {
    var changed = removeHiddenLayers(doc, root) > 0;
    if (changed) print("note hidden-layers-removed");
    return flattenPages(doc, root, pages) || changed;
}
