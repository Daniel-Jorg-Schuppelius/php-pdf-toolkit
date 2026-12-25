// Metadaten einer PDF setzen oder entfernen (Info-Woerterbuch und XMP).
//
// Aufruf (mutool run):
//   pdf-metadata.js <lib.js> <eingabe> <ausgabe> clear
//   pdf-metadata.js <lib.js> <eingabe> <ausgabe> set <datei>
//
// clear leert das Info-Woerterbuch und entfernt jeden XMP-Strom (/Metadata) -
// am Dokument, an Seiten, Bildern und Formen (Nachscan 25.12.2026 N6-02) - und
// die Kameradaten in JPEG-Bildern (Exif mit Geraet und Ort, XMP, Photoshop,
// Kommentare); die Bilddaten selbst bleiben unveraendert.
// set liest Zeilen "Schluessel=Wert" aus der Datei (UTF-8): Title, Author,
// Subject, Keywords, Creator, Producer. Ein leerer Wert entfernt den Eintrag.
// Auch set entfernt den XMP-Strom, sonst zeigten Betrachter weiter die alten
// Werte daraus. Nicht genannte Eintraege bleiben.
//
// Die letzte Ausgabezeile ist die Seitenzahl der Datei.

var SCRIPT = "pdf-metadata";
load(scriptArgs[0]);
load(scriptArgs[0].replace(/lib\.js$/, "scrub-lib.js"));

if (args.length < 3) fail("zu wenige Argumente");

var input = args[0];
var output = args[1];
var mode = String(args[2]).toLowerCase();
var KEYS = ["Title", "Author", "Subject", "Keywords", "Creator", "Producer"];

var doc = openPdf(input);
var trailer = doc.getTrailer();

function infoDictionary(create) {
    var info = trailer.get("Info");
    if (!isMissing(info)) return info;
    if (!create) return null;
    var dict = doc.addObject(doc.newDictionary());
    // Mit der ersten Aenderung legt MuPDF einen neuen Trailer an, "trailer" ist dann alt
    doc.getTrailer().put("Info", dict);
    return dict;
}

function removeXmp() {
    var root = trailer.get("Root");
    if (!isMissing(root) && !isMissing(root.get("Metadata"))) root.delete("Metadata");
}

function isXmp(value) {
    return !isMissing(value) && value.isStream() && (nameOf(value.get("Type")) === "Metadata" || nameOf(value.get("Subtype")) === "XML");
}

// Nullt die Kameradaten eines JPEG an Ort und Stelle: APP1 (Exif, XMP), APP13
// (Photoshop) und Kommentare. APP0, das Farbprofil (APP2) und die Farbangabe
// von Adobe (APP14) braucht die Anzeige. Liefert die Zahl der Bereiche.
function blankCameraData(jpeg) {
    if (jpeg.length < 4 || jpeg[0] !== 0xFF || jpeg[1] !== 0xD8) return 0;
    var blanked = 0;
    var at = 2;
    while (at + 4 <= jpeg.length && jpeg[at] === 0xFF) {
        var marker = jpeg[at + 1];
        if (marker === 0xFF) { at++; continue; }
        if (marker === 0xDA || marker === 0xD9) break; // Bilddaten
        var end = at + 2 + jpeg[at + 2] * 256 + jpeg[at + 3];
        if (marker === 0xE1 || marker === 0xED || marker === 0xFE) {
            for (var i = at + 4; i < end && i < jpeg.length; i++) jpeg[i] = 0;
            blanked++;
        }
        at = end;
    }
    return blanked;
}

// Filter eines Bildes, letzter ist das Bildformat
function imageFilters(image) {
    var filter = image.get("Filter");
    if (isMissing(filter)) return [];
    if (filter.isName()) return [filter.asName()];
    var list = [];
    for (var i = 0; i < filter.length; i++) list.push(nameOf(filter.get(i)));
    return list;
}

function cleanPhoto(image) {
    var filters = imageFilters(image);
    if (filters.length === 0 || filters[filters.length - 1] !== "DCTDecode") return;
    var jpeg = image.readRawStream();
    if (filters.length > 1) {
        // Zusaetzlich verpackt: die Huelle ueber ein Hilfsobjekt abnehmen
        var wrap = doc.newDictionary();
        var outer = doc.newArray();
        for (var f = 0; f < filters.length - 1; f++) outer.push(doc.newName(filters[f]));
        wrap.put("Filter", outer);
        jpeg = doc.addRawStream(jpeg, wrap).readStream();
    }
    if (blankCameraData(jpeg) === 0) return;
    if (filters.length > 1) {
        var parms = image.get("DecodeParms");
        var own = !isMissing(parms) && parms.isArray() ? parms.get(filters.length - 1) : null;
        image.put("Filter", doc.newName("DCTDecode"));
        if (hasKey(image, "DecodeParms")) image.delete("DecodeParms");
        if (!isMissing(own)) image.put("DecodeParms", own);
    }
    image.writeRawStream(jpeg);
}

// XMP und Kameradaten an allem, was von root aus erreichbar ist
function removeAllXmp(root) {
    var photos = [];
    walkObjects([{ v: root, c: null, s: null, k: "", pk: "", arr: false }], {
        dict: function (item) {
            if (isXmp(item.v.get("Metadata"))) item.v.delete("Metadata");
            if (nameOf(item.v.get("Subtype")) === "Image" && item.v.isStream()) photos.push(item.v);
            return true;
        }
    }, {}, true);
    for (var i = 0; i < photos.length; i++) cleanPhoto(photos[i]);
}

if (mode === "clear") {
    var existing = infoDictionary(false);
    if (existing !== null) {
        var keys = [];
        eachEntry(existing, function (key) { keys.push(key); });
        for (var i = 0; i < keys.length; i++) existing.delete(keys[i]);
    }
    removeXmp();
    if (!isMissing(trailer.get("Root"))) removeAllXmp(trailer.get("Root"));
} else if (mode === "set") {
    if (args.length < 4) fail("Datei mit den Werten fehlt");
    var lines = String(read(args[3])).split("\n");
    var info = infoDictionary(true);
    for (var l = 0; l < lines.length; l++) {
        var line = lines[l].replace(/\r$/, "");
        if (line === "") continue;
        var eq = line.indexOf("=");
        if (eq < 1) fail("Zeile ohne Schluessel: " + line);
        var key = line.substring(0, eq);
        var value = line.substring(eq + 1);
        if (KEYS.indexOf(key) < 0) fail("unbekannter Schluessel: " + key);
        if (value === "") info.delete(key);
        else info.put(key, doc.newString(value));
    }
    removeXmp();
} else {
    fail("Modus muss clear oder set sein");
}

doc.save(output, "garbage,compress");
print(doc.countPages());
