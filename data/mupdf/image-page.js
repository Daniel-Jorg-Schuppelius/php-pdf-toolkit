// Legt Bilder je auf eine Seite eines festen Blatts, ohne sie neu zu kodieren.
//
// Aufruf (mutool run):
//   image-page.js <lib.js> <ausgabe> <blatt> <randMm> <ausrichtung> <bild1> [bild2 ...]
//
// <blatt>       a3, a4, a5, letter, legal
// <randMm>      Rand rundum in Millimetern
// <ausrichtung> auto (Blatt dreht sich nach dem Bild), portrait oder landscape
//
// Jedes Bild wird gleichmaessig so verkleinert, dass es in den Bereich
// innerhalb des Rands passt, und darin zentriert; ein kleines Bild wird nicht
// vergroessert ueber seine Groesse bei 150 dpi hinaus. Die Bilddaten (JPEG,
// PNG, ...) uebernimmt MuPDF unveraendert in die PDF.
//
// Ein TIFF mit mehreren Seiten (Faxserver, Scanner) ergibt je Seite ein Blatt;
// verkleinerte Vorschaubilder darin zaehlen nicht. Dafuer muss die Datei auf
// .tif oder .tiff enden: MuPDF vor 1.24 erkennt sie sonst nicht. Die
// Aufnahmerichtung (EXIF, TIFF) dreht das Bild auf dem Blatt, nicht die Bilddaten.
// Ausgabe: Zahl der Seiten.

var SCRIPT = "image-page";
load(scriptArgs[0]);

// ------------------------------------------------------------ Bildkopf lesen

function bytesAre(buffer, at, codes) {
    if (at + codes.length > buffer.length) return false;
    for (var i = 0; i < codes.length; i++) if (buffer[at + i] !== codes[i]) return false;
    return true;
}

// Verzeichnisse einer TIFF-Struktur (auch der EXIF-Block eines JPEG):
// je Bild { reduced: Vorschaubild, orientation: 1-8, stretch: Hoehe eines Pixels
// im Verhaeltnis zur Breite }. Faxe haben senkrecht oft nur die halbe Aufloesung.
function tiffImages(buffer, base) {
    var little = bytesAre(buffer, base, [73, 73, 42, 0]);
    if (!little && !bytesAre(buffer, base, [77, 77, 0, 42])) return [];
    function number(at, size) {
        if (at < 0 || at + size > buffer.length) return 0;
        var value = 0;
        for (var i = 0; i < size; i++) value = value * 256 + buffer[little ? at + size - 1 - i : at + i];
        return value;
    }
    function ratio(at) {
        var offset = base + number(at, 4);
        var below = number(offset + 4, 4);
        return below > 0 ? number(offset, 4) / below : 0;
    }
    var images = [];
    var seen = {};
    var next = number(base + 4, 4);
    while (next > 0 && !seen[next] && images.length < 10000) {
        seen[next] = true;
        var at = base + next;
        var count = number(at, 2);
        if (count < 1 || at + 2 + count * 12 > buffer.length) break;
        var image = { reduced: false, orientation: 1, stretch: 1 };
        var across = 0, down = 0;
        for (var e = 0; e < count; e++) {
            var entry = at + 2 + e * 12;
            var tag = number(entry, 2);
            var value = number(entry + 8, number(entry + 2, 2) === 3 ? 2 : 4);
            if (tag === 254) image.reduced = value % 2 === 1;
            else if (tag === 255) image.reduced = image.reduced || value === 2;
            else if (tag === 274 && value >= 1 && value <= 8) image.orientation = value;
            else if (tag === 282) across = ratio(entry + 8);
            else if (tag === 283) down = ratio(entry + 8);
        }
        if (across > 0 && down > 0 && across / down > 0.25 && across / down < 4) image.stretch = across / down;
        images.push(image);
        next = number(at + 2 + count * 12, 4);
    }
    return images;
}

// Aufnahmerichtung eines JPEG oder PNG, 1 = wie gespeichert
function storedOrientation(buffer) {
    var at, length, images;
    if (bytesAre(buffer, 0, [255, 216])) {
        at = 2;
        while (at + 4 <= buffer.length && buffer[at] === 255) {
            var marker = buffer[at + 1];
            if (marker === 218 || marker === 217) return 1;
            length = buffer[at + 2] * 256 + buffer[at + 3];
            if (marker === 225 && bytesAre(buffer, at + 4, [69, 120, 105, 102, 0, 0])) {
                images = tiffImages(buffer, at + 10);
                return images.length > 0 ? images[0].orientation : 1;
            }
            at += 2 + length;
        }
        return 1;
    }
    if (!bytesAre(buffer, 0, [137, 80, 78, 71, 13, 10, 26, 10])) return 1;
    at = 8;
    while (at + 12 <= buffer.length) {
        length = ((buffer[at] * 256 + buffer[at + 1]) * 256 + buffer[at + 2]) * 256 + buffer[at + 3];
        if (bytesAre(buffer, at + 4, [101, 88, 73, 102])) {
            images = tiffImages(buffer, at + 8);
            return images.length > 0 ? images[0].orientation : 1;
        }
        at += 12 + length;
    }
    return 1;
}

// Matrix, die das Bild (Einheitsquadrat, oberste Zeile bei y = 1) aufrecht in
// eine Flaeche von w x h stellt
function uprightMatrix(orientation, w, h) {
    switch (orientation) {
        case 2: return [-w, 0, 0, h, w, 0];
        case 3: return [-w, 0, 0, -h, w, h];
        case 4: return [w, 0, 0, -h, 0, h];
        case 5: return [0, -h, -w, 0, w, h];
        case 6: return [0, -h, w, 0, 0, h];
        case 7: return [0, h, w, 0, 0, 0];
        case 8: return [0, h, -w, 0, w, 0];
        default: return [w, 0, 0, h, 0, 0];
    }
}

// Die Seiten eines mehrseitigen TIFF; null = ein einzelnes Bild
function tiffSheets(path, buffer) {
    var images = tiffImages(buffer, 0);
    if (images.length < 2) return null;
    var doc = typeof Document.openDocument === "function" ? Document.openDocument(path) : new Document(path);
    var count = doc.countPages();
    if (count !== images.length) fail("TIFF mit " + images.length + " Bildern, lesbar sind " + count);
    var sheets = [];
    for (var p = 0; p < count; p++) {
        if (images[p].reduced && p > 0) continue;
        var found = null;
        doc.loadPage(p).run({ fillImage: function (image) { found = image; } }, [1, 0, 0, 1, 0, 0]);
        if (found === null) fail("Seite " + (p + 1) + " des TIFF ist nicht lesbar");
        sheets.push({ image: found, orientation: images[p].orientation, stretch: images[p].stretch });
    }
    return sheets;
}

if (args.length < 5) fail("zu wenige Argumente");

var output = args[0];
var sheetName = args[1];
var margin = mmToPt(floatArg(2, "Rand"));
var turning = String(args[3]).toLowerCase();
var files = args.slice(4);

var out = new PDFDocument();

function addSheet(image, orientation, stretch, name) {
    var iw = image.getWidth(), ih = image.getHeight() * stretch;
    if (iw < 1 || ih < 1) fail("Bild ohne Masse: " + name);
    // Ab 5 liegt das Bild auf der Seite: Breite und Hoehe tauschen
    if (orientation >= 5) { var side = iw; iw = ih; ih = side; }

    var landscape = turning === "landscape" ? true : turning === "portrait" ? false : iw > ih;
    var sheet = sheetSize(sheetName, landscape);
    var areaWidth = sheet[0] - 2 * margin, areaHeight = sheet[1] - 2 * margin;
    if (areaWidth <= 1 || areaHeight <= 1) fail("Rand ist groesser als das Blatt");

    // Bei 150 dpi entspricht ein Pixel 72/150 Punkt; darueber hinaus nicht vergroessern
    var natural = 72 / 150;
    var scale = Math.min(areaWidth / iw, areaHeight / ih, natural);
    var w = iw * scale, h = ih * scale;
    var x = margin + (areaWidth - w) / 2, y = margin + (areaHeight - h) / 2;

    var resources = out.newDictionary();
    var xobjects = out.newDictionary();
    xobjects.put("Im0", out.addImage(image));
    resources.put("XObject", xobjects);
    var content = "q 1 0 0 1 " + decimal(x) + " " + decimal(y) + " cm " + uprightMatrix(orientation, w, h).map(decimal).join(" ") + " cm /Im0 Do Q";
    out.insertPage(-1, out.addPage([0, 0, sheet[0], sheet[1]], 0, resources, content));
    total++;
}

var total = 0;
for (var i = 0; i < files.length; i++) {
    var head = readFile(files[i]);
    var sheets = tiffSheets(files[i], head);
    if (sheets !== null) {
        for (var s = 0; s < sheets.length; s++) addSheet(sheets[s].image, sheets[s].orientation, sheets[s].stretch, files[i]);
        continue;
    }
    var single = tiffImages(head, 0);
    addSheet(new Image(files[i]), single.length > 0 ? single[0].orientation : storedOrientation(head), single.length > 0 ? single[0].stretch : 1, files[i]);
}

out.save(output, "garbage,compress");
print(total);
