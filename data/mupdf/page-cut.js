// Entfernt auf jeder Seite den Inhalt ausserhalb der sichtbaren Seite
// (CropBox): Was ein Zuschnitt nur ausgeblendet hat, steht danach nicht mehr in
// der Datei (cut-lib.js). Dazu gehoeren Anmerkungen und Formularfelder, die ganz
// ausserhalb liegen, und der Strukturbaum: Er wiederholt den Wortlaut der Seite.
//
// Aufruf (mutool run):
//   page-cut.js <lib.js> <eingabe> <ausgabe>
//
// Ausgabe: "note cut-content-remains", wenn auf einer Seite etwas stehen blieb,
// zuletzt die Seitenzahl.

var SCRIPT = "page-cut";
load(scriptArgs[0]);
load(scriptArgs[0].replace(/lib\.js$/, "scrub-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "tree-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "cut-lib.js"));

if (args.length < 2) fail("zu wenige Argumente");

var doc = openPdf(args[0]);
var trailer = doc.getTrailer();
var root = trailer.get("Root");
if (isMissing(root)) fail("PDF ohne Root");
var pages = treePages(doc, root);
var cut = newCut(doc, root, trailer, pages);
var complete = true;
var dropped = false;

// Anmerkungen ganz ausserhalb der sichtbaren Seite; ein Notizfenster (Popup)
// folgt seiner Anmerkung, wo immer es selbst liegt
function cutOuterAnnotations(page) {
    var annots = page.get("Annots");
    if (isMissing(annots) || !annots.isArray()) return;
    var view = visibleBox(page);
    var kept = doc.newArray();
    var popups = {};
    var a, annot, num;
    for (a = 0; a < annots.length; a++) {
        annot = annots.get(a);
        if (isMissing(annot) || !annot.isDictionary() || nameOf(annot.get("Subtype")) === "Popup") continue;
        var rect = toRect(annot.get("Rect"));
        if (rect === null || !isOutside(rect, view)) continue;
        popups[objectKey(annot.get("Popup"))] = true;
        num = objectKey(annot);
        if (num > 0) cut.gone[num] = true;
    }
    for (a = 0; a < annots.length; a++) {
        annot = annots.get(a);
        if (isMissing(annot) || !annot.isDictionary()) continue;
        num = objectKey(annot);
        if (num > 0 && popups[num]) cut.gone[num] = true;
        var box = nameOf(annot.get("Subtype")) === "Popup" ? null : toRect(annot.get("Rect"));
        if (cut.gone[num] || (num === 0 && box !== null && isOutside(box, view))) { dropped = true; continue; }
        if (num > 0) cut.keptAnnots[num] = true;
        kept.push(annot);
    }
    if (kept.length === annots.length) return;
    if (kept.length === 0) page.delete("Annots");
    else page.put("Annots", kept);
}

for (var p = 0; p < pages.length; p++) {
    ownInherited(pages[p]);
    cutOuterAnnotations(pages[p]);
    if (hasKey(pages[p], "Thumb")) pages[p].delete("Thumb");
}
if (dropped) {
    cutForm(cut);
    cutReferences(cut);
}
for (var i = 0; i < pages.length; i++) if (!cutPage(doc, i)) complete = false;
if ((cutFound || dropped || !complete) && hasKey(root, "StructTreeRoot")) {
    root.delete("StructTreeRoot");
    if (hasKey(root, "MarkInfo")) root.delete("MarkInfo");
    for (var q = 0; q < pages.length; q++) if (hasKey(pages[q], "StructParents")) pages[q].delete("StructParents");
}
doc.save(args[1], "garbage,compress");
if (!complete) print("note cut-content-remains");
print(pages.length);
