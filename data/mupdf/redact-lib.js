// Bilder, mit denen die Schwaerzung von MuPDF nicht zurechtkommt (nach lib.js,
// scrub-lib.js, tree-lib.js und cut-lib.js laden).
//
// Fuellmuster: MuPDF schwaerzt, was der Inhaltsstrom der Seite und ihrer Formen zeichnet. Ein
// Kachelmuster (PatternType 1) nimmt es unveraendert mit: Die schwarze Flaeche deckt
// ein Bild darin nur zu, in der Datei steht es weiter ganz (gemessen 1.19 bis 1.27).
//
// Wo ein Muster zu sehen ist, weiss nur MuPDF selbst: Flaeche, Umriss und Schrift
// koennen es tragen. Gemessen wird an einem zweiten Exemplar der Datei, in dem jedes
// Muster statt seines Inhalts eine Marke zeichnet. Der naheliegende Weg ueber
// beginTile des Geraets scheidet aus: Jeder Aufruf belegt einen Platz, den MuPDF
// nicht freigibt, nach gut 60 stuerzt mutool ab (1.17 bis 1.27).

// Ein so kleines Bild (Bildpunkte je Seite), das eine Flaeche so oft fuellt, ist eine
// Schraffur, wie sie Windows fuer schattierte Tabellenzellen schreibt, kein Inhalt
var HATCH_PIXELS = 32;
var HATCH_REPEATS = 16;

// Ecke der Marke; ihre Breite nennt das Muster
var MARK_AT = 7919;

// Kachelmuster, die der Inhalt einer Seite erreicht: aus ihren Ressourcen, aus
// Formen, Masken, Type3-Zeichen und anderen Mustern; je { stream, resources }
function tilingPatterns(page) {
    var found = [];
    var queue = [];
    var doneResources = {}, doneStreams = {};
    collectContentStreams(lookup(page, "Resources"), queue, doneResources, null);
    while (queue.length > 0) {
        var job = queue.pop();
        var id = objectKey(job.stream);
        if (id > 0) {
            if (doneStreams[id]) continue;
            doneStreams[id] = true;
        }
        var own = job.noOwn ? null : job.stream.get("Resources");
        var resources = isMissing(own) ? job.resources : own;
        if (hasKey(job.stream, "PatternType")) found.push({ stream: job.stream, resources: resources });
        collectContentStreams(resources, queue, doneResources, null);
    }
    return found;
}

function inverse(m) {
    var det = m[0] * m[3] - m[1] * m[2];
    if (!(Math.abs(det) > 1e-9)) return null;
    return [m[3] / det, -m[1] / det, -m[2] / det, m[0] / det, (m[2] * m[5] - m[3] * m[4]) / det, (m[1] * m[4] - m[0] * m[5]) / det];
}

// Rahmen ohne bekannte Grenze; endliche Zahlen, weil Unendlich mal 0 keine ist
var NO_LIMIT = 1e7;

function everywhere() {
    return [-NO_LIMIT, -NO_LIMIT, NO_LIMIT, NO_LIMIT];
}

// Was eine Seite zeichnet:
//   images - { box, pixels }: Rahmen und Bildpunkte der laengeren Seite
//   uses   - { pattern, ctm, area }: Nummer des Musters aus der Marke, seine Lage und
//            der Rahmen der Flaeche, die es fuellt
function drawnContent(doc, index) {
    var page = doc.loadPage(index);
    var result = { images: [], uses: [] };
    var clips = [];
    function clip(bounds) {
        clips.push(bounds);
    }
    function area() {
        var box = everywhere();
        for (var i = 0; i < clips.length; i++) box = [Math.max(box[0], clips[i][0]), Math.max(box[1], clips[i][1]), Math.min(box[2], clips[i][2]), Math.min(box[3], clips[i][3])];
        return box;
    }
    function points(path) {
        var list = [];
        function add(x, y) { list.push([x, y]); }
        path.walk({
            moveTo: add,
            lineTo: add,
            curveTo: function (x1, y1, x2, y2, x3, y3) { add(x1, y1); add(x2, y2); add(x3, y3); },
            closePath: function () {}
        });
        return list;
    }
    function pathBounds(path, ctm) {
        var bounds = newBounds();
        points(path).forEach(function (point) { addPoint(bounds, ctm, point[0], point[1]); });
        return bounds;
    }
    // Buchstaben mit reichlich Rand
    function textBounds(text, ctm) {
        var bounds = newBounds();
        text.walk({
            showGlyph: function (font, trm) {
                var box = rectBounds([-1, -1, 2, 2], multiply(trm, ctm));
                addPoint(bounds, [1, 0, 0, 1, 0, 0], box[0], box[1]);
                addPoint(bounds, [1, 0, 0, 1, 0, 0], box[2], box[3]);
            }
        });
        return bounds;
    }
    // Umriss: Strichstaerke nach aussen, mit Spitzen; unbekannt = keine Grenze
    function widened(bounds, stroke, ctm) {
        var width = strokeWidth(stroke);
        if (!(width > 0)) return everywhere();
        var extra = 5 * width * Math.max(Math.abs(ctm[0]) + Math.abs(ctm[2]), Math.abs(ctm[1]) + Math.abs(ctm[3]));
        return [bounds[0] - extra, bounds[1] - extra, bounds[2] + extra, bounds[3] + extra];
    }
    function image(object, ctm) {
        result.images.push({ box: rectBounds([0, 0, 1, 1], ctm), pixels: Math.max(object.getWidth(), object.getHeight()) });
    }
    var device = {
        fillPath: function (path, evenOdd, ctm) {
            var list = points(path);
            if (list.length < 3 || list[0][0] !== MARK_AT || list[0][1] !== MARK_AT || list[1][1] !== MARK_AT || list[2][0] !== MARK_AT) return;
            result.uses.push({ pattern: list[1][0] - MARK_AT - 1, ctm: ctm, area: area() });
        },
        fillImage: image,
        fillImageMask: image,
        clipImageMask: function (object, ctm) { image(object, ctm); clip(rectBounds([0, 0, 1, 1], ctm)); },
        clipPath: function (path, evenOdd, ctm) { clip(pathBounds(path, ctm)); },
        clipStrokePath: function (path, stroke, ctm) { clip(widened(pathBounds(path, ctm), stroke, ctm)); },
        clipText: function (text, ctm) { clip(textBounds(text, ctm)); },
        clipStrokeText: function (text, stroke, ctm) { clip(widened(textBounds(text, ctm), stroke, ctm)); },
        // Nach einer Maske folgt ein popClip wie nach einem Ausschnitt
        endMask: function () { clip(everywhere()); },
        popClip: function () { clips.pop(); }
    };
    if (typeof page.runPageContents === "function") page.runPageContents(device, [1, 0, 0, 1, 0, 0]);
    else page.run(device, [1, 0, 0, 1, 0, 0], true);
    // Geht die Rechnung nicht auf, gilt keine Grenze
    if (clips.length > 0) result.uses.forEach(function (use) { use.area = everywhere(); });
    return result;
}

// Rechtecke der Anzeige in den Koordinaten, in denen MuPDF die Seite zeichnet
function drawnRects(doc, index, rects) {
    var view = viewOf(doc.loadPage(index));
    var scale = viewScale(doc.findPage(index), view);
    return rects.map(function (rect) { return [rect[0] * scale + view[0], rect[1] * scale + view[1], rect[2] * scale + view[0], rect[3] * scale + view[1]]; });
}

// Wie viele Wiederholungen eines Bildes eine Flaeche beruehrt
function repeats(box, area, steps) {
    var count = 1;
    for (var axis = 0; axis < 2; axis++) {
        var step = Math.abs(steps[axis]);
        if (!(step > 0)) continue;
        count *= Math.max(0, Math.floor((area[axis + 2] - box[axis]) / step) - Math.ceil((area[axis] - box[axis + 2]) / step) + 1);
    }
    return count;
}

// Seiten (1-basiert), auf denen ein Rechteck ein Bild in einem Fuellmuster
// beruehrt; perPage = { Seite: Rechtecke in Anzeigekoordinaten }, path = dieselbe
// Datei fuer das zweite Exemplar. Im Zweifel zaehlt die Seite mit.
function pagesWithPatternImages(doc, path, perPage) {
    var numbers = Object.keys(perPage).filter(function (number) { return tilingPatterns(doc.findPage(number - 1)).length > 0; });
    if (numbers.length === 0) return [];
    var probe = openPdf(path);
    var patterns = [];
    var known = {};
    numbers.forEach(function (number) {
        tilingPatterns(probe.findPage(number - 1)).forEach(function (pattern) {
            var id = objectKey(pattern.stream);
            if (id > 0 && known[id]) return;
            known[id] = true;
            var steps = [pattern.stream.get("XStep"), pattern.stream.get("YStep")].map(function (step) { return isMissing(step) ? 0 : step.valueOf(); });
            patterns.push({ stream: pattern.stream, resources: pattern.resources, content: pattern.stream.readStream(), steps: steps, images: null });
        });
    });
    // Erst alle lesen, dann ersetzen: Ein Muster kann ein anderes benutzen
    patterns.forEach(function (pattern, number) {
        var mark = new Buffer();
        mark.writeLine([MARK_AT, MARK_AT, "m", MARK_AT + number + 1, MARK_AT, "l", MARK_AT, MARK_AT + 1, "l f"].join(" "));
        pattern.stream.writeStream(mark);
    });

    // Bilder eines Musters in seinem eigenen Raum, gemessen an einer Seite, die nur
    // seinen Inhalt zeigt. Ein Muster im Muster zaehlt mit seiner ganzen Flaeche.
    function imagesOf(pattern) {
        if (pattern.images !== null) return pattern.images;
        pattern.images = [];
        var form = probe.newDictionary();
        form.put("Type", probe.newName("XObject"));
        form.put("Subtype", probe.newName("Form"));
        form.put("BBox", pattern.stream.get("BBox"));
        if (!isMissing(pattern.resources)) form.put("Resources", pattern.resources);
        var group = probe.newDictionary();
        group.put("Pt", probe.addStream(pattern.content, form));
        var resources = probe.newDictionary();
        resources.put("XObject", group);
        probe.insertPage(-1, probe.addPage([0, 0, 100, 100], 0, resources, "/Pt Do"));
        var own = drawnContent(probe, probe.countPages() - 1);
        var flip = [1, 0, 0, -1, 0, 100];
        own.images.forEach(function (image) { pattern.images.push({ box: rectBounds(image.box, flip), pixels: image.pixels }); });
        own.uses.forEach(function (use) {
            if (imagesOf(patterns[use.pattern]).length > 0) pattern.images.push({ box: rectBounds(use.area, flip), pixels: Infinity });
        });
        return pattern.images;
    }
    function isHit(use, rect) {
        if (isBeyond(use.area, rect, 0)) return false;
        var pattern = patterns[use.pattern];
        var back = inverse(use.ctm);
        return imagesOf(pattern).some(function (image) {
            if (back === null) return true;
            if (image.pixels <= HATCH_PIXELS && use.area[2] < NO_LIMIT && repeats(image.box, rectBounds(use.area, back), pattern.steps) >= HATCH_REPEATS) return false;
            return repeats(image.box, rectBounds(rect, back), pattern.steps) > 0;
        });
    }
    return numbers.filter(function (number) {
        var uses = drawnContent(probe, number - 1).uses;
        return uses.length > 0 && drawnRects(probe, number - 1, perPage[number]).some(function (rect) {
            return uses.some(function (use) { return isHit(use, rect); });
        });
    });
}
