// Legt Bilder je auf eine Seite, die genau so gross ist wie das Bild bei der
// angegebenen Aufloesung - fuer Seiten, die zuvor gerastert wurden und ihre
// Masse behalten sollen.
//
// Aufruf (mutool run):
//   image-exact-page.js <lib.js> <ausgabe> <dpi> <bild1> [bild2 ...]
//
// Die Bilddaten uebernimmt MuPDF unveraendert in die PDF (ein Bit je Pixel
// bleibt ein Bit je Pixel).

var SCRIPT = "image-exact-page";
load(scriptArgs[0]);

if (args.length < 3) fail("zu wenige Argumente");

var output = args[0];
var dpi = floatArg(1, "Aufloesung");
if (dpi <= 0) fail("Aufloesung muss groesser als 0 sein");
var files = args.slice(2);

var out = new PDFDocument();

for (var i = 0; i < files.length; i++) {
    var image = new Image(files[i]);
    var iw = image.getWidth(), ih = image.getHeight();
    if (iw < 1 || ih < 1) fail("Bild ohne Masse: " + files[i]);

    var w = iw * 72 / dpi, h = ih * 72 / dpi;
    var resources = out.newDictionary();
    var xobjects = out.newDictionary();
    xobjects.put("Im0", out.addImage(image));
    resources.put("XObject", xobjects);
    var content = "q " + decimal(w) + " 0 0 " + decimal(h) + " 0 0 cm /Im0 Do Q";
    out.insertPage(-1, out.addPage([0, 0, w, h], 0, resources, content));
}

out.save(output, "garbage,compress");
print(files.length);
