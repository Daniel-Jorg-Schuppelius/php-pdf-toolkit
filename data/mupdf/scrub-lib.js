// Gemeinsame Hilfen fuer Schwaerzen, Nachweis und Bereinigen (mutool run):
// Suchbegriffe in Zeichenketten und Stroemen finden, das Dokument ablaufen,
// ausgeblendete Ebenen aufloesen, eingebettete Dateien bewerten.
//
// Geladen NACH lib.js (braucht isMissing, eachEntry, lookup, fail):
//   load(scriptArgs[0].replace(/lib\.js$/, "scrub-lib.js"));
//
// MuJS-Grenzen, die den Aufbau bestimmen (gemessen mit 1.17, 1.19, 1.21, 1.25):
// - Die Aufruftiefe ist klein: Lesezeichenketten und Strukturbaeume werden
//   deshalb mit eigenem Stapel abgelaufen, nie rekursiv.
// - Zeichenketten wachsen quadratisch, wenn man sie Zeichen fuer Zeichen
//   verkettet: Text entsteht in Bloecken (join).
// - dict.put(schluessel, "text") legt einen NAMEN an; Zeichenketten nur ueber
//   doc.newString().
// - PDFObject.asString() liefert PDFDocEncoding und UTF-16 als Text,
//   asByteString() die rohen Bytes - beides in allen Versionen.
// - Regulaere Ausdruecke mit offenem Ende ([\s\S]*?) brechen in MuJS bis 1.21
//   an langen Texten mit "regexec failed" ab (gemessen an ToUnicode-Tabellen
//   von Bankauszuegen): Tabellen und XMP werden mit indexOf zerlegt.
// - doc.save(..., "garbage=compact") schreibt unter 1.19 bei verschluesselter
//   Quelle einen falschen /Encrypt-Verweis; es bleibt bei "garbage".

// ------------------------------------------------------------ Suchbegriffe

// Vergleichsform wie PDFRedactHelper::compact(): zerlegte Schreibweise (NFKD),
// klein, ohne Leerraum
var NEEDLES = [];

// Platzhalter fuer eine Zeichenkette, die den Begriff trug
var SCRUB_MARK = "***";

function setNeedles(list) {
    NEEDLES = [];
    for (var i = 0; i < list.length; i++) {
        var needle = compactText(String(list[i]));
        if (needle !== "") NEEDLES.push(needle);
    }
}

function isSpaceCode(c) {
    if (c <= 32) return c === 32 || (c >= 9 && c <= 13) || c === 0;
    if (c < 0x85) return false;
    return c === 0x85 || c === 0xA0 || c === 0xAD || c === 0x1680 || (c >= 0x2000 && c <= 0x200D) || c === 0x2028 || c === 0x2029 ||
        c === 0x202F || c === 0x205F || c === 0x2060 || c === 0x3000 || c === 0xFEFF;
}

// Zerlegung (Unicode NFKD, klein) der Zeichen, die sich mehrfach schreiben
// lassen: "\u00fc" steht auch als "u" + "\u0308" (so schreibt macOS), eine
// Ligatur als ihre Buchstaben. MuJS kennt kein String.normalize und vor 1.21
// nicht jede Kleinschreibung (S und T mit Komma). Je Eintrag das Zeichen und
// dahinter seine Zerlegung, erzeugt aus PDFRedactHelper::compact() fuer
// U+00A0-058F, U+1E00-218F und die Ligaturen (PDFRedactHelperTest vergleicht
// beide Seiten). U+25CC vertritt den Traeger eines freistehenden Akzents,
// damit "\u00b4" nicht am Buchstaben davor haengt. Zeichen anderer Schriften
// bleiben, wie sie sind - die Begriffe kommen deshalb zusammengesetzt (NFC).
var FOLD_TABLE =
    "\u00a8\u25cc\u0308 \u00aaa \u00af\u25cc\u0304 \u00b22 \u00b33 \u00b4\u25cc\u0301 \u00b5\u03bc \u00b8\u25cc\u0327 \u00b91 \u00bao " +
    "\u00bc1\u20444 \u00bd1\u20442 \u00be3\u20444 \u00e0a\u0300 \u00e1a\u0301 \u00e2a\u0302 \u00e3a\u0303 \u00e4a\u0308 \u00e5a\u030a " +
    "\u00e7c\u0327 \u00e8e\u0300 \u00e9e\u0301 \u00eae\u0302 \u00ebe\u0308 \u00eci\u0300 \u00edi\u0301 \u00eei\u0302 \u00efi\u0308 " +
    "\u00f1n\u0303 \u00f2o\u0300 \u00f3o\u0301 \u00f4o\u0302 \u00f5o\u0303 \u00f6o\u0308 \u00f9u\u0300 \u00fau\u0301 \u00fbu\u0302 " +
    "\u00fcu\u0308 \u00fdy\u0301 \u00ffy\u0308 \u0101a\u0304 \u0103a\u0306 \u0105a\u0328 \u0107c\u0301 \u0109c\u0302 \u010bc\u0307 " +
    "\u010dc\u030c \u010fd\u030c \u0113e\u0304 \u0115e\u0306 \u0117e\u0307 \u0119e\u0328 \u011be\u030c \u011dg\u0302 \u011fg\u0306 " +
    "\u0121g\u0307 \u0123g\u0327 \u0125h\u0302 \u0129i\u0303 \u012bi\u0304 \u012di\u0306 \u012fi\u0328 \u0130i\u0307 \u0133ij " +
    "\u0135j\u0302 \u0137k\u0327 \u013al\u0301 \u013cl\u0327 \u013el\u030c \u0140l\u00b7 \u0144n\u0301 \u0146n\u0327 \u0148n\u030c " +
    "\u0149\u02bcn \u014do\u0304 \u014fo\u0306 \u0151o\u030b \u0155r\u0301 \u0157r\u0327 \u0159r\u030c \u015bs\u0301 \u015ds\u0302 " +
    "\u015fs\u0327 \u0161s\u030c \u0163t\u0327 \u0165t\u030c \u0169u\u0303 \u016bu\u0304 \u016du\u0306 \u016fu\u030a \u0171u\u030b " +
    "\u0173u\u0328 \u0175w\u0302 \u0177y\u0302 \u017az\u0301 \u017cz\u0307 \u017ez\u030c \u017fs \u018e\u01dd \u019f\u0275 \u01a1o\u031b " +
    "\u01a6\u0280 \u01b0u\u031b \u01c6dz\u030c \u01c9lj \u01ccnj \u01cea\u030c \u01d0i\u030c \u01d2o\u030c \u01d4u\u030c " +
    "\u01d6u\u0308\u0304 \u01d8u\u0308\u0301 \u01dau\u0308\u030c \u01dcu\u0308\u0300 \u01dfa\u0308\u0304 \u01e1a\u0307\u0304 " +
    "\u01e3\u00e6\u0304 \u01e7g\u030c \u01e9k\u030c \u01ebo\u0328 \u01edo\u0328\u0304 \u01ef\u0292\u030c \u01f0j\u030c \u01f3dz " +
    "\u01f5g\u0301 \u01f6\u0195 \u01f7\u01bf \u01f8n\u0300 \u01f9n\u0300 \u01fba\u030a\u0301 \u01fd\u00e6\u0301 \u01ff\u00f8\u0301 " +
    "\u0201a\u030f \u0203a\u0311 \u0205e\u030f \u0207e\u0311 \u0209i\u030f \u020bi\u0311 \u020do\u030f \u020fo\u0311 \u0211r\u030f " +
    "\u0213r\u0311 \u0215u\u030f \u0217u\u0311 \u0218s\u0326 \u0219s\u0326 \u021at\u0326 \u021bt\u0326 \u021c\u021d \u021eh\u030c " +
    "\u021fh\u030c \u0220\u019e \u0222\u0223 \u0224\u0225 \u0226a\u0307 \u0227a\u0307 \u0228e\u0327 \u0229e\u0327 \u022ao\u0308\u0304 " +
    "\u022bo\u0308\u0304 \u022co\u0303\u0304 \u022do\u0303\u0304 \u022eo\u0307 \u022fo\u0307 \u0230o\u0307\u0304 \u0231o\u0307\u0304 " +
    "\u0232y\u0304 \u0233y\u0304 \u023a\u2c65 \u023b\u023c \u023d\u019a \u023e\u2c66 \u0241\u0242 \u0243\u0180 \u0244\u0289 \u0245\u028c " +
    "\u0246\u0247 \u0248\u0249 \u024a\u024b \u024c\u024d \u024e\u024f \u02b0h \u02b1\u0266 \u02b2j \u02b3r \u02b4\u0279 \u02b5\u027b " +
    "\u02b6\u0281 \u02b7w \u02b8y \u02d8\u25cc\u0306 \u02d9\u25cc\u0307 \u02da\u25cc\u030a \u02db\u25cc\u0328 \u02dc\u25cc\u0303 " +
    "\u02dd\u25cc\u030b \u02e0\u0263 \u02e1l \u02e2s \u02e3x \u02e4\u0295 \u0340\u0300 \u0341\u0301 \u0343\u0313 \u0344\u0308\u0301 " +
    "\u0370\u0371 \u0372\u0373 \u0374\u02b9 \u0376\u0377 \u037a\u25cc\u0345 \u037e; \u037f\u03f3 \u0384\u25cc\u0301 " +
    "\u0385\u25cc\u0308\u0301 \u0387\u00b7 \u0390\u03b9\u0308\u0301 \u03ac\u03b1\u0301 \u03ad\u03b5\u0301 \u03ae\u03b7\u0301 " +
    "\u03af\u03b9\u0301 \u03b0\u03c5\u0308\u0301 \u03c2\u03c3 \u03ca\u03b9\u0308 \u03cb\u03c5\u0308 \u03cc\u03bf\u0301 " +
    "\u03cd\u03c5\u0301 \u03ce\u03c9\u0301 \u03cf\u03d7 \u03d0\u03b2 \u03d1\u03b8 \u03d2\u03c5 \u03d3\u03c5\u0301 \u03d4\u03c5\u0308 " +
    "\u03d5\u03c6 \u03d6\u03c0 \u03d8\u03d9 \u03da\u03db \u03dc\u03dd \u03de\u03df \u03e0\u03e1 \u03f0\u03ba \u03f1\u03c1 \u03f2\u03c3 " +
    "\u03f4\u03b8 \u03f5\u03b5 \u03f7\u03f8 \u03f9\u03c3 \u03fa\u03fb \u03fd\u037b \u03fe\u037c \u03ff\u037d \u0400\u0435\u0300 " +
    "\u040d\u0438\u0300 \u0439\u0438\u0306 \u0450\u0435\u0300 \u0451\u0435\u0308 \u0453\u0433\u0301 \u0457\u0456\u0308 " +
    "\u045c\u043a\u0301 \u045d\u0438\u0300 \u045e\u0443\u0306 \u0477\u0475\u030f \u048a\u048b \u048c\u048d \u048e\u048f \u04c0\u04cf " +
    "\u04c2\u0436\u0306 \u04c5\u04c6 \u04c9\u04ca \u04cd\u04ce \u04d1\u0430\u0306 \u04d3\u0430\u0308 \u04d7\u0435\u0306 " +
    "\u04db\u04d9\u0308 \u04dd\u0436\u0308 \u04df\u0437\u0308 \u04e3\u0438\u0304 \u04e5\u0438\u0308 \u04e7\u043e\u0308 " +
    "\u04eb\u04e9\u0308 \u04ec\u044d\u0308 \u04ed\u044d\u0308 \u04ef\u0443\u0304 \u04f1\u0443\u0308 \u04f3\u0443\u030b " +
    "\u04f5\u0447\u0308 \u04f6\u04f7 \u04f9\u044b\u0308 \u04fa\u04fb \u04fc\u04fd \u04fe\u04ff \u0500\u0501 \u0502\u0503 \u0504\u0505 " +
    "\u0506\u0507 \u0508\u0509 \u050a\u050b \u050c\u050d \u050e\u050f \u0510\u0511 \u0512\u0513 \u0514\u0515 \u0516\u0517 \u0518\u0519 " +
    "\u051a\u051b \u051c\u051d \u051e\u051f \u0520\u0521 \u0522\u0523 \u0524\u0525 \u0526\u0527 \u0528\u0529 \u052a\u052b \u052c\u052d " +
    "\u052e\u052f \u0587\u0565\u0582 \u1e01a\u0325 \u1e03b\u0307 \u1e05b\u0323 \u1e07b\u0331 \u1e09c\u0327\u0301 \u1e0bd\u0307 " +
    "\u1e0dd\u0323 \u1e0fd\u0331 \u1e11d\u0327 \u1e13d\u032d \u1e15e\u0304\u0300 \u1e17e\u0304\u0301 \u1e19e\u032d \u1e1be\u0330 " +
    "\u1e1de\u0327\u0306 \u1e1ff\u0307 \u1e21g\u0304 \u1e23h\u0307 \u1e25h\u0323 \u1e27h\u0308 \u1e29h\u0327 \u1e2bh\u032e \u1e2di\u0330 " +
    "\u1e2fi\u0308\u0301 \u1e31k\u0301 \u1e33k\u0323 \u1e35k\u0331 \u1e37l\u0323 \u1e39l\u0323\u0304 \u1e3bl\u0331 \u1e3dl\u032d " +
    "\u1e3fm\u0301 \u1e41m\u0307 \u1e43m\u0323 \u1e45n\u0307 \u1e47n\u0323 \u1e49n\u0331 \u1e4bn\u032d \u1e4do\u0303\u0301 " +
    "\u1e4fo\u0303\u0308 \u1e51o\u0304\u0300 \u1e53o\u0304\u0301 \u1e55p\u0301 \u1e57p\u0307 \u1e59r\u0307 \u1e5br\u0323 " +
    "\u1e5dr\u0323\u0304 \u1e5fr\u0331 \u1e61s\u0307 \u1e63s\u0323 \u1e65s\u0301\u0307 \u1e67s\u030c\u0307 \u1e69s\u0323\u0307 " +
    "\u1e6bt\u0307 \u1e6dt\u0323 \u1e6ft\u0331 \u1e71t\u032d \u1e73u\u0324 \u1e75u\u0330 \u1e77u\u032d \u1e79u\u0303\u0301 " +
    "\u1e7bu\u0304\u0308 \u1e7dv\u0303 \u1e7fv\u0323 \u1e81w\u0300 \u1e83w\u0301 \u1e85w\u0308 \u1e87w\u0307 \u1e89w\u0323 \u1e8bx\u0307 " +
    "\u1e8dx\u0308 \u1e8fy\u0307 \u1e91z\u0302 \u1e93z\u0323 \u1e95z\u0331 \u1e96h\u0331 \u1e97t\u0308 \u1e98w\u030a \u1e99y\u030a " +
    "\u1e9aa\u02be \u1e9bs\u0307 \u1e9e\u00df \u1ea1a\u0323 \u1ea3a\u0309 \u1ea5a\u0302\u0301 \u1ea7a\u0302\u0300 \u1ea9a\u0302\u0309 " +
    "\u1eaba\u0302\u0303 \u1eada\u0323\u0302 \u1eafa\u0306\u0301 \u1eb1a\u0306\u0300 \u1eb3a\u0306\u0309 \u1eb5a\u0306\u0303 " +
    "\u1eb7a\u0323\u0306 \u1eb9e\u0323 \u1ebbe\u0309 \u1ebde\u0303 \u1ebfe\u0302\u0301 \u1ec1e\u0302\u0300 \u1ec3e\u0302\u0309 " +
    "\u1ec5e\u0302\u0303 \u1ec7e\u0323\u0302 \u1ec9i\u0309 \u1ecbi\u0323 \u1ecdo\u0323 \u1ecfo\u0309 \u1ed1o\u0302\u0301 " +
    "\u1ed3o\u0302\u0300 \u1ed5o\u0302\u0309 \u1ed7o\u0302\u0303 \u1ed9o\u0323\u0302 \u1edbo\u031b\u0301 \u1eddo\u031b\u0300 " +
    "\u1edfo\u031b\u0309 \u1ee1o\u031b\u0303 \u1ee3o\u031b\u0323 \u1ee5u\u0323 \u1ee7u\u0309 \u1ee9u\u031b\u0301 \u1eebu\u031b\u0300 " +
    "\u1eedu\u031b\u0309 \u1eefu\u031b\u0303 \u1ef1u\u031b\u0323 \u1ef3y\u0300 \u1ef5y\u0323 \u1ef7y\u0309 \u1ef9y\u0303 \u1efa\u1efb " +
    "\u1efc\u1efd \u1efe\u1eff \u1f00\u03b1\u0313 \u1f01\u03b1\u0314 \u1f02\u03b1\u0313\u0300 \u1f03\u03b1\u0314\u0300 " +
    "\u1f04\u03b1\u0313\u0301 \u1f05\u03b1\u0314\u0301 \u1f06\u03b1\u0313\u0342 \u1f07\u03b1\u0314\u0342 \u1f10\u03b5\u0313 " +
    "\u1f11\u03b5\u0314 \u1f12\u03b5\u0313\u0300 \u1f13\u03b5\u0314\u0300 \u1f14\u03b5\u0313\u0301 \u1f15\u03b5\u0314\u0301 " +
    "\u1f20\u03b7\u0313 \u1f21\u03b7\u0314 \u1f22\u03b7\u0313\u0300 \u1f23\u03b7\u0314\u0300 \u1f24\u03b7\u0313\u0301 " +
    "\u1f25\u03b7\u0314\u0301 \u1f26\u03b7\u0313\u0342 \u1f27\u03b7\u0314\u0342 \u1f30\u03b9\u0313 \u1f31\u03b9\u0314 " +
    "\u1f32\u03b9\u0313\u0300 \u1f33\u03b9\u0314\u0300 \u1f34\u03b9\u0313\u0301 \u1f35\u03b9\u0314\u0301 \u1f36\u03b9\u0313\u0342 " +
    "\u1f37\u03b9\u0314\u0342 \u1f40\u03bf\u0313 \u1f41\u03bf\u0314 \u1f42\u03bf\u0313\u0300 \u1f43\u03bf\u0314\u0300 " +
    "\u1f44\u03bf\u0313\u0301 \u1f45\u03bf\u0314\u0301 \u1f50\u03c5\u0313 \u1f51\u03c5\u0314 \u1f52\u03c5\u0313\u0300 " +
    "\u1f53\u03c5\u0314\u0300 \u1f54\u03c5\u0313\u0301 \u1f55\u03c5\u0314\u0301 \u1f56\u03c5\u0313\u0342 \u1f57\u03c5\u0314\u0342 " +
    "\u1f60\u03c9\u0313 \u1f61\u03c9\u0314 \u1f62\u03c9\u0313\u0300 \u1f63\u03c9\u0314\u0300 \u1f64\u03c9\u0313\u0301 " +
    "\u1f65\u03c9\u0314\u0301 \u1f66\u03c9\u0313\u0342 \u1f67\u03c9\u0314\u0342 \u1f70\u03b1\u0300 \u1f71\u03b1\u0301 \u1f72\u03b5\u0300 " +
    "\u1f73\u03b5\u0301 \u1f74\u03b7\u0300 \u1f75\u03b7\u0301 \u1f76\u03b9\u0300 \u1f77\u03b9\u0301 \u1f78\u03bf\u0300 " +
    "\u1f79\u03bf\u0301 \u1f7a\u03c5\u0300 \u1f7b\u03c5\u0301 \u1f7c\u03c9\u0300 \u1f7d\u03c9\u0301 \u1f80\u03b1\u0313\u0345 " +
    "\u1f81\u03b1\u0314\u0345 \u1f82\u03b1\u0313\u0300\u0345 \u1f83\u03b1\u0314\u0300\u0345 \u1f84\u03b1\u0313\u0301\u0345 " +
    "\u1f85\u03b1\u0314\u0301\u0345 \u1f86\u03b1\u0313\u0342\u0345 \u1f87\u03b1\u0314\u0342\u0345 \u1f90\u03b7\u0313\u0345 " +
    "\u1f91\u03b7\u0314\u0345 \u1f92\u03b7\u0313\u0300\u0345 \u1f93\u03b7\u0314\u0300\u0345 \u1f94\u03b7\u0313\u0301\u0345 " +
    "\u1f95\u03b7\u0314\u0301\u0345 \u1f96\u03b7\u0313\u0342\u0345 \u1f97\u03b7\u0314\u0342\u0345 \u1fa0\u03c9\u0313\u0345 " +
    "\u1fa1\u03c9\u0314\u0345 \u1fa2\u03c9\u0313\u0300\u0345 \u1fa3\u03c9\u0314\u0300\u0345 \u1fa4\u03c9\u0313\u0301\u0345 " +
    "\u1fa5\u03c9\u0314\u0301\u0345 \u1fa6\u03c9\u0313\u0342\u0345 \u1fa7\u03c9\u0314\u0342\u0345 \u1fb0\u03b1\u0306 \u1fb1\u03b1\u0304 " +
    "\u1fb2\u03b1\u0300\u0345 \u1fb3\u03b1\u0345 \u1fb4\u03b1\u0301\u0345 \u1fb6\u03b1\u0342 \u1fb7\u03b1\u0342\u0345 \u1fbd\u25cc\u0313 " +
    "\u1fbe\u03b9 \u1fbf\u25cc\u0313 \u1fc0\u25cc\u0342 \u1fc1\u25cc\u0308\u0342 \u1fc2\u03b7\u0300\u0345 \u1fc3\u03b7\u0345 " +
    "\u1fc4\u03b7\u0301\u0345 \u1fc6\u03b7\u0342 \u1fc7\u03b7\u0342\u0345 \u1fcd\u25cc\u0313\u0300 \u1fce\u25cc\u0313\u0301 " +
    "\u1fcf\u25cc\u0313\u0342 \u1fd0\u03b9\u0306 \u1fd1\u03b9\u0304 \u1fd2\u03b9\u0308\u0300 \u1fd3\u03b9\u0308\u0301 \u1fd6\u03b9\u0342 " +
    "\u1fd7\u03b9\u0308\u0342 \u1fdd\u25cc\u0314\u0300 \u1fde\u25cc\u0314\u0301 \u1fdf\u25cc\u0314\u0342 \u1fe0\u03c5\u0306 " +
    "\u1fe1\u03c5\u0304 \u1fe2\u03c5\u0308\u0300 \u1fe3\u03c5\u0308\u0301 \u1fe4\u03c1\u0313 \u1fe5\u03c1\u0314 \u1fe6\u03c5\u0342 " +
    "\u1fe7\u03c5\u0308\u0342 \u1fed\u25cc\u0308\u0300 \u1fee\u25cc\u0308\u0301 \u1fef` \u1ff2\u03c9\u0300\u0345 \u1ff3\u03c9\u0345 " +
    "\u1ff4\u03c9\u0301\u0345 \u1ff6\u03c9\u0342 \u1ff7\u03c9\u0342\u0345 \u1ffd\u25cc\u0301 \u1ffe\u25cc\u0314 \u2010- \u2011- " +
    "\u2017\u25cc\u0333 \u2024. \u2025.. \u2026... \u2033\u2032\u2032 \u2034\u2032\u2032\u2032 \u2036\u2035\u2035 " +
    "\u2037\u2035\u2035\u2035 \u203c!! \u203e\u25cc\u0305 \u2047?? \u2048?! \u2049!? \u2057\u2032\u2032\u2032\u2032 \u20700 \u2071i " +
    "\u20744 \u20755 \u20766 \u20777 \u20788 \u20799 \u207a+ \u207b\u2212 \u207c= \u207d( \u207e) \u207fn \u20800 \u20811 \u20822 " +
    "\u20833 \u20844 \u20855 \u20866 \u20877 \u20888 \u20899 \u208a+ \u208b\u2212 \u208c= \u208d( \u208e) \u2090a \u2091e \u2092o " +
    "\u2093x \u2094\u0259 \u2095h \u2096k \u2097l \u2098m \u2099n \u209ap \u209bs \u209ct \u20a8rs \u2100a/c \u2101a/s \u2102c " +
    "\u2103\u00b0c \u2105c/o \u2106c/u \u2107\u025b \u2109\u00b0f \u210ag \u210bh \u210ch \u210dh \u210eh \u210f\u0127 \u2110i \u2111i " +
    "\u2112l \u2113l \u2115n \u2116no \u2119p \u211aq \u211br \u211cr \u211dr \u2120sm \u2121tel \u2122tm \u2124z \u2126\u03c9 \u2128z " +
    "\u212ak \u212ba\u030a \u212cb \u212dc \u212fe \u2130e \u2131f \u2132\u214e \u2133m \u2134o \u2135\u05d0 \u2136\u05d1 \u2137\u05d2 " +
    "\u2138\u05d3 \u2139i \u213bfax \u213c\u03c0 \u213d\u03b3 \u213e\u03b3 \u213f\u03c0 \u2140\u2211 \u2145d \u2146d \u2147e \u2148i " +
    "\u2149j \u21501\u20447 \u21511\u20449 \u21521\u204410 \u21531\u20443 \u21542\u20443 \u21551\u20445 \u21562\u20445 \u21573\u20445 " +
    "\u21584\u20445 \u21591\u20446 \u215a5\u20446 \u215b1\u20448 \u215c3\u20448 \u215d5\u20448 \u215e7\u20448 \u215f1\u2044 \u2170i " +
    "\u2171ii \u2172iii \u2173iv \u2174v \u2175vi \u2176vii \u2177viii \u2178ix \u2179x \u217axi \u217bxii \u217cl \u217dc \u217ed " +
    "\u217fm \u2183\u2184 \u21890\u20443 \u24601 \u24612 \u24623 \u24634 \u24645 \u24656 \u24667 \u24678 \u24689 \u246910 \u246a11 " +
    "\u246b12 \u246c13 \u246d14 \u246e15 \u246f16 \u247017 \u247118 \u247219 \u247320 \ufb00ff \ufb01fi \ufb02fl \ufb03ffi \ufb04ffl " +
    "\ufb05st \ufb06st";
var FOLD = {};
(function () {
    var entries = FOLD_TABLE.split(" ");
    for (var i = 0; i < entries.length; i++) FOLD[entries[i].charCodeAt(0)] = entries[i].substring(1);
})();

// Ein Zeichen in der Vergleichsform; Leerraum ist die leere Zeichenkette
function compactChar(code) {
    if (isSpaceCode(code)) return "";
    if (code >= 0xFF01 && code <= 0xFF5E) code -= 0xFEE0; // Formen voller Breite
    var direct = FOLD[code];
    if (direct !== undefined) return direct;
    var lower = String.fromCharCode(code).toLowerCase();
    if (code < 128) return lower;
    var folded = FOLD[lower.charCodeAt(0)];
    return folded !== undefined && lower.length === 1 ? folded : lower;
}

// Dasselbe je Bytewert, vorab berechnet
var COMPACT_CHARS = [];
(function () {
    for (var c = 0; c < 256; c++) COMPACT_CHARS.push(compactChar(c));
})();

// Baut Text aus Zeichencodes in Bloecken; Leerraum faellt gleich weg. Kurze
// Bloecke per +=, weil Felder in aelteren MuJS-Fassungen langsam sind.
function CodeText() {
    this.parts = [];
    this.chunk = "";
    this.count = 0;
}
CodeText.prototype.add = function (code) {
    var piece = code < 256 ? COMPACT_CHARS[code] : compactChar(code);
    if (piece === "") return;
    this.chunk += piece;
    if (++this.count >= 64) {
        this.parts.push(this.chunk);
        this.chunk = "";
        this.count = 0;
    }
};
CodeText.prototype.text = function () {
    if (this.count > 0) {
        this.parts.push(this.chunk);
        this.chunk = "";
        this.count = 0;
    }
    return joinAll(this.parts);
};

// Viele Stuecke verketten: join() haengt in MuJS Stueck fuer Stueck an und
// misst das Ergebnis jedes Mal neu; in Gruppen bleibt es linear
function joinAll(parts) {
    while (parts.length > 64) {
        var next = [];
        for (var i = 0; i < parts.length; i += 64) next.push(parts.slice(i, i + 64).join(""));
        parts = next;
    }
    return parts.join("");
}

function compactText(text) {
    if (text === "") return "";
    var out = new CodeText();
    var chars = text.split("");
    var n = chars.length;
    for (var i = 0; i < n; i++) out.add(chars[i].charCodeAt(0));
    return out.text();
}

function hexPair(text) {
    if (text.length < 2) return -1;
    var hi = hexValue(text.charCodeAt(0));
    var lo = hexValue(text.charCodeAt(1));
    return hi < 0 || lo < 0 ? -1 : hi * 16 + lo;
}

// %XX-Folgen als UTF-8 lesen (Link-Ziele). Der Text ist schon kompakt; er wird
// an den Prozentzeichen geteilt, damit die Arbeit linear bleibt.
function percentDecoded(text) {
    var parts = text.split("%");
    var out = [parts[0]];
    var run = [];
    for (var i = 1; i < parts.length; i++) {
        var part = parts[i];
        var head = part.substring(0, 2);
        var value = hexPair(head);
        if (value < 0) {
            if (run.length > 0) { out.push(utf8Compact(run, 0)); run = []; }
            out.push("%");
            out.push(part);
            continue;
        }
        run.push(value);
        if (part !== head) {
            out.push(utf8Compact(run, 0));
            run = [];
            out.push(part.substring(2));
        }
    }
    if (run.length > 0) out.push(utf8Compact(run, 0));
    // "+" steht in Abfragen fuer ein Leerzeichen
    return joinAll(joinAll(out).split("+"));
}

var ENTITIES = { amp: 38, lt: 60, gt: 62, quot: 34, apos: 39, nbsp: 160, auml: 228, ouml: 246, uuml: 252, szlig: 223 };

function entityCode(body) {
    if (body.charAt(0) !== "#") return ENTITIES.hasOwnProperty(body) ? ENTITIES[body] : -1;
    var code = body.charAt(1) === "x" ? parseInt(body.substring(2), 16) : parseInt(body.substring(1), 10);
    return isNaN(code) || code < 0 || code > 0xFFFF ? -1 : code;
}

// &#252; &#xFC; &amp; ... aufloesen (XML, HTML, XMP). Der Text ist schon
// kompakt und klein geschrieben; geteilt wird an den Und-Zeichen.
function entityDecoded(text) {
    var parts = text.split("&");
    var out = [parts[0]];
    for (var i = 1; i < parts.length; i++) {
        var part = parts[i];
        var end = part.substring(0, 10).indexOf(";");
        var code = end > 0 ? entityCode(part.substring(0, end)) : -1;
        if (code < 0) {
            out.push("&");
            out.push(part);
            continue;
        }
        out.push(compactChar(code));
        out.push(part.substring(end + 1));
    }
    return joinAll(out);
}

// Akzent, der zum Buchstaben davor gehoert (U+0300 bis U+036F)
function isMarkCode(code) {
    return code >= 0x300 && code <= 0x36F;
}

// Steht der Begriff im Text? "schu" steht nicht in "schu\u0308ler":
// Folgt ein Akzent, endet der Begriff mitten in einem Buchstaben. Geteilt
// statt weitergesucht, damit die Arbeit linear bleibt.
function needleHit(text, needle) {
    if (text.indexOf(needle) < 0) return false;
    var parts = text.split(needle);
    for (var i = 1; i < parts.length; i++) {
        if (parts[i] === "" || !isMarkCode(parts[i].charCodeAt(0))) return true;
    }
    return false;
}

function isLetterCode(code) {
    if (code < 0xC0) return code >= 97 && code <= 122;
    return code !== 0xD7 && code !== 0xF7 && (code < 0x2000 || code > 0x2BFF) && code !== 0xFFFD;
}

// Ohne Trennstriche zwischen Buchstaben ("muster-mann" liest sich auch als
// "mustermann"); zwischen Ziffern bleiben sie, "1-2" ist nicht "12"
function hyphenJoined(text) {
    var parts = text.split("-");
    var out = [parts[0]];
    for (var i = 1; i < parts.length; i++) {
        var before = parts[i - 1];
        var letters = before !== "" && parts[i] !== "" && isLetterCode(before.charCodeAt(before.length - 1)) && isLetterCode(parts[i].charCodeAt(0));
        out.push(letters ? parts[i] : "-" + parts[i]);
    }
    return joinAll(out);
}

function anyNeedleHit(text) {
    for (var i = 0; i < NEEDLES.length; i++) {
        if (needleHit(text, NEEDLES[i])) return true;
    }
    return false;
}

// Steht ein Suchbegriff im (schon kompakten) Text, auch mit Trennstrich?
function compactHit(text) {
    if (text === "" || NEEDLES.length === 0) return false;
    if (anyNeedleHit(text)) return true;
    return text.indexOf("-") >= 0 && anyNeedleHit(hyphenJoined(text));
}

// Kompakter Text samt seiner Lesarten mit aufgeloesten %XX und &...;
function compactHitWithVariants(text) {
    if (compactHit(text)) return true;
    if (text.indexOf("%") >= 0 && compactHit(percentDecoded(text))) return true;
    if (text.indexOf("&") >= 0 && compactHit(entityDecoded(text))) return true;
    return false;
}

function textHit(text) {
    if (NEEDLES.length === 0) return false;
    return compactHitWithVariants(compactText(text));
}

function latin1Compact(bytes, start) {
    var parts = [];
    var chunk = "";
    var count = 0;
    var n = bytes.length;
    for (var i = start; i < n; i++) {
        chunk += COMPACT_CHARS[bytes[i]];
        if (++count >= 64) {
            parts.push(chunk);
            chunk = "";
            count = 0;
        }
    }
    parts.push(chunk);
    return joinAll(parts);
}

function utf8Compact(bytes, start) {
    var out = new CodeText();
    var i = start;
    var n = bytes.length;
    while (i < n) {
        var b = bytes[i];
        if (b < 0x80) { out.add(b); i++; continue; }
        var need = b >= 0xF0 ? 3 : (b >= 0xE0 ? 2 : (b >= 0xC0 ? 1 : -1));
        if (need < 0 || i + need >= n) { i++; continue; }
        var code = need === 1 ? (b & 0x1F) : (need === 2 ? (b & 0x0F) : (b & 0x07));
        var ok = true;
        for (var k = 1; k <= need; k++) {
            var cont = bytes[i + k];
            if ((cont & 0xC0) !== 0x80) { ok = false; break; }
            code = code * 64 + (cont & 0x3F);
        }
        if (!ok) { i++; continue; }
        if (code <= 0xFFFF) out.add(code);
        i += need + 1;
    }
    return out.text();
}

function utf16Compact(bytes, start, bigEndian) {
    var out = new CodeText();
    for (var i = start; i + 1 < bytes.length; i += 2) {
        out.add(bigEndian ? bytes[i] * 256 + bytes[i + 1] : bytes[i + 1] * 256 + bytes[i]);
    }
    return out.text();
}

// Bytes in allen Schreibweisen, in denen der Begriff stehen kann: einzelne
// Bytes (ASCII, Latin-1, PDFDocEncoding), UTF-8, UTF-16 mit und ohne Marke
function bytesHit(bytes) {
    var n = bytes.length;
    if (n === 0 || NEEDLES.length === 0) return false;
    if (n >= 2 && bytes[0] === 0xFE && bytes[1] === 0xFF) return compactHitWithVariants(utf16Compact(bytes, 2, true));
    if (n >= 2 && bytes[0] === 0xFF && bytes[1] === 0xFE) return compactHitWithVariants(utf16Compact(bytes, 2, false));
    var high = false;
    var zeroEven = 0;
    var zeroOdd = 0;
    for (var i = 0; i < n; i++) {
        var b = bytes[i];
        if (b >= 0x80) high = true;
        else if (b === 0) { if (i % 2 === 0) zeroEven++; else zeroOdd++; }
    }
    var start = (n >= 3 && bytes[0] === 0xEF && bytes[1] === 0xBB && bytes[2] === 0xBF) ? 3 : 0;
    if (compactHitWithVariants(latin1Compact(bytes, start))) return true;
    if (high && compactHitWithVariants(utf8Compact(bytes, start))) return true;
    if (n % 2 === 0 || zeroEven + zeroOdd > 0) {
        if (zeroEven > 0 && compactHitWithVariants(utf16Compact(bytes, 0, true))) return true;
        if (zeroOdd > 0 && compactHitWithVariants(utf16Compact(bytes, 0, false))) return true;
    }
    return false;
}

// Zeichenkette eines PDF-Objekts (literal oder hex, PDFDocEncoding, UTF-16BE, UTF-8)
function stringObjectHit(obj) {
    if (NEEDLES.length === 0) return false;
    if (textHit(obj.asString())) return true;
    return bytesHit(obj.asByteString());
}

// Sieht der Inhalt nach Text aus? (keine Nullbytes ausser bei UTF-16, kaum Steuerzeichen)
function looksLikeText(bytes) {
    var n = bytes.length;
    if (n === 0) return true;
    if (n >= 2 && ((bytes[0] === 0xFE && bytes[1] === 0xFF) || (bytes[0] === 0xFF && bytes[1] === 0xFE))) return true;
    var control = 0;
    for (var i = 0; i < n; i++) {
        var b = bytes[i];
        if (b === 0) return false;
        if (b < 32 && b !== 9 && b !== 10 && b !== 13 && b !== 12) control++;
    }
    return control * 50 <= n;
}

// ------------------------------------------------------------ Objekte

function nameOf(obj) {
    return isMissing(obj) || !obj.isName() ? "" : obj.asName();
}

function objectKey(obj) {
    return !isMissing(obj) && obj.isIndirect() ? obj.asIndirect() : 0;
}

function hasKey(dict, key) {
    return !isMissing(dict.get(key));
}

function isSpaceByte(b) {
    return b === 0 || b === 9 || b === 10 || b === 12 || b === 13 || b === 32;
}

function isDelimiterByte(b) {
    // ( ) < > [ ] { } / %
    return b === 40 || b === 41 || b === 60 || b === 62 || b === 91 || b === 93 || b === 123 || b === 125 || b === 47 || b === 37;
}

function hexValue(b) {
    if (b >= 48 && b <= 57) return b - 48;
    if (b >= 65 && b <= 70) return b - 55;
    if (b >= 97 && b <= 102) return b - 87;
    return -1;
}

// ------------------------------------------------------------ Inhaltsstrom

// Laeuft durch einen Inhaltsstrom und meldet je Operator
//   onOp(op, start, end, strings, names)
// mit strings = [{ start, end, bytes }] und names = ["MC0", ...] der
// Operanden. Zahlen werden nur uebersprungen; Inline-Bilder (BI ... ID ... EI)
// bleiben ungelesen.
function scanContent(buffer, onOp) {
    var n = buffer.length;
    var i = 0;
    var strings = [];
    var names = [];
    var opStart = -1;
    while (i < n) {
        var b = buffer[i];
        if (isSpaceByte(b)) { i++; continue; }
        if (b === 37) { // Kommentar
            while (i < n && buffer[i] !== 10 && buffer[i] !== 13) i++;
            continue;
        }
        var start = i;
        if (opStart < 0) opStart = i;
        if (b === 40) { // ( literale Zeichenkette )
            var bytes = [];
            var depth = 1;
            i++;
            while (i < n && depth > 0) {
                var c = buffer[i];
                if (c === 92 && i + 1 < n) { // Backslash
                    var e = buffer[i + 1];
                    if (e === 110) { bytes.push(10); i += 2; }
                    else if (e === 114) { bytes.push(13); i += 2; }
                    else if (e === 116) { bytes.push(9); i += 2; }
                    else if (e === 98) { bytes.push(8); i += 2; }
                    else if (e === 102) { bytes.push(12); i += 2; }
                    else if (e >= 48 && e <= 55) {
                        var octal = 0;
                        var digits = 0;
                        i++;
                        while (digits < 3 && i < n && buffer[i] >= 48 && buffer[i] <= 55) { octal = octal * 8 + buffer[i] - 48; i++; digits++; }
                        bytes.push(octal & 255);
                    }
                    else if (e === 13) { i += (i + 2 < n && buffer[i + 2] === 10) ? 3 : 2; }
                    else if (e === 10) { i += 2; }
                    else { bytes.push(e); i += 2; }
                    continue;
                }
                if (c === 40) depth++;
                if (c === 41) { depth--; if (depth === 0) { i++; break; } }
                bytes.push(c);
                i++;
            }
            strings.push({ start: start, end: i, bytes: bytes });
            continue;
        }
        if (b === 60 && i + 1 < n && buffer[i + 1] === 60) { i += 2; continue; }
        if (b === 62 && i + 1 < n && buffer[i + 1] === 62) { i += 2; continue; }
        if (b === 60) { // <hex>
            var hex = [];
            i++;
            while (i < n && buffer[i] !== 62) {
                var h = hexValue(buffer[i]);
                if (h >= 0) hex.push(h);
                i++;
            }
            i++;
            if (hex.length % 2 === 1) hex.push(0);
            var hb = [];
            for (var k = 0; k < hex.length; k += 2) hb.push(hex[k] * 16 + hex[k + 1]);
            strings.push({ start: start, end: i, bytes: hb });
            continue;
        }
        if (b === 91 || b === 93 || b === 123 || b === 125 || b === 41 || b === 62) { i++; continue; }
        if (b === 47) { // /Name
            i++;
            while (i < n && !isSpaceByte(buffer[i]) && !isDelimiterByte(buffer[i])) i++;
            var name = "";
            for (var q = start + 1; q < i; q++) name += String.fromCharCode(buffer[q]);
            names.push(name);
            continue;
        }
        // Zahl oder Operator
        while (i < n && !isSpaceByte(buffer[i]) && !isDelimiterByte(buffer[i])) i++;
        var first = buffer[start];
        if ((first >= 48 && first <= 57) || first === 43 || first === 45 || first === 46) continue; // Zahl
        var word = "";
        for (var w = start; w < i; w++) word += String.fromCharCode(buffer[w]);
        if (word === "true" || word === "false" || word === "null") continue;
        onOp(word, opStart, i, strings, names);
        if (strings.length > 0) strings = [];
        if (names.length > 0) names = [];
        opStart = -1;
        if (word === "BI") { // Inline-Bild: Daten nach ID bis EI ueberspringen
            while (i < n) {
                if (buffer[i] === 73 && i + 1 < n && buffer[i + 1] === 68 && isSpaceByte(buffer[i - 1]) && (i + 2 >= n || isSpaceByte(buffer[i + 2]))) { i += 3; break; }
                i++;
            }
            while (i < n) {
                if (buffer[i] === 69 && i + 1 < n && buffer[i + 1] === 73 && isSpaceByte(buffer[i - 1]) && (i + 2 >= n || isSpaceByte(buffer[i + 2]) || isDelimiterByte(buffer[i + 2]))) { i += 2; break; }
                i++;
            }
        }
    }
}

// ------------------------------------------------------------ Schriften

function plainText(buffer) {
    var parts = [];
    var chunk = "";
    var count = 0;
    var n = buffer.length;
    for (var i = 0; i < n; i++) {
        chunk += String.fromCharCode(buffer[i]);
        if (++count >= 64) {
            parts.push(chunk);
            chunk = "";
            count = 0;
        }
    }
    parts.push(chunk);
    return joinAll(parts);
}

// UTF-16BE-Hexfolge ("00410042") als Text
function hexText(hex) {
    var text = "";
    for (var i = 0; i + 3 < hex.length; i += 4) text += String.fromCharCode(parseInt(hex.substring(i, i + 4), 16));
    if (hex.length === 2) text = String.fromCharCode(parseInt(hex, 16));
    return text;
}

// Abschnitte "begin... end..." einer CMap; ohne regulaere Ausdruecke, weil
// MuJS (1.17-1.21) an langen Tabellen mit "regexec failed" abbricht
function cmapSections(text, begin, end) {
    var sections = [];
    var at = 0;
    while (true) {
        var from = text.indexOf(begin, at);
        if (from < 0) break;
        var to = text.indexOf(end, from + begin.length);
        if (to < 0) break;
        sections.push(text.substring(from + begin.length, to));
        at = to + end.length;
    }
    return sections;
}

// Zerlegt einen CMap-Abschnitt in Hexfolgen und die Klammern "[" und "]"
function cmapTokens(section) {
    var tokens = [];
    var i = 0;
    var n = section.length;
    while (i < n) {
        var c = section.charAt(i);
        if (c === "<") {
            var close = section.indexOf(">", i + 1);
            if (close < 0) break;
            var hex = "";
            for (var k = i + 1; k < close; k++) {
                if (hexValue(section.charCodeAt(k)) >= 0) hex += section.charAt(k);
            }
            tokens.push(hex);
            i = close + 1;
            continue;
        }
        if (c === "[" || c === "]") tokens.push(c);
        i++;
    }
    return tokens;
}

// ToUnicode-Tabelle: { width, single: { Code: Text }, ranges: [[von, bis, Startcode]] }
function parseToUnicode(stream) {
    var result = { width: 0, single: {}, ranges: [] };
    var text;
    try {
        text = plainText(stream.readStream());
    } catch (e) {
        return null;
    }
    var s;
    var t;
    var tokens;
    var sections = cmapSections(text, "begincodespacerange", "endcodespacerange");
    for (s = 0; s < sections.length; s++) {
        tokens = cmapTokens(sections[s]);
        if (tokens.length > 0 && tokens[0] !== "[" && tokens[0] !== "]") result.width = Math.max(result.width, Math.ceil(tokens[0].length / 2));
    }
    sections = cmapSections(text, "beginbfchar", "endbfchar");
    for (s = 0; s < sections.length; s++) {
        tokens = cmapTokens(sections[s]);
        for (t = 0; t + 1 < tokens.length; t += 2) {
            if (tokens[t] === "" || tokens[t] === "[" || tokens[t] === "]") continue;
            if (result.width === 0) result.width = Math.ceil(tokens[t].length / 2);
            result.single[parseInt(tokens[t], 16)] = hexText(tokens[t + 1]);
        }
    }
    sections = cmapSections(text, "beginbfrange", "endbfrange");
    for (s = 0; s < sections.length; s++) {
        tokens = cmapTokens(sections[s]);
        t = 0;
        while (t + 2 < tokens.length) {
            var lo = parseInt(tokens[t], 16);
            var hi = parseInt(tokens[t + 1], 16);
            if (isNaN(lo) || isNaN(hi)) { t++; continue; }
            if (result.width === 0) result.width = Math.ceil(tokens[t].length / 2);
            if (tokens[t + 2] === "[") {
                var k = 0;
                t += 3;
                while (t < tokens.length && tokens[t] !== "]") {
                    if (lo + k <= hi) result.single[lo + k] = hexText(tokens[t]);
                    k++;
                    t++;
                }
                t++;
                continue;
            }
            var start = hexText(tokens[t + 2]);
            if (start.length > 0 && hi >= lo) result.ranges.push([lo, hi, start]);
            t += 3;
        }
    }
    if (result.width === 0) result.width = 1;
    return result;
}

function mappedText(map, code) {
    var hit = map.single[code];
    if (hit !== undefined) return hit;
    for (var i = 0; i < map.ranges.length; i++) {
        var range = map.ranges[i];
        if (code >= range[0] && code <= range[1]) {
            var base = range[2];
            var text = base.substring(0, base.length - 1) + String.fromCharCode(base.charCodeAt(base.length - 1) + code - range[0]);
            map.single[code] = text;
            return text;
        }
    }
    return null;
}

var DECODER_CACHE = {};

// Lesart einer Schrift: { width: Bytes je Code, map: ToUnicode oder null }
function fontDecoder(font) {
    if (isMissing(font) || !font.isDictionary()) return null;
    var id = objectKey(font);
    if (id > 0 && DECODER_CACHE[id] !== undefined) return DECODER_CACHE[id];
    var composite = nameOf(font.get("Subtype")) === "Type0";
    var decoder = { width: composite ? 2 : 1, map: null };
    var cmap = font.get("ToUnicode");
    if (!isMissing(cmap) && cmap.isStream()) {
        var map = parseToUnicode(cmap);
        if (map !== null) {
            decoder.map = map;
            if (composite) decoder.width = map.width;
        }
    }
    if (id > 0) DECODER_CACHE[id] = decoder;
    return decoder;
}

// Text einer gezeigten Zeichenkette in der Lesart der Schrift, schon kompakt.
// Ohne Tabelle gilt bei einfachen Schriften der Bytewert, bei zusammengesetzten
// der Code als Unicode (so schreibt die Texterkennung ihre Ebene).
function shownText(out, bytes, decoder) {
    var width = decoder === null ? 1 : decoder.width;
    var map = decoder === null ? null : decoder.map;
    for (var i = 0; i + width <= bytes.length; i += width) {
        var code = 0;
        for (var k = 0; k < width; k++) code = code * 256 + bytes[i + k];
        var text = map === null ? null : mappedText(map, code);
        if (text === null) {
            if (map !== null && width > 1) { out.add(0xFFFD); continue; }
            // Byte 0 ist hier ein Zeichen, kein Leerraum: sonst lesen sich die
            // Glyphennummern einer Untermengen-Schrift als Wort
            out.add(code === 0 ? 0xFFFD : code);
            continue;
        }
        for (var t = 0; t < text.length; t++) out.add(text.charCodeAt(t));
    }
}

// ------------------------------------------------------------ Fundstellen im Inhaltsstrom

var SHOW_OPS = { Tj: 1, TJ: 1, "'": 1, '"': 1 };

// Fundstellen eines Inhaltsstroms: { shown: Zahl der Textausgaben mit Begriff,
// props: [{ start, end }] Zeichenketten anderer Operatoren (ActualText in BDC) }.
// Die Zeichenketten eines Operators zaehlen zusammen - ein TJ-Feld trennt ein
// Wort an Unterschneidungen. Gelesen wird in der Lesart der gesetzten Schrift
// (ToUnicode), wie es ein Textauszug taete.
function contentHits(buffer, resources) {
    var result = { shown: 0, props: [] };
    if (NEEDLES.length === 0) return result;
    var fonts = isMissing(resources) || !resources.isDictionary() ? null : resources.get("Font");
    if (isMissing(fonts) || !fonts.isDictionary()) fonts = null;
    var decoder = null;
    var stack = [];
    scanContent(buffer, function (op, start, end, strings, names) {
        if (op === "Tf") {
            decoder = fonts !== null && names.length > 0 ? fontDecoder(fonts.get(names[names.length - 1])) : null;
            return;
        }
        if (op === "q") { stack.push(decoder); return; }
        if (op === "Q") { if (stack.length > 0) decoder = stack.pop(); return; }
        if (strings.length === 0) return;
        if (SHOW_OPS[op]) {
            var out = new CodeText();
            for (var s = 0; s < strings.length; s++) shownText(out, strings[s].bytes, decoder);
            if (compactHit(out.text())) result.shown++;
            return;
        }
        for (var t = 0; t < strings.length; t++) {
            if (bytesHit(strings[t].bytes)) result.props.push({ start: strings[t].start, end: strings[t].end, text: "(" + SCRUB_MARK + ")" });
        }
    });
    return result;
}

// Sammelt, was unter Ressourcen an Inhaltsstroemen haengt: Formen, Muster,
// Zeichen einer Type3-Schrift, Masken (mask: true). keep(xobject) = false laesst
// ein XObject aus.
function collectContentStreams(resources, queue, doneResources, keep) {
    if (isMissing(resources) || !resources.isDictionary()) return;
    var id = objectKey(resources);
    if (id > 0) {
        if (doneResources[id]) return;
        doneResources[id] = true;
    }
    var xobjects = resources.get("XObject");
    if (!isMissing(xobjects) && xobjects.isDictionary()) {
        eachEntry(xobjects, function (key, xobject) {
            if (isMissing(xobject) || !xobject.isDictionary()) return;
            if (keep && !keep(xobjects, key, xobject)) return;
            if (xobject.isStream() && nameOf(xobject.get("Subtype")) === "Form") queue.push({ stream: xobject, resources: resources });
        });
    }
    var patterns = resources.get("Pattern");
    if (!isMissing(patterns) && patterns.isDictionary()) {
        eachEntry(patterns, function (key, pattern) {
            if (!isMissing(pattern) && pattern.isStream()) queue.push({ stream: pattern, resources: resources });
        });
    }
    var fonts = resources.get("Font");
    if (!isMissing(fonts) && fonts.isDictionary()) {
        eachEntry(fonts, function (key, font) {
            if (isMissing(font) || !font.isDictionary() || nameOf(font.get("Subtype")) !== "Type3") return;
            var procs = font.get("CharProcs");
            if (isMissing(procs) || !procs.isDictionary()) return;
            var own = font.get("Resources");
            eachEntry(procs, function (glyph, proc) {
                if (!isMissing(proc) && proc.isStream()) queue.push({ stream: proc, resources: isMissing(own) ? resources : own, noOwn: true });
            });
        });
    }
    var states = resources.get("ExtGState");
    if (!isMissing(states) && states.isDictionary()) {
        eachEntry(states, function (key, state) {
            if (isMissing(state) || !state.isDictionary()) return;
            var mask = state.get("SMask");
            if (isMissing(mask) || !mask.isDictionary()) return;
            var group = mask.get("G");
            if (!isMissing(group) && group.isStream()) queue.push({ stream: group, resources: resources, mask: true });
        });
    }
}

// Erscheinungsbilder einer Anmerkung in die Warteschlange
function queueAppearances(annot, resources, queue) {
    var ap = annot.get("AP");
    if (isMissing(ap) || !ap.isDictionary()) return;
    eachEntry(ap, function (key, appearance) {
        if (isMissing(appearance)) return;
        if (appearance.isStream()) queue.push({ stream: appearance, resources: resources });
        else if (appearance.isDictionary()) {
            eachEntry(appearance, function (state, stream) {
                if (!isMissing(stream) && stream.isStream()) queue.push({ stream: stream, resources: resources });
            });
        }
    });
}

// Inhalt einer Seite als ein Buffer; mehrere Teilstroeme haengen zusammen
// (ein markierter Bereich oder die gesetzte Schrift laeuft ueber die Grenze)
function pageContent(page) {
    var contents = page.get("Contents");
    if (isMissing(contents)) return null;
    if (contents.isArray()) {
        var whole = new Buffer();
        for (var c = 0; c < contents.length; c++) {
            var part = contents.get(c);
            if (isMissing(part) || !part.isStream()) continue;
            whole.writeBuffer(part.readStream());
            whole.writeLine("");
        }
        return { buffer: whole, stream: null };
    }
    if (!contents.isStream()) return null;
    return { buffer: contents.readStream(), stream: contents };
}

function writePageContent(doc, page, content, buffer) {
    if (content.stream !== null) content.stream.writeStream(buffer);
    else page.put("Contents", doc.addStream(buffer, doc.newDictionary()));
}

// Ruft visit(buffer, resources, write, wo) fuer jeden Inhaltsstrom der
// gewaehlten Seiten: Seiteninhalt, Formen, Muster, Type3-Zeichen und die
// Erscheinungsbilder der Anmerkungen. write(buffer) schreibt den Strom neu.
// Liefert die Nummern der besuchten Stromobjekte.
function eachContentStream(doc, index, selection, visit) {
    var doneStreams = {};
    var doneResources = {};
    for (var p = 0; p < index.list.length; p++) {
        if (selection !== null && !selection[p + 1]) continue;
        var page = index.list[p];
        var where = "page:" + (p + 1);
        var resources = lookup(page, "Resources");
        var content = pageContent(page);
        if (content !== null) {
            var id = objectKey(content.stream);
            if (content.stream === null) {
                var parts = page.get("Contents");
                for (var c = 0; c < parts.length; c++) {
                    var partId = objectKey(parts.get(c));
                    if (partId > 0) doneStreams[partId] = true;
                }
            }
            if (id === 0 || !doneStreams[id]) {
                if (id > 0) doneStreams[id] = true;
                (function (page, content) {
                    visit(content.buffer, resources, function (buffer) { writePageContent(doc, page, content, buffer); }, where);
                })(page, content);
            }
        }
        var queue = [];
        collectContentStreams(resources, queue, doneResources, null);
        var annots = page.get("Annots");
        if (!isMissing(annots) && annots.isArray()) {
            for (var a = 0; a < annots.length; a++) {
                var annot = annots.get(a);
                if (!isMissing(annot) && annot.isDictionary()) queueAppearances(annot, resources, queue);
            }
        }
        var budget = 500000;
        while (queue.length > 0 && budget-- > 0) {
            var job = queue.pop();
            var stream = job.stream;
            var streamId = objectKey(stream);
            if (streamId > 0) {
                if (doneStreams[streamId]) continue;
                doneStreams[streamId] = true;
            }
            var own = job.noOwn ? null : stream.get("Resources");
            var streamResources = isMissing(own) ? job.resources : own;
            var buffer;
            try {
                buffer = stream.readStream();
            } catch (e) {
                continue;
            }
            (function (stream) {
                visit(buffer, streamResources, function (changed) { stream.writeStream(changed); }, where);
            })(stream);
            collectContentStreams(streamResources, queue, doneResources, null);
        }
    }
    return doneStreams;
}

// Ersetzt Bereiche { start, end, text } (aufsteigend, ohne Ueberlappung)
function applyEdits(buffer, edits) {
    var result = new Buffer();
    var e = 0;
    var i = 0;
    while (i < buffer.length) {
        if (e < edits.length && i === edits[e].start) {
            var text = edits[e].text;
            for (var k = 0; k < text.length; k++) result.writeByte(text.charCodeAt(k));
            i = edits[e].end;
            e++;
            continue;
        }
        result.writeByte(buffer[i]);
        i++;
    }
    return result;
}

// Byte hinter "/Colors 0" ab from, oder -1
function colorsZero(buffer, from, to) {
    var key = "/Colors 0";
    for (var i = from; i + key.length <= to; i++) {
        var k = 0;
        while (k < key.length && buffer[i + k] === key.charCodeAt(k)) k++;
        if (k === key.length && (i + k >= to || isSpaceByte(buffer[i + k]) || isDelimiterByte(buffer[i + k]))) return i + k;
    }
    return -1;
}

// MuPDF bis 1.23 schreibt bei applyRedactions() jedes Inline-Bild neu. Nennt
// dessen Vorfilter die Zahl der Farben nicht (Ghostscript laesst sie weg, wenn es
// eine ist), steht danach "/Colors 0" da, und andere Programme zeigen das Bild
// nicht mehr an, wo immer es auf der Seite steht.
function repairInlineImages(doc, page) {
    if (typeof doc.loadPage(0).getBounds === "function") return;
    eachContentStream(doc, { list: [page] }, null, function (buffer, resources, write) {
        if (colorsZero(buffer, 0, buffer.length) < 0) return;
        var edits = [];
        scanContent(buffer, function (op, start, end) {
            if (op !== "BI") return;
            // Das Woerterbuch endet vor den Bilddaten (ID)
            var to = end;
            while (to + 3 < buffer.length && !(isSpaceByte(buffer[to]) && buffer[to + 1] === 73 && buffer[to + 2] === 68 && isSpaceByte(buffer[to + 3]))) to++;
            var at = colorsZero(buffer, end, to);
            if (at > 0) edits.push({ start: at - 1, end: at, text: "1" });
        });
        if (edits.length > 0) write(applyEdits(buffer, edits));
    });
}

// ------------------------------------------------------------ Durchlauf

// Schluessel, unter denen nie Kundentext steht (Zahlenfelder, Schriftdaten,
// Farbraeume samt ihrer binaeren Tabellen, Darstellungsanweisungen). Dazu
// gehoert der Name einer Schrift (FontDescriptor/FontFamily, BaseFont): Er
// benennt das Werkzeug, nicht den Inhalt - eine Hausschrift, die wie die Bank
// heisst, bleibt (und liesse sich nicht ersetzen, ohne die Schrift zu brechen).
var WALK_SKIP = {
    Widths: 1, W: 1, W2: 1, FontFile: 1, FontFile2: 1, FontFile3: 1, ToUnicode: 1, CIDToGIDMap: 1, CIDSet: 1, Differences: 1,
    CIDSystemInfo: 1, FontDescriptor: 1, Encoding: 1, ColorSpace: 1, CS: 1, Decode: 1, DecodeParms: 1, Filter: 1, Shading: 1,
    Function: 1, Matrix: 1, BBox: 1, MediaBox: 1, CropBox: 1, BleedBox: 1, TrimBox: 1, ArtBox: 1, Rect: 1, QuadPoints: 1,
    DestOutputProfile: 1, SMask: 1, Mask: 1, JBIG2Globals: 1, TR: 1, TR2: 1, BG: 1, BG2: 1, UCR: 1, UCR2: 1, HT: 1, DA: 1,
    ByteRange: 1, Cert: 1, Length: 1, Border: 1, C: 1, IC: 1, InkList: 1, Vertices: 1, L: 1, CL: 1, RD: 1, BS: 1
};

// Rolle eines Stroms: "content" (Seiteninhalt, Form, Erscheinungsbild),
// "text" (XMP, JavaScript, XFA), "file" (eingebettete Datei), "none"
// (Bild, Schrift, Farbprofil, Tabellen) oder "sniff" (unbekannt)
function streamRole(stream, key, parentKey) {
    var subtype = nameOf(stream.get("Subtype"));
    var type = nameOf(stream.get("Type"));
    if (subtype === "Image") return "none";
    if (type === "EmbeddedFile" || parentKey === "EF" || key === "EF") return "file";
    if (type === "Metadata" || subtype === "XML" || key === "Metadata") return "text";
    if (key === "JS" || key === "XFA") return "text";
    if (subtype === "Form") return "content";
    if (key === "Contents" || parentKey === "CharProcs") return "content";
    // Erscheinungsbild einer Anmerkung: AP/N oder AP/N/<Zustand>
    if (parentKey === "AP" || parentKey === "N" || parentKey === "R" || parentKey === "D") return "content";
    if (!isMissing(stream.get("PatternType"))) return stream.get("PatternType").valueOf() === 1 ? "content" : "none";
    if (type === "ObjStm" || type === "XRef" || type === "CMap") return "none";
    if (hasKey(stream, "Length1") || hasKey(stream, "Length2") || hasKey(stream, "Length3")) return "none";
    if (hasKey(stream, "FunctionType") || hasKey(stream, "ShadingType") || hasKey(stream, "CMapName")) return "none";
    if (hasKey(stream, "N") && hasKey(stream, "Alternate")) return "none"; // ICC-Profil
    return "sniff";
}

// Laeuft alle von roots erreichbaren Objekte ab, jedes indirekte einmal.
// handler:
//   dict(item)   - vor dem Abstieg; false = nicht absteigen
//   string(item) - Zeichenkette
//   name(item)   - Name unter D oder Dest (benanntes Ziel)
//   stream(item, role)
// item = { v: Wert, c: Behaelter, s: Schluessel oder Index im Behaelter,
//          k: naechster Dictionary-Schluessel, pk: der darueber, arr: liegt in einem Feld }
// full = ohne Auslassungen (WALK_SKIP, Schriften): fuer die Frage, was
// ueberhaupt noch erreichbar ist.
function walkObjects(roots, handler, seen, full) {
    var stack = [];
    for (var r = roots.length - 1; r >= 0; r--) stack.push(roots[r]);
    while (stack.length > 0) {
        var item = stack.pop();
        var v = item.v;
        if (isMissing(v)) continue;
        if (v.isIndirect()) {
            var num = v.asIndirect();
            if (seen[num]) continue;
            seen[num] = true;
        }
        if (v.isString()) {
            if (handler.string) handler.string(item);
            continue;
        }
        if (v.isName()) {
            if ((item.k === "D" || item.k === "Dest") && handler.name) handler.name(item);
            continue;
        }
        if (v.isStream()) {
            if (handler.stream) handler.stream(item, streamRole(v, item.k, item.pk));
        }
        if (v.isDictionary()) {
            if (handler.dict && handler.dict(item) === false) continue;
            var isFont = nameOf(v.get("Type")) === "Font";
            var isSignature = hasKey(v, "ByteRange");
            pushEntries(stack, v, item.k, isFont && !full, isSignature && !full, full === true);
            continue;
        }
        if (v.isArray()) {
            for (var i = v.length - 1; i >= 0; i--) stack.push({ v: v.get(i), c: v, s: i, k: item.k, pk: item.pk, arr: true });
        }
    }
}

function pushEntries(stack, dict, parentKey, isFont, isSignature, full) {
    eachEntry(dict, function (key, value) {
        if (!full && WALK_SKIP[key]) return;
        // Schrift: nur die Zeichenprogramme einer Type3-Schrift tragen Inhalt
        if (isFont && key !== "CharProcs" && key !== "Resources" && key !== "DescendantFonts") return;
        // Signatur: /Contents ist das binaere Siegel, kein Text
        if (isSignature && key === "Contents") return;
        stack.push({ v: value, c: dict, s: key, k: key, pk: parentKey, arr: false });
    });
}

// Begrenzter Ablauf eines Teilbaums (Anmerkung, Formularfeld, Aktion): Steht
// ein Suchbegriff in einer Zeichenkette, einem benannten Ziel oder einem
// Strom darunter? skip = Schluessel, die nicht verfolgt werden.
function subtreeHit(root, skip) {
    if (NEEDLES.length === 0) return false;
    var found = false;
    var seen = {};
    var budget = 20000;
    walkObjects([{ v: root, c: null, s: null, k: "", pk: "", arr: false }], {
        dict: function (item) {
            if (found || --budget < 0) return false;
            if (item.c !== null) {
                if (skip[item.k]) return false;
                var type = nameOf(item.v.get("Type"));
                if (type === "Page" || type === "Pages" || type === "Catalog") return false;
            }
            return true;
        },
        string: function (item) {
            if (!found && !skip[item.k] && stringObjectHit(item.v)) found = true;
        },
        name: function (item) {
            if (!found && textHit(item.v.asName())) found = true;
        },
        stream: function (item, role) {
            if (found || skip[item.k] || role === "none") return;
            if (streamHit(item.v, role)) found = true;
        }
    }, seen);
    return found;
}

// Traegt ein Strom den Begriff? content: jede Zeichenkette zaehlt.
function streamHit(stream, role) {
    var buffer;
    try {
        buffer = stream.readStream();
    } catch (e) {
        return role === "file";
    }
    if (role === "content") {
        var hits = contentHits(buffer, stream.get("Resources"));
        return hits.shown > 0 || hits.props.length > 0;
    }
    if (role === "sniff" && !looksLikeText(buffer)) return false;
    return bytesHit(buffer);
}

// ------------------------------------------------------------ Seiten

// Seitenobjekte und ihre Nummern: { byKey: { Objektnummer: Seite (1-basiert) }, list: [Objekt, ...] }
function pageIndex(doc) {
    var index = { byKey: {}, list: [] };
    var count = doc.countPages();
    for (var p = 0; p < count; p++) {
        var page = doc.findPage(p);
        index.list.push(page);
        var key = objectKey(page);
        if (key > 0) index.byKey[key] = p + 1;
    }
    return index;
}

// ------------------------------------------------------------ Schwaerzungen

// Rechteck der Anzeige im Nutzerraum der Seite ([x0, y0, x1, y1], y nach oben);
// null, wenn die Seite keine lesbare Box hat. MuPDF rechnet UserUnit in seinen
// Seitenraum ein und beschneidet die CropBox je Version verschieden - deshalb
// entsteht /Rect hier selbst statt ueber setRect().
function userRect(page, rect) {
    var box = toRect(lookup(page, "MediaBox")) === null ? [0, 0, 612, 792] : visibleBox(page);
    var angle = normalizeAngle(rotation(page));
    function point(x, y) {
        if (angle === 90) return [box[0] + y, box[1] + x];
        if (angle === 180) return [box[2] - x, box[1] + y];
        if (angle === 270) return [box[2] - y, box[3] - x];
        return [box[0] + x, box[3] - y];
    }
    var a = point(rect[0], rect[1]);
    var b = point(rect[2], rect[3]);
    var user = [Math.min(a[0], b[0]), Math.min(a[1], b[1]), Math.max(a[0], b[0]), Math.max(a[1], b[1])];
    for (var i = 0; i < 4; i++) if (typeof user[i] !== "number" || isNaN(user[i])) return null;
    return user;
}

// Sichtbare Seite in den Koordinaten, in denen MuPDF sie zeichnet
function viewOf(page) {
    return typeof page.getBounds === "function" ? page.getBounds() : page.bound();
}

// Punkte der Anzeige je Einheit der Seite; view = ihr Rahmen laut MuPDF. Die
// UserUnit rechnet es erst nach 1.19 in seine Koordinaten ein: Welche gilt, zeigt
// die Groesse der Seite.
function viewScale(page, view) {
    var unit = lookup(page, "UserUnit");
    var scale = isMissing(unit) || !(unit.valueOf() > 0) ? 1 : unit.valueOf();
    var box = toRect(lookup(page, "MediaBox")) === null ? [0, 0, 612, 792] : visibleBox(page);
    var ratio = (view[2] - view[0] + view[3] - view[1]) / (box[2] - box[0] + box[3] - box[1]);
    return Math.abs(ratio - scale) < Math.abs(ratio - 1) ? scale : 1;
}

// Setzt /Rect der zuletzt angelegten Anmerkung
function placeRedaction(doc, page, user) {
    var annots = page.get("Annots");
    var last = isMissing(annots) || !annots.isArray() || annots.length === 0 ? null : annots.get(annots.length - 1);
    if (isMissing(last) || nameOf(last.get("Subtype")) !== "Redact") fail("Schwaerzung nicht angelegt");
    var numbers = doc.newArray();
    for (var i = 0; i < 4; i++) numbers.push(user[i]);
    last.put("Rect", numbers);
}

// ------------------------------------------------------------ Eingebettete Dateien

// Namen, unter denen ZUGFeRD, Factur-X und XRechnung ihre Rechnungsdaten einbetten
var EINVOICE_NAMES = { "factur-x.xml": 1, "zugferd-invoice.xml": 1, "xrechnung.xml": 1 };

function isFilespec(dict) {
    return hasKey(dict, "EF") || nameOf(dict.get("Type")) === "Filespec";
}

function filespecName(fs) {
    var keys = ["UF", "F", "Unix", "DOS", "Mac"];
    for (var i = 0; i < keys.length; i++) {
        var value = fs.get(keys[i]);
        if (!isMissing(value) && value.isString() && value.asString() !== "") return value.asString();
    }
    return "";
}

// Dateiname der Rechnungsdatei laut XMP (DocumentFileName bei Factur-X und
// ZUGFeRD), kompakt und klein geschrieben; "" ohne diese Kennzeichnung.
// Ohne regulaeren Ausdruck (MuJS bricht an langen Texten ab).
function xmpInvoiceFileName(root) {
    var metadata = root.get("Metadata");
    if (isMissing(metadata) || !metadata.isStream()) return "";
    var text;
    try {
        text = plainText(metadata.readStream());
    } catch (e) {
        return "";
    }
    // <fx:DocumentFileName>factur-x.xml</...> oder fx:DocumentFileName="factur-x.xml"
    var at = text.indexOf("DocumentFileName");
    if (at < 0) return "";
    var rest = text.substring(at + 16, at + 16 + 300);
    var from = 0;
    while (from < rest.length && " \t\r\n=>\"'".indexOf(rest.charAt(from)) >= 0) from++;
    var to = from;
    while (to < rest.length && "<\"'".indexOf(rest.charAt(to)) < 0) to++;
    return compactText(rest.substring(from, to));
}

// Ist die Dateiangabe die Rechnungsdatei einer E-Rechnung? Ueblicher Name
// (EINVOICE_NAMES) oder der Name, den das XMP nennt (xmpInvoiceFileName)
function isInvoiceFilespec(fs, xmpName) {
    if (isMissing(fs) || !fs.isDictionary()) return false;
    var name = compactText(filespecName(fs));
    if (name === "") return false;
    return EINVOICE_NAMES[name] === 1 || (xmpName !== "" && name === xmpName);
}

// Bewertet eine eingebettete Datei: "" = bleibt, "term" = Begriff im Namen,
// in der Beschreibung oder im Inhalt, "unsearchable" = Inhalt nicht als Text
// lesbar (PDF, Bild, Archiv) - vorsichtshalber wie ein Treffer.
function filespecVerdict(fs) {
    if (NEEDLES.length === 0) return "";
    var texts = ["UF", "F", "Unix", "DOS", "Mac", "Desc"];
    for (var i = 0; i < texts.length; i++) {
        var value = fs.get(texts[i]);
        if (!isMissing(value) && value.isString() && stringObjectHit(value)) return "term";
    }
    var verdict = "";
    var streams = [];
    var ef = fs.get("EF");
    if (!isMissing(ef) && ef.isDictionary()) {
        eachEntry(ef, function (key, stream) { streams.push(stream); });
    }
    if (hasKey(fs, "RF")) verdict = "unsearchable"; // zugehoerige Dateien: nicht einzeln bewertet
    for (var s = 0; s < streams.length; s++) {
        var stream = streams[s];
        if (isMissing(stream) || !stream.isStream()) continue;
        var buffer;
        try {
            buffer = stream.readStream();
        } catch (e) {
            verdict = "unsearchable";
            continue;
        }
        if (!looksLikeText(buffer)) {
            verdict = "unsearchable";
            continue;
        }
        if (bytesHit(buffer)) return "term";
    }
    return verdict;
}

// ------------------------------------------------------------ Namensbaeume

// Eintraege eines Namensbaums in Reihenfolge: [{ key: Objekt, value: Objekt }]
function nameTreeEntries(tree) {
    var entries = [];
    var stack = [tree];
    var seen = {};
    var budget = 200000;
    while (stack.length > 0 && budget-- > 0) {
        var node = stack.pop();
        if (isMissing(node) || !node.isDictionary()) continue;
        var id = objectKey(node);
        if (id > 0) {
            if (seen[id]) continue;
            seen[id] = true;
        }
        var names = node.get("Names");
        if (!isMissing(names) && names.isArray()) {
            for (var i = 0; i + 1 < names.length; i += 2) entries.push({ key: names.get(i), value: names.get(i + 1) });
        }
        var kids = node.get("Kids");
        if (!isMissing(kids) && kids.isArray()) {
            for (var k = kids.length - 1; k >= 0; k--) stack.push(kids.get(k));
        }
    }
    return entries;
}

// Schreibt den Namensbaum root[name] flach neu, ohne die Eintraege, fuer die
// drop(entry) wahr ist; liefert die Zahl der entfernten Eintraege. Ohne
// Treffer bleibt der Baum, wie er ist.
function filterNameTree(doc, holder, name, drop) {
    var tree = holder.get(name);
    if (isMissing(tree) || !tree.isDictionary()) return 0;
    var entries = nameTreeEntries(tree);
    var kept = [];
    for (var i = 0; i < entries.length; i++) {
        if (!drop(entries[i])) kept.push(entries[i]);
    }
    var removed = entries.length - kept.length;
    if (removed === 0) return 0;
    if (kept.length === 0) {
        holder.delete(name);
        return removed;
    }
    var names = doc.newArray();
    for (var k = 0; k < kept.length; k++) {
        names.push(kept[k].key);
        names.push(kept[k].value);
    }
    var flat = doc.newDictionary();
    flat.put("Names", names);
    holder.put(name, flat);
    return removed;
}

// ------------------------------------------------------------ Ebenen (Optional Content)

// Ausgeblendete Ebenen der Vorgabe-Ansicht: { Objektnummer: true }. Grundlage
// ist OCProperties/D (BaseState, ON, OFF); dazu Ebenen, die die Automatik (AS,
// Ereignis View) ueber ihre Usage ausblendet.
function hiddenLayers(root) {
    var hidden = {};
    var ocp = root.get("OCProperties");
    if (isMissing(ocp) || !ocp.isDictionary()) return hidden;
    var groups = ocp.get("OCGs");
    var config = ocp.get("D");
    if (isMissing(groups) || !groups.isArray()) return hidden;
    var baseOff = false;
    var i;
    if (!isMissing(config) && config.isDictionary()) {
        baseOff = nameOf(config.get("BaseState")) === "OFF";
    }
    if (baseOff) {
        for (i = 0; i < groups.length; i++) {
            var id = objectKey(groups.get(i));
            if (id > 0) hidden[id] = true;
        }
    }
    if (!isMissing(config) && config.isDictionary()) {
        var on = config.get("ON");
        if (!isMissing(on) && on.isArray()) {
            for (i = 0; i < on.length; i++) delete hidden[objectKey(on.get(i))];
        }
        var off = config.get("OFF");
        if (!isMissing(off) && off.isArray()) {
            for (i = 0; i < off.length; i++) {
                var offId = objectKey(off.get(i));
                if (offId > 0) hidden[offId] = true;
            }
        }
        var auto = config.get("AS");
        if (!isMissing(auto) && auto.isArray()) {
            for (i = 0; i < auto.length; i++) {
                var entry = auto.get(i);
                if (isMissing(entry) || !entry.isDictionary() || nameOf(entry.get("Event")) !== "View") continue;
                var list = entry.get("OCGs");
                if (isMissing(list) || !list.isArray()) continue;
                for (var g = 0; g < list.length; g++) {
                    var group = list.get(g);
                    if (isMissing(group) || !group.isDictionary()) continue;
                    var usage = group.get("Usage");
                    if (isMissing(usage) || !usage.isDictionary()) continue;
                    var view = usage.get("View");
                    if (isMissing(view) || !view.isDictionary()) continue;
                    var state = nameOf(view.get("ViewState"));
                    var groupId = objectKey(group);
                    if (groupId === 0) continue;
                    if (state === "OFF") hidden[groupId] = true;
                    else if (state === "ON") delete hidden[groupId];
                }
            }
        }
    }
    return hidden;
}

function hiddenCount(hidden) {
    var n = 0;
    for (var key in hidden) n++;
    return n;
}

// Sichtbarkeitsausdruck eines OCMD: [/And ...], [/Or ...], [/Not x] oder eine Ebene
function expressionVisible(expr, hidden, depth) {
    if (isMissing(expr) || depth > 32) return true;
    if (expr.isArray()) {
        if (expr.length === 0) return true;
        var op = nameOf(expr.get(0));
        var i;
        if (op === "Not") return expr.length > 1 ? !expressionVisible(expr.get(1), hidden, depth + 1) : true;
        if (op === "And") {
            for (i = 1; i < expr.length; i++) if (!expressionVisible(expr.get(i), hidden, depth + 1)) return false;
            return true;
        }
        if (op === "Or") {
            for (i = 1; i < expr.length; i++) if (expressionVisible(expr.get(i), hidden, depth + 1)) return true;
            return expr.length <= 1;
        }
        return true;
    }
    return !hidden[objectKey(expr)];
}

// Ist der Inhalt unter diesem /OC-Eintrag (Ebene oder OCMD) ausgeblendet?
function contentHidden(oc, hidden) {
    if (isMissing(oc) || !oc.isDictionary()) return false;
    if (nameOf(oc.get("Type")) !== "OCMD") return hidden[objectKey(oc)] === true;
    if (hasKey(oc, "VE")) return !expressionVisible(oc.get("VE"), hidden, 0);
    var groups = oc.get("OCGs");
    var list = [];
    if (!isMissing(groups)) {
        if (groups.isArray()) for (var i = 0; i < groups.length; i++) list.push(groups.get(i));
        else list.push(groups);
    }
    if (list.length === 0) return false;
    var onCount = 0;
    for (var k = 0; k < list.length; k++) if (!hidden[objectKey(list[k])]) onCount++;
    var policy = nameOf(oc.get("P"));
    if (policy === "AllOn") return onCount !== list.length;
    if (policy === "AnyOff") return onCount === list.length;
    if (policy === "AllOff") return onCount !== 0;
    return onCount === 0; // AnyOn
}

// Schneidet aus einem Inhaltsstrom alles, was unter einer ausgeblendeten
// Ebene liegt: "/OC /Name BDC ... EMC" und "/Name Do" fuer XObjects mit
// ausgeblendetem /OC. Liefert die Aenderungen oder null, wenn nichts zu tun ist.
function hiddenContentEdits(buffer, resources, hidden) {
    var properties = isMissing(resources) ? null : resources.get("Properties");
    var xobjects = isMissing(resources) ? null : resources.get("XObject");
    var edits = [];
    var depth = 0;        // Tiefe der markierten Bereiche
    var cutDepth = -1;    // Tiefe, auf der der laufende Schnitt begann
    var cutStart = -1;
    scanContent(buffer, function (op, start, end, strings, names) {
        if (op === "BDC" || op === "BMC") {
            depth++;
            if (cutDepth < 0 && op === "BDC" && names.length >= 2 && names[0] === "OC" && !isMissing(properties) && properties.isDictionary()) {
                if (contentHidden(properties.get(names[1]), hidden)) {
                    cutDepth = depth;
                    cutStart = start;
                }
            }
            return;
        }
        if (op === "EMC") {
            if (cutDepth === depth) {
                edits.push({ start: cutStart, end: end, text: "" });
                cutDepth = -1;
            }
            if (depth > 0) depth--;
            return;
        }
        if (op === "Do" && cutDepth < 0 && names.length >= 1 && !isMissing(xobjects) && xobjects.isDictionary()) {
            var xobject = xobjects.get(names[names.length - 1]);
            if (!isMissing(xobject) && xobject.isDictionary() && contentHidden(xobject.get("OC"), hidden)) {
                edits.push({ start: start, end: end, text: "" });
            }
        }
    });
    if (cutDepth >= 0) edits.push({ start: cutStart, end: buffer.length, text: "" }); // Bereich ohne EMC: bis zum Ende
    return edits.length === 0 ? null : edits;
}

// Entfernt den Inhalt ausgeblendeter Ebenen aus dem ganzen Dokument und die
// Ebenen selbst aus OCProperties. Liefert die Zahl der entfernten Ebenen.
function removeHiddenLayers(doc, root) {
    var hidden = hiddenLayers(root);
    var total = hiddenCount(hidden);
    if (total === 0) return 0;

    var doneStreams = {};
    var doneResources = {};

    // Ressourcen: ausgeblendete XObjects loesen, Formen, Muster und
    // Type3-Zeichen darunter bearbeiten
    function cleanResources(resources, queue) {
        var drop = [];
        collectContentStreams(resources, queue, doneResources, function (xobjects, key, xobject) {
            if (!contentHidden(xobject.get("OC"), hidden)) return true;
            drop.push({ holder: xobjects, key: key });
            return false;
        });
        for (var d = 0; d < drop.length; d++) drop[d].holder.delete(drop[d].key);
    }

    function dropHiddenProperties(resources) {
        if (isMissing(resources) || !resources.isDictionary()) return;
        var properties = resources.get("Properties");
        if (isMissing(properties) || !properties.isDictionary()) return;
        var drop = [];
        eachEntry(properties, function (key, value) {
            if (contentHidden(value, hidden)) drop.push(key);
        });
        for (var d = 0; d < drop.length; d++) properties.delete(drop[d]);
    }

    var propertyHolders = [];

    function processQueue(queue) {
        var budget = 500000;
        while (queue.length > 0 && budget-- > 0) {
            var job = queue.pop();
            var stream = job.stream;
            var id = objectKey(stream);
            if (id > 0) {
                if (doneStreams[id]) continue;
                doneStreams[id] = true;
            }
            var own = job.noOwn ? null : stream.get("Resources");
            var resources = isMissing(own) ? job.resources : own;
            var buffer = stream.readStream();
            var edits = hiddenContentEdits(buffer, resources, hidden);
            if (edits !== null) stream.writeStream(applyEdits(buffer, edits));
            propertyHolders.push(resources);
            cleanResources(resources, queue);
        }
    }

    var count = doc.countPages();
    for (var p = 0; p < count; p++) {
        var page = doc.findPage(p);
        var resources = lookup(page, "Resources");
        var contents = page.get("Contents");
        if (!isMissing(contents)) {
            if (contents.isArray()) {
                // Ein markierter Bereich darf ueber die Teilstroeme laufen: als Ganzes bearbeiten
                var whole = new Buffer();
                for (var c = 0; c < contents.length; c++) {
                    whole.writeBuffer(contents.get(c).readStream());
                    whole.writeLine("");
                }
                var edits = hiddenContentEdits(whole, resources, hidden);
                if (edits !== null) page.put("Contents", doc.addStream(applyEdits(whole, edits), doc.newDictionary()));
            } else if (contents.isStream()) {
                var id = objectKey(contents);
                if (id === 0 || !doneStreams[id]) {
                    if (id > 0) doneStreams[id] = true;
                    var buffer = contents.readStream();
                    var pageEdits = hiddenContentEdits(buffer, resources, hidden);
                    if (pageEdits !== null) contents.writeStream(applyEdits(buffer, pageEdits));
                }
            }
        }
        var queue = [];
        propertyHolders.push(resources);
        cleanResources(resources, queue);

        // Anmerkungen: ausgeblendete entfernen, Erscheinungsbilder bearbeiten
        var annots = page.get("Annots");
        if (!isMissing(annots) && annots.isArray()) {
            var kept = doc.newArray();
            var dropped = false;
            for (var a = 0; a < annots.length; a++) {
                var annot = annots.get(a);
                if (isMissing(annot) || !annot.isDictionary()) continue;
                if (contentHidden(annot.get("OC"), hidden)) { dropped = true; continue; }
                kept.push(annot);
                queueAppearances(annot, resources, queue);
            }
            if (dropped) {
                if (kept.length === 0) page.delete("Annots");
                else page.put("Annots", kept);
            }
        }
        processQueue(queue);
    }
    for (var h = 0; h < propertyHolders.length; h++) dropHiddenProperties(propertyHolders[h]);

    // Die Ebenen selbst aus der Verwaltung nehmen
    var ocp = root.get("OCProperties");
    function withoutHidden(list, depth) {
        var result = doc.newArray();
        for (var i = 0; i < list.length; i++) {
            var item = list.get(i);
            if (isMissing(item)) continue;
            if (item.isArray()) {
                if (depth < 32) result.push(withoutHidden(item, depth + 1));
                continue;
            }
            if (item.isDictionary() && hidden[objectKey(item)]) continue;
            result.push(item);
        }
        return result;
    }
    function filterKey(dict, key) {
        var value = dict.get(key);
        if (isMissing(value) || !value.isArray()) return;
        var filtered = withoutHidden(value, 0);
        if (filtered.length === 0) dict.delete(key);
        else dict.put(key, filtered);
    }
    filterKey(ocp, "OCGs");
    if (hasKey(ocp, "Configs")) ocp.delete("Configs");
    var config = ocp.get("D");
    if (!isMissing(config) && config.isDictionary()) {
        var keys = ["ON", "OFF", "Order", "Locked", "RBGroups"];
        for (var k = 0; k < keys.length; k++) filterKey(config, keys[k]);
        var auto = config.get("AS");
        if (!isMissing(auto) && auto.isArray()) {
            for (var s = 0; s < auto.length; s++) {
                var entry = auto.get(s);
                if (!isMissing(entry) && entry.isDictionary()) filterKey(entry, "OCGs");
            }
        }
        // Was bleibt, ist sichtbar: die Vorgabe darf nichts mehr ausblenden
        if (nameOf(config.get("BaseState")) === "OFF") config.delete("BaseState");
    }
    if (!hasKey(ocp, "OCGs")) root.delete("OCProperties");
    return total;
}

// ------------------------------------------------------------ Dokumentweite Suche

// Schluessel, deren Zeichenkette ein Ziel oder ein Programm ist: ein
// Platzhalter ergaebe dort keinen Sinn, der Eintrag faellt weg
var DELETE_KEYS = { D: 1, Dest: 1, URI: 1, JS: 1 };

// Fundort einer Zeichenkette fuer den Bericht ("places"); Info, Anmerkungen
// und Formularfelder raeumt pdf-redact.js schon vor dem Durchlauf
var STRING_PLACES = { Title: "outline", ActualText: "structure", Alt: "structure", E: "structure", P: "pagelabel", URI: "links", D: "links", Dest: "links", JS: "javascript" };

function stringPlace(key) {
    return STRING_PLACES.hasOwnProperty(key) ? STRING_PLACES[key] : "other";
}

function notePlace(stats, place) {
    if (stats.places) stats.places[place] = true;
}

// Sucht die Begriffe im ganzen Dokument und - mit o.fix - entfernt sie.
//   o = { doc, root, trailer, index (pageIndex), selection ({Seite: true} oder null),
//         fix, judge(filespec) -> "" | "term" | "unsearchable", stats }
// stats.places (falls vorhanden) sammelt mit o.fix die Fundorte ({ outline: true, ... }).
// Seiteninhalt, Anmerkungen und Ressourcen zaehlen nur fuer die gewaehlten
// Seiten; alles am Dokument (Metadaten, Lesezeichen, Namen, Formular,
// Struktur, Anhaenge) immer. Liefert die Stellen, an denen ein Begriff
// steht und nicht entfernt wurde: ["art@ort", ...].
function sweepDocument(o) {
    var hits = [];
    var stats = o.stats;
    var mark = function () { return o.doc.newString(SCRUB_MARK); };

    function place(item) {
        var id = objectKey(item.c);
        return (item.k === "" ? "" : "/" + item.k) + (id > 0 ? "@obj:" + id : "");
    }

    // 1. Inhaltsstroeme der gewaehlten Seiten, in der Lesart ihrer Schriften
    var scanned = {};
    if (NEEDLES.length > 0) {
        scanned = eachContentStream(o.doc, o.index, o.selection, function (buffer, resources, write, where) {
            var found = contentHits(buffer, resources);
            if (found.props.length > 0) {
                if (o.fix) {
                    write(applyEdits(buffer, found.props));
                    stats.strings += found.props.length;
                    notePlace(stats, "structure");
                } else {
                    hits.push("content-property@" + where);
                }
            }
            if (found.shown > 0) hits.push("content@" + where);
        });
    }

    // 2. Alle erreichbaren Objekte
    var roots = [{ v: o.root, c: null, s: null, k: "", pk: "", arr: false }];
    var info = o.trailer.get("Info");
    if (!isMissing(info)) roots.push({ v: info, c: o.trailer, s: "Info", k: "Info", pk: "", arr: false });
    walkObjects(roots, {
        dict: function (item) {
            var v = item.v;
            var pageNumber = o.index.byKey[objectKey(v)];
            if (pageNumber && o.selection !== null && !o.selection[pageNumber]) return false;
            if (hasKey(v, "PieceInfo")) {
                if (o.fix) { v.delete("PieceInfo"); stats.privateData++; }
                else hits.push("private-data" + place({ c: v, k: "PieceInfo" }));
            }
            if (pageNumber && hasKey(v, "Thumb")) {
                if (o.fix) { v.delete("Thumb"); stats.thumbnails++; }
                else hits.push("thumbnail@page:" + pageNumber);
            }
            if (NEEDLES.length === 0) return true;
            if (hasKey(v, "AF")) {
                var af = v.get("AF");
                var list = [];
                if (af.isArray()) for (var i = 0; i < af.length; i++) list.push(af.get(i));
                else list.push(af);
                var kept = o.doc.newArray();
                for (var k = 0; k < list.length; k++) {
                    if (o.judge(list[k]) === "") kept.push(list[k]);
                }
                if (o.fix && kept.length !== list.length) {
                    if (kept.length === 0) v.delete("AF");
                    else v.put("AF", kept);
                }
            }
            if (isFilespec(v)) {
                var verdict = o.judge(v);
                if (verdict !== "" && !o.fix) hits.push("attachment-" + verdict + place({ c: v, k: "" }));
            }
            return true;
        },
        string: function (item) {
            if (NEEDLES.length === 0 || !stringObjectHit(item.v)) return;
            if (!o.fix) { hits.push("string" + place(item)); return; }
            if (!item.arr && DELETE_KEYS[item.k]) item.c.delete(item.s);
            else item.c.put(item.s, mark());
            stats.strings++;
            notePlace(stats, stringPlace(item.k));
        },
        name: function (item) {
            if (NEEDLES.length === 0 || !textHit(item.v.asName())) return;
            if (o.fix && !item.arr) { item.c.delete(item.s); stats.strings++; notePlace(stats, "links"); return; }
            hits.push("destination" + place(item));
        },
        stream: function (item, role) {
            if (NEEDLES.length === 0 || role === "none" || role === "file") return;
            var id = objectKey(item.v);
            if (role === "content") {
                if (id > 0 && scanned[id]) return;
                // Inhaltsstrom, den keine gewaehlte Seite zeichnet: ohne Seite keine Wahl
                if (o.selection !== null && item.k === "Contents") return;
            }
            var buffer;
            try {
                buffer = item.v.readStream();
            } catch (e) {
                return;
            }
            if (role === "content") {
                var found = contentHits(buffer, item.v.get("Resources"));
                if (found.props.length > 0) {
                    if (o.fix) { item.v.writeStream(applyEdits(buffer, found.props)); stats.strings += found.props.length; notePlace(stats, "structure"); }
                    else hits.push("content-property@obj:" + id);
                }
                if (found.shown > 0) hits.push("content@obj:" + id);
                return;
            }
            if (role === "sniff" && !looksLikeText(buffer)) return;
            if (!bytesHit(buffer)) return;
            if (o.fix && !item.arr && item.c !== null && (item.k === "Metadata" || item.k === "JS")) {
                if (item.k === "Metadata") { stats.metadata++; notePlace(stats, "xmp"); }
                else { stats.strings++; notePlace(stats, "javascript"); }
                item.c.delete(item.s);
                return;
            }
            hits.push((item.k === "Metadata" ? "metadata" : "stream") + place(item));
        }
    }, {});

    // 3. Schluessel, die selbst Kundentext sein koennen
    if (NEEDLES.length > 0) {
        if (!isMissing(info) && info.isDictionary()) {
            eachEntry(info, function (key) { if (textHit(key)) hits.push("info-key"); });
        }
        var dests = o.root.get("Dests");
        if (!isMissing(dests) && dests.isDictionary()) {
            eachEntry(dests, function (key) { if (textHit(key)) hits.push("destination/Dests"); });
        }
    }
    return hits;
}

// ------------------------------------------------------------ Bericht

// Schreibt den Bericht als JSON; der Aufrufer liest ihn nach dem Lauf
function writeReport(path, report) {
    if (!path) return;
    var buffer = new Buffer();
    buffer.write(JSON.stringify(report));
    buffer.save(path);
}
