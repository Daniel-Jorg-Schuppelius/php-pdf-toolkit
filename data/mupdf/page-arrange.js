// Ordnet die Seiten einer PDF neu: Reihenfolge, Drehung je Seite, Weglassen
// und Verdoppeln in einem Schritt.
//
// Aufruf (mutool run):
//   page-arrange.js <lib.js> <eingabe> <ausgabe> <folge> [extract]
//
// <folge> nennt die Zielseiten in ihrer Reihenfolge als Quellseiten (1-basiert),
// je mit optionaler Drehung in Grad, die zur bestehenden Drehung der Seite
// hinzukommt: "3:90,1,1,2:180" ergibt vier Seiten: Seite 3 um 90 Grad gedreht,
// Seite 1 zweimal, Seite 2 um 180 Grad gedreht. Anmerkungen (Formularfelder,
// Kommentare) bleiben an ihrer Seite; eine verdoppelte Seite teilt sie sich mit
// ihrer Kopie. Eine 0 fuegt eine leere Seite ein, so gross und so gedreht wie
// die Seite davor (am Anfang: Seite 1).
//
// Die Seitenobjekte bleiben dieselben, nur der Seitenbaum entsteht neu:
// Lesezeichen und Verknuepfungen gelten weiter. Nicht genannte Seiten fallen
// ganz weg, mit allem, was zu ihnen gehoert (tree-lib.js, cutPages); an der
// gespeicherten Datei wird nachgesehen, dass nichts davon uebrig ist.
//
// extract: Die Seiten werden eine eigene Datei. Vom Dokument selbst bleiben das
// Formular (Felder dieser Seiten), die Ebenen, Lesezeichen und benannte Ziele,
// nicht aber Metadaten, Anhaenge, Strukturbaum, Skripte und Zugriffsschutz.
//
// Nichts wird gerendert: Jede Zielseite nutzt den Inhaltsstrom der Quellseite.
// Ausgabe: Zeilen "note <kennung>" fuer Hinweise, zuletzt die Seitenzahl.
// shared-resources: Es liess sich nicht pruefen, ob gemeinsame Ressourcen noch
// gebraucht werden; Bilder entfernter Seiten koennen in der Datei stehen.

var SCRIPT = "page-arrange";
load(scriptArgs[0]);
load(scriptArgs[0].replace(/lib\.js$/, "scrub-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "tree-lib.js"));

if (args.length < 3) fail("zu wenige Argumente");

var input = args[0];
var output = args[1];
var sequence = String(args[2]).split(",");
var extract = args.length > 3 && args[3] === "extract"; // dahinter eine Arbeitsdatei

var doc = openPdf(input);
var trailer = doc.getTrailer();
var root = trailer.get("Root");
if (isMissing(root)) fail("PDF ohne Root");
var sources = treePages(doc, root);
var count = sources.length;

// Erst lesen, dann umbauen: Kopien und leere Seiten entstehen aus dem
// unveraenderten Bestand
var pages = [];       // { page: Seite, angle: Drehung }
var used = {};
var reference = 1;
var referenceAngle = null;
for (var i = 0; i < sequence.length; i++) {
    var item = sequence[i].trim();
    if (item === "") continue;
    var parts = item.split(":");
    var number = parseInt(parts[0], 10);
    var delta = parts.length > 1 ? parseInt(parts[1], 10) : 0;
    if (isNaN(number) || number < 0 || number > count) fail("Seite " + parts[0] + " gibt es nicht (" + count + " Seiten)");
    if (isNaN(delta) || delta % 90 !== 0) fail("Drehung " + parts[1] + " ist kein Vielfaches von 90");

    if (number === 0) {
        // Leere Seite wie die Seite davor: gleicher Rahmen, gleiche Drehung
        var model = sources[reference - 1];
        var blank = doc.newDictionary();
        blank.put("MediaBox", visibleBox(model));
        blank.put("Resources", doc.newDictionary());
        pages.push({ page: doc.addObject(blank), angle: normalizeAngle((referenceAngle === null ? rotation(model) : referenceAngle) + delta) });
        continue;
    }

    var source = sources[number - 1];
    var key = objectKey(source);
    var angle = normalizeAngle(rotation(source) + delta);
    // Dasselbe Seitenobjekt steht nur einmal im Baum, jede weitere Seite ist eine Kopie
    if (key === 0 || used[key]) pages.push({ page: doc.addObject(copyPage(doc, source, true)), angle: angle });
    else pages.push({ page: source, angle: angle });
    if (key > 0) used[key] = true;
    reference = number;
    referenceAngle = angle;
}

if (pages.length === 0) fail("die Folge ist leer");

var gonePages = [];
var listed = {};
for (var s = 0; s < count; s++) {
    var num = objectKey(sources[s]);
    if (num > 0 && (used[num] || listed[num])) continue;
    listed[num] = true;
    // Direkt im Baum stehende Seiten haben keine Nummer: genannt gelten sie als kopiert
    if (num === 0) continue;
    gonePages.push(sources[s]);
}

var owners = {};
for (var o = 0; o < count; o++) owners[objectKey(sources[o])] = resourceOwner(sources[o]);
var list = [];
for (var p = 0; p < pages.length; p++) {
    var page = pages[p].page;
    ownInherited(page);
    if (pages[p].angle === 0) page.delete("Rotate");
    else page.put("Rotate", pages[p].angle);
    list.push(page);
}
for (var g = 0; g < gonePages.length; g++) ownInherited(gonePages[g]);
setPageTree(doc, root, list);

var removed = null;
if (gonePages.length > 0 || extract) removed = cutPages(doc, root, trailer, list, gonePages, owners, extract);

if (extract) {
    // Ein Teil traegt nur, was seine Seiten brauchen: neu durchgezaehlt, sonst haette
    // jede herausgeloeste Seite die Objekttabelle der ganzen Quelle. Dafuer wird er
    // zwischendurch gespeichert und neu gelesen - nach dem Umbau teilen sich Seiten
    // Woerterbuecher, und "compact" zaehlte die Verweise darin mehrfach um.
    if (args.length < 5) fail("Arbeitsdatei fehlt");
    var end = doc.getTrailer(); // "trailer" ist seit der ersten Aenderung alt
    if (hasKey(end, "Info")) end.delete("Info");
    doc.save(args[4], "garbage,decrypt");
    new PDFDocument(args[4]).save(output, "garbage=compact,compress");
} else {
    // garbage ohne compact: die Objektnummern gelten in der Ausgabe weiter
    doc.save(output, "garbage,compress");
}
if (removed !== null) {
    var left = strayObjects(output, extract ? [] : removed.gone);
    if (left.length > 0) fail("entfernte Seiten stehen noch in der Datei (" + left.length + " Objekte)");
    if (removed.unsure) print("note shared-resources");
}
print(pages.length);
