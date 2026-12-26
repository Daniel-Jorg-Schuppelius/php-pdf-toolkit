// Inhalt ausserhalb der sichtbaren Seite wirklich entfernen (nach lib.js,
// scrub-lib.js und tree-lib.js laden).
//
// Ein kleinerer Seitenrahmen blendet nur aus: Der Rest der Seite bleibt im
// Inhaltsstrom und laesst sich mit jedem Bearbeitungsprogramm wieder aufziehen
// (Nachscan 25.12.2026 N6-10). cutPage() nimmt ihn heraus:
// - Linien, Flaechen und Formen, die ganz ausserhalb liegen, aus dem
//   Inhaltsstrom der Seite und der Formen, die ueber die Kante reichen,
// - Text und Bildteile ueber die Schwaerzung von MuPDF (ohne schwarze Flaeche);
//   Bildpixel entfernt MuPDF ab 1.19 (gemessen: 1.17 nicht).
// Ein Buchstabe auf der Schnittkante soll nicht verschwinden, er bleibt ganz;
// Bilder enden an der Kante.
//
// Danach zeichnet MuPDF die Seite auf ein zaehlendes Geraet (pageMarks) und jedes
// Bild, das ueber die Kante reicht, auf ein kleines Raster (imageLook). Fehlt
// innen etwas oder sieht es anders aus, gilt die unveraenderte Seite (1.21
// verschiebt beim Schwaerzen manchen Text, 1.19 verliert selten eine Farbe, 1.25
// zerstoert Strichbilder im Inhaltsstrom); steht aussen noch etwas, sagt der
// Rueckgabewert es. So faellt auch auf, was die Schwaerzung gar nicht anfasst:
// Bilder in Fuellmustern und in Masken des Grafikzustands. Bilder, die ueber die
// Kante reichen, werden neu gepackt: Ein JPEG-Scan wird dadurch meist groesser.

// Breite der Kante in Punkten nach jeder Seite: Was nur sie beruehrt (eine
// Tabellenlinie auf dem Schnitt), zaehlt weder innen noch aussen
var CUT_SLACK = 0.75;

// Weiter ragt kein Buchstabe ueber die Kante; mehr Rand bliebe sonst stehen
var CUT_MAX_GROW = 72;

// So viele Buchstaben neben der Kante werden je Seite einzeln entfernt
var CUT_MAX_STRAYS = 1000;

// Zusaetzlicher Abstand in Punkten beim zweiten Versuch
var CUT_EXTRA = 12;

// Zeit fuer alle Seiten zusammen in Millisekunden; danach bleiben Seiten, wie
// sie sind (die Zeitgrenze des Aufrufs liegt bei mindestens 180 s)
var CUT_BUDGET = 90000;
var cutStarted = Date.now();

// Raster fuer ein Bild ueber der Kante: Punkte an der laengeren Seite
var CUT_LOOK = 240;

// Hat cutPage() auf einer Seite etwas ausserhalb gefunden?
var cutFound = false;

function newBounds() {
    return [Infinity, Infinity, -Infinity, -Infinity];
}

function addPoint(bounds, m, x, y) {
    var px = m[0] * x + m[2] * y + m[4];
    var py = m[1] * x + m[3] * y + m[5];
    if (px < bounds[0]) bounds[0] = px;
    if (py < bounds[1]) bounds[1] = py;
    if (px > bounds[2]) bounds[2] = px;
    if (py > bounds[3]) bounds[3] = py;
}

function rectBounds(rect, m) {
    var bounds = newBounds();
    addPoint(bounds, m, rect[0], rect[1]);
    addPoint(bounds, m, rect[2], rect[1]);
    addPoint(bounds, m, rect[0], rect[3]);
    addPoint(bounds, m, rect[2], rect[3]);
    return bounds;
}

// Liegt der Rahmen um mehr als slack ausserhalb? Negativ: ragt er weniger hinein?
function isBeyond(bounds, view, slack) {
    return bounds[2] < view[0] - slack || bounds[0] > view[2] + slack || bounds[3] < view[1] - slack || bounds[1] > view[3] + slack;
}

function isOutside(bounds, view) {
    return isBeyond(bounds, view, CUT_SLACK);
}

// Reicht der Rahmen nirgends ueber die Kante?
function isWithin(bounds, view) {
    return bounds[0] >= view[0] - CUT_SLACK && bounds[1] >= view[1] - CUT_SLACK && bounds[2] <= view[2] + CUT_SLACK && bounds[3] <= view[3] + CUT_SLACK;
}

// Strichstaerke; 1.27 gibt sie nur noch ueber eine Methode heraus
function strokeWidth(stroke) {
    if (typeof stroke.getLineWidth === "function") return stroke.getLineWidth();
    return stroke.lineWidth || stroke.linewidth || 0;
}

// Zeichnet ein Bild allein auf ein kleines Raster aus Graustufen:
//   inside - die Punkte im Ausschnitt
//   hidden - ausserhalb steht mehr als eine Farbe; null, wenn das Bild so knapp
//            uebersteht, dass dort kein ganzer Punkt liegt
function imageLook(draw, ctm, bounds, view) {
    var width = bounds[2] - bounds[0], height = bounds[3] - bounds[1];
    var scale = CUT_LOOK / Math.max(width, height);
    var columns = Math.max(1, Math.ceil(width * scale)), rows = Math.max(1, Math.ceil(height * scale));
    var gray = typeof DeviceGray === "undefined" ? ColorSpace.DeviceGray : DeviceGray;
    var raster = new Pixmap(gray, [0, 0, columns, rows], false);
    raster.clear(255);
    var device = new DrawDevice([scale, 0, 0, scale, -bounds[0] * scale, -bounds[1] * scale], raster);
    draw(device, gray);
    if (typeof device.close === "function") device.close();
    var edge = [(view[0] - bounds[0]) * scale, (view[1] - bounds[1]) * scale, (view[2] - bounds[0]) * scale, (view[3] - bounds[1]) * scale];
    var det = ctm[0] * ctm[3] - ctm[1] * ctm[2];
    var straight = (ctm[1] === 0 && ctm[2] === 0) || (ctm[0] === 0 && ctm[3] === 0);
    var inside = [], low = Infinity, high = -Infinity;
    for (var y = 0; y < rows; y++) for (var x = 0; x < columns; x++) {
        if (!straight) {
            // Schraeg liegende Bilder fuellen ihren Rahmen nicht aus
            var px = (x + 0.5) / scale + bounds[0] - ctm[4], py = (y + 0.5) / scale + bounds[1] - ctm[5];
            var u = (ctm[3] * px - ctm[2] * py) / det, v = (ctm[0] * py - ctm[1] * px) / det;
            if (!(u > 0.02 && u < 0.98 && v > 0.02 && v < 0.98)) continue;
        }
        if (x >= edge[0] + 1 && y >= edge[1] + 1 && x + 2 <= edge[2] && y + 2 <= edge[3]) inside.push(raster.getSample(x, y, 0));
        else if (x + 2 <= edge[0] || y + 2 <= edge[1] || x >= edge[2] + 1 || y >= edge[3] + 1) {
            var tone = raster.getSample(x, y, 0);
            if (tone < low) low = tone;
            if (tone > high) high = tone;
        }
    }
    return { inside: inside, hidden: high < low ? null : high - low > 2 };
}

// Sehen die Bilder ueber der Kante innen noch gleich aus?
function sameLooks(before, after) {
    if (before.length !== after.length) return false;
    for (var i = 0; i < before.length; i++) {
        var a = before[i].inside, b = after[i].inside;
        if (a.length !== b.length) return false;
        var sum = 0, far = 0;
        for (var p = 0; p < a.length; p++) {
            var difference = Math.abs(a[p] - b[p]);
            sum += difference;
            if (difference > 48) far++;
        }
        if (sum > 3 * a.length || far > 0.005 * a.length) return false;
    }
    return true;
}

// Was der Inhalt der Seite zeichnet, getrennt nach innen und aussen:
//   { inside, outside }  - Zahl der Zeichen, Linien und Flaechen, Bilder
//   place, tone          - Summe ihrer Lagen bzw. Farben und Strichstaerken innen:
//                          Verschiebt oder verfaerbt sich etwas, aendern sie sich
//   looks                - Bilder, die ueber die Kante reichen (imageLook)
//   grow                 - wie weit Buchstaben ueber die Kante ragen (Anzeige: links, oben, rechts, unten)
//   strays               - Mitte der Buchstaben, von denen nichts in den Ausschnitt ragt
// Koordinaten der Anzeige: sichtbare Seite, y nach unten.
function pageMarks(doc, index) {
    var page = doc.loadPage(index);
    var view = viewOf(page);
    var marks = { view: view, inside: 0, outside: 0, place: 0, tone: 0, looks: [], grow: [0, 0, 0, 0], strays: [] };

    // paint = [Farbwerte, Deckkraft, Strich]
    function toneOf(paint) {
        if (!paint) return 0;
        var sum = typeof paint[1] === "number" ? paint[1] : 0;
        for (var i = 0; paint[0] && i < paint[0].length; i++) sum += (i + 1) * paint[0][i];
        var stroke = paint[2];
        if (stroke) sum += strokeWidth(stroke);
        return sum;
    }
    function count(bounds, paint) {
        // Leere Pfade zeichnen nichts
        if (!(bounds[2] - bounds[0] > 0.01 || bounds[3] - bounds[1] > 0.01)) return false;
        if (isOutside(bounds, view)) { marks.outside++; return false; }
        if (isBeyond(bounds, view, -CUT_SLACK)) return false;
        marks.inside++;
        marks.place += bounds[0] + 3 * bounds[1];
        marks.tone += toneOf(paint);
        return true;
    }
    function text(object, ctm, paint) {
        object.walk({
            showGlyph: function (font, trm, glyph, unicode) {
                if (unicode === 32 || unicode === 160) return;
                var advance = 0.5;
                try { advance = font.advanceGlyph(glyph, 0) || 0.5; } catch (e) { advance = 0.5; }
                var bounds = rectBounds([0, -0.2, advance, 0.8], multiply(trm, ctm));
                if (!count(bounds, paint)) {
                    if (isBeyond(bounds, view, -0.01) && marks.strays.length <= CUT_MAX_STRAYS) {
                        var x = (bounds[0] + bounds[2]) / 2, y = (bounds[1] + bounds[3]) / 2;
                        var w = (bounds[2] - bounds[0]) / 10, h = (bounds[3] - bounds[1]) / 10;
                        marks.strays.push([x - w, y - h, x + w, y + h]);
                    }
                    return;
                }
                // MuPDF misst Buchstaben nach Ober- und Unterlaenge der Schrift, also hoeher
                var loose = rectBounds([0, -0.35, advance, 1.25], multiply(trm, ctm));
                var over = [view[0] - loose[0], view[1] - loose[1], loose[2] - view[2], loose[3] - view[3]];
                for (var i = 0; i < 4; i++) if (over[i] > marks.grow[i]) marks.grow[i] = Math.min(over[i], CUT_MAX_GROW);
            }
        });
    }
    function path(object, ctm, paint) {
        var bounds = newBounds();
        var from = null;
        function add(x, y) {
            if (from !== null) addPoint(bounds, ctm, from[0], from[1]);
            from = null;
            addPoint(bounds, ctm, x, y);
        }
        object.walk({
            // Ein Startpunkt ohne Linie zeichnet nichts
            moveTo: function (x, y) { from = [x, y]; },
            lineTo: add,
            curveTo: function (x1, y1, x2, y2, x3, y3) { add(x1, y1); add(x2, y2); add(x3, y3); },
            closePath: function () {}
        });
        count(bounds, paint);
    }
    function image(ctm, draw) {
        var bounds = rectBounds([0, 0, 1, 1], ctm);
        if (count(bounds) && !isWithin(bounds, view)) marks.looks.push(imageLook(draw, ctm, bounds, view));
    }
    function stencil(object, ctm) {
        image(ctm, function (device, gray) { device.fillImageMask(object, ctm, gray, [0], 1); });
    }
    var device = {
        fillText: function (object, ctm, space, color, alpha) { text(object, ctm, [color, alpha]); },
        strokeText: function (object, stroke, ctm, space, color, alpha) { text(object, ctm, [color, alpha]); },
        clipText: function (object, ctm) { text(object, ctm); },
        clipStrokeText: function (object, stroke, ctm) { text(object, ctm); },
        ignoreText: function (object, ctm) { text(object, ctm); },
        fillPath: function (object, evenOdd, ctm, space, color, alpha) { path(object, ctm, [color, alpha]); },
        strokePath: function (object, stroke, ctm, space, color, alpha) { path(object, ctm, [color, alpha, stroke]); },
        fillImage: function (object, ctm) { image(ctm, function (device) { device.fillImage(object, ctm, 1); }); },
        fillImageMask: stencil,
        clipImageMask: stencil
    };
    // Nur der Seiteninhalt: Anmerkungen liegen daneben, cutPage() aendert sie nicht
    if (typeof page.runPageContents === "function") page.runPageContents(device, [1, 0, 0, 1, 0, 0]);
    else page.run(device, [1, 0, 0, 1, 0, 0], true);
    return marks;
}

// Zahlen zwischen from und to im Inhaltsstrom, Byte fuer Byte gelesen: Der Weg
// ueber Zeichenketten kostet bei grossen Seiten Sekunden, und MuJS bis 1.21 liest
// negative ganze Zahlen aus Text als NaN
function operands(buffer, from, to) {
    var numbers = [];
    var value = 0, scale = 0, negative = false, digits = false;
    for (var i = from; i <= to; i++) {
        var b = i < to ? buffer[i] : 32;
        if (b >= 48 && b <= 57) {
            if (scale > 0) { value += (b - 48) / scale; scale *= 10; }
            else value = value * 10 + b - 48;
            digits = true;
        } else if (b === 46 && scale === 0) scale = 10;
        else {
            if (digits) numbers.push(negative ? -value : value);
            value = 0;
            scale = 0;
            digits = false;
            negative = b === 45;
        }
    }
    return numbers;
}

var PAINT_PATH = { "f": 1, "F": 1, "f*": 1, "B": 1, "B*": 1, "b": 1, "b*": 1, "S": 1, "s": 1 };

// Tiefer verschachtelt werden Formen nicht durchsucht
var CUT_FORM_DEPTH = 8;

// Ressourcen einer Form ohne die, die ihr Inhalt nicht nennt; dasselbe Objekt,
// wenn keine ueberzaehlig ist
function slimResources(job, form, resources) {
    var holder = job.doc.newDictionary();
    holder.put("Contents", form);
    var names = usedNames(holder, resources);
    if (names === null) { job.unsure = true; return resources; }
    var spare = false;
    eachEntry(resources, function (kind, group) {
        if (SHARED_KINDS.indexOf(kind) < 0) return;
        for (var name in namedEntries(group)) if (names.indexOf(name) < 0) spare = true;
    });
    return spare ? ownResources(job.doc, resources, names, function () { job.unsure = true; }) : resources;
}

// Ressourcen mit weiteren Formen; null, wenn sich das Woerterbuch nicht kopieren
// laesst (Namen nur aus Ziffern, siehe namedEntries())
function withForms(doc, resources, forms) {
    var entries = namedEntries(resources.get("XObject"));
    var group = doc.newDictionary();
    var name;
    for (name in entries) {
        if (/^[0-9]+$/.test(name)) return null;
        group.put(name, entries[name]);
    }
    for (name in forms) group.put(name, forms[name]);
    var copy = doc.newDictionary();
    eachEntry(resources, function (kind, value) { if (kind !== "XObject") copy.put(kind, value); });
    copy.put("XObject", group);
    return copy;
}

// Ein Bild, das bei place gezeichnet wird, ohne die Pixel ausserhalb von view oder,
// mit areas, unter diesen Flaechen (Nutzerraum). Geschnitten wird es allein auf
// einer Seite in seinem Dokument helper; null, wenn MuPDF es dort nicht anfasst.
function cutAlone(helper, image, place, view, areas) {
    var before = objectKey(image);
    var group = helper.newDictionary();
    group.put("Im", image);
    var resources = helper.newDictionary();
    resources.put("XObject", group);
    var numbers = [];
    for (var i = 0; i < 6; i++) numbers.push(decimal(place[i]));
    helper.insertPage(-1, helper.addPage(view, 0, resources, "0 g q " + numbers.join(" ") + " cm /Im Do Q"));
    var page = helper.findPage(0);
    if (areas) redactAreas(helper, 0, page, areas.map(function (area) { return [area[0] - view[0], view[3] - area[3], area[2] - view[0], view[3] - area[1]]; }), 2, 1, 0);
    else redactAround(helper, 0, page, [0, 0, view[2] - view[0], view[3] - view[1]], [0, 0, 0, 0], 2, 1, 0);
    var cut = null;
    var left = page.get("Resources");
    if (!isMissing(left)) eachEntry(left, function (kind, entries) {
        if (kind === "XObject") eachEntry(entries, function (name, value) { cut = value; });
    });
    return cut === null || objectKey(cut) === before ? null : cut;
}

// Dasselbe in einem eigenen Dokument und ohne die Masken des Bildes
function cutPixels(target, source, place, view, areas) {
    var helper = new PDFDocument();
    var image = helper.graftObject(source);
    var masks = ["SMask", "Mask"];
    for (var m = 0; m < masks.length; m++) if (hasKey(image, masks[m])) image.delete(masks[m]);
    var cut = cutAlone(helper, image, place, view, areas);
    return cut === null ? null : target.graftObject(cut);
}

// Ein Bild samt Masken als Kopie, die an der Kante endet oder, mit job.areas,
// unter diesen Flaechen leer ist; null, wenn es sich so nicht schneiden laesst
function cutImage(job, image, place) {
    var key = objectKey(image) + ":" + place.join(",");
    if (job.cuts[key] !== undefined) return job.cuts[key];
    job.cuts[key] = null;
    var softMask = image.get("SMask"), mask = image.get("Mask");
    // Eine Farbe als Maske (Mask als Liste) und eine Maske im JPEG-2000-Strom
    // gingen beim Neupacken verloren
    if (hasKey(image, "SMaskInData") || (!isMissing(mask) && !mask.isStream())) return null;
    var copy = cutPixels(job.doc, image, place, job.view, job.areas);
    if (copy === null) return null;
    var part;
    if (!isMissing(softMask)) {
        part = cutPixels(job.doc, softMask, place, job.view, job.areas);
        if (part === null) return null;
        if (hasKey(softMask, "Matte")) part.put("Matte", softMask.get("Matte"));
        copy.put("SMask", part);
    } else if (!isMissing(mask)) {
        part = cutPixels(job.doc, mask, place, job.view, job.areas);
        if (part === null) return null;
        copy.put("Mask", part);
    }
    var kept = ["Interpolate", "Intent", "OC"];
    for (var k = 0; k < kept.length; k++) if (hasKey(image, kept[k])) copy.put(kept[k], image.get(kept[k]));
    job.cuts[key] = copy;
    return copy;
}

// Nimmt aus einem Inhaltsstrom, was ganz ausserhalb von job.view (Nutzerraum)
// liegt: Formen, mit job.paths auch Linien und Flaechen; dazu Auszeichnungen, in
// denen nichts mehr steht. Formen, die ueber die Kante reichen, werden ebenso
// durchgesehen und durch eine Kopie ersetzt, mit job.images auch Bilder.
//   job = { doc, view, paths, images, cuts, unsure }; unsure = eine Form blieb, wie
//   sie ist; cuts = schon geschnittene Bilder
// Liefert { buffer, resources } oder null, wenn alles bleibt.
function trimContent(job, buffer, resources, ctm, width, depth) {
    var edits = [];
    var base = [ctm, width];
    var saved = [];
    var bounds = newBounds();
    var pieces = [];
    var clips = false;
    var xobjects = isMissing(resources) || !resources.isDictionary() ? {} : namedEntries(resources.get("XObject"));
    var forms = {};
    var added = 0;
    var marked = false;

    function reset() {
        bounds = newBounds();
        pieces = [];
        clips = false;
    }
    // Strichstaerke im Nutzerraum, halb nach aussen
    function outside(extra) {
        return bounds[2] >= bounds[0] && isOutside([bounds[0] - extra, bounds[1] - extra, bounds[2] + extra, bounds[3] + extra], job.view);
    }
    // Neue Form ohne das, was ausserhalb liegt; null, wenn sie bleibt
    function trimForm(form, place) {
        var own = form.get("Resources");
        var source = form.readStream();
        // Eine Form ohne eigene Ressourcen benutzt die ihrer Umgebung
        if (isMissing(own)) {
            var shared = trimContent(job, source, resources, place, width, depth + 1);
            if (shared === null) return null;
            if (shared.resources !== resources) { job.unsure = true; return null; }
            return formCopy(job.doc, form, shared.buffer, null);
        }
        var inner = trimContent(job, source, own, place, width, depth + 1);
        if (inner === null) {
            var slim = slimResources(job, form, own);
            return slim === own ? null : formCopy(job.doc, form, source, slim);
        }
        var copy = formCopy(job.doc, form, inner.buffer, inner.resources);
        copy.put("Resources", slimResources(job, copy, inner.resources));
        return copy;
    }
    function useForm(name, start, end) {
        var form = xobjects[name];
        if (isMissing(form) || !form.isStream()) return;
        var isForm = nameOf(form.get("Subtype")) === "Form";
        var box = isForm ? toRect(form.get("BBox")) : [0, 0, 1, 1];
        if (box === null) return;
        var place = isForm ? multiply(formMatrix(form), ctm) : ctm;
        var frame = rectBounds(box, place);
        if (isOutside(frame, job.view)) {
            edits.push({ start: start, end: end, text: " " });
            return;
        }
        if (isForm ? frame[0] >= job.view[0] && frame[1] >= job.view[1] && frame[2] <= job.view[2] && frame[3] <= job.view[3] : !job.images || isWithin(frame, job.view)) return;
        if (depth >= CUT_FORM_DEPTH) { job.unsure = true; return; }
        var copy = isForm ? trimForm(form, place) : cutImage(job, form, place);
        if (copy === null) return;
        var fresh = "Cut" + depth + "x" + added;
        while (xobjects[fresh] !== undefined) fresh += "x";
        added++;
        forms[fresh] = copy;
        edits.push({ start: start, end: end, text: "/" + fresh + " Do" });
    }
    scanContent(buffer, function (op, start, end, strings, names) {
        var n;
        switch (op) {
            case "q": saved.push([ctm, width]); return;
            case "Q": var last = saved.length > 0 ? saved.pop() : base; ctm = last[0]; width = last[1]; return;
            case "cm": n = operands(buffer, start, end); if (n.length === 6) ctm = multiply(n, ctm); return;
            case "w": n = operands(buffer, start, end); if (n.length === 1) width = n[0]; return;
            case "m": case "l": case "c": case "v": case "y": case "re":
                if (!job.paths) return;
                pieces.push({ start: start, end: end, text: " " });
                n = operands(buffer, start, end);
                if (op === "re") {
                    addPoint(bounds, ctm, n[0], n[1]);
                    addPoint(bounds, ctm, n[0] + n[2], n[1]);
                    addPoint(bounds, ctm, n[0], n[1] + n[3]);
                    addPoint(bounds, ctm, n[0] + n[2], n[1] + n[3]);
                } else for (var i = 0; i + 1 < n.length; i += 2) addPoint(bounds, ctm, n[i], n[i + 1]);
                return;
            case "h": pieces.push({ start: start, end: end, text: " " }); return;
            case "W": case "W*": clips = true; return;
            case "n": reset(); return;
            case "BDC": case "BMC": marked = true; return;
            case "Do": if (names.length > 0) useForm(plainName(names[0]), start, end); return;
        }
        if (PAINT_PATH[op] !== 1) return;
        var stroked = op !== "f" && op !== "F" && op !== "f*";
        var extra = stroked ? Math.abs(width) * Math.sqrt(Math.abs(ctm[0] * ctm[3] - ctm[1] * ctm[2])) / 2 : 0;
        // Ein Pfad, der zugleich beschneidet, begrenzt weiter, was folgt: nur nicht mehr
        // zeichnen. Zwischen Pfad und Malbefehl stehen auch Farbe und Strichstaerke
        // (so schreibt es MuPDF 1.19); sie gelten weiter und bleiben.
        if (pieces.length > 0 && outside(extra)) {
            if (!clips) for (var p = 0; p < pieces.length; p++) edits.push(pieces[p]);
            edits.push({ start: end - op.length, end: end, text: clips ? "n" : " " });
        }
        reset();
    });
    if (added > 0) {
        var wider = withForms(job.doc, resources, forms);
        if (wider === null) {
            // Die Kopien lassen sich nicht eintragen: Diese Formen bleiben
            job.unsure = true;
            edits = edits.filter(function (edit) { return edit.text.charAt(0) !== "/"; });
        } else resources = wider;
    }
    var trimmed = edits.length === 0 ? buffer : applyEdits(buffer, edits);
    var marks = marked ? emptyMarkEdits(trimmed) : null;
    if (marks !== null) trimmed = applyEdits(trimmed, marks);
    return trimmed === buffer ? null : { buffer: trimmed, resources: resources };
}

var SHOWS = { "Tj": 1, "TJ": 1, "'": 1, "\"": 1, "Do": 1, "sh": 1, "BI": 1, "EI": 1 };

// Auszeichnungen (BDC ... EMC), in denen nichts mehr gezeichnet wird: Ihre
// Angaben nennen den entfernten Text oft im Klartext (ActualText)
function emptyMarkEdits(buffer) {
    var edits = [];
    var open = [];
    scanContent(buffer, function (op, start, end) {
        if (op === "BDC" || op === "BMC") {
            open.push({ start: start, end: end, drawn: false });
            return;
        }
        if (op === "EMC") {
            var mark = open.pop();
            if (mark === undefined) return;
            if (mark.drawn) {
                if (open.length > 0) open[open.length - 1].drawn = true;
                return;
            }
            edits.push({ start: mark.start, end: mark.end, text: " " });
            edits.push({ start: start, end: end, text: " " });
            return;
        }
        if (open.length > 0 && (SHOWS[op] === 1 || PAINT_PATH[op] === 1)) open[open.length - 1].drawn = true;
    });
    edits.sort(function (a, b) { return a.start - b.start; });
    return edits.length === 0 ? null : edits;
}

// MuPDF loescht Bildpixel unter einer Schwaerzung verlaesslich erst ab 1.19; die
// Methode process() der Seite kam mit derselben Version
function erasesPixels(page) {
    return typeof page.process === "function";
}

// Schwaerzt Rechtecke der Anzeige ohne schwarze Flaeche; images, lines und text
// wie bei redactOutside()
function redactAreas(doc, index, page, areas, images, lines, text) {
    var loaded = doc.loadPage(index);
    var scale = viewScale(page, viewOf(loaded));
    for (var s = 0; s < areas.length; s++) {
        var annot = loaded.createAnnotation("Redact");
        annot.setRect([0, 0, 1, 1]);
        if (typeof annot.update === "function") annot.update();
        for (var i = 0; i < 4; i++) areas[s][i] /= scale;
        placeRedaction(doc, page, userRect(page, areas[s]));
    }
    loaded.applyRedactions(false, images, lines, text);
    if (hasKey(page, "Annots") && page.get("Annots").length === 0) page.delete("Annots");
}

// Schwaerzt vier Streifen rund um die sichtbare Seite;
// keep = Abstand der Streifen zur Kante (Anzeige: links, oben, rechts, unten)
function redactAround(doc, index, page, view, keep, images, lines, text) {
    var far = 20000;
    var inner = [view[0] - keep[0], view[1] - keep[1], view[2] + keep[2], view[3] + keep[3]];
    redactAreas(doc, index, page, [
        [inner[0] - far, inner[1] - far, inner[0], inner[3] + far],
        [inner[2], inner[1] - far, inner[2] + far, inner[3] + far],
        [inner[0] - far, inner[1] - far, inner[2] + far, inner[1]],
        [inner[0] - far, inner[3], inner[2] + far, inner[3] + far]
    ], images, lines, text);
}

// Seit 1.24 lassen sich Text, Bilder und Linien einzeln schwaerzen
function separatesKinds(page) {
    return typeof page.getBounds === "function";
}

// Bilder: 2 = Pixel entfernen, 0 = lassen; Linien (ab 1.24): 1 = entfernen,
// was ganz unter der Flaeche liegt; Text (ab 1.24): 0 = entfernen, 1 = lassen.
// Bilder und Linien enden genau an der Kante, Text braucht Abstand (grow). Vor
// 1.24 geht nur beides zusammen, und 1.19 verliert dabei die Maske eines Bildes:
// Dort schneidet trimContent() die Bilder einzeln (cutImage). In 1.17 heisst der
// Wert nur "Bilder lassen": Mit 0 wuerde es sie entfernen und stuerzt bei
// Strichbildern ab.
function redactOutside(doc, index, page, marks, extra) {
    var keep = [];
    for (var i = 0; i < 4; i++) keep.push(marks.grow[i] + extra);
    var loaded = doc.loadPage(index);
    if (separatesKinds(loaded)) redactAround(doc, index, page, marks.view, [0, 0, 0, 0], 2, 1, 1);
    redactAround(doc, index, page, marks.view, keep, erasesPixels(loaded) ? 0 : 2, 0, 0);
}

// Ragt ein Buchstabe ueber die Kante, bleiben daneben andere stehen, die ganz
// ausserhalb liegen: Der Streifen beginnt erst hinter dem, der am weitesten ragt.
// Sie gehen einzeln, jeder an seiner Mitte. Liefert die neue Zaehlung oder null,
// wenn danach innen etwas fehlt; die Seite ist dann wieder wie vorher.
function redactStrays(doc, index, page, marks) {
    var contents = page.get("Contents"), resources = page.get("Resources");
    redactAreas(doc, index, page, marks.strays, erasesPixels(doc.loadPage(index)) ? 0 : 2, 0, 0);
    var after = pageMarks(doc, index);
    if (sameInside(marks, after)) return after;
    page.put("Contents", contents);
    page.put("Resources", resources);
    return null;
}

// Steht innen noch dasselbe, an derselben Stelle und in derselben Farbe?
function sameInside(before, after) {
    return after.inside === before.inside && Math.abs(after.place - before.place) <= 0.5 + 0.05 * before.inside
        && Math.abs(after.tone - before.tone) <= 0.05 + 0.002 * before.inside && sameLooks(before.looks, after.looks);
}

// Ungenutzte Ressourcen entfernen; false = nicht lesbar
function tidyResources(doc, page) {
    var resources = page.get("Resources");
    if (isMissing(resources) || !resources.isDictionary()) return true;
    var names = usedNames(page, resources);
    if (names === null) return false;
    page.put("Resources", ownResources(doc, resources, names, function () {}));
    return true;
}

// Entfernt auf Seite index (0-basiert) alles ausserhalb der sichtbaren Seite.
// Liefert true, wenn danach nichts mehr davon in der Seite steht.
function cutPage(doc, index) {
    if (Date.now() - cutStarted > CUT_BUDGET) return false;
    var page = doc.findPage(index);
    var before;
    try {
        before = pageMarks(doc, index);
    } catch (e) {
        return false;
    }
    if (before.outside === 0 && before.looks.length === 0) return true;
    cutFound = true;

    var content = pageContent(page);
    if (content === null) return true;
    var oldContents = page.get("Contents");
    var oldResources = lookup(page, "Resources");
    if (isMissing(oldResources)) oldResources = doc.newDictionary();
    function write(buffer) {
        page.put("Contents", doc.addStream(buffer, doc.newDictionary()));
    }
    function restore() {
        page.put("Contents", oldContents);
        page.put("Resources", oldResources);
        return false;
    }
    // Der Schrift nach kann ein Buchstabe hoeher sein, als er aussieht: Fehlt danach
    // innen etwas, gilt ein zweiter Versuch mit Abstand zur Kante
    for (var extra = 0; extra <= CUT_EXTRA; extra += CUT_EXTRA) {
        var after;
        var unsure = false;
        try {
            // Ein eigener Strom: Andere Seiten koennen denselben benutzen
            write(content.buffer);
            redactOutside(doc, index, page, before, extra);
            after = pageMarks(doc, index);
            if (after.strays.length > 0 && after.strays.length <= CUT_MAX_STRAYS && sameInside(before, after)) after = redactStrays(doc, index, page, after) || after;
            repairInlineImages(doc, page);
            // Linien und Flaechen kennt die Schwaerzung vor 1.24 nicht, Formen und leere
            // Auszeichnungen laesst sie immer stehen
            var loaded = doc.loadPage(index);
            var job = { doc: doc, view: visibleBox(page), paths: after.outside > 0, images: erasesPixels(loaded) && !separatesKinds(loaded), cuts: {}, unsure: false };
            var trimmed = trimContent(job, pageContent(page).buffer, lookup(page, "Resources") || oldResources, [1, 0, 0, 1, 0, 0], 1, 0);
            if (trimmed !== null) {
                write(trimmed.buffer);
                page.put("Resources", trimmed.resources);
                after = pageMarks(doc, index);
            }
            if (job.unsure) unsure = true;
            if (!tidyResources(doc, page)) return restore();
        } catch (e) {
            return restore();
        }
        if (sameInside(before, after)) {
            if (after.outside > 0 || unsure) return false;
            if (before.looks.length === 0) return true;
            return erasesPixels(doc.loadPage(index)) && !after.looks.some(function (look) { return look.hidden; });
        }
        restore();
    }
    return false;
}
