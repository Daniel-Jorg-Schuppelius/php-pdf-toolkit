// Was neben dem Seiteninhalt steht: Anmerkungen (Formularfelder, Stempel,
// Kommentare) und ausgeblendete Ebenen - ansehen oder fuer ein anderes
// Werkzeug vorbereiten (annot-lib.js).
//
// Aufruf (mutool run):
//   page-extras.js <lib.js> <eingabe> <ausgabe> <aktion>
//
// <aktion>
//   inspect  schreibt nichts; Zeilen "annots <zahl>" (Eintraege aller Seiten),
//            "hidden-layers <zahl>"
//   content  fuer Werkzeuge, die nur den Seiteninhalt uebernehmen (FPDI):
//            sichtbare Anmerkungen in den Inhalt, Ausgeblendetes entfernt
//   layers   entfernt nur Ausgeblendetes
//
// Die Ausgabe entsteht nur, wenn etwas zu tun war. Zuletzt die Seitenzahl.

var SCRIPT = "page-extras";
load(scriptArgs[0]);
load(scriptArgs[0].replace(/lib\.js$/, "scrub-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "tree-lib.js"));
load(scriptArgs[0].replace(/lib\.js$/, "annot-lib.js"));

if (args.length < 3) fail("zu wenige Argumente");
var action = String(args[2]);

var doc = openPdf(args[0]);
var root = doc.getTrailer().get("Root");
if (isMissing(root)) fail("PDF ohne Root");
var pages = treePages(doc, root);
var changed = false;
var p;

if (action === "inspect") {
    var annots = 0;
    for (p = 0; p < pages.length; p++) annots += annotList(pages[p]).length;
    print("annots " + annots);
    print("hidden-layers " + hiddenCount(hiddenLayers(root)));
} else if (action === "content") {
    changed = prepareContent(doc, root, pages);
} else if (action === "layers") {
    changed = removeHiddenLayers(doc, root) > 0;
    if (changed) print("note hidden-layers-removed");
} else fail("unbekannte Aktion: " + action);

if (changed) doc.save(args[1], "garbage,compress");
print(pages.length);
