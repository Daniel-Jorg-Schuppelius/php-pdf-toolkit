// Namenlose Schriften nach ihren Breiten benennen.
//
// Aufruf (mutool run):
//   pdf-font-names.js <lib.js> <eingabe> <ausgabe>
//
// SkyPDF bettet Arial als "AAAAAB+FEF852ED92C-Roman" ein: Der Name ist eine
// Hex-Folge, der eingebetteten Schrift fehlt die name-Tabelle. pdf2docx
// uebernimmt "FEF852ED92C" in die DOCX, Word kennt die Schrift nicht und setzt
// eine Serifenschrift mit anderen Breiten ein. Jede Seite lief um einige Zeilen
// ueber (Pruefungsbericht, gemessen 15.12.2026: 5 Seiten PDF, 9 Seiten Word);
// mit "Arial" bleiben es 5.
//
// Regel: Ist der Name ohne Subset-Praefix und Stilendung nur eine Hex-Folge
// (mindestens 8 Ziffern) und die Schrift eingebettet, werden ihre Breiten fuer
// druckbares ASCII mit den Standardschriften von MuPDF verglichen (Helvetica,
// Times, Courier, je normal und fett; breitengleich mit Arial, Times New Roman,
// Courier New). Weicht die beste im Mittel hoechstens MAX_DEVIATION/1000 em ab
// (bei mindestens MIN_GLYPHS Zeichen), bekommt die Schrift deren Namen in
// BaseFont und FontName; das Subset-Praefix bleibt. Gezeichnet wird weiter die
// eingebettete Schrift, die Seiten sehen gleich aus. Der Name entscheidet nur,
// welche Schrift ein Layout-Import (PDF nach DOCX/ODT) eintraegt.
//
// Die vorletzte Ausgabezeile nennt die Zahl der umbenannten Schriften, die
// letzte die Seitenzahl. Die Ausgabe entsteht nur, wenn etwas umbenannt wurde.

var SCRIPT = "pdf-font-names";
load(scriptArgs[0]);
load(scriptArgs[0].replace(/lib\.js$/, "font-lib.js"));

if (args.length < 2) fail("zu wenige Argumente");

var input = args[0];
var output = args[1];

var doc = openPdf(input);
var count = doc.countPages();

var MAX_DEVIATION = 10;
var MIN_GLYPHS = 3;

// Vergleichsschriften: MuPDF-Name, eingetragener Name, fett
var CANDIDATES = [
    ["Helvetica", "Arial", false],
    ["Helvetica-Bold", "Arial", true],
    ["Times-Roman", "Times New Roman", false],
    ["Times-Bold", "Times New Roman", true],
    ["Courier", "Courier New", false],
    ["Courier-Bold", "Courier New", true]
];

// Breiten der Vergleichsschriften fuer druckbares ASCII, einmal je Lauf
var references = null;

function referenceWidths() {
    if (references !== null) return references;
    references = [];
    for (var i = 0; i < CANDIDATES.length; i++) {
        var font = new Font(CANDIDATES[i][0]);
        var widths = {};
        for (var u = 0x21; u <= 0x7E; u++) {
            var glyph = font.encodeCharacter(u);
            if (glyph > 0) widths[u] = Math.round(font.advanceGlyph(glyph, 0) * 1000);
        }
        references.push(widths);
    }
    return references;
}

// Name ohne Subset-Praefix ("AAAAAB+") und Stilendung ("-Roman", ",Bold")
function nameCore(name) {
    var core = name.replace(/^[A-Z]{6}\+/, "");
    var cut = core.search(/[-,]/);
    return cut < 0 ? core : core.substring(0, cut);
}

function isHashName(name) {
    return /^[0-9A-Fa-f]{8,}$/.test(nameCore(name));
}

function isEmbedded(descriptor) {
    if (isMissing(descriptor) || !descriptor.isDictionary()) return false;
    return !isMissing(descriptor.get("FontFile")) || !isMissing(descriptor.get("FontFile2")) || !isMissing(descriptor.get("FontFile3"));
}

// Breite je Unicode-Zeichen (druckbares ASCII) aus W bzw. Widths und ToUnicode
function asciiWidths(font, subtype) {
    var widths = glyphWidths(font, subtype);
    var toUnicode = font.get("ToUnicode");
    if (widths === null || isMissing(toUnicode) || !toUnicode.isStream()) return null;
    var entries = toUnicodeEntries(bufferText(toUnicode.readStream()));
    var result = {};
    for (var key in entries.map) {
        var unicode = entries.map[key];
        if (unicode < 0x21 || unicode > 0x7E || result[unicode] !== undefined) continue;
        var width = widths.byCode[toNumber(key)];
        result[unicode] = width === undefined ? widths.fallback : width;
    }
    return result;
}

// Index der passenden Vergleichsschrift oder -1
function bestCandidate(widths) {
    var refs = referenceWidths();
    var best = -1;
    var bestDeviation = 0;
    for (var i = 0; i < refs.length; i++) {
        var sum = 0;
        var n = 0;
        for (var u in widths) {
            if (refs[i][u] === undefined) continue;
            sum += Math.abs(widths[u] - refs[i][u]);
            n++;
        }
        if (n < MIN_GLYPHS) continue;
        var deviation = sum / n;
        if (best < 0 || deviation < bestDeviation) {
            best = i;
            bestDeviation = deviation;
        }
    }
    return best >= 0 && bestDeviation <= MAX_DEVIATION ? best : -1;
}

// Benennt eine Schrift um, wenn die Regel oben greift; true bei Aenderung
function renameFont(font) {
    var subtype = nameOf(font.get("Subtype"));
    if (subtype !== "Type0" && subtype !== "TrueType" && subtype !== "Type1") return false;
    var name = nameOf(font.get("BaseFont"));
    if (!isHashName(name)) return false;
    var described = font;
    if (subtype === "Type0") {
        var descendants = font.get("DescendantFonts");
        if (isMissing(descendants) || !descendants.isArray() || descendants.length < 1) return false;
        described = descendants.get(0);
        if (isMissing(described) || !described.isDictionary()) return false;
    }
    var descriptor = described.get("FontDescriptor");
    if (!isEmbedded(descriptor)) return false;
    var widths = asciiWidths(font, subtype);
    if (widths === null) return false;
    var match = bestCandidate(widths);
    if (match < 0) return false;

    var prefix = /^[A-Z]{6}\+/.test(name) ? name.substring(0, 7) : "";
    var newName = doc.newName(prefix + CANDIDATES[match][1] + (CANDIDATES[match][2] ? "-Bold" : ""));
    font.put("BaseFont", newName);
    if (described !== font) described.put("BaseFont", newName);
    descriptor.put("FontName", newName);
    return true;
}

// ------------------------------------------------------------ Durchlauf

var seen = {};
var renamed = 0;

function visitFonts(resources) {
    if (isMissing(resources)) return;
    var fonts = resources.get("Font");
    if (isMissing(fonts) || !fonts.isDictionary()) return;
    eachEntry(fonts, function (key, font) {
        if (isMissing(font) || !font.isDictionary()) return;
        var id = font.isIndirect() ? String(font.asIndirect()) : null;
        if (id !== null) {
            if (seen[id]) return;
            seen[id] = true;
        }
        // Eine Tabelle, an der die Regex-Maschine scheitert, laesst nur
        // diese Schrift unbenannt
        try {
            if (renameFont(font)) renamed++;
        } catch (e) {
            return;
        }
    });
}

// Form-XObjects mit eigenen Ressourcen
function visitForms(resources, depth) {
    if (isMissing(resources) || depth > 16) return;
    var xobjects = resources.get("XObject");
    if (isMissing(xobjects) || !xobjects.isDictionary()) return;
    eachEntry(xobjects, function (key, xobject) {
        if (isMissing(xobject) || !xobject.isStream() || nameOf(xobject.get("Subtype")) !== "Form") return;
        var own = xobject.get("Resources");
        if (isMissing(own)) return;
        var id = xobject.isIndirect() ? "x" + xobject.asIndirect() : null;
        if (id !== null) {
            if (seen[id]) return;
            seen[id] = true;
        }
        visitFonts(own);
        visitForms(own, depth + 1);
    });
}

for (var p = 0; p < count; p++) {
    var resources = lookup(doc.findPage(p), "Resources");
    visitFonts(resources);
    visitForms(resources, 0);
}

if (renamed > 0) doc.save(output, "garbage,compress");
print(renamed);
print(count);
