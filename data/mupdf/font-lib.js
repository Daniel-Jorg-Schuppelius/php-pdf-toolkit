// Gemeinsame Hilfen fuer Schriften (mutool run): ToUnicode-Tabellen lesen,
// Glyphbreiten aus W bzw. Widths, Zahlen und Bytes aus PDF-Objekten.
// Genutzt von pdf-phantom-spaces.js und pdf-font-names.js.
//
// Geladen NACH lib.js (braucht isMissing):
//   load(scriptArgs[0].replace(/lib\.js$/, "font-lib.js"));

// ------------------------------------------------------------ Zahlen und Bytes

// Zahl aus dem Inhaltsstrom. Das Vorzeichen wird selbst abgetrennt: MuJS in
// MuPDF 1.19 und 1.21 liefert fuer parseFloat("-1") und Number("-1") NaN
// (gemessen; "-1.5" und "-.5" gehen) - jede Tm-Matrix "1 0 0 -1 ..." waere
// sonst unbrauchbar.
function toNumber(word) {
    var sign = 1;
    var first = word.charAt(0);
    if (first === "-" || first === "+") {
        if (first === "-") sign = -1;
        word = word.substring(1);
    }
    return sign * parseFloat(word);
}

// Bytes als Zeichen 0-255. In Stuecken zu 512 Zeichen: "+=" ueber den ganzen
// Text kopiert in MuJS jedes Mal alles (72 KB ToUnicode: 0,7 s). Nicht
// String.fromCharCode.apply: 1024 Argumente sprengen den Stapel von MuJS in
// MuPDF 1.17 bis 1.21 ("stack overflow", gemessen 14.12.2026).
function bufferText(buffer) {
    var parts = [];
    var chunk = "";
    for (var i = 0; i < buffer.length; i++) {
        chunk += String.fromCharCode(buffer[i]);
        if (chunk.length === 512) {
            parts.push(chunk);
            chunk = "";
        }
    }
    parts.push(chunk);
    return parts.join("");
}

function objectNumber(obj) {
    return isMissing(obj) ? 0 : toNumber(String(obj.valueOf()));
}

// ------------------------------------------------------------ ToUnicode

function nameOf(obj) {
    return isMissing(obj) || !obj.isName() ? "" : obj.asName();
}

function hexNumber(text) {
    return parseInt(text, 16);
}

// ToUnicode lesen. Nie RegExp.exec mit /g in einer Schleife: MuJS fuehrt
// lastIndex als 16-Bit-Zahl. Endet ein Treffer hinter Zeichen 65535, springt
// lastIndex an den Anfang zurueck, und die Schleife laeuft endlos (gemessen
// 14.12.2026, mutool 1.25.1: Znuny-Ticket mit 72 KB ToUnicode, das Skript hing
// ohne Ende). String.match mit /g zaehlt richtig. Ebenso kein Regex mit
// [^...]* ueber lange Stuecke: Ab etwa 1000 Zeichen bricht MuJS mit
// "regexec failed" ab (491 von 3825 Katalog-PDFs, lange bfrange-Arrays).

// Inhalte der Bloecke "begin<name> ... end<name>"
function cmapBlocks(text, name) {
    var open = "begin" + name;
    var close = "end" + name;
    var bodies = [];
    var at = text.indexOf(open);
    while (at >= 0) {
        var end = text.indexOf(close, at + open.length);
        if (end < 0) break;
        bodies.push(text.substring(at + open.length, end));
        at = text.indexOf(open, end + close.length);
    }
    return bodies;
}

function hexDigits(token) {
    return token.replace(/[<>\s]/g, "");
}

// Paare "<a> <b>" eines Blocks (codespacerange, bfchar) als [a, b] in Hex-Ziffern
function cmapPairs(body) {
    var found = body.match(/<[0-9A-Fa-f]+>\s*<[0-9A-Fa-f]+>/g) || [];
    var pairs = [];
    for (var i = 0; i < found.length; i++) {
        var digits = found[i].match(/[0-9A-Fa-f]+/g);
        pairs.push([digits[0], digits[1]]);
    }
    return pairs;
}

// Ruft fn(lo, hi, start, items, digits) fuer jeden Eintrag eines bfrange-Blocks
// auf: start ist die Hex-Ziffernfolge des Zielwerts (<lo> <hi> <start>), items
// die Liste der Hex-Ziffernfolgen (<lo> <hi> [<a> <b> ...]); das jeweils andere
// ist null. digits: Ziffern von lo (fuer die Codebreite).
function eachBfrange(body, fn) {
    var tokens = body.match(/<[0-9A-Fa-f\s]*>|\[|\]/g) || [];
    var i = 0;
    while (i + 2 < tokens.length) {
        var lo = hexDigits(tokens[i]);
        var hi = hexDigits(tokens[i + 1]);
        var third = tokens[i + 2];
        if (tokens[i].charAt(0) !== "<" || tokens[i + 1].charAt(0) !== "<" || lo === "" || hi === "") {
            i++;
            continue;
        }
        if (third.charAt(0) === "<") {
            fn(hexNumber(lo), hexNumber(hi), hexDigits(third), null, lo);
            i += 3;
            continue;
        }
        if (third !== "[") {
            i++;
            continue;
        }
        var items = [];
        var k = i + 3;
        for (; k < tokens.length && tokens[k] !== "]"; k++) {
            if (tokens[k].charAt(0) === "<") items.push(hexDigits(tokens[k]));
        }
        fn(hexNumber(lo), hexNumber(hi), null, items, lo);
        i = k + 1;
    }
}

// Einzelne Zuordnungen Code -> UTF-16-Einheit der Tabelle und ihre Codebereiche
function toUnicodeEntries(text) {
    var result = { width: 0, map: {}, ranges: [] };
    var b, i, pairs;
    var spaces = cmapBlocks(text, "codespacerange");
    for (b = 0; b < spaces.length; b++) {
        pairs = cmapPairs(spaces[b]);
        for (i = 0; i < pairs.length; i++) {
            result.width = Math.max(result.width, Math.ceil(pairs[i][0].length / 2));
            result.ranges.push([hexNumber(pairs[i][0]), hexNumber(pairs[i][1])]);
        }
    }
    var chars = cmapBlocks(text, "bfchar");
    for (b = 0; b < chars.length; b++) {
        pairs = cmapPairs(chars[b]);
        for (i = 0; i < pairs.length; i++) {
            if (result.width === 0) result.width = Math.ceil(pairs[i][0].length / 2);
            result.map[hexNumber(pairs[i][0])] = pairs[i][1].length <= 4 ? hexNumber(pairs[i][1]) : -1;
        }
    }
    var ranges = cmapBlocks(text, "bfrange");
    for (b = 0; b < ranges.length; b++) {
        eachBfrange(ranges[b], function (lo, hi, start, items, digits) {
            if (result.width === 0) result.width = Math.ceil(digits.length / 2);
            if (hi - lo > 65535) return;
            if (start !== null) {
                var first = start !== "" && start.length <= 4 ? hexNumber(start) : -1;
                for (var c = lo; c <= hi; c++) result.map[c] = first < 0 ? -1 : first + c - lo;
                return;
            }
            for (var k = 0; k < items.length && lo + k <= hi; k++) {
                result.map[lo + k] = items[k] !== "" && items[k].length <= 4 ? hexNumber(items[k]) : -1;
            }
        });
    }
    if (result.width === 0) result.width = 1;
    return result;
}

// ------------------------------------------------------------ Breiten

// Glyphbreiten in 1/1000 Schriftgroesse: { byCode, fallback } oder null
function glyphWidths(font, subtype) {
    if (subtype === "Type0") {
        var descendants = font.get("DescendantFonts");
        if (isMissing(descendants) || !descendants.isArray() || descendants.length < 1) return null;
        var cid = descendants.get(0);
        if (isMissing(cid) || !cid.isDictionary()) return null;
        var widths = { byCode: {}, fallback: isMissing(cid.get("DW")) ? 1000 : objectNumber(cid.get("DW")) };
        var w = cid.get("W");
        if (!isMissing(w) && w.isArray()) {
            var i = 0;
            while (i < w.length) {
                var first = objectNumber(w.get(i));
                var next = w.get(i + 1);
                if (!isMissing(next) && next.isArray()) {
                    for (var k = 0; k < next.length; k++) widths.byCode[first + k] = objectNumber(next.get(k));
                    i += 2;
                } else {
                    var last = objectNumber(next);
                    var value = objectNumber(w.get(i + 2));
                    for (var c = first; c <= last && c - first < 65536; c++) widths.byCode[c] = value;
                    i += 3;
                }
            }
        }
        // Nur Identity-Kodierung: Code = CID
        return nameOf(font.get("Encoding")).indexOf("Identity") === 0 ? widths : null;
    }
    var list = font.get("Widths");
    if (isMissing(list) || !list.isArray()) return null;
    var simple = { byCode: {}, fallback: 0 };
    var descriptor = font.get("FontDescriptor");
    if (!isMissing(descriptor) && descriptor.isDictionary() && !isMissing(descriptor.get("MissingWidth"))) {
        simple.fallback = objectNumber(descriptor.get("MissingWidth"));
    }
    var firstChar = isMissing(font.get("FirstChar")) ? 0 : objectNumber(font.get("FirstChar"));
    for (var j = 0; j < list.length; j++) simple.byCode[firstChar + j] = objectNumber(list.get(j));
    return simple;
}
