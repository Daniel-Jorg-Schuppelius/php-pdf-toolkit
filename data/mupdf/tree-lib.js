// Seitenbaum umbauen und Seiten wirklich entfernen (nach lib.js und
// scrub-lib.js laden).
//
// Eine Seite ist nicht weg, wenn sie nur nicht mehr im Seitenbaum steht:
// Lesezeichen, benannte Ziele, Verknuepfungen, Strukturbaum, Formularfelder
// und Artikelfaeden zeigen weiter auf ihr Objekt, und jeder dieser Verweise
// haelt sie samt Inhalt in der Datei (Nachscan 25.12.2026 N6-01).
// - setPageTree() haengt die vorhandenen Seitenobjekte um, statt Kopien
//   anzulegen: Ziele, die auf sie zeigen, gelten weiter (N6-09).
// - cutPages() loest alles, was zu weggefallenen Seiten gehoert, und leert
//   ihre Objekte.
// - strayObjects() ist der Nachweis an der gespeicherten Datei.

// Seitenobjekte in Reihenfolge. Eigener Ablauf statt findPage(): Der sucht in
// alten Versionen fuer jede Seite von vorn.
function treePages(doc, root) {
    var pages = pageNodes(root);
    var count = doc.countPages();
    if (pages.length === count) return pages;
    pages = [];
    for (var p = 0; p < count; p++) pages.push(doc.findPage(p));
    return pages;
}

// Blaetter des Seitenbaums in ihrer Reihenfolge, ohne Abgleich mit /Count
function pageNodes(root) {
    var pages = [];
    var seen = {};
    var stack = [root.get("Pages")];
    while (stack.length > 0) {
        var node = stack.pop();
        if (isMissing(node) || !node.isDictionary()) continue;
        var kids = node.get("Kids");
        if (isMissing(kids) || !kids.isArray()) {
            pages.push(node);
            continue;
        }
        var num = objectKey(node);
        if (num > 0) {
            if (seen[num]) continue;
            seen[num] = true;
        }
        for (var i = kids.length - 1; i >= 0; i--) stack.push(kids.get(i));
    }
    return pages;
}

// Geerbte Attribute auf die Seite selbst schreiben
function ownInherited(page) {
    for (var i = 0; i < INHERITED.length; i++) {
        if (hasKey(page, INHERITED[i])) continue;
        var value = lookup(page, INHERITED[i]);
        if (!isMissing(value)) page.put(INHERITED[i], value);
    }
}

// Neuer, flacher Seitenbaum aus Verweisen auf Seitenobjekte. Die Seiten tragen
// ihre geerbten Attribute schon selbst (copyPage, ownInherited).
function setPageTree(doc, root, pages) {
    var tree = doc.addObject(doc.newDictionary());
    var kids = doc.newArray();
    for (var p = 0; p < pages.length; p++) {
        pages[p].put("Type", doc.newName("Page"));
        pages[p].put("Parent", tree);
        kids.push(pages[p]);
    }
    tree.put("Type", doc.newName("Pages"));
    tree.put("Kids", kids);
    tree.put("Count", pages.length);
    root.put("Pages", tree);
}

// ------------------------------------------------------------ Seiten entfernen

// Stand eines Umbaus. pages sind die Seiten des Ergebnisses.
//   kept        - Objektnummern dieser Seiten
//   gone        - Objektnummern, auf die am Ende nichts mehr zeigen darf
//   keptAnnots  - Objektnummern der Anmerkungen, die bleiben
//   goneNames   - benannte Ziele auf weggefallene Seiten
//   unsure      - es liess sich nicht alles pruefen
function newCut(doc, root, trailer, pages) {
    var cut = { doc: doc, root: root, trailer: trailer, kept: {}, gone: {}, keptAnnots: {}, goneNames: {}, extract: false, unsure: false };
    for (var p = 0; p < pages.length; p++) cut.kept[objectKey(pages[p])] = true;
    return cut;
}

// Gehoert das Objekt zu einer weggefallenen Seite? Seitenobjekte, die schon
// vorher neben dem Baum standen (Rest eines anderen Werkzeugs), zaehlen mit.
function isGone(cut, obj) {
    var num = objectKey(obj);
    if (num === 0 || cut.kept[num]) return false;
    if (cut.gone[num]) return true;
    if (!obj.isDictionary() || nameOf(obj.get("Type")) !== "Page") return false;
    cut.gone[num] = true;
    return true;
}

function byteKey(obj) {
    if (obj.isName()) return obj.asName();
    var bytes = obj.asByteString();
    var key = "";
    for (var i = 0; i < bytes.length; i++) key += String.fromCharCode(bytes[i]);
    return key;
}

// Zeigt ein Ziel ([Seite /Fit], << /D ... >>, Name oder Zeichenkette) auf eine
// weggefallene Seite?
function destGone(cut, dest) {
    if (isMissing(dest)) return false;
    if (dest.isString() || dest.isName()) return cut.goneNames[byteKey(dest)] === true;
    if (dest.isArray()) {
        var first = dest.length > 0 ? dest.get(0) : null;
        // Das erste Feld eines Ziels ist immer eine Seite (oder ein Strukturelement)
        return !isMissing(first) && first.isIndirect() && !cut.kept[first.asIndirect()] && (isGone(cut, first) || !hasKey(first, "S"));
    }
    if (dest.isDictionary()) return destGone(cut, dest.get("D"));
    return false;
}

function actionGone(cut, action) {
    if (isMissing(action) || !action.isDictionary() || nameOf(action.get("S")) !== "GoTo") return false;
    return destGone(cut, action.get("D"));
}

function targetGone(cut, item) {
    return destGone(cut, item.get("Dest")) || actionGone(cut, item.get("A"));
}

// Benannte Ziele auf weggefallene Seiten loeschen und merken
function cutDestinations(cut) {
    cut.goneNames = {};
    var names = cut.root.get("Names");
    if (!isMissing(names) && names.isDictionary()) {
        filterNameTree(cut.doc, names, "Dests", function (entry) {
            if (isMissing(entry.key) || !destGone(cut, entry.value)) return false;
            cut.goneNames[byteKey(entry.key)] = true;
            return true;
        });
    }
    var dests = cut.root.get("Dests");
    if (isMissing(dests) || !dests.isDictionary()) return;
    var drop = [];
    eachEntry(dests, function (key, value) { if (destGone(cut, value)) drop.push(key); });
    for (var d = 0; d < drop.length; d++) {
        cut.goneNames[drop[d]] = true;
        dests.delete(drop[d]);
    }
}

// Lesezeichen auf weggefallene Seiten: Der Titel ist meist deren Ueberschrift,
// der Eintrag faellt weg, Untereintraege auf andere Seiten ruecken auf.
function cutOutline(cut) {
    var top = cut.root.get("Outlines");
    if (isMissing(top) || !top.isDictionary()) return;
    var seen = {};
    var changed = false;

    function children(node, depth) {
        var items = [];
        var item = node.get("First");
        while (!isMissing(item) && item.isDictionary()) {
            var num = objectKey(item);
            if (num === 0 || seen[num]) break;
            seen[num] = true;
            var next = item.get("Next");
            var kids = depth < 48 && hasKey(item, "First") ? children(item, depth + 1) : [];
            if (targetGone(cut, item)) {
                changed = true;
                items = items.concat(kids);
            } else {
                items.push({ item: item, kids: kids });
            }
            item = next;
        }
        return items;
    }

    // Verkettung neu schreiben; liefert die Zahl der sichtbaren Eintraege darunter
    function link(node, items, isTop) {
        var count = node.get("Count");
        var open = isTop || (!isMissing(count) && count.valueOf() > 0);
        var keys = ["First", "Last", "Count"];
        for (var k = 0; k < keys.length; k++) if (hasKey(node, keys[k])) node.delete(keys[k]);
        if (items.length === 0) return 0;
        var visible = 0;
        for (var i = 0; i < items.length; i++) {
            var item = items[i].item;
            visible += 1 + link(item, items[i].kids, false);
            item.put("Parent", node);
            if (i > 0) item.put("Prev", items[i - 1].item);
            else if (hasKey(item, "Prev")) item.delete("Prev");
            if (i + 1 < items.length) item.put("Next", items[i + 1].item);
            else if (hasKey(item, "Next")) item.delete("Next");
        }
        node.put("First", items[0].item);
        node.put("Last", items[items.length - 1].item);
        node.put("Count", open ? visible : -visible);
        return open ? visible : 0;
    }

    var items = children(top, 0);
    if (!changed) return;
    if (items.length > 0) {
        link(top, items, true);
        return;
    }
    cut.root.delete("Outlines");
    if (nameOf(cut.root.get("PageMode")) === "UseOutlines") cut.root.delete("PageMode");
}

// Anmerkungen: Was nur an weggefallenen Seiten haengt, faellt weg, ebenso
// Verknuepfungen, die auf sie zeigen
function cutAnnotations(cut, pages, gonePages) {
    var p, a, annots, annot, num;
    cut.keptAnnots = {};
    var done = {};
    for (p = 0; p < pages.length; p++) {
        annots = pages[p].get("Annots");
        if (isMissing(annots) || !annots.isArray()) continue;
        var listNum = objectKey(annots);
        if (listNum > 0 && done[listNum]) continue;
        if (listNum > 0) done[listNum] = true;
        var kept = cut.doc.newArray();
        for (a = 0; a < annots.length; a++) {
            annot = annots.get(a);
            if (isMissing(annot) || !annot.isDictionary()) continue;
            num = objectKey(annot);
            if (nameOf(annot.get("Subtype")) === "Link" && targetGone(cut, annot)) {
                if (num > 0) cut.gone[num] = true;
                continue;
            }
            if (num > 0) cut.keptAnnots[num] = true;
            kept.push(annot);
        }
        if (kept.length === annots.length) continue;
        if (kept.length === 0) pages[p].delete("Annots");
        else pages[p].put("Annots", kept);
    }
    for (p = 0; p < gonePages.length; p++) {
        annots = gonePages[p].get("Annots");
        if (isMissing(annots) || !annots.isArray()) continue;
        for (a = 0; a < annots.length; a++) {
            annot = annots.get(a);
            num = objectKey(annot);
            if (num === 0 || cut.keptAnnots[num] || isMissing(annot) || !annot.isDictionary()) continue;
            cut.gone[num] = true;
            var popup = objectKey(annot.get("Popup"));
            if (popup > 0 && !cut.keptAnnots[popup]) cut.gone[popup] = true;
        }
    }
}

// Formular: Felder ohne Flaeche auf einer verbliebenen Seite fallen weg, samt
// Wert. XFA beschreibt das ganze Formular mit allen Werten und geht immer.
function cutForm(cut) {
    var acro = cut.root.get("AcroForm");
    if (isMissing(acro) || !acro.isDictionary()) return;
    if (hasKey(acro, "XFA")) acro.delete("XFA");
    if (hasKey(cut.root, "NeedsRendering")) cut.root.delete("NeedsRendering");

    // null = unveraendert
    function prune(list, depth) {
        var kept = cut.doc.newArray();
        for (var i = 0; i < list.length; i++) {
            var node = list.get(i);
            if (isMissing(node) || !node.isDictionary()) continue;
            var num = objectKey(node);
            var kids = node.get("Kids");
            var widget = nameOf(node.get("Subtype")) === "Widget";
            var stays;
            if (cut.gone[num]) stays = false;
            else if (!isMissing(kids) && kids.isArray() && kids.length > 0) {
                var sub = depth < 24 ? prune(kids, depth + 1) : null;
                if (sub !== null && sub.length > 0) node.put("Kids", sub);
                stays = sub === null || sub.length > 0;
            }
            else if (widget) stays = cut.keptAnnots[num] === true || (!cut.extract && !isGone(cut, node.get("P")));
            else stays = !cut.extract;
            if (stays) kept.push(node);
            else if (num > 0) cut.gone[num] = true;
        }
        return kept.length === list.length ? null : kept;
    }

    var fields = acro.get("Fields");
    if (isMissing(fields) || !fields.isArray()) return;
    var kept = prune(fields, 0);
    if ((kept === null ? fields : kept).length === 0) {
        cut.root.delete("AcroForm");
        return;
    }
    if (kept !== null) acro.put("Fields", kept);
    var order = acro.get("CO");
    if (isMissing(order) || !order.isArray()) return;
    var co = cut.doc.newArray();
    for (var i = 0; i < order.length; i++) if (!cut.gone[objectKey(order.get(i))]) co.push(order.get(i));
    if (co.length === 0) acro.delete("CO");
    else acro.put("CO", co);
}

// Strukturbaum: Elemente ohne Inhalt auf einer verbliebenen Seite fallen weg.
// Reicht ein Element ueber beide, bleibt es ohne Wortlaut (ActualText, Alt ...) -
// der umfasst auch den entfernten Teil.
function cutStructure(cut) {
    var tree = cut.root.get("StructTreeRoot");
    if (isMissing(tree) || !tree.isDictionary()) return;
    var seen = {};
    var dropped = {};
    var changed = false;
    var TEXTS = ["ActualText", "Alt", "E", "T"];

    function frame(elem, pageGone) {
        var own = elem.get("Pg");
        var kids = elem.get("K");
        var list = [];
        if (!isMissing(kids)) {
            if (kids.isArray()) for (var i = 0; i < kids.length; i++) list.push(kids.get(i));
            else list.push(kids);
        }
        return { elem: elem, pageGone: isMissing(own) ? pageGone : isGone(cut, own), kids: list, at: 0, kept: [], cut: false };
    }

    function leafGone(kid, type, pageGone) {
        var own = kid.get("Pg");
        if (type === "OBJR" && isGone(cut, kid.get("Obj"))) return true;
        return isMissing(own) ? pageGone : isGone(cut, own);
    }

    var stack = [frame(tree, false)];
    while (stack.length > 0) {
        var f = stack[stack.length - 1];
        if (f.at < f.kids.length) {
            var kid = f.kids[f.at++];
            if (isMissing(kid)) continue;
            if (!kid.isDictionary()) { // MCID
                if (f.pageGone) f.cut = true;
                else f.kept.push(kid);
                continue;
            }
            var type = nameOf(kid.get("Type"));
            if (type === "MCR" || type === "OBJR") {
                if (leafGone(kid, type, f.pageGone)) f.cut = true;
                else f.kept.push(kid);
                continue;
            }
            var num = objectKey(kid);
            if (num > 0 && seen[num]) {
                if (!dropped[num]) f.kept.push(kid);
                continue;
            }
            if (num > 0) seen[num] = true;
            stack.push(frame(kid, f.pageGone));
            continue;
        }
        stack.pop();
        var parent = stack.length > 0 ? stack[stack.length - 1] : null;
        var empty = f.kept.length === 0 && (f.cut || (f.kids.length === 0 && f.pageGone));
        if (f.cut || empty) changed = true;
        if (parent !== null) {
            if (f.cut || empty) parent.cut = true;
            if (empty) {
                var id = objectKey(f.elem);
                if (id > 0) { dropped[id] = true; cut.gone[id] = true; }
                continue;
            }
            parent.kept.push(f.elem);
        } else if (empty) {
            cut.root.delete("StructTreeRoot");
            if (hasKey(cut.root, "MarkInfo")) cut.root.delete("MarkInfo");
            return;
        }
        if (!f.cut) continue;
        var list = cut.doc.newArray();
        for (var k = 0; k < f.kept.length; k++) list.push(f.kept[k]);
        f.elem.put("K", list);
        for (var t = 0; t < TEXTS.length; t++) if (hasKey(f.elem, TEXTS[t])) f.elem.delete(TEXTS[t]);
        if (hasKey(f.elem, "Pg") && isGone(cut, f.elem.get("Pg"))) f.elem.delete("Pg");
    }
    if (!changed) return;
    filterNameTree(cut.doc, tree, "IDTree", function (entry) { return dropped[objectKey(entry.value)] === true; });
    cutParentTree(cut, tree, dropped);
}

// ParentTree (Zahlenbaum): Eintraege auf weggefallene Elemente loesen
function cutParentTree(cut, tree, dropped) {
    var top = tree.get("ParentTree");
    if (isMissing(top) || !top.isDictionary()) return;
    var nums = cut.doc.newArray();
    var seen = {};
    var stack = [top];
    while (stack.length > 0) {
        var node = stack.pop();
        if (isMissing(node) || !node.isDictionary()) continue;
        var id = objectKey(node);
        if (id > 0) {
            if (seen[id]) continue;
            seen[id] = true;
        }
        var kids = node.get("Kids");
        if (!isMissing(kids) && kids.isArray()) for (var k = kids.length - 1; k >= 0; k--) stack.push(kids.get(k));
        var pairs = node.get("Nums");
        if (isMissing(pairs) || !pairs.isArray()) continue;
        for (var i = 0; i + 1 < pairs.length; i += 2) {
            var value = pairs.get(i + 1);
            if (isMissing(value)) continue;
            if (value.isArray()) {
                var left = false;
                var list = cut.doc.newArray();
                for (var v = 0; v < value.length; v++) {
                    var elem = value.get(v);
                    var stays = !isMissing(elem) && !dropped[objectKey(elem)];
                    if (stays) left = true;
                    list.push(stays ? elem : cut.doc.newNull());
                }
                if (!left) continue;
                value = list;
            } else if (dropped[objectKey(value)]) continue;
            nums.push(pairs.get(i));
            nums.push(value);
        }
    }
    var flat = cut.doc.newDictionary();
    flat.put("Nums", nums);
    tree.put("ParentTree", flat);
}

// Ressourcen, die eine verbliebene Seite mit einer weggefallenen teilt (oft
// haengen alle Bilder der Datei an einem gemeinsamen Woerterbuch): Was der
// Inhalt der Seite nicht nennt, faellt aus ihrem Woerterbuch.
var SHARED_KINDS = ["XObject", "Pattern", "ExtGState", "Properties"];

// Objektnummern der Eintraege, je gemeinsames Woerterbuch einmal gelesen
function resourceNumbers(resources, cache) {
    var numbers = [];
    for (var k = 0; k < SHARED_KINDS.length; k++) {
        var group = resources.get(SHARED_KINDS[k]);
        if (isMissing(group) || !group.isDictionary()) continue;
        var id = objectKey(group);
        if (id > 0 && cache[id]) {
            numbers.push(cache[id]);
            continue;
        }
        var list = [];
        eachEntry(group, function (key, value) {
            var num = objectKey(value);
            if (num > 0) list.push(num);
        });
        if (id > 0) cache[id] = list;
        numbers.push(list);
    }
    return numbers;
}

// Namen im Inhaltsstrom stehen in Rohform: #xx aufloesen
function plainName(name) {
    if (name.indexOf("#") < 0) return name;
    return name.replace(/#([0-9A-Fa-f][0-9A-Fa-f])/g, function (all, hex) { return String.fromCharCode(parseInt(hex, 16)); });
}

// Eintraege einer Ressourcenart als { Name: Wert }. Ueber eachEntry() statt
// get(): Einen Namen aus Ziffern ("/00000014") haelt die JS-Schnittstelle fuer
// einen Feldindex - get() findet ihn vor 1.23 nicht, put() scheitert immer.
function namedEntries(group) {
    var entries = {};
    if (!isMissing(group) && group.isDictionary()) eachEntry(group, function (name, value) { entries[name] = value; });
    return entries;
}

// Ressourcennamen, die der Inhalt einer Seite nennt - auch ueber Formen,
// Muster, Masken, Type3-Zeichen und Erscheinungsbilder ohne eigene Ressourcen;
// null = nicht lesbar
function usedNames(page, resources) {
    var used = {};
    var names = [];
    function note(op, start, end, strings, list) {
        for (var i = 0; i < list.length; i++) {
            var name = plainName(list[i]);
            if (used[name] === true) continue;
            used[name] = true;
            names.push(name);
        }
    }
    var groups = {};
    function entry(kind, name) {
        if (groups[kind] === undefined) groups[kind] = namedEntries(resources.get(kind));
        var value = groups[kind][name];
        return isMissing(value) || !value.isDictionary() ? null : value;
    }
    function scan(stream) {
        if (!isMissing(stream) && stream.isStream() && !hasKey(stream, "Resources")) scanContent(stream.readStream(), note);
    }
    try {
        var content = pageContent(page);
        if (content !== null) scanContent(content.buffer, note);
        var annots = page.get("Annots");
        if (!isMissing(annots) && annots.isArray()) {
            var queue = [];
            for (var a = 0; a < annots.length; a++) {
                var annot = annots.get(a);
                if (!isMissing(annot) && annot.isDictionary()) queueAppearances(annot, resources, queue);
            }
            for (var q = 0; q < queue.length; q++) scan(queue[q].stream);
        }
        for (var n = 0; n < names.length; n++) {
            var form = entry("XObject", names[n]);
            if (form !== null && nameOf(form.get("Subtype")) === "Form") scan(form);
            var pattern = entry("Pattern", names[n]);
            if (pattern !== null) scan(pattern);
            var state = entry("ExtGState", names[n]);
            var mask = state === null ? null : state.get("SMask");
            if (!isMissing(mask) && mask.isDictionary()) scan(mask.get("G"));
            var font = entry("Font", names[n]);
            var procs = font === null || hasKey(font, "Resources") ? null : font.get("CharProcs");
            if (!isMissing(procs) && procs.isDictionary()) eachEntry(procs, function (glyph, proc) { scan(proc); });
        }
    } catch (e) {
        return null;
    }
    return names;
}

// Woher eine Seite ihre Ressourcen hat - gleich heisst: dasselbe Woerterbuch
function resourceOwner(page) {
    var node = page;
    for (var depth = 0; depth < 64 && !isMissing(node); depth++) {
        var value = node.get("Resources");
        if (!isMissing(value)) return objectKey(value) > 0 ? "r" + objectKey(value) : "n" + objectKey(node);
        node = node.get("Parent");
    }
    return "";
}

// owners: resourceOwner() je Seite, vor dem Umbau des Baums gelesen
function cutSharedResources(cut, pages, gonePages, owners) {
    var shared = {};
    var cache = {};
    var verdicts = {};
    var g, i;
    function each(resources, fn) {
        var lists = resourceNumbers(resources, cache);
        for (var l = 0; l < lists.length; l++) {
            for (var n = 0; n < lists[l].length; n++) if (fn(lists[l][n]) === false) return;
        }
    }
    for (g = 0; g < gonePages.length; g++) {
        var from = gonePages[g].get("Resources");
        var key = owners[objectKey(gonePages[g])];
        if (isMissing(from) || !from.isDictionary() || verdicts[key]) continue;
        verdicts[key] = true;
        each(from, function (num) { shared[num] = true; });
    }
    var checked = {};
    for (i = 0; i < pages.length; i++) {
        var pageNum = objectKey(pages[i]);
        if (checked[pageNum]) continue;
        checked[pageNum] = true;
        var resources = pages[i].get("Resources");
        if (isMissing(resources) || !resources.isDictionary()) continue;
        var owner = owners[pageNum];
        if (owner === undefined || verdicts[owner] === undefined) {
            var suspicious = false;
            each(resources, function (num) {
                if (shared[num]) suspicious = true;
                return !suspicious;
            });
            if (owner !== undefined) verdicts[owner] = suspicious;
            if (!suspicious) continue;
        } else if (!verdicts[owner]) continue;
        var names = usedNames(pages[i], resources);
        if (names === null) {
            cut.unsure = true;
            continue;
        }
        pages[i].put("Resources", ownResources(cut.doc, resources, names, function () { cut.unsure = true; }));
    }
}

// Eigenes Ressourcen-Woerterbuch, in den SHARED_KINDS nur mit den genannten
// Namen. Eine Art, in der ein genannter Name nur aus Ziffern besteht, bleibt
// ganz (namedEntries) und wird ueber onWhole() gemeldet.
function ownResources(doc, resources, names, onWhole) {
    var wanted = {};
    for (var n = 0; n < names.length; n++) wanted[names[n]] = true;
    var copy = doc.newDictionary();
    eachEntry(resources, function (kind, group) {
        if (SHARED_KINDS.indexOf(kind) < 0 || isMissing(group) || !group.isDictionary()) {
            copy.put(kind, group);
            return;
        }
        var entries = namedEntries(group);
        var left = doc.newDictionary();
        var dropped = false;
        var whole = false;
        for (var name in entries) {
            if (wanted[name] !== true) dropped = true;
            else if (/^[0-9]+$/.test(name)) whole = true;
            else left.put(name, entries[name]);
        }
        if (whole && dropped) onWhole();
        copy.put(kind, whole || !dropped ? group : left);
    });
    return copy;
}

// Laeuft alles ab, was in die Ausgabe geschrieben wird, und loest Verweise auf
// Entferntes: null im Feld, sonst faellt der Eintrag weg. Liefert die
// erreichten Objektnummern. Eigener Ablauf neben walkObjects(): Hier zaehlt
// jeder Verweis, auch der zweite auf dasselbe Objekt, und nur Behaelter.
function cutReferences(cut) {
    var seen = {};
    var found = [];
    var stack = [];
    function visit(value, holder, key) {
        if (value === null || value === undefined) return;
        if (value.isIndirect()) {
            var num = value.asIndirect();
            if (cut.gone[num] || (!seen[num] && isGone(cut, value))) {
                found.push({ holder: holder, key: key });
                return;
            }
            if (seen[num]) return;
            seen[num] = true;
        }
        if (value.isDictionary() || value.isArray()) stack.push(value);
    }
    visit(cut.root, null, "");
    if (hasKey(cut.trailer, "Info")) visit(cut.trailer.get("Info"), cut.trailer, "Info");
    while (stack.length > 0) {
        var container = stack.pop();
        if (container.isArray()) {
            for (var i = 0; i < container.length; i++) visit(container.get(i), container, i);
        } else {
            (function (dict) {
                eachEntry(dict, function (key, value) { visit(value, dict, key); });
            })(container);
        }
    }
    for (var f = 0; f < found.length; f++) {
        if (found[f].holder.isArray()) found[f].holder.put(found[f].key, cut.doc.newNull());
        else found[f].holder.delete(found[f].key);
    }
    return seen;
}

function emptyObject(obj) {
    var keys = [];
    eachEntry(obj, function (key) { keys.push(key); });
    for (var k = 0; k < keys.length; k++) obj.delete(keys[k]);
}

// Loest alles, was zu den weggefallenen Seiten gehoert. Nach setPageTree().
//   pages     - die Seiten des Ergebnisses (Verweise)
//   gonePages - die weggefallenen
//   owners    - { Objektnummer der Seite: resourceOwner() } vor dem Umbau
//   extract   - Teil einer Datei: vom Dokument bleiben nur Formular, Ebenen,
//               Lesezeichen und benannte Ziele
// Liefert { gone: [Objektnummer, ...], unsure: true, wenn sich nicht pruefen
// liess, ob gemeinsame Ressourcen noch gebraucht werden }.
function cutPages(doc, root, trailer, pages, gonePages, owners, extract) {
    var cut = newCut(doc, root, trailer, pages);
    cut.extract = extract === true;
    var p;
    var streams = {};
    function eachContent(page, fn) {
        var contents = page.get("Contents");
        if (isMissing(contents)) return;
        if (!contents.isArray()) { fn(objectKey(contents)); return; }
        for (var c = 0; c < contents.length; c++) fn(objectKey(contents.get(c)));
    }
    for (p = 0; p < gonePages.length; p++) {
        var num = objectKey(gonePages[p]);
        if (num > 0) cut.gone[num] = true;
        eachContent(gonePages[p], function (id) { if (id > 0) streams[id] = true; });
    }
    for (p = 0; p < pages.length; p++) eachContent(pages[p], function (id) { delete streams[id]; });

    cutSharedResources(cut, pages, gonePages, owners);
    if (cut.extract) {
        var KEEP = { Type: 1, Version: 1, Pages: 1, AcroForm: 1, OCProperties: 1, Lang: 1, ViewerPreferences: 1, Extensions: 1, Outlines: 1, Dests: 1, PageMode: 1 };
        var drop = [];
        // Benannte Ziele zuerst: Verknuepfungen auf fremde Seiten fallen weg
        cutDestinations(cut);
        cutOutline(cut);
        var names = root.get("Names");
        var targets = isMissing(names) || !names.isDictionary() ? null : names.get("Dests");
        if (!isMissing(targets)) {
            var onlyTargets = cut.doc.newDictionary();
            onlyTargets.put("Dests", targets);
            root.put("Names", onlyTargets);
            KEEP.Names = 1;
        }
        eachEntry(root, function (key) { if (!KEEP[key]) drop.push(key); });
        for (var d = 0; d < drop.length; d++) root.delete(drop[d]);
        for (p = 0; p < pages.length; p++) if (hasKey(pages[p], "StructParents")) pages[p].delete("StructParents");
    } else {
        cutDestinations(cut);
        cutOutline(cut);
    }
    cutAnnotations(cut, pages, gonePages);
    cutForm(cut);
    if (!cut.extract) {
        cutStructure(cut);
        if (destGone(cut, root.get("OpenAction")) || actionGone(cut, root.get("OpenAction"))) root.delete("OpenAction");
    }
    // Artikelfaeden laufen ueber mehrere Seiten: mit einer davon faellt der Faden
    var threads = false;
    for (p = 0; p < gonePages.length; p++) if (hasKey(gonePages[p], "B")) threads = true;
    if (threads || cut.extract) {
        if (hasKey(root, "Threads")) root.delete("Threads");
        for (p = 0; p < pages.length; p++) if (hasKey(pages[p], "B")) pages[p].delete("B");
    }

    for (p = 0; p < gonePages.length; p++) emptyObject(gonePages[p]);

    // Was sonst noch auf Entferntes zeigt (Aktionen, OBJR, unbekannte Eintraege)
    var reached = cutReferences(cut);
    for (var key in streams) if (reached[key]) fail("Inhalt einer entfernten Seite ist weiter in Gebrauch (Objekt " + key + ")");

    return { gone: numbersOf(cut.gone).concat(numbersOf(streams)), unsure: cut.unsure };
}

function numbersOf(map) {
    var numbers = [];
    for (var id in map) numbers.push(parseInt(id, 10));
    return numbers;
}

// Nachweis an der gespeicherten Datei: Seitenobjekte neben dem Baum und
// Objekte aus gone (Nummern gelten weiter, garbage ohne compact), die noch
// Inhalt tragen. Liefert ihre Nummern.
function strayObjects(path, gone) {
    var doc = new PDFDocument(path);
    var tree = {};
    var pages = treePages(doc, doc.getTrailer().get("Root"));
    for (var p = 0; p < pages.length; p++) tree[objectKey(pages[p])] = true;
    var left = [];
    var expected = {};
    for (var g = 0; g < gone.length; g++) expected[gone[g]] = true;
    var size = doc.countObjects();
    for (var n = 1; n < size; n++) {
        if (tree[n]) continue;
        var obj;
        try {
            obj = doc.newIndirect(n, 0);
            if (isMissing(obj)) continue;
            if (expected[n]) { left.push(n); continue; }
            if (!obj.isDictionary()) continue;
            if (nameOf(obj.get("Type")) === "Page") left.push(n);
        } catch (e) {
            continue;
        }
    }
    return left;
}
