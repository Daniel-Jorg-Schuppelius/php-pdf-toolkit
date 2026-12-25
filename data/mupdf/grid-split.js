// Zerlegt die Seiten einer PDF in ein Raster aus gleich grossen Teilen.
//
// Aufruf (mutool run):
//   grid-split.js <lib.js> <eingabe> <ausgabe> <zeilen> <spalten> <von> <bis>
//                 <rand-oben> <rand-rechts> <rand-unten> <rand-links> <single|separate>
//
// Jeder Teil wird eine eigene Seite mit eigenem Seitenrahmen - nichts wird neu
// gerendert, Text bleibt Text. In einer gemeinsamen Datei teilen sich die Teile
// einer Seite deren Inhaltsstrom. Reihenfolge: Seite fuer Seite, je
// Seite zeilenweise von oben nach unten und links nach rechts, so wie die
// Seite angezeigt wird (/Rotate ist beruecksichtigt). Raender in Punkten,
// ebenfalls in Anzeigeausrichtung. Seiten ausserhalb von <von>..<bis>
// bleiben unveraendert an ihrer Stelle.
//
// single:   <ausgabe> ist die Ziel-PDF.
// separate: <ausgabe> ist ein Verzeichnis; jede Seite des Ergebnisses wird
//           eine eigene Datei 000001.pdf, 000002.pdf, ...
//
// Abgeschnitten heisst entfernt (cut-lib.js): Die Raender stehen danach nicht
// mehr in der Datei, bei separate auch nicht die Nachbarfelder. Gelingt das
// nicht ganz, meldet das Skript "note cut-content-remains". Formularfelder,
// Stempel und Kommentare stehen danach fest auf dem Teil, zu dem sie gehoeren
// (annot-lib.js).
//
// Ausgabe: Zeilen "note <kennung>" fuer Hinweise, zuletzt die Seitenzahl.

var SCRIPT = "grid-split";
load(scriptArgs[0]);
load(scriptArgs[0].replace(/lib\.js$/, "scrub-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "tree-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "cut-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "annot-lib.js"));

var BOXES = ["MediaBox", "CropBox", "BleedBox", "TrimBox", "ArtBox"];

// Punkt in Anzeigekoordinaten (u nach rechts, v nach unten, Ursprung oben
// links der angezeigten Seite) in PDF-Koordinaten des Seitenrahmens
function toUser(box, angle, u, v) {
    switch (angle) {
        case 90: return [box[0] + v, box[1] + u];
        case 180: return [box[2] - u, box[1] + v];
        case 270: return [box[2] - v, box[3] - u];
        default: return [box[0] + u, box[3] - v];
    }
}

// Groesse der Seite in der Anzeige ohne die Raender
function usableArea(page, margins) {
    var box = visibleBox(page);
    var angle = rotation(page);
    var turned = angle === 90 || angle === 270;
    var width = (turned ? box[3] - box[1] : box[2] - box[0]) - margins.left - margins.right;
    var height = (turned ? box[2] - box[0] : box[3] - box[1]) - margins.top - margins.bottom;
    if (width <= 1 || height <= 1) fail("Rand ist groesser als die Seite");
    return { box: box, angle: angle, width: width, height: height };
}

function userArea(area, u, v, width, height) {
    var a = toUser(area.box, area.angle, u, v);
    var b = toUser(area.box, area.angle, u + width, v + height);
    return [Math.min(a[0], b[0]), Math.min(a[1], b[1]), Math.max(a[0], b[0]), Math.max(a[1], b[1])];
}

function setFrame(page, rect) {
    for (var i = 0; i < BOXES.length; i++) page.delete(BOXES[i]);
    page.put("MediaBox", rect);
    page.put("CropBox", rect);
}

// Rahmen der Felder in Lesereihenfolge
function cellFrames(page, rows, cols, margins) {
    var area = usableArea(page, margins);
    var cellWidth = area.width / cols;
    var cellHeight = area.height / rows;
    var frames = [];
    for (var row = 0; row < rows; row++) {
        for (var col = 0; col < cols; col++) frames.push(userArea(area, margins.left + col * cellWidth, margins.top + row * cellHeight, cellWidth, cellHeight));
    }
    return frames;
}

// Oft haengen alle Bilder der Datei an einem gemeinsamen Woerterbuch: Die Seite
// behaelt nur, was sie nennt
function trimResources(page) {
    var resources = page.get("Resources");
    if (isMissing(resources) || !resources.isDictionary()) return;
    var names = usedNames(page, resources);
    if (names === null) complete = false;
    else page.put("Resources", ownResources(doc, resources, names, function () { complete = false; }));
}

// Seite allein in einem neuen Dokument
var PAGE_KEYS = ["MediaBox", "CropBox", "BleedBox", "TrimBox", "ArtBox", "Rotate", "UserUnit", "Resources", "Contents", "Group"];

function singlePage(page) {
    var single = new PDFDocument();
    var dict = doc.newDictionary();
    dict.put("Type", doc.newName("Page"));
    for (var k = 0; k < PAGE_KEYS.length; k++) if (hasKey(page, PAGE_KEYS[k])) dict.put(PAGE_KEYS[k], page.get(PAGE_KEYS[k]));
    single.insertPage(-1, single.addObject(single.graftObject(dict)));
    return single;
}

if (args.length < 11) fail("zu wenige Argumente");

var input = args[0];
var output = args[1];
var rows = intArg(2, "Zeilen");
var cols = intArg(3, "Spalten");
var first = intArg(4, "Von-Seite");
var last = intArg(5, "Bis-Seite");
var margins = {
    top: floatArg(6, "Rand oben"),
    right: floatArg(7, "Rand rechts"),
    bottom: floatArg(8, "Rand unten"),
    left: floatArg(9, "Rand links"),
};
var separate = args[10] === "separate";

if (rows < 1 || cols < 1) fail("Zeilen und Spalten muessen mindestens 1 sein");
// Ein Raster aus einem Teil ist nur mit Rand sinnvoll: Das beschneidet die Seite um den Rand
if (rows * cols < 2 && margins.top + margins.right + margins.bottom + margins.left <= 0) fail("mindestens zwei Teile oder ein Rand noetig");

var doc = openPdf(input);
var root = doc.getTrailer().get("Root");
if (isMissing(root)) fail("PDF ohne Root");

var sources = treePages(doc, root);
var count = sources.length;
if (first < 1) first = 1;
if (last < 1 || last > count) last = count;
if (first > last) fail("Seitenbereich " + first + "-" + last + " liegt ausserhalb der " + count + " Seiten");

for (var s = 0; s < count; s++) ownInherited(sources[s]);
// Einzeldateien kennen weder Ebenen noch Anmerkungen der Quelle; in einer
// gemeinsamen Datei bleiben Seiten ausserhalb des Bereichs, wie sie sind
if (separate) prepareContent(doc, root, sources);
else flattenPages(doc, root, sources, function (index) { return index + 1 >= first && index + 1 <= last; });

var hasMargins = margins.top + margins.right + margins.bottom + margins.left > 0;
var complete = true;
var total = 0;

function writeSingle(page, cut) {
    var single = singlePage(page);
    if (cut && !cutPage(single, 0)) complete = false;
    total++;
    single.save(output + "/" + padNumber(total, 6) + ".pdf", "garbage,compress");
}

// Miniatur und private Daten zeigen die ganze Seite; Anmerkungen gehoeren nicht zum Feld
var WHOLE_PAGE = ["Thumb", "PieceInfo", "Annots", "AA"];
var pages = [];
for (var index = 0; index < count; index++) {
    var page = sources[index];
    if (separate) trimResources(page);
    if (index + 1 < first || index + 1 > last) {
        if (separate) writeSingle(page, false);
        else pages.push(page);
        continue;
    }
    var frames = cellFrames(page, rows, cols, margins);
    for (var w = 0; w < WHOLE_PAGE.length; w++) if (hasKey(page, WHOLE_PAGE[w])) page.delete(WHOLE_PAGE[w]);
    if (separate) {
        for (var f = 0; f < frames.length; f++) {
            setFrame(page, frames[f]);
            writeSingle(page, true);
        }
        continue;
    }
    if (hasMargins) {
        var area = usableArea(page, margins);
        setFrame(page, userArea(area, margins.left, margins.top, area.width, area.height));
        if (!cutPage(doc, index)) complete = false;
    }
    // Das erste Feld ist die Seite selbst: Lesezeichen und Verknuepfungen gelten weiter
    for (var c = 0; c < frames.length; c++) {
        var cell = c === 0 ? page : doc.addObject(copyPage(doc, page, false));
        if (c > 0 && hasKey(cell, "StructParents")) cell.delete("StructParents");
        pages.push(cell);
    }
    for (var r = 0; r < frames.length; r++) setFrame(pages[pages.length - frames.length + r], frames[r]);
}

if (!separate) {
    // Der Strukturbaum nennt auch den Wortlaut dessen, was am Rand stand
    if (hasMargins && hasKey(root, "StructTreeRoot")) {
        root.delete("StructTreeRoot");
        if (hasKey(root, "MarkInfo")) root.delete("MarkInfo");
        for (var q = 0; q < pages.length; q++) if (hasKey(pages[q], "StructParents")) pages[q].delete("StructParents");
    }
    setPageTree(doc, root, pages);
    doc.save(output, "garbage,compress");
    total = pages.length;
}

if (!complete) print("note cut-content-remains");
print(total);
