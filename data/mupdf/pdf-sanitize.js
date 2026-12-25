// PDF bereinigen: Anmerkungen, Verknuepfungen, Formulare, JavaScript und
// eingebettete Dateien entfernen.
//
// Aufruf (mutool run):
//   pdf-sanitize.js <lib.js> <eingabe> <ausgabe> <was>
//
// <was> ist eine Liste aus annots, links, forms, javascript, attachments,
// private, layers, outline, durch Komma getrennt:
//   annots      - Kommentare, Stempel, Markierungen (alle Anmerkungen ausser
//                 Verknuepfungen, Formularfeldern und Dateianhaengen)
//   links       - Verknuepfungen (Link)
//   forms       - Formularfelder: AcroForm samt XFA und Widget-Anmerkungen,
//                 mit ihnen Signaturen. Ohne vorheriges Einbrennen
//                 verschwinden die eingetragenen Werte mit; dafuer gibt es
//                 PDFSanitizeHelper::flatten() (Ghostscript).
//   javascript  - jede Aktion mit JavaScript, wo immer sie haengt (Lesezeichen,
//                 Folgeaktionen, Medienwiedergabe), Names/JavaScript, alle
//                 AA-Aktionen an Dokument, Seiten, Anmerkungen und Feldern,
//                 ein XFA-Formular mit Skripten. Eine Folgeaktion ohne Skript
//                 rueckt an die Stelle der entfernten.
//   attachments - eingebettete Dateien, wo immer sie haengen: Names/EmbeddedFiles,
//                 FileAttachment-Anmerkungen, /AF an Dokument, Seiten und
//                 Objekten (so traegt ZUGFeRD/PDF-A-3 seine Rechnungsdatei),
//                 die Mappe (Collection); jeder Dateiverweis verliert seinen
//                 Inhalt (EF/RF), damit kein uebersehener Verweis ihn haelt
//   private     - private Anwendungsdaten (/PieceInfo an Dokument, Seiten und
//                 Formen) und Seitenminiaturen (/Thumb)
//   layers      - Inhalte ausgeblendeter Ebenen (Optional Content) samt der
//                 Ebenen selbst; sichtbare Ebenen bleiben
//   outline     - Lesezeichen
//
// Aushaengen genuegt nicht: Strukturbaum, Elternfelder und Antworten zeigen
// weiter auf entfernte Anmerkungen und Felder und hielten sie samt Text in der
// Datei (Nachscan 25.12.2026 N6-02). Alle Verweise darauf werden geloest, und
// an der gespeicherten Datei wird jedes Objekt nachgesehen: Ein Rest ist ein
// Fehler, kein Ergebnis.
//
// Nichts wird gerendert, der sichtbare Seiteninhalt bleibt. Gespeichert wird
// als neue Datei ohne Nachtrag; unbenutzte Objekte fallen weg. Die letzte
// Ausgabezeile ist die Seitenzahl der Datei.

var SCRIPT = "pdf-sanitize";
load(scriptArgs[0]);
load(scriptArgs[0].replace(/lib\.js$/, "scrub-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "tree-lib.js"));

if (args.length < 3) fail("zu wenige Argumente");

var input = args[0];
var output = args[1];
var what = {};
var names = String(args[2]).split(",");
for (var n = 0; n < names.length; n++) {
    var name = names[n].trim().toLowerCase();
    if (name === "") continue;
    if (["annots", "links", "forms", "javascript", "attachments", "private", "layers", "outline"].indexOf(name) < 0) fail("unbekannte Angabe: " + name);
    what[name] = true;
}
if (Object.keys(what).length === 0) fail("nichts zu bereinigen");

// ------------------------------------------------------------ Was gehoert weg?

function isDict(obj) {
    return !isMissing(obj) && obj.isDictionary();
}

var FIELD_TYPES = { Btn: 1, Tx: 1, Ch: 1, Sig: 1 };

function isField(dict) {
    return FIELD_TYPES[nameOf(dict.get("FT"))] === 1 || nameOf(dict.get("Subtype")) === "Widget";
}

function isAnnotation(dict) {
    return hasKey(dict, "Rect") && nameOf(dict.get("Subtype")) !== "";
}

// Soll die Anmerkung weg?
function dropAnnotation(annot) {
    var subtype = nameOf(annot.get("Subtype"));
    if (subtype === "Link") return what.links === true;
    if (subtype === "Widget") return what.forms === true;
    if (subtype === "FileAttachment") return what.attachments === true || what.annots === true;
    return what.annots === true;
}

// Eine Aktion mit JavaScript. Ein Strukturelement traegt unter /S seine Rolle.
function isScript(action) {
    return isDict(action) && nameOf(action.get("S")) === "JavaScript" && nameOf(action.get("Type")) !== "StructElem"
        && (hasKey(action, "JS") || !hasKey(action, "P"));
}

var ACTIONS = {
    GoTo: 1, GoToR: 1, GoToE: 1, GoToDp: 1, Launch: 1, Thread: 1, URI: 1, Sound: 1, Movie: 1, Hide: 1, Named: 1, SubmitForm: 1,
    ResetForm: 1, ImportData: 1, JavaScript: 1, SetOCGState: 1, Rendition: 1, Trans: 1, GoTo3DView: 1, RichMediaExecute: 1
};

// AA ist auch ein moeglicher Name in einem Ressourcen-Woerterbuch: Es zaehlt,
// woran es haengt oder was darin steht
function isTriggerSet(holder, value) {
    if (!isDict(value) || value.isStream()) return false;
    var type = nameOf(holder.get("Type"));
    if (type === "Catalog" || type === "Page" || type === "Annot" || isField(holder) || isAnnotation(holder)) return true;
    var found = false;
    eachEntry(value, function (key, action) {
        if (isDict(action) && ACTIONS[nameOf(action.get("S"))] === 1) found = true;
    });
    return found;
}

function hasRenditionScript(dict) {
    return nameOf(dict.get("S")) === "Rendition" && hasKey(dict, "JS");
}

// Verknuepfte Dateien (AF) und Inhalt eines Dateiverweises (EF); beides koennte
// auch ein Ressourcenname sein
function isFileList(value) {
    return !isMissing(value) && (value.isArray() || (value.isDictionary() && isFilespec(value)));
}

function isFileContent(value) {
    if (!isDict(value) || value.isStream()) return false;
    var keys = ["F", "UF", "DOS", "Mac", "Unix"];
    for (var k = 0; k < keys.length; k++) {
        var file = value.get(keys[k]);
        if (!isMissing(file) && file.isStream()) return true;
    }
    return false;
}

function formScripts(xfa) {
    var text = "";
    var parts = xfa.isArray() ? xfa.length : 1;
    for (var i = 0; i < parts; i++) {
        var part = xfa.isArray() ? xfa.get(i) : xfa;
        if (!isMissing(part) && part.isStream()) text += plainText(part.readStream());
    }
    return /<(?:\w+:)?script[\s>\/]/i.test(text);
}

// ------------------------------------------------------------ Entfernen

var doc = openPdf(input);
var trailer = doc.getTrailer();
var root = trailer.get("Root");
if (isMissing(root)) fail("PDF ohne Root");
var pages = treePages(doc, root);
var cut = newCut(doc, root, trailer, pages);
var holders = [];    // Objekte mit Anmerkungsliste: Seiten, auch Vorlagen neben dem Seitenbaum
var popups = [];

// Seiten sind nie Teil dessen, was wegfaellt
function markGone(obj) {
    var num = objectKey(obj);
    if (num > 0 && !cut.kept[num]) cut.gone[num] = true;
}

// Was von einer Aktion ohne Skript bleibt: sie selbst, ihre Folgeaktion oder null
function withoutScript(action, depth) {
    if (isMissing(action) || depth > 32) return null;
    if (action.isArray()) {
        var list = doc.newArray();
        for (var i = 0; i < action.length; i++) {
            var left = withoutScript(action.get(i), depth + 1);
            if (left === null) continue;
            if (left.isArray()) for (var k = 0; k < left.length; k++) list.push(left.get(k));
            else list.push(left);
        }
        return list.length === 0 ? null : list;
    }
    return isScript(action) ? withoutScript(action.get("Next"), depth + 1) : action;
}

function stripScripts(dict) {
    var changes = [];
    eachEntry(dict, function (key, value) {
        if (isMissing(value)) return;
        if (key === "AA" && isTriggerSet(dict, value)) changes.push({ key: key, value: null });
        else if (value.isArray()) {
            for (var i = 0; i < value.length; i++) {
                if (!isScript(value.get(i))) continue;
                changes.push({ key: key, value: withoutScript(value, 0) });
                break;
            }
        } else if (isScript(value)) changes.push({ key: key, value: withoutScript(value, 0) });
    });
    for (var c = 0; c < changes.length; c++) {
        if (changes[c].value === null) dict.delete(changes[c].key);
        else dict.put(changes[c].key, changes[c].value);
    }
    if (hasRenditionScript(dict)) dict.delete("JS");
    // Startskript einer 3D-Ansicht
    if (hasKey(dict, "OnInstantiate")) dict.delete("OnInstantiate");
}

var nameTree = root.get("Names");
if (isDict(nameTree)) {
    if (what.javascript && hasKey(nameTree, "JavaScript")) nameTree.delete("JavaScript");
    if (what.attachments && hasKey(nameTree, "EmbeddedFiles")) nameTree.delete("EmbeddedFiles");
    var empty = true;
    eachEntry(nameTree, function () { empty = false; });
    if (empty) root.delete("Names");
}
if (what.attachments && hasKey(root, "Collection")) root.delete("Collection");
if (what.outline && hasKey(root, "Outlines")) {
    root.delete("Outlines");
    if (nameOf(root.get("PageMode")) === "UseOutlines") root.delete("PageMode");
}
var form = root.get("AcroForm");
if (isDict(form)) {
    if (what.forms) {
        var nodes = [form.get("Fields")];
        var known = {};
        while (nodes.length > 0) {
            var node = nodes.pop();
            if (isMissing(node)) continue;
            if (node.isArray()) {
                for (var i = 0; i < node.length; i++) nodes.push(node.get(i));
                continue;
            }
            var id = objectKey(node);
            if (!node.isDictionary() || (id > 0 && (known[id] || cut.kept[id]))) continue;
            known[id] = true;
            markGone(node);
            nodes.push(node.get("Kids"));
        }
    } else if (what.javascript && hasKey(form, "XFA") && formScripts(form.get("XFA"))) form.delete("XFA");
}
if (what.forms) {
    // Perms und DSS gehoeren zu den Signaturen, NeedsRendering zu XFA
    var formKeys = ["AcroForm", "NeedsRendering", "Perms", "DSS"];
    for (var k = 0; k < formKeys.length; k++) if (hasKey(root, formKeys[k])) root.delete(formKeys[k]);
}

// Ein Durchlauf ueber alles Erreichbare: Skripte, Dateien und Anwendungsdaten
// gleich, Anmerkungen und Felder erst merken
walkObjects([{ v: root, c: null, s: null, k: "", pk: "", arr: false }], {
    dict: function (item) {
        var dict = item.v;
        if (what.javascript) stripScripts(dict);
        if (what.attachments) {
            if (hasKey(dict, "AF") && isFileList(dict.get("AF"))) dict.delete("AF");
            if (isFileContent(dict.get("EF"))) {
                dict.delete("EF");
                if (hasKey(dict, "RF")) dict.delete("RF");
            }
        }
        if (what["private"]) {
            if (hasKey(dict, "PieceInfo")) dict.delete("PieceInfo");
            if (cut.kept[objectKey(dict)] && hasKey(dict, "Thumb")) dict.delete("Thumb");
        }
        if (isAnnotation(dict)) {
            if (nameOf(dict.get("Subtype")) === "Popup") popups.push(dict);
            if (dropAnnotation(dict)) markGone(dict);
        } else if (what.forms && isField(dict)) markGone(dict);
        var annots = dict.get("Annots");
        if (!isMissing(annots) && annots.isArray()) holders.push(dict);
        return true;
    }
}, {}, true);

// Anmerkungslisten neu schreiben, soweit drop() trifft
function filterAnnotations(drop) {
    for (var h = 0; h < holders.length; h++) {
        var annots = holders[h].get("Annots");
        if (isMissing(annots) || !annots.isArray()) continue;
        var kept = doc.newArray();
        for (var a = 0; a < annots.length; a++) {
            var annot = annots.get(a);
            if (isMissing(annot) || !annot.isDictionary() || drop(annot)) continue;
            kept.push(annot);
        }
        if (kept.length === annots.length) continue;
        if (kept.length === 0) holders[h].delete("Annots");
        else holders[h].put("Annots", kept);
    }
}

function eachAnnotation(fn) {
    for (var h = 0; h < holders.length; h++) {
        var annots = holders[h].get("Annots");
        if (isMissing(annots) || !annots.isArray()) continue;
        for (var a = 0; a < annots.length; a++) if (isDict(annots.get(a))) fn(annots.get(a));
    }
}

filterAnnotations(function (annot) { return dropAnnotation(annot) || cut.gone[objectKey(annot)] === true; });

if (what.layers) {
    // removeHiddenLayers() haengt Anmerkungen ausgeblendeter Ebenen nur aus
    var listed = [];
    eachAnnotation(function (annot) { listed.push(annot); });
    removeHiddenLayers(doc, root);
    eachAnnotation(function (annot) { cut.keptAnnots[objectKey(annot)] = true; });
    var hiddenFields = false;
    for (var l = 0; l < listed.length; l++) {
        if (cut.keptAnnots[objectKey(listed[l])]) continue;
        markGone(listed[l]);
        if (isField(listed[l])) hiddenFields = true;
    }
    if (hiddenFields) cutForm(cut);
}

// Das Notizfenster eines entfernten Kommentars traegt nichts mehr
var orphans = false;
for (var u = 0; u < popups.length; u++) {
    if (!cut.gone[objectKey(popups[u].get("Parent"))]) continue;
    markGone(popups[u]);
    orphans = true;
}
if (orphans) filterAnnotations(function (annot) { return cut.gone[objectKey(annot)] === true; });

cutStructure(cut);
cutReferences(cut);

doc.save(output, "garbage,compress");

// ------------------------------------------------------------ Nachweis

// Zaehlt je Schritt, was in der gespeicherten Datei noch davon steht. Jedes
// Objekt der Datei wird angesehen, nicht nur die erreichbaren.
function leftovers(path) {
    var saved = new PDFDocument(path);
    var found = {};
    var inTree = {};
    var savedRoot = saved.getTrailer().get("Root");
    var savedPages = treePages(saved, savedRoot);
    for (var p = 0; p < savedPages.length; p++) inTree[objectKey(savedPages[p])] = true;

    function note(step) {
        found[step] = (found[step] || 0) + 1;
    }
    function check(dict, num) {
        if (what.javascript) {
            if (isScript(dict) || hasRenditionScript(dict) || isTriggerSet(dict, dict.get("AA"))) note("javascript");
        }
        if (isAnnotation(dict) && dropAnnotation(dict)) note("annots");
        if (what.forms && isField(dict)) note("forms");
        if (what.attachments && (nameOf(dict.get("Type")) === "EmbeddedFile" || isFileContent(dict.get("EF")))) note("attachments");
        if (what["private"] && (hasKey(dict, "PieceInfo") || (inTree[num] && hasKey(dict, "Thumb")))) note("private");
    }
    if (what.forms && hasKey(savedRoot, "AcroForm")) note("forms");
    if (what.outline && hasKey(savedRoot, "Outlines")) note("outline");
    var size = saved.countObjects();
    for (var n = 1; n < size; n++) {
        var stack = [];
        try {
            var obj = saved.newIndirect(n, 0);
            if (!isMissing(obj) && (obj.isDictionary() || obj.isArray())) stack.push(obj);
        } catch (e) {
            continue;
        }
        var first = true;
        while (stack.length > 0) {
            var value = stack.pop();
            if (value.isDictionary()) check(value, first ? n : 0);
            first = false;
            // Nur unmittelbar enthaltene Werte: Verweise sind eigene Objekte
            var push = function (inner) {
                if (inner !== null && inner !== undefined && !inner.isIndirect() && (inner.isDictionary() || inner.isArray())) stack.push(inner);
            };
            if (value.isArray()) for (var i = 0; i < value.length; i++) push(value.get(i));
            else eachEntry(value, function (key, inner) { push(inner); });
        }
    }
    return found;
}

var left = leftovers(output);
var steps = [];
for (var step in left) steps.push(step + " (" + left[step] + ")");
var stray = strayObjects(output, numbersOf(cut.gone)).length;
if (stray > 0) steps.push("entfernte Objekte (" + stray + ")");
if (steps.length > 0) fail("nach dem Bereinigen noch in der Datei: " + steps.join(", "));
print(pages.length);
