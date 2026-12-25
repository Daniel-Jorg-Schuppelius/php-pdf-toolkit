// Liest jede Seite einmal ganz und zaehlt, was sie zeichnet: Fehlen Teile der
// Datei (abgebrochener Download, beschaedigter Anhang), faellt es hier auf.
//
// Aufruf (mutool run):
//   pdf-check.js <lib.js> <eingabe>
//
// Ausgabe: "note damaged-source", wenn einer Seite Inhalt, Schrift, Bild oder
// Form fehlt; "marks <zahl>" fuer die gezeichneten Zeichen, Bilder und Linien;
// zuletzt die Seitenzahl laut Datei. Kaputte Stroeme meldet MuPDF selbst auf der
// Fehlerausgabe (PDFDamageHelper wertet sie aus).

var SCRIPT = "pdf-check";
load(scriptArgs[0]);
load(scriptArgs[0].replace(/lib\.js$/, "scrub-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "tree-lib.js"));

if (args.length < 1) fail("zu wenige Argumente");

var doc = openPdf(args[0]);
var root = doc.getTrailer().get("Root");
if (isMissing(root)) fail("PDF ohne Root");
var pages = pageNodes(root);
var count = doc.countPages();
var marks = 0;
// Abgeschnittene Dateien nennen mehr Seiten, als noch da sind
var damaged = pages.length !== count;

// Verweis auf ein Objekt, das es nicht gibt
function isLost(value) {
    return value !== null && value !== undefined && value.isIndirect() && isMissing(value);
}

function checkContents(page) {
    var contents = page.get("Contents");
    if (isLost(contents)) return false;
    if (isMissing(contents) || !contents.isArray()) return true;
    for (var c = 0; c < contents.length; c++) if (isLost(contents.get(c))) return false;
    return true;
}

// Schriften, Bilder und Formen, die der Inhalt nennt und die es nicht gibt
function checkResources(page) {
    var resources = lookup(page, "Resources");
    if (isLost(resources)) return false;
    if (isMissing(resources) || !resources.isDictionary()) return true;
    var names = null;
    var complete = true;
    ["Font", "XObject"].forEach(function (kind) {
        var group = resources.get(kind);
        if (isLost(group)) { complete = false; return; }
        if (isMissing(group) || !group.isDictionary()) return;
        eachEntry(group, function (name, value) {
            if (!complete || !isLost(value)) return;
            if (names === null) names = usedNames(page, resources) || [];
            if (names.indexOf(name) >= 0) complete = false;
        });
    });
    return complete;
}

function mark() { marks++; }
function glyphs(text) { text.walk({ showGlyph: mark }); }
var device = {
    fillText: glyphs, strokeText: glyphs, clipText: glyphs, clipStrokeText: glyphs, ignoreText: glyphs,
    fillPath: mark, strokePath: mark, fillImage: mark, fillImageMask: mark, clipImageMask: mark, fillShade: mark
};

for (var p = 0; p < pages.length; p++) if (!checkContents(pages[p]) || !checkResources(pages[p])) damaged = true;
for (var i = 0; i < count; i++) {
    try {
        doc.loadPage(i).run(device, [1, 0, 0, 1, 0, 0]);
    } catch (e) {
        damaged = true;
    }
}
if (damaged) print("note damaged-source");
print("marks " + marks);
print(count);
