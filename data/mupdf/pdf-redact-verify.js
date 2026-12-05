// Nachweis nach dem Schwaerzen: Steht ein Suchbegriff noch irgendwo in der
// gespeicherten Datei? Geprueft wird das ganze Dokument, nicht der Seitentext
// (den prueft PDFRedactHelper::findText ueber pdftotext):
// - jede Zeichenkette jedes erreichbaren Objekts (literal oder hex,
//   PDFDocEncoding, UTF-16, UTF-8): Info, Lesezeichen, Anmerkungen,
//   Link-Ziele, Formularfelder, Strukturbaum, Ebenennamen, Namensbaeume ...
// - entpackte Stroeme: XMP und andere Metadaten, JavaScript, XFA,
//   Inhaltsstroeme der gewaehlten Seiten samt Formen und Erscheinungsbildern
//   (Zeichenketten in der Lesart ihrer Schrift), eingebettete Dateien
// - eingebettete Dateien, deren Inhalt sich nicht als Text lesen laesst,
//   zaehlen als Rest (sie koennen den Begriff tragen)
// - ausgeblendete Ebenen, Seitenminiaturen und private Anwendungsdaten
//   duerfen nicht mehr vorhanden sein
// - Objekte, die kein Verweis mehr erreicht (Reste einer unvollstaendigen
//   Speicherung), werden wie erreichbare durchsucht
// - E-Rechnung: Eine Rechnungsdatei mit Inhalt ("einvoice") oder die
//   XMP-Kennzeichnung als E-Rechnung ("einvoice-marking") darf nach dem
//   Schwaerzen nicht bleiben - die Rechnungsdatei faellt immer heraus
//   (Entscheidung Daniel 03.12.2026)
//
// Aufruf (mutool run):
//   pdf-redact-verify.js <lib.js> <eingabe> <bericht> <datei>
//
// Die Datei traegt je Zeile "term<TAB>Begriff" und optional "pages<TAB>1,2".
// Der Bericht ist JSON: { "remnants": ["art@ort", ...] } - nie der Begriff
// selbst. Die letzte Ausgabezeile ist 1 + Zahl der Reste.

var SCRIPT = "pdf-redact-verify";
load(scriptArgs[0]);
load(scriptArgs[0].replace(/lib\.js$/, "scrub-lib.js"));

if (args.length < 3) fail("zu wenige Argumente");

var input = args[0];
var reportPath = args[1];
var lines = String(read(args[2])).split("\n");

var doc = openPdf(input);
var count = doc.countPages();
var terms = [];
var selection = null;
for (var l = 0; l < lines.length; l++) {
    var parts = lines[l].replace(/\r$/, "").split("\t");
    if (parts[0] === "term") terms.push(parts.slice(1).join("\t"));
    if (parts[0] === "pages") {
        selection = {};
        var numbers = String(parts[1] || "").split(",");
        for (var s = 0; s < numbers.length; s++) {
            var selected = parseInt(numbers[s], 10);
            if (!isNaN(selected)) selection[selected] = true;
        }
    }
}
setNeedles(terms);
if (NEEDLES.length === 0) fail("kein Suchbegriff");

var trailer = doc.getTrailer();
var root = trailer.get("Root");
if (isMissing(root)) fail("PDF ohne Root");

var remnants = sweepDocument({
    doc: doc, root: root, trailer: trailer, index: pageIndex(doc), selection: selection, fix: false,
    judge: function (fs) { return isMissing(fs) || !fs.isDictionary() ? "" : filespecVerdict(fs); },
    stats: { strings: 0, metadata: 0, privateData: 0, thumbnails: 0 }
});

if (hiddenCount(hiddenLayers(root)) > 0) remnants.push("hidden-layer");

// Miniaturen auch auf Seiten ausserhalb der Auswahl
for (var t = 0; t < count; t++) {
    var page = doc.findPage(t);
    if (selection !== null && !selection[t + 1] && hasKey(page, "Thumb")) remnants.push("thumbnail@page:" + (t + 1));
}

// E-Rechnung: Kennzeichnung im XMP und Rechnungsdateien mit Inhalt
var xmpInvoice = xmpInvoiceFileName(root);
if (xmpInvoice !== "") remnants.push("einvoice-marking");

// Objekte, die der Ablauf nicht erreicht hat: Zeichenketten und Stroeme
// ohne Ruecksicht auf ihre Rolle. Nach einer sauberen Speicherung gibt es
// keine. Derselbe Ablauf findet Rechnungsdateien, die noch Inhalt tragen.
var reached = {};
walkObjects([
    { v: root, c: null, s: null, k: "", pk: "", arr: false },
    { v: trailer.get("Info"), c: trailer, s: "Info", k: "Info", pk: "", arr: false }
], {
    dict: function (item) {
        var v = item.v;
        if (isFilespec(v) && (hasKey(v, "EF") || hasKey(v, "RF")) && isInvoiceFilespec(v, xmpInvoice)) {
            var id = objectKey(v);
            remnants.push("einvoice" + (id > 0 ? "@obj:" + id : ""));
        }
        return true;
    }
}, reached, true);

// Traegt das Objekt selbst den Begriff? Verweise auf andere Objekte werden
// nicht verfolgt - die haben ihre eigene Nummer.
function ownHit(obj) {
    var stack = [obj];
    var first = true;
    var budget = 20000;
    while (stack.length > 0 && budget-- > 0) {
        var value = stack.pop();
        if (isMissing(value)) continue;
        if (!first && value.isIndirect()) continue;
        first = false;
        if (value.isString()) {
            if (stringObjectHit(value)) return true;
            continue;
        }
        if (value.isStream()) {
            var role = streamRole(value, "", "");
            if (role !== "none" && streamHit(value, role === "file" ? "sniff" : role)) return true;
        }
        if (value.isDictionary()) {
            eachEntry(value, function (key, child) { stack.push(child); });
        } else if (value.isArray()) {
            for (var i = 0; i < value.length; i++) stack.push(value.get(i));
        }
    }
    return false;
}

var size = doc.countObjects();
for (var n = 1; n < size; n++) {
    if (reached[n]) continue;
    try {
        var obj = doc.newIndirect(n, 0);
        if (isMissing(obj)) continue;
        var type = obj.isDictionary() ? nameOf(obj.get("Type")) : "";
        if (type === "ObjStm" || type === "XRef") continue;
        if (ownHit(obj)) remnants.push("orphan@obj:" + n);
    } catch (e) {
        continue;
    }
}

writeReport(reportPath, { remnants: remnants });
print(1 + remnants.length);
