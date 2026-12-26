// Bilder, mit denen die Schwaerzung von MuPDF nicht zurechtkommt (nach lib.js,
// scrub-lib.js, tree-lib.js und cut-lib.js laden).
//
// Fuellmuster: MuPDF schwaerzt, was der Inhaltsstrom der Seite und ihrer Formen
// zeichnet. Ein Kachelmuster (PatternType 1) nimmt es unveraendert mit: Die schwarze
// Flaeche deckt ein Bild darin nur zu, in der Datei steht es weiter ganz (gemessen
// 1.19 bis 1.27). Ebenso die Maske eines Grafikzustands (ExtGState, SMask).
//
// Wo ein Muster zu sehen ist, weiss nur MuPDF selbst: Flaeche, Umriss und Schrift
// koennen es tragen. Gemessen wird an einem zweiten Exemplar der Datei, in dem jedes
// Muster statt seines Inhalts eine Marke zeichnet. Der naheliegende Weg ueber
// beginTile des Geraets scheidet aus: Jeder Aufruf belegt einen Platz, den MuPDF
// nicht freigibt, nach gut 60 stuerzt mutool ab (1.17 bis 1.27). Masken zeichnet
// MuPDF mit, was zwischen beginMask und endMask kommt, gehoert dazu.
//
// Bilder mit eigener Maske: MuPDF 1.19 verliert die Maske beim Schwaerzen, das Bild
// deckt danach seine ganze Flaeche zu. eraseMaskedImages() schneidet Bild und Maske
// dort einzeln.

// Ein so kleines Bild (Bildpunkte je Seite), das eine Flaeche so oft fuellt, ist eine
// Schraffur, wie sie Windows fuer schattierte Tabellenzellen schreibt, kein Inhalt
var HATCH_PIXELS = 32;
var HATCH_REPEATS = 16;

// Ecke der Marke; ihre Breite nennt das Muster
var MARK_AT = 7919;

// Was der Inhalt einer Seite erreicht, aus ihren Ressourcen, aus Formen, Masken,
// Type3-Zeichen und Mustern:
//   patterns - Kachelmuster, je { stream, resources }
//   masked   - setzt ein Grafikzustand eine Maske?
function reachedContent(page) {
    var found = { patterns: [], masked: false };
    var queue = [];
    var doneResources = {}, doneStreams = {};
    collectContentStreams(lookup(page, "Resources"), queue, doneResources, null);
    while (queue.length > 0) {
        var job = queue.pop();
        if (job.mask) found.masked = true;
        var id = objectKey(job.stream);
        if (id > 0) {
            if (doneStreams[id]) continue;
            doneStreams[id] = true;
        }
        var own = job.noOwn ? null : job.stream.get("Resources");
        var resources = isMissing(own) ? job.resources : own;
        if (hasKey(job.stream, "PatternType")) found.patterns.push({ stream: job.stream, resources: resources });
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
//   images - { box, pixels, clip, masking }: Rahmen, Bildpunkte der laengeren Seite;
//            clip = nur als Ausschnitt benutzt, etwa die Maske eines Bildes;
//            masking = gehoert zur Maske eines Grafikzustands
//   uses   - { pattern, ctm, area }: Nummer des Musters aus der Marke, seine Lage und
//            der Rahmen der Flaeche, die es fuellt
function drawnContent(doc, index) {
    var page = doc.loadPage(index);
    var result = { images: [], uses: [] };
    var clips = [];
    var masks = 0;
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
    function add(object, ctm, clip) {
        result.images.push({ box: rectBounds([0, 0, 1, 1], ctm), pixels: Math.max(object.getWidth(), object.getHeight()), clip: clip, masking: masks > 0 });
    }
    function image(object, ctm) {
        add(object, ctm, false);
    }
    var device = {
        fillPath: function (path, evenOdd, ctm) {
            var list = points(path);
            if (list.length < 3 || list[0][0] !== MARK_AT || list[0][1] !== MARK_AT || list[1][1] !== MARK_AT || list[2][0] !== MARK_AT) return;
            result.uses.push({ pattern: list[1][0] - MARK_AT - 1, ctm: ctm, area: area() });
        },
        fillImage: image,
        fillImageMask: image,
        clipImageMask: function (object, ctm) { add(object, ctm, true); clip(rectBounds([0, 0, 1, 1], ctm)); },
        clipPath: function (path, evenOdd, ctm) { clip(pathBounds(path, ctm)); },
        clipStrokePath: function (path, stroke, ctm) { clip(widened(pathBounds(path, ctm), stroke, ctm)); },
        clipText: function (text, ctm) { clip(textBounds(text, ctm)); },
        clipStrokeText: function (text, stroke, ctm) { clip(widened(textBounds(text, ctm), stroke, ctm)); },
        beginMask: function () { masks++; },
        // Nach einer Maske folgt ein popClip wie nach einem Ausschnitt
        endMask: function () { masks--; clip(everywhere()); },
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

// Wo ein Rechteck ein Bild beruehrt, das MuPDF nicht schwaerzt: Orte der Form
// "pattern-image@page:2" (Fuellmuster) und "mask-image@page:2" (Maske eines
// Grafikzustands), Seiten 1-basiert. perPage = { Seite: Rechtecke in
// Anzeigekoordinaten }, path = dieselbe Datei fuer das zweite Exemplar. Im Zweifel
// zaehlt die Seite mit.
function lockedImages(doc, path, perPage) {
    var patterned = false;
    var numbers = Object.keys(perPage).filter(function (number) {
        var reached = reachedContent(doc.findPage(number - 1));
        if (reached.patterns.length > 0) patterned = true;
        return reached.patterns.length > 0 || reached.masked;
    });
    var probe = patterned ? openPdf(path) : doc;
    var patterns = [];
    var known = {};
    if (patterned) numbers.forEach(function (number) {
        reachedContent(probe.findPage(number - 1)).patterns.forEach(function (pattern) {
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
    var places = [];
    numbers.forEach(function (number) {
        var drawn = drawnContent(probe, number - 1);
        var rects = drawnRects(probe, number - 1, perPage[number]);
        if (rects.some(function (rect) { return drawn.uses.some(function (use) { return isHit(use, rect); }); })) places.push("pattern-image@page:" + number);
        if (rects.some(function (rect) { return drawn.images.some(function (image) { return image.masking && !isBeyond(image.box, rect, 0); }); })) places.push("mask-image@page:" + number);
    });
    return places;
}

// ------------------------------------------------------------ Bilder mit eigener Maske

// Verliert dieses MuPDF beim Schwaerzen die Maske eines Bildes (gemessen: nur 1.19)?
// Nachgesehen an einem Bild aus 2 x 2 Punkten.
function losesMasks() {
    var helper = new PDFDocument();
    function image(mask) {
        var data = new Buffer();
        for (var i = 0; i < 4; i++) data.writeByte(i * 80);
        var dict = helper.newDictionary();
        dict.put("Type", helper.newName("XObject"));
        dict.put("Subtype", helper.newName("Image"));
        dict.put("Width", 2);
        dict.put("Height", 2);
        dict.put("BitsPerComponent", 8);
        dict.put("ColorSpace", helper.newName("DeviceGray"));
        if (mask !== null) dict.put("SMask", mask);
        return helper.addStream(data, dict);
    }
    var cut = cutAlone(helper, image(image(null)), [2, 0, 0, 2, 0, 0], [0, 0, 2, 2], [[0, 0, 1, 2]]);
    return cut === null || !hasKey(cut, "SMask");
}

// Nimmt aus den Bildern eines Inhaltsstroms und seiner Formen die Pixel unter
// job.areas (Nutzerraum): Kopien treten an ihre Stelle. Bilder im Inhaltsstrom
// selbst, die eine Flaeche beruehrt, fallen ganz weg - so haelt es auch MuPDF 1.19.
//   job = { doc, view, areas, look, frames, masked, cuts, unsure }; look = nur
//   nachsehen: frames = Rahmen der Bilder darunter, masked = eines davon hat eine
//   Maske; unsure = ein Bild blieb, wie es ist
// Liefert { buffer, resources } oder null, wenn alles bleibt.
function eraseImages(job, buffer, resources, ctm, depth) {
    var edits = [];
    var base = ctm;
    var saved = [];
    var inline = -1;
    var xobjects = isMissing(resources) || !resources.isDictionary() ? {} : namedEntries(resources.get("XObject"));
    var copies = {};
    var added = 0;

    function covered(frame) {
        return job.areas.some(function (area) { return !isBeyond(frame, area, 0); });
    }
    function eraseForm(form) {
        if (depth >= CUT_FORM_DEPTH) { job.unsure = true; return null; }
        var own = form.get("Resources");
        // Eine Form ohne eigene Ressourcen benutzt die ihrer Umgebung
        var inner = eraseImages(job, form.readStream(), isMissing(own) ? resources : own, multiply(formMatrix(form), ctm), depth + 1);
        return inner === null ? null : formCopy(job.doc, form, inner.buffer, inner.resources);
    }
    function eraseImage(image, frame) {
        job.frames.push(frame);
        var mask = image.get("Mask");
        if (hasKey(image, "SMask") || (!isMissing(mask) && mask.isStream())) job.masked = true;
        if (job.look) return null;
        var copy = cutImage(job, image, ctm);
        if (copy === null) job.unsure = true;
        return copy;
    }
    function endInline(at) {
        if (inline >= 0) edits.push({ start: inline, end: at, text: " " });
        inline = -1;
    }
    scanContent(buffer, function (op, start, end, strings, names) {
        endInline(start);
        switch (op) {
            case "q": saved.push(ctm); return;
            case "Q": ctm = saved.length > 0 ? saved.pop() : base; return;
            case "cm": var n = operands(buffer, start, end); if (n.length === 6) ctm = multiply(n, ctm); return;
            case "BI":
                var there = rectBounds([0, 0, 1, 1], ctm);
                if (!covered(there)) return;
                job.frames.push(there);
                inline = start;
                return;
            case "Do": break;
            default: return;
        }
        var object = names.length > 0 ? xobjects[plainName(names[0])] : null;
        if (isMissing(object) || !object.isStream()) return;
        var isForm = nameOf(object.get("Subtype")) === "Form";
        var box = isForm ? toRect(object.get("BBox")) : [0, 0, 1, 1];
        if (box === null) return;
        var frame = rectBounds(box, isForm ? multiply(formMatrix(object), ctm) : ctm);
        if (!covered(frame)) return;
        var copy = isForm ? eraseForm(object) : eraseImage(object, frame);
        if (copy === null) return;
        var fresh = "Cut" + depth + "x" + added;
        while (xobjects[fresh] !== undefined) fresh += "x";
        added++;
        copies[fresh] = copy;
        edits.push({ start: start, end: end, text: "/" + fresh + " Do" });
    });
    endInline(buffer.length);
    if (job.look || edits.length === 0) return null;
    if (added > 0) resources = withForms(job.doc, resources, copies);
    if (resources === null) { job.unsure = true; return null; }
    return { buffer: applyEdits(buffer, edits), resources: resources };
}

// Hat der Durchlauf jedes Bild gesehen, das MuPDF unter den Flaechen zeichnet? Er
// liest den Inhaltsstrom selbst, und ein uebersehenes Bild bliebe zugedeckt stehen.
function sawAllImages(job, index, rects) {
    var page = job.doc.findPage(index);
    var view = viewOf(job.doc.loadPage(index));
    var scale = viewScale(page, view);
    var frames = job.frames.slice();
    return drawnContent(job.doc, index).images.every(function (image) {
        var box = [(image.box[0] - view[0]) / scale, (image.box[1] - view[1]) / scale, (image.box[2] - view[0]) / scale, (image.box[3] - view[1]) / scale];
        if (rects.every(function (rect) { return isBeyond(box, rect, -0.1); })) return true;
        var user = userRect(page, box);
        for (var f = 0; f < frames.length; f++) {
            if (!user.every(function (value, i) { return Math.abs(value - frames[f][i]) < 0.5; })) continue;
            if (!image.clip) frames.splice(f, 1);
            return true;
        }
        return false;
    });
}

// Nimmt die Pixel unter den Rechtecken (Anzeige) aus allen Bildern der Seite, einzeln
// und samt Maske, wenn eines eine Maske hat und dieses MuPDF sie verliert. true =
// erledigt, applyRedactions() darf die Bilder lassen; false = die Seite ist
// unveraendert, MuPDF muss sie selbst schwaerzen.
function eraseMaskedImages(doc, index, rects) {
    var loaded = doc.loadPage(index);
    if (!erasesPixels(loaded) || separatesKinds(loaded)) return false;
    var page = doc.findPage(index);
    var content = pageContent(page), resources = lookup(page, "Resources");
    var areas = rects.map(function (rect) { return userRect(page, rect); });
    if (content === null || isMissing(resources) || areas.indexOf(null) >= 0) return false;
    var job = { doc: doc, view: visibleBox(page), areas: areas, look: true, frames: [], masked: false, cuts: {}, unsure: false };
    try {
        eraseImages(job, content.buffer, resources, [1, 0, 0, 1, 0, 0], 0);
        if (!job.masked || job.unsure || !losesMasks() || !sawAllImages(job, index, rects)) return false;
        job.look = false;
        var erased = eraseImages(job, content.buffer, resources, [1, 0, 0, 1, 0, 0], 0);
        if (job.unsure || erased === null) return false;
    } catch (e) {
        return false;
    }
    page.put("Contents", doc.addStream(erased.buffer, doc.newDictionary()));
    page.put("Resources", erased.resources);
    return true;
}
