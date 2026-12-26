// Bereiche einer PDF schwaerzen: Text und Bildpixel unter dem Rechteck
// werden entfernt, nicht nur ueberdeckt (Redact-Anmerkung + applyRedactions).
// Mit Suchbegriffen verschwindet der Begriff aus dem GANZEN Dokument, nicht
// nur aus dem Seiteninhalt (Scan 03.12.2026 S4-01, Entscheidung E-1).
//
// Aufruf (mutool run):
//   pdf-redact.js <lib.js> <eingabe> <ausgabe> <datei>
//
// Die Datei traegt je Zeile
//   Seite<TAB>x0<TAB>y0<TAB>x1<TAB>y1   Rechteck in Punkten (1/72 Zoll) im
//       Seitenraum der Anzeige: Ursprung oben links in der CropBox, y nach
//       unten, Drehung der Seite bereits angewandt, UserUnit nicht - so wie
//       PDFRedactHelper::findText die Fundstellen liefert. Seite 1-basiert.
//   term<TAB>Begriff                    Suchbegriff (beliebig viele Zeilen)
//   pages<TAB>1,2,5                     Seiten, auf denen Inhalt und
//       Anmerkungen bereinigt werden; ohne die Zeile alle
//   report<TAB>Pfad                     dorthin schreibt das Skript seinen
//       Bericht als JSON
//
// Immer, auch ohne Begriff:
// - Inhalte ausgeblendeter Ebenen (Optional Content) werden entfernt - sie
//   liegen unter dem Balken, ohne dass die Suche sie sieht.
// - Seitenminiaturen (/Thumb) und private Anwendungsdaten (/PieceInfo) fallen
//   weg: beide koennen die Seite zeigen, wie sie vor dem Schwaerzen war.
//
// Mit Begriffen (verglichen ohne Gross-/Kleinschreibung, Leerraum und
// Trennstriche zwischen Buchstaben, zusammengesetzt wie zerlegt geschrieben,
// in PDFDocEncoding, UTF-16 und UTF-8):
// - Info-Eintraege mit Treffer und die XMP-Metadaten mit Treffer
// - Anmerkungen der gewaehlten Seiten mit Treffer (Text, Rich Text, Autor,
//   Popup, Link-Ziel, Erscheinungsbild) samt Antworten; Formularfelder mit
//   Treffer (Wert, Vorgabe, Name, Tooltip) samt ihren Feldflaechen; XFA
// - benannte Ziele, JavaScript-Namen und andere Namensbaum-Eintraege mit Treffer
// - eingebettete Dateien: Treffer im Namen, in der Beschreibung oder im
//   Inhalt (Text/XML, entpackt). Ein Inhalt, der sich nicht als Text lesen
//   laesst (PDF, Bild, Archiv), zaehlt vorsichtshalber wie ein Treffer. Der
//   Anhang verschwindet samt Verweisen (Names/EmbeddedFiles, /AF,
//   Dateianhang-Anmerkung). War es die Rechnungsdatei einer E-Rechnung
//   (ZUGFeRD, Factur-X), gehen auch die XMP-Metadaten: Die Datei darf sich
//   nicht weiter als E-Rechnung ausweisen.
// - jede uebrige Zeichenkette mit Treffer (Lesezeichen, Strukturbaum mit
//   ActualText/Alt, Ebenennamen, Seitenbeschriftungen ...) wird durch "***"
//   ersetzt; Ziele und Skripte fallen weg.
// Der Bericht nennt unter "places", wo der Begriff ausserhalb des
// Seiteninhalts stand (info, xmp, outline, annotations, form, ...).
//
// E-Rechnung (ZUGFeRD, Factur-X, XRechnung): Wird ueberhaupt etwas
// geschwaerzt (ein Rechteck oder ein Treffer im Dokument), faellt die
// eingebettete Rechnungsdatei IMMER heraus, auch ohne Treffer darin, samt
// Verweisen und der XMP-Kennzeichnung (Entscheidung Daniel 03.12.2026): Sie
// traegt Betraege, Namen und Konten in eigener Schreibweise ("1234.56" statt
// "1.234,56"), die keine Suche sicher findet.
//
// Bleibt der Begriff an einer Stelle, die sich nicht entfernen laesst (Text
// im Seiteninhalt ausserhalb der Rechtecke, unbekannter Strom), lehnt das
// Skript ab - es entsteht keine Ausgabe.
//
// Ebenso, wenn unter einem Rechteck Text stehen bleibt (auch ohne Begriff) oder ein
// Bild in einem Fuellmuster oder in der Maske eines Grafikzustands liegt: Beides
// schwaerzt MuPDF nicht (redact-lib.js). Schraffuren aus winzigen Bildern zaehlen
// nicht.
//
// Gespeichert wird als neue Datei ohne Nachtrag, unbenutzte Objekte fallen
// weg. Bilder: nur die Pixel unter dem Rechteck werden geschwaerzt (Methode 2; mit
// Maske in 1.19 einzeln, eraseMaskedImages() in redact-lib.js), Vektorgrafik bleibt
// (MuPDF kennt dafuer erst ab 1.24 eine Methode).
//
// Mit Begriffen darf die Datei ohne Rechteck kommen: Der Begriff steht dann
// nur ausserhalb des Seitentexts (Metadaten, Lesezeichen, Anhang ...). Steht
// er doch im Seiteninhalt, lehnt das Skript ab wie oben.
//
// Die letzte Ausgabezeile ist 1 + Zahl der geschwaerzten Rechtecke (mutool
// run meldet 0 als "ohne Ergebnis").

var SCRIPT = "pdf-redact";
load(scriptArgs[0]);
load(scriptArgs[0].replace(/lib\.js$/, "scrub-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "tree-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "cut-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "redact-lib.js"));

if (args.length < 3) fail("zu wenige Argumente");

var input = args[0];
var output = args[1];
var lines = String(read(args[2])).split("\n");

// MuJS in 1.19 und 1.21 liest parseFloat("-50") als NaN (nur "-50.5" geht):
// das Vorzeichen selbst abtrennen. Negativ sind Flaechen vor der CropBox.
function coordinate(text) {
    return text.charAt(0) === "-" ? -parseFloat(text.substring(1)) : parseFloat(text);
}

var doc = openPdf(input);
var count = doc.countPages();

var perPage = {};
var total = 0;
var terms = [];
var selection = null;
var reportPath = "";
for (var l = 0; l < lines.length; l++) {
    var line = lines[l].replace(/\r$/, "");
    if (line === "") continue;
    var parts = line.split("\t");
    if (parts[0] === "term") {
        terms.push(parts.slice(1).join("\t"));
        continue;
    }
    if (parts[0] === "report") {
        reportPath = parts.slice(1).join("\t");
        continue;
    }
    if (parts[0] === "pages") {
        selection = {};
        var numbers = String(parts[1] || "").split(",");
        for (var s = 0; s < numbers.length; s++) {
            var selected = parseInt(numbers[s], 10);
            if (isNaN(selected) || selected < 1 || selected > count) fail("Seite " + numbers[s] + " gibt es nicht (" + count + " Seiten)");
            selection[selected] = true;
        }
        continue;
    }
    if (parts.length < 5) fail("Zeile unvollstaendig: " + line);
    var page = parseInt(parts[0], 10);
    if (isNaN(page) || page < 1 || page > count) fail("Seite " + parts[0] + " gibt es nicht (" + count + " Seiten)");
    var box = [];
    for (var i = 1; i < 5; i++) {
        var v = coordinate(parts[i]);
        if (isNaN(v)) fail("Koordinate fehlt: " + line);
        box.push(v);
    }
    var rect = [Math.min(box[0], box[2]), Math.min(box[1], box[3]), Math.max(box[0], box[2]), Math.max(box[1], box[3])];
    if (rect[2] <= rect[0] || rect[3] <= rect[1]) fail("leeres Rechteck: " + line);
    if (!(page in perPage)) perPage[page] = [];
    perPage[page].push(rect);
    total++;
}
setNeedles(terms);
if (terms.length > 0 && NEEDLES.length === 0) fail("kein Suchbegriff");
if (total === 0 && NEEDLES.length === 0) fail("kein Rechteck");

var trailer = doc.getTrailer();
var root = trailer.get("Root");
if (isMissing(root)) fail("PDF ohne Root");

var report = {
    rects: total, terms: NEEDLES.length, layers: 0, attachments: [], eInvoice: false, metadataRemoved: false,
    info: 0, annotations: 0, fields: 0, names: 0, strings: 0, privateData: 0, thumbnails: 0, places: [], rejected: ""
};

// Name der Rechnungsdatei laut XMP - vor jeder Bereinigung gelesen, die das
// XMP entfernen kann
var XMP_INVOICE = xmpInvoiceFileName(root);

function reject(message) {
    report.rejected = message;
    writeReport(reportPath, report);
    fail(message);
}

// ------------------------------------------------------------ Ebenen

report.layers = removeHiddenLayers(doc, root);

// ------------------------------------------------------------ Anhaenge

var judged = {};

// Bewertet eine eingebettete Datei einmal; bei Treffer wird ihr Inhalt
// geloest (EF/RF), der Bericht nennt sie
function judgeFilespec(fs, forced) {
    if (isMissing(fs) || !fs.isDictionary()) return "";
    var id = objectKey(fs);
    if (id > 0 && judged[id] !== undefined && (!forced || judged[id] !== "")) return judged[id];
    var verdict = filespecVerdict(fs);
    if (verdict === "" && forced) verdict = "term";
    if (id > 0) judged[id] = verdict;
    if (verdict !== "") {
        var name = filespecName(fs);
        report.attachments.push({ name: name, reason: verdict });
        if (EINVOICE_NAMES[name.toLowerCase()]) report.eInvoice = true;
        if (hasKey(fs, "EF")) fs.delete("EF");
        if (hasKey(fs, "RF")) fs.delete("RF");
    }
    return verdict;
}

// Nennen die XMP-Metadaten eine der entfernten Dateien als Rechnungsdatei?
function xmpNamesRemovedInvoice() {
    if (XMP_INVOICE === "") return false;
    for (var a = 0; a < report.attachments.length; a++) {
        if (compactText(report.attachments[a].name) === XMP_INVOICE) return true;
    }
    return false;
}

// E-Rechnung: Wird geschwaerzt, faellt die Rechnungsdatei immer heraus, auch
// ohne Treffer darin - aus dem Namensbaum, aus /AF an jedem Objekt und als
// Dateianhang-Anmerkung (Entscheidung Daniel 03.12.2026). Grund "einvoice".
function removeInvoiceFiles(pageKeys) {
    function drop(fs) {
        if (!isInvoiceFilespec(fs, XMP_INVOICE)) return false;
        var id = objectKey(fs);
        var name = filespecName(fs);
        var known = id > 0 && judged[id] !== undefined && judged[id] !== "";
        for (var a = 0; !known && a < report.attachments.length; a++) {
            if (report.attachments[a].name === name) known = true;
        }
        if (!known) report.attachments.push({ name: name, reason: "einvoice" });
        if (id > 0) judged[id] = judged[id] || "einvoice";
        report.eInvoice = true;
        if (hasKey(fs, "EF")) fs.delete("EF");
        if (hasKey(fs, "RF")) fs.delete("RF");
        return true;
    }
    var names = root.get("Names");
    if (!isMissing(names) && names.isDictionary()) {
        filterNameTree(doc, names, "EmbeddedFiles", function (entry) { return drop(entry.value); });
        var empty = true;
        eachEntry(names, function () { empty = false; });
        if (empty) root.delete("Names");
    }
    walkObjects([{ v: root, c: null, s: null, k: "", pk: "", arr: false }], {
        dict: function (item) {
            var v = item.v;
            if (hasKey(v, "AF")) {
                var af = v.get("AF");
                var list = [];
                if (af.isArray()) for (var i = 0; i < af.length; i++) list.push(af.get(i));
                else list.push(af);
                var kept = doc.newArray();
                for (var k = 0; k < list.length; k++) if (!drop(list[k])) kept.push(list[k]);
                if (kept.length !== list.length) {
                    if (kept.length === 0) v.delete("AF");
                    else v.put("AF", kept);
                }
            }
            var annots = pageKeys[objectKey(v)] ? v.get("Annots") : null;
            if (!isMissing(annots) && annots.isArray()) {
                var keptAnnots = doc.newArray();
                for (var n = 0; n < annots.length; n++) {
                    var annot = annots.get(n);
                    var attached = !isMissing(annot) && annot.isDictionary() && nameOf(annot.get("Subtype")) === "FileAttachment";
                    if (attached && drop(annot.get("FS"))) continue;
                    keptAnnots.push(annot);
                }
                if (keptAnnots.length !== annots.length) {
                    if (keptAnnots.length === 0) v.delete("Annots");
                    else v.put("Annots", keptAnnots);
                }
            }
            return true;
        }
    }, {});
}

// ------------------------------------------------------------ Formular und Anmerkungen

var FIELD_SKIP = { Kids: 1, Parent: 1, P: 1, IRT: 1 };
var ANNOT_SKIP = { Parent: 1, P: 1, IRT: 1, Kids: 1, FS: 1 };
var doomed = {};

function doomSubtree(node) {
    var stack = [node];
    var budget = 100000;
    while (stack.length > 0 && budget-- > 0) {
        var current = stack.pop();
        if (isMissing(current) || !current.isDictionary()) continue;
        var id = objectKey(current);
        if (id > 0) {
            if (doomed[id]) continue;
            doomed[id] = true;
        }
        var kids = current.get("Kids");
        if (!isMissing(kids) && kids.isArray()) for (var k = 0; k < kids.length; k++) stack.push(kids.get(k));
    }
}

// Feldliste ohne Felder mit Treffer; null = unveraendert
function pruneFields(list, depth) {
    var kept = doc.newArray();
    var changed = false;
    for (var i = 0; i < list.length; i++) {
        var node = list.get(i);
        if (isMissing(node) || !node.isDictionary()) { changed = true; continue; }
        if (doomed[objectKey(node)] || subtreeHit(node, FIELD_SKIP)) {
            doomSubtree(node);
            report.fields++;
            changed = true;
            continue;
        }
        var kids = node.get("Kids");
        if (!isMissing(kids) && kids.isArray() && depth < 24) {
            var sub = pruneFields(kids, depth + 1);
            if (sub !== null) {
                if (sub.length === 0 && nameOf(node.get("Subtype")) !== "Widget") { changed = true; continue; }
                if (sub.length === 0) node.delete("Kids");
                else node.put("Kids", sub);
            }
        }
        kept.push(node);
    }
    return changed ? kept : null;
}

function cleanForm() {
    var acro = root.get("AcroForm");
    if (isMissing(acro) || !acro.isDictionary()) return;
    if (hasKey(acro, "XFA") && subtreeHit(acro.get("XFA"), {})) {
        acro.delete("XFA");
        report.fields++;
    }
    var fields = acro.get("Fields");
    if (isMissing(fields) || !fields.isArray()) return;
    var kept = pruneFields(fields, 0);
    if (kept !== null) acro.put("Fields", kept);
    var order = acro.get("CO");
    if (!isMissing(order) && order.isArray()) {
        var co = doc.newArray();
        for (var i = 0; i < order.length; i++) if (!doomed[objectKey(order.get(i))]) co.push(order.get(i));
        if (co.length === 0) acro.delete("CO");
        else acro.put("CO", co);
    }
}

function annotationHit(annot) {
    if (hasKey(annot, "FS") && judgeFilespec(annot.get("FS"), false) !== "") return true;
    if (subtreeHit(annot, ANNOT_SKIP)) return true;
    if (nameOf(annot.get("Subtype")) === "Widget") {
        // Wert und Name stehen oft am Elternfeld
        var parent = annot.get("Parent");
        for (var level = 0; level < 16 && !isMissing(parent) && parent.isDictionary(); level++) {
            if (doomed[objectKey(parent)]) return true;
            parent = parent.get("Parent");
        }
    }
    return false;
}

function cleanAnnotations() {
    for (var p = 0; p < count; p++) {
        var page = doc.findPage(p);
        var annots = page.get("Annots");
        if (isMissing(annots) || !annots.isArray()) continue;
        var selected = selection === null || selection[p + 1] === true;
        var list = [];
        var dropped = {};
        var droppedCount = 0;
        for (var a = 0; a < annots.length; a++) {
            var annot = annots.get(a);
            if (isMissing(annot) || !annot.isDictionary()) continue;
            var id = objectKey(annot);
            var drop = doomed[id] === true || (selected && annotationHit(annot));
            list.push({ annot: annot, id: id, drop: drop });
            if (drop) {
                droppedCount++;
                if (id > 0) dropped[id] = true;
            }
        }
        if (droppedCount === 0) continue;
        // Antworten und Popups einer entfernten Anmerkung gehen mit
        for (var round = 0; round < 8; round++) {
            var more = false;
            for (var k = 0; k < list.length; k++) {
                if (list[k].drop) continue;
                var irt = objectKey(list[k].annot.get("IRT"));
                var owner = nameOf(list[k].annot.get("Subtype")) === "Popup" ? objectKey(list[k].annot.get("Parent")) : 0;
                if ((irt > 0 && dropped[irt]) || (owner > 0 && dropped[owner])) {
                    list[k].drop = true;
                    droppedCount++;
                    if (list[k].id > 0) dropped[list[k].id] = true;
                    more = true;
                }
            }
            if (!more) break;
        }
        var kept = doc.newArray();
        for (var n = 0; n < list.length; n++) if (!list[n].drop) kept.push(list[n].annot);
        if (kept.length === 0) page.delete("Annots");
        else page.put("Annots", kept);
        report.annotations += droppedCount;
    }
}

// ------------------------------------------------------------ Namen und Info

function cleanNames() {
    var names = root.get("Names");
    if (!isMissing(names) && names.isDictionary()) {
        var trees = [];
        eachEntry(names, function (key) { trees.push(key); });
        for (var t = 0; t < trees.length; t++) {
            (function (treeName) {
                var removed = filterNameTree(doc, names, treeName, function (entry) {
                    var keyHit = !isMissing(entry.key) && entry.key.isString() && stringObjectHit(entry.key);
                    if (treeName === "EmbeddedFiles") return judgeFilespec(entry.value, keyHit) !== "";
                    if (keyHit) return true;
                    return treeName === "JavaScript" && subtreeHit(entry.value, {});
                });
                if (treeName !== "EmbeddedFiles") report.names += removed;
            })(trees[t]);
        }
        var empty = true;
        eachEntry(names, function () { empty = false; });
        if (empty) root.delete("Names");
    }
    var dests = root.get("Dests");
    if (!isMissing(dests) && dests.isDictionary()) {
        var drop = [];
        eachEntry(dests, function (key) { if (textHit(key)) drop.push(key); });
        for (var d = 0; d < drop.length; d++) dests.delete(drop[d]);
        report.names += drop.length;
    }
}

function cleanInfo() {
    var info = trailer.get("Info");
    if (isMissing(info) || !info.isDictionary()) return;
    var drop = [];
    eachEntry(info, function (key, value) {
        if (textHit(key)) { drop.push(key); return; }
        if (isMissing(value)) return;
        if (value.isString() ? stringObjectHit(value) : subtreeHit(value, {})) drop.push(key);
    });
    for (var d = 0; d < drop.length; d++) info.delete(drop[d]);
    report.info = drop.length;
}

if (NEEDLES.length > 0) {
    cleanForm();
    cleanAnnotations();
    cleanNames();
    cleanInfo();
}

// ------------------------------------------------------------ Schwaerzen

// Zaehlt die Buchstaben, die der Seiteninhalt setzt, je Zeichen: alle und die,
// deren Kern unter einer Flaeche liegt. Auch unsichtbare (Textebene eines
// Scans), ohne Leerzeichen. masked = einer davon gehoert zur Maske eines
// Grafikzustands.
function countLetters(index, rects) {
    var page = doc.loadPage(index);
    var view = viewOf(page);
    var scale = viewScale(doc.findPage(index), view);
    var letters = { all: {}, under: {}, masked: false };
    var masks = 0;

    function covered(m) {
        for (var r = 0; r < rects.length; r++) {
            var inside = true;
            for (var c = 0; c < 4 && inside; c++) {
                var x = c & 1 ? 0.35 : 0.1;
                var y = c & 2 ? 0.45 : 0.05;
                var px = (m[0] * x + m[2] * y + m[4] - view[0]) / scale;
                var py = (m[1] * x + m[3] * y + m[5] - view[1]) / scale;
                inside = px > rects[r][0] && px < rects[r][2] && py > rects[r][1] && py < rects[r][3];
            }
            if (inside) return true;
        }
        return false;
    }
    function text(object, ctm) {
        object.walk({
            showGlyph: function (font, trm, glyph, unicode) {
                if (unicode === 32 || unicode === 160) return;
                var key = unicode + "/" + glyph;
                letters.all[key] = (letters.all[key] || 0) + 1;
                if (!covered(multiply(trm, ctm))) return;
                letters.under[key] = (letters.under[key] || 0) + 1;
                if (masks > 0) letters.masked = true;
            }
        });
    }
    var device = {
        beginMask: function () { masks++; },
        endMask: function () { masks--; },
        fillText: text,
        clipText: text,
        ignoreText: text,
        strokeText: function (object, stroke, ctm) { text(object, ctm); },
        clipStrokeText: function (object, stroke, ctm) { text(object, ctm); }
    };
    // Nur der Seiteninhalt: Anmerkungen schwaerzt MuPDF nicht
    if (typeof page.runPageContents === "function") page.runPageContents(device, [1, 0, 0, 1, 0, 0]);
    else page.run(device, [1, 0, 0, 1, 0, 0], true);
    return letters;
}

// Fehlen danach weniger Buchstaben, als unter den Flaechen standen? MuPDF 1.17
// und 1.19 verrechnen sich bei Text in Formen mit /Matrix: Er bleibt stehen, die
// Flaeche deckt ihn nur zu. Verglichen wird die Zahl, nicht der Ort - MuPDF
// verschiebt mitunter Text, der stehen bleiben soll, unter eine Flaeche. Masken
// nimmt MuPDF unveraendert mit; malt nichts mehr durch sie, fehlen sie im Vergleich.
function textRemains(before, after) {
    if (before.masked) return true;
    for (var key in before.under) {
        if (before.all[key] - (after.all[key] || 0) < before.under[key]) return true;
    }
    return false;
}

var locked = lockedImages(doc, input, perPage);
if (locked.length > 0) reject("ein Bild in einem Fuellmuster oder einer Transparenzmaske unter der Schwaerzung laesst sich nicht entfernen: " + locked.join(", "));

var pages = Object.keys(perPage);
for (var p = 0; p < pages.length; p++) {
    var number = parseInt(pages[p], 10);
    var pdfPage = doc.loadPage(number - 1);
    var rects = perPage[number];
    var before = countLetters(number - 1, rects);
    for (var r = 0; r < rects.length; r++) {
        var annot = pdfPage.createAnnotation("Redact");
        annot.setRect(rects[r]);
        if (typeof annot.update === "function") annot.update();
        var user = userRect(doc.findPage(number - 1), rects[r]);
        if (user !== null) placeRedaction(doc, doc.findPage(number - 1), user);
    }
    // true = schwarze Flaeche zeichnen; 2 = Bildpixel unter der Flaeche entfernen,
    // 0 = Bilder lassen
    pdfPage.applyRedactions(true, eraseMaskedImages(doc, number - 1, rects) ? 0 : 2);
    repairInlineImages(doc, doc.findPage(number - 1));
    if (textRemains(before, countLetters(number - 1, rects))) reject("Text unter der Schwaerzung laesst sich nicht entfernen (Seite " + number + "): content@page:" + number);
}

// ------------------------------------------------------------ Rest des Dokuments

var stats = { strings: 0, metadata: 0, privateData: 0, thumbnails: 0, places: {} };
var index = pageIndex(doc);
var left = sweepDocument({
    doc: doc, root: root, trailer: trailer, index: index, selection: selection, fix: true,
    judge: function (fs) { return judgeFilespec(fs, false); }, stats: stats
});
report.strings = stats.strings;
report.privateData = stats.privateData;
report.thumbnails = stats.thumbnails;
report.metadataRemoved = stats.metadata > 0;

// Miniaturen und Anwendungsdaten auch auf Seiten ausserhalb der Auswahl
for (var t = 0; t < count; t++) {
    var plain = doc.findPage(t);
    if (hasKey(plain, "Thumb")) { plain.delete("Thumb"); report.thumbnails++; }
    if (hasKey(plain, "PieceInfo")) { plain.delete("PieceInfo"); report.privateData++; }
}

// Wo stand der Begriff ausserhalb des Seiteninhalts?
var places = stats.places;
if (report.info > 0) places.info = true;
if (report.annotations > 0) places.annotations = true;
if (report.fields > 0) places.form = true;
if (report.names > 0) places.names = true;
for (var at = 0; at < report.attachments.length; at++) {
    if (report.attachments[at].reason === "term") places.attachments = true;
}
report.places = Object.keys(places);

// Geschwaerzt wurde, wenn ein Rechteck da war oder das Dokument einen Treffer
// trug (auch ein nicht durchsuchbarer Anhang zaehlt) - dann geht eine
// E-Rechnung immer ihre Rechnungsdatei los
var redacted = total > 0 || report.places.length > 0 || report.attachments.length > 0;
if (redacted) removeInvoiceFiles(index.byKey);

// E-Rechnung ohne ihre Rechnungsdatei: Die Kennzeichnung in den XMP-Metadaten
// (Factur-X/ZUGFeRD, PDF/A-3) darf nicht stehen bleiben - auch nicht, wenn
// das XMP eine Rechnungsdatei nennt, die es gar nicht gibt
if (!report.eInvoice && xmpNamesRemovedInvoice()) report.eInvoice = true;
if ((report.eInvoice || (redacted && XMP_INVOICE !== "")) && hasKey(root, "Metadata")) {
    root.delete("Metadata");
    report.metadataRemoved = true;
}

// Warum der Begriff auf einer Seite stehen bleibt. Die Orte stehen am Ende der
// Meldung hinter dem letzten Doppelpunkt - Aufrufer lesen sie dort.
function pageReasons(places) {
    var reasons = [];
    for (var i = 0; i < places.length; i++) {
        if (places[i].indexOf("content@page:") !== 0) continue;
        var number = places[i].substring(13);
        reasons.push("Seite " + number + (perPage[number] ? " neben den Rechtecken" : " im Inhaltsstrom, aber nicht als Seitentext auffindbar"));
    }
    return reasons.length === 0 ? "" : " (" + reasons.join("; ") + ")";
}

if (left.length > 0) {
    var shown = left.slice(0, 8);
    reject("der Suchbegriff steht an " + left.length + " Stelle(n), die sich nicht entfernen lassen" + pageReasons(shown) + ": " + shown.join(", "));
}

// Neue Datei ohne Nachtrag; garbage schreibt nur, was noch ein Verweis
// erreicht - von Entferntem bleibt kein Objekt. Nicht garbage=compact: Mit
// neu vergebenen Nummern schreibt MuPDF 1.19 bei verschluesselter Quelle
// einen falschen /Encrypt-Verweis, die Ausgabe ist dann unlesbar (gemessen).
doc.save(output, "garbage,compress");
writeReport(reportPath, report);
print(1 + total);
