// Aufruf (mutool run): compact-chars.js <lib.js> <ausgabe> <von-bis> [...]
// Schreibt je Zeichen "code=folge" (hex) in der Vergleichsform von scrub-lib.js.
load(scriptArgs[0]);
load(scriptArgs[0].replace(/lib\.js$/, "scrub-lib.js"));

var out = new Buffer();
for (var a = 1; a < args.length; a++) {
    var range = args[a].split("-");
    for (var c = parseInt(range[0], 16); c <= parseInt(range[1], 16); c++) {
        var text = compactText(String.fromCharCode(c));
        var codes = [];
        for (var i = 0; i < text.length; i++) codes.push(text.charCodeAt(i).toString(16));
        out.writeLine(c.toString(16) + "=" + codes.join(" "));
    }
}
out.save(args[0]);
