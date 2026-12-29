# PHP PDF Toolkit

A PHP 8.3+ library for extracting text from PDF documents and creating PDFs with intelligent reader/writer selection.

## Features

### PDF Text Extraction (Readers)

- **Multiple PDF Readers** with automatic fallback:
  - `pdftotext` (poppler-utils) - Fast extraction for text-based PDFs
  - `PDFBox` (Apache, Java) - Better handling of complex layouts
  - `Tesseract` - OCR for scanned documents
  - `OCRmyPDF` - High-quality OCR with preprocessing

- **Automatic Reader Selection** - Tries text extraction first, falls back to OCR if needed
- **Mixed Documents (since 0.44.0)** - A letter with a text layer followed by scanned pages is read completely: only the pages without a usable text layer go through OCR, the text keeps the page order (see [Text Extraction](#text-extraction))
- **Caching** - Extracted text is cached to avoid redundant processing
- **Language Support** - Configurable OCR languages (German + English by default)

### PDF Creation (Writers)

- **Multiple PDF Writers** with automatic fallback:
  - `Dompdf` - HTML to PDF conversion (pure PHP, LGPL). Since 0.44.0 a `<script>` in the HTML no longer ends up as document JavaScript in the PDF, unless `disable_javascript => false` is passed; embedded PHP is always off
  - `TCPDF` - Programmatic PDF creation (pure PHP, LGPL). Since 0.44.0 local images referenced by the HTML (also inside SVG and as list symbols) are only loaded from the directories in the option `chroot` (a path or a list, the same option as for Dompdf); without it only images embedded as `data:` URIs are drawn. Before, the fallback from Dompdf to TCPDF lifted Dompdf's file restriction
  - `wkhtmltopdf` - High-quality HTML rendering via WebKit (external tool); since 0.34.0 always called with `--disable-local-file-access` and, unless `disable_javascript => false` is passed, `--disable-javascript`. Directories the HTML may load images or fonts from are named in the option `allow_local_paths` or, since 0.45.0, `chroot` as for the other writers. Since 0.45.0 it also loads nothing from the network, like Dompdf, unless `remote_enabled => true` is passed: an `<iframe>` pointing at an internal address used to end up readable in the PDF. wkhtmltopdf has no switch for that, so the writer sets a proxy that refuses every connection; sources that are blocked are missing from the PDF and named in a warning. wkhtmltopdf has been unmaintained upstream since 2023 - prefer Dompdf or TCPDF for new code

- **Automatic Writer Selection** - Uses the first available writer by priority. A preferred writer that cannot take the content (missing tool, content type) is replaced by the next one; since 0.45.0 that is a warning in the log. Content with the metadata `invoice_xml` only goes to `ZugferdWriter` (registered since 0.45.0): if the invoice cannot be embedded, `createPdf()` returns `false` and `createPdfString()` `null`, where the next writer used to return a plain PDF without the invoice. Asking for `PDFWriterType::Zugferd` without `invoice_xml` fails as well
- **Multiple Input Formats** - HTML, plain text, or HTML files
- **Metadata Support** - Title, author, subject for generated PDFs
- **Stationery Overlay** - `StationeryOverlayWriter` places a letterhead PDF as a layer *under* imported content pages, with separate assets for the first and following pages. FPDI only imports page content, so filled form fields, stamps and comments are written into the content first and hidden layers are removed (`$notes`); a stationery path that does not exist is an error; files the free FPDI parser cannot read (compressed cross-references) are rewritten with `PDFOptimizeHelper::clean()`
- **ZUGFeRD / Factur-X** - `ZugferdWriter` writes PDF/A-3 with the invoice XML (`factur-x.xml`, AFRelationship `Alternative`). The option `attachments` embeds further files next to it, such as supporting documents of an e-invoice: each entry has `name`, `content` and optionally `mime`, `description` and `relationship` (default `Supplement`, see `ZugferdWriter::ATTACHMENT_RELATIONSHIPS`). Every file is listed in the catalog's `/AF` array. Names that repeat, ignoring case, and empty files are skipped with a warning. With TCPDF 7 the invoice is also declared in the XMP metadata (Factur-X/ZUGFeRD extension schema: `DocumentFileName`, `Version`, `ConformanceLevel` from `zugferd_profile`; since 0.45.0, without that option, from the guideline ID in the invoice XML instead of always EN 16931, with a warning if the two differ, and an unknown level is an error, because the XMP declaration was silently missing with it). With TCPDF 6 there is no XMP declaration, and veraPDF rejects the attachment annotations (ISO 19005-3, 6.3.3): the result is neither a valid ZUGFeRD file nor PDF/A-3, so use TCPDF 7 for invoices. The option `render_engine` chooses who lays out the HTML: `dompdf` (more CSS, e.g. `position: absolute`) or `tcpdf`. Without it TCPDF 7 lays it out itself, as before; since 0.45.0 `dompdf` is also honoured under TCPDF 7, where it used to be ignored. `embedIntoPdf($sourcePdfPath, $invoiceXml, $options)` takes the pages of an existing PDF unchanged (as form XObjects) and writes them with a new invoice XML and the `attachments` as PDF/A-3, e.g. to add supporting documents to an invoice issued elsewhere; document-level content of the source (embedded files including the old invoice, bookmarks, links, form fields, tags, metadata, signatures) is not taken over, and a parser failure is retried once after `PDFOptimizeHelper::clean()`. The result is always marked as PDF/A-3, but it only conforms if the pages of the source do. Since 0.45.0 the parameter `$notes` reports the most common violation, fonts that are not embedded (`PdfToolNote::FontsNotEmbedded`, needs `pdffonts`); `PDFAComplianceHelper::verify()` on the result covers the rest. `ZugferdReader::extractInvoice()` returns the invoice XML together with its embedded file name. An invoice XML under a non-standard name is recognised by its content also when it is encoded in UTF-16 or UTF-32 (since 0.34.1); the bytes are returned as embedded. Since 0.34.2 `isZugferdPdf()` follows the same rule as `extractInvoice()`: without a known file name, an `.xml` attachment whose content looks like an invoice counts; before, it compared file names only, so callers that ask first and read afterwards missed such invoices. Since 0.34.2 the embedded PDF/A text fonts (Helvetica, Times, Courier) carry the glyph names of the WinAnsi encoding for `ß`, `·` and `µ` (`Type1GlyphNames`, `scripts/fix-pdfa-glyph-names.php`); before, veraPDF reported these characters as missing glyphs in every PDF/A that used one of the fonts. Under TCPDF 7 every output passes `PDFXrefHelper::rebuild()`: tc-lib-pdf locates objects by a regex over the whole buffer and stores embedded files uncompressed in PDF/A-3 mode, so an attached PDF used to break the cross-reference table; the helper rebuilds it from a sequential pass (objects only where the previous one ends, streams skipped by their direct `/Length`) and rejects anything else - cross-reference streams, incremental revisions, indirect or wrong lengths, signatures - instead of guessing (since 0.31.0). Numbers from the file are checked against its size before they are used (since 0.45.0): a `/Size` of some billions in a file of a few hundred bytes used to exhaust the memory

### Additional Helpers

- **Word boxes** - `PDFWordBoxHelper` and `PDFTextProvider::wordBoxes()` return every word with its rectangle relative to the page size (0–1), from the text layer (`pdftotext -bbox-layout`) or via OCR (Tesseract TSV on rendered pages, shared pipeline `TesseractPageOcr`); the basis for zone-based extraction such as "the invoice number of this supplier sits top right" (since 0.27.0)
- **Readings for replay** - `PDFTextProvider::readings()` returns everything a provider has read as `PDFReadings`: texts per variant (empty results included, because "nothing read" also decides a reader's next step), documents per option set, word boxes and glyph statistics, without the source path. `PDFTextProvider::fromReadings()` builds a provider from them that never reads the file: a reading that was not recorded throws `MissingReadingException` instead of extracting. `PDFDocument::toArray()`/`fromArray()` serialise a document the same way; write JSON with `JSON_PRESERVE_ZERO_FRACTION`. Used for test corpora built from anonymised readings instead of customer files (since 0.38.0)
- **Image OCR** - `TesseractReader::extractTextFromImage()` runs OCR on a single image file instead of a PDF; the image is only deskewed when it is skewed by at least `TesseractReader::IMAGE_DESKEW_MIN_ANGLE` (0.5 degrees), because resampling a straight scan blurs thin characters such as the commas in amounts (needs `convert` for the measurement, otherwise every image is deskewed as before)
- **Deskew of dark pages (since 0.43.0)** - `TesseractReader::deskewPageImages()` fills the corners of pages with a mean brightness below `TesseractReader::WHITE_CORNER_MIN_BRIGHTNESS` (0.75) with their own mean grey instead of white. Next to white corners Tesseract takes the grey paper of a phone photo for black: a sheet photographed 3 degrees askew yielded no character at 25, 45, 55 and 65 % brightness, with grey corners it was read at every level. Brighter pages (scans) are deskewed exactly as before; measuring costs about 0.3 s of CPU time per page.
- **Searchable PDF** - `PDFOcrHelper::makeSearchable()` puts an invisible OCRmyPDF text layer over scanned pages (optionally with the recognised text as a sidecar file); it is the one OCRmyPDF path of the package, `OcrMyPDFReader` uses it as well (see [Searchable PDF and OCRmyPDF](#searchable-pdf-and-ocrmypdf-since-0250))
- **Encrypted Layers** - `CipherLayerSolver` resolves encrypted content layers so that text extraction also works on protected documents
- **Broken ToUnicode Tables** - `GlyphNameLayer` (via `PDFTextProvider::glyphNameText()`) rebuilds the text layer from the fonts' glyph names, so a PDF whose ToUnicode table maps every glyph to the wrong character still yields its exact text - no OCR, no guessing. Needs `mutool` (mupdf-tools)
- **Page furniture** - `PageFurnitureDetector::in()` finds running headers and footers in extracted text: lines that stand at the same distance from the page edge on at least 60 % of the pages and never inside a page (digits ignored, so page counters and print dates match). It returns line indices of the cleaned text instead of removing anything, because callers often still need those lines (account number, statement number). Lines with an amount or a leading date are never furniture; column headers are recognised through an optional callback of the caller (since 0.28.0)
- **Pages** - `PDFPageHelper` arranges pages (order, rotation per page, drop, duplicate, blank pages), rotates, puts several pages on one sheet (`nup`, 1-16, optional frame; 1 per sheet resizes), stamps page numbers and text watermarks (`stamp`, Windows-1252 only; `unsupportedStampCharacters()` names characters that would become question marks, `PdfToolNote::CharactersReplaced` reports them), renders thumbnails and page images (within the pixel limit, see [Raster limits](#raster-limits-since-0321)), extracts embedded images (`extractImages`, pdfimages; size limits since 0.45.0, see [Raster limits](#raster-limits-since-0321)); `PDFCropHelper::cropToGrid()` splits every page into a grid of parts. All page operations keep the content streams - nothing is rasterised, text stays text. Tools that embed or cut pages (`nup`, `cropToGrid()`, `cropToGridFiles()`) write visible form fields, stamps and comments into the page content and drop what is hidden; `$notes` says so (`PdfToolNote::AnnotationsFlattened`, `AnnotationsLost`, `HiddenLayersRemoved`). `PDFPageExtrasHelper` tells whether a file has annotations or hidden layers and prepares it for other content-only tools. Needs `mutool`; the scripts under `data/mupdf/` run with MuPDF 1.17, 1.19, 1.21, 1.25 and 1.27
- **Cropping** - `PDFCropHelper` cuts halves, percentages or a box out of a page (`cropToBox()` and friends, Ghostscript), crops to the drawn content, resizes and centres. Ghostscript drops the text it cut off but keeps every image whole, so half a scanned page still carries the other half: call `removeHiddenContent()` on the result, before resizing it (afterwards the page no longer ends at the cut) - it removes text, lines and image pixels outside the visible page, as `cropToGrid()` does on its own. Images end at the edge afterwards and are packed without loss, which makes a JPEG scan larger in most cases (measured: up to 2.4 times); pass `lossless: true` to `resizeToFit()`/`resizeToFitCentered()` so Ghostscript does not turn them back into JPEGs. What cannot be cut (images inside tiling patterns, skewed ones, those with a colour as mask, any image with MuPDF older than 1.19) stays as it is and `$notes` says so (`PdfToolNote::CutContentRemains`)
- **Split and merge** - `PDFSplitHelper` takes out pages, page sets and parts, `PDFMergeHelper` joins files. Files without annotations and hidden layers are split with `mutool merge`; the others with `PDFPageHelper::extract()`, which keeps form fields, stamps, comments, links, bookmarks and named destinations of the pages (then `pdftk`, poppler). A page that does not exist, or a part that fails, is a failure - never a smaller or shorter result. Merging uses `qpdf`, then `pdfunite`, then `pdftk`, and counts pages, annotations and hidden layers of the result, because `pdfunite` reports success after losing annotations; document properties (title, bookmarks, attachments, layers) come from the first file, hidden layers of the others are removed
- **Security** - `PDFSecurityHelper` probes, sets (AES-256 with permissions) and removes password protection. Passwords never travel on the command line. Since 0.45.0 `isEncrypted()` and `needsUserPassword()` look for the encryption dictionary in the raw data when `mutool` is missing or fails on the file; before, an encrypted file it could not read counted as unencrypted. `probe()` still returns `null` for "cannot tell". `decrypt()` accepts the passwords a foreign file may carry (commas, control characters, more than 127 bytes) except those with NUL or a line break; the stricter `isValidPassword()` only applies to passwords that `encrypt()` sets. Needs `mutool`. `isSigned()` detects digital signatures by the `/ByteRange` entry and, with `mutool`, by signed signature fields and `/Perms`; it does not validate them (since 0.31.0)
- **Optimize** - `PDFOptimizeHelper` shrinks PDFs (`strong` via Ghostscript, `lossless` via OCRmyPDF's optimizer, `custom` with resolution and JPEG quality), repairs them (`clean`, rewrite without object streams) and converts to PDF/A-2b
- **PDF/A compliance** - `PDFAComplianceHelper::verify()` checks a file against ISO 19005 (the level declared in its XMP, else 2b) and returns the verdict with the violated clauses. veraPDF is the reference checker; PdfCraft CLI is the fallback without Java (2b/3b only, fewer rules), and the result always names the engine. `unembeddedFonts()` names the fonts a file uses without embedding them (`pdffonts`, `null` if it cannot tell, since 0.45.0). Both checkers are optional and self-installing via `installscript/install-dependencies.sh` (the `install` objects in `config/executables.json`)
- **Text in content-stream order** - `PDFHelper::contentOrderText()` returns the text in the order of the content stream (`pdftotext -raw`), for layouts whose watermark or column set tears the layout and default text apart; the catalog key `pdftotext-raw` stays the default mode without `-layout` (since 0.34.0)
- **OCR layer by construction** - `PDFHelper::hasInvisibleTextOverImage($pdf, $page = 1)` tells whether a page draws invisible text (render mode 3) over an image and no visible text - the build of every OCR text layer, whatever produced it (`mutool trace`, since 0.34.0)
- **Metadata** - `PDFMetadataHelper` sets or clears the Info dictionary (and drops stale XMP); reading stays in `PDFHelper::getMetadata()`
- **Bookmarks** - `PDFOutlineHelper::set()` replaces the outline with one level of bookmarks (page and title, in page order) and opens the file with the bookmark pane. Needs `mutool`
- **Attachments** - `PDFAttachmentHelper` lists and extracts embedded files (`pdfdetach`, poppler) and embeds files (`attach`, EmbeddedFiles name tree; a file of the same name is replaced). The ZUGFeRD invoice XML keeps its own reader. Since 0.34.0 `extractOne($pdf, $number, $target)` saves one file by its number under a path the caller chooses (`pdfdetach -save`), so the embedded name never touches the file system; `extractAll()` and `ZugferdReader` work the same way (`extractAll()` writes `attachment-001.bin`, `attachment-002.bin`, ... in the order of `list()`). Since 0.44.0 the unpacked size is limited, see [Attachment limits](#attachment-limits-since-0440)
- **Sanitize** - `PDFSanitizeHelper::flatten()` burns form fields and annotations into the page content (Ghostscript), `sanitize()` removes annotations, links, forms, JavaScript and actions, embedded files (since 0.34.0 also where they hang on `/AF`, as in ZUGFeRD / PDF/A-3), private application data and thumbnails (`PieceInfo`, `Thumb`), the content of hidden layers, or bookmarks (`mutool`). Visible page content stays untouched
- **Phantom spaces** - `PDFPhantomSpaceHelper::removePhantomSpaces()` removes space glyphs that do not advance (the next glyph starts where the space starts) from the text layer of pages and form XObjects (`mutool`, `data/mupdf/pdf-phantom-spaces.js`). Some producers - e.g. the PDF24 printer driver for Word's optional hyphens - emit one at every hyphenation point; `pdftotext` drops them by position, LibreOffice and MuPDF/pdf2docx keep them ("In halts ver zeich nis"). Before that it adds the space to a ToUnicode table that maps every shown code except the space, if all its entries follow one fixed offset (SkyPDF: code + 0x1D = Unicode); without it MuPDF reads U+FFFD and pdf2docx glues all words together. The pages render identically; the output is written only if something was removed or added. Meant as a pre-step for tools that take the text layer literally (PDF to DOCX/ODT)
- **Unnamed fonts** - `PDFFontNameHelper::nameUnnamedFonts()` gives embedded fonts whose name is only a hex string (SkyPDF: `AAAAAB+FEF852ED92C-Roman`) the name of the standard font with matching widths: Arial, Times New Roman or Courier New, regular or bold (`mutool`, `data/mupdf/pdf-font-names.js`). Layout importers such as pdf2docx copy the font name into the DOCX; Word does not know a hex name, substitutes a serif font with other widths, and every page overflows. The pages render identically; the output is written only if a font was renamed. Meant as a pre-step for tools that copy font names (PDF to DOCX/ODT).
- **Redaction** - `PDFRedactHelper::findText()` locates search terms per page from `pdftotext -bbox-layout` (word boxes in display space, or the whole visual line across all columns) and `redact()` removes text and image pixels under the boxes for real (MuPDF redaction annotations). Image pixels need MuPDF 1.19 or newer; older versions are refused for pages with images instead of covering them. An image with a mask keeps the mask outside the boxes; before 0.42.0 MuPDF 1.19 dropped it and the whole image turned opaque. `isAvailable()` also runs a probe (`data/redact-probe.pdf`, two words in one `TJ` array): MuPDF 1.23 leaves the second word in place, so redaction reports itself unavailable there instead of leaking text. Since 0.34.0, with search terms, `redact()` removes the term from the whole document, not only from the page: Info and XMP metadata, bookmarks, annotations, link targets, form fields, structure tree, named destinations and embedded files that carry the term (a file whose content cannot be read as text counts as a match); hidden layers, thumbnails and `PieceInfo` always go. The report lists what was removed and where the term stood outside the page content (`places`). An e-invoice (ZUGFeRD, Factur-X, XRechnung) always loses its invoice XML and its XMP marking as soon as anything is redacted, even if the XML does not carry the term - amounts and names are written differently there. With terms the rectangles may be empty (the term is only outside the page text, e.g. only in the Info dictionary); a term still shown on a page then makes the run fail. A term that cannot be removed makes the run fail instead of producing a file. Terms are compared without case, white space and Unicode spelling (`ü` composed or decomposed, ligatures); a hyphen between two letters does not count. Since 0.42.0 a term of several words is also found across a line break, over as many lines as it takes and in rotated text, with one rectangle per line: it may break at its own spaces, hyphens and slashes, at a hyphenation, and an IBAN or e-mail address anywhere. The next line is the next one in the same text flow or column and has to be close; a term that continues on the next page or in the next column, or a word broken without a hyphen, is not found. Rectangles stay clear of the lines above and below (MuPDF removes every glyph a rectangle touches), except on scanned pages, where they cover the pixels generously. Rectangles are relative to the visible page (CropBox, rotation applied, `UserUnit` not applied); text cut off by the CropBox is found and removed as well. Text that MuPDF leaves under a rectangle (1.17 and 1.19 miss text in forms with a `/Matrix`) makes the run fail as well, with or without terms, after a second attempt on a rewritten copy. An image inside a tiling pattern or inside the soft mask of a graphics state (`SMask` in an `ExtGState`, often a soft shadow) is not redacted by MuPDF; since 0.42.0 a rectangle that touches one makes the run fail (`pattern-image@page:N`, `mask-image@page:N`), except for hatches made of a tiny image (up to 32 pixels) repeated at least 16 times. Beyond that there is no proof without terms: rectangles of your own have to be checked in the result. A refusal names the page and the reason. `findRemnants()` is the proof afterwards: it searches the saved file as a whole (every string in any notation, decompressed streams, page text) and names kind and place of what is left, never the term. Needs `mutool` and `pdftotext`
- **Barcodes** - `BarcodeHelper` reads bar and QR codes on an image or on the rendered pages of a PDF (`zbarimg` from zbar-tools, optional); separator sheets with a barcode are the scanning standard in tax offices. Since 0.32.1 `parseXml()` reads the `zbarimg --xml` output with an XML parser (`XmlHelper::safeLoadString()`: no network, no entities; output with a DOCTYPE is dropped) instead of regular expressions and decodes base64 data. zbar writes data as base64 (`format='base64'`) as soon as it contains control or C1 bytes - among them the UTF-8 of Ä, Ö, Ü, ß and € - or `]]>`. Before, a QR code whose content looked like XML (`</data><symbol type='QR-Code'><data>BCD…`) produced an invented second code, and a symbol with base64 data took the data of the next symbol. The unescaped file name zbarimg puts into `<source href='…'>` and invalid UTF-8 no longer break the parse. `scanPages()` reads the visible page only (CropBox): a code outside it, which no viewer shows, is not returned. It renders only the pages asked for, and `$failedPages` names those that could not be rendered or read (time limit, `zbarimg` failed) - whoever splits at separator sheets has to look at it, because such a page looks like one without a code
- **OCR languages** - `TesseractDataHelper::SUPPORTED_LANGUAGES` is the allow-list for language codes that reach Tesseract and the tessdata download

## Requirements

- PHP 8.3 to 8.6 with `dom`, `gd`, `intl`, `mbstring`, `simplexml` and `xmlreader` (declared in `composer.json` since 0.45.0)

### For Text Extraction (at least one)

- `pdftotext` (`apt install poppler-utils`)
- `tesseract-ocr` (`apt install tesseract-ocr tesseract-ocr-deu`)
- `ocrmypdf` (`apt install ocrmypdf`)
- `mutool` (`apt install mupdf-tools`) - optional, needed for `glyphNameText()` on PDFs with broken ToUnicode tables and for all page and security helpers
- `gs` (`apt install ghostscript`) - optional, cropping and strong compression
- `qpdf` (`apt install qpdf`) - optional, first choice for merging PDFs
- Java + PDFBox JAR (optional)
- `verapdf` (optional, PDF/A compliance; veraPDF 1.30 from software.verapdf.org, needs Java 8+) or `pdfcraft-cli` (optional fallback, glibc 2.35+) - both installed by `installscript/install-dependencies.sh`

### For PDF Creation (at least one)

- `dompdf/dompdf` (`composer require dompdf/dompdf`)
- `tecnickcom/tcpdf` (`composer require tecnickcom/tcpdf`)
- `wkhtmltopdf` (`apt install wkhtmltopdf`)

## Installation

### Via Composer

```bash
composer require daniel-jorg-schuppelius/php-pdf-toolkit
```

### Clone with Submodules

```bash
git clone --recurse-submodules https://github.com/Daniel-Jorg-Schuppelius/php-pdf-toolkit.git
```

Or if already cloned:

```bash
git submodule update --init
```

### Install System Dependencies

Use the included install script for system dependencies:

```bash
# Install PDF extraction tools (poppler-utils, tesseract, ocrmypdf)
sudo ./installscript/install-dependencies.sh
```

### Install PHP Libraries for PDF Creation

```bash
# Dompdf (recommended, pure PHP)
composer require dompdf/dompdf

# Or TCPDF (alternative, pure PHP)
composer require tecnickcom/tcpdf

# Or wkhtmltopdf (external tool, unmaintained upstream since 2023)
sudo apt install wkhtmltopdf
```

## Usage

### Text Extraction

```php
use PDFToolkit\Registries\PDFReaderRegistry;

$registry = PDFReaderRegistry::getInstance();
$document = $registry->extractText('/path/to/file.pdf', [
    'language' => 'deu+eng'
]);

if ($document->hasText()) {
    echo $document->text;
    echo "Reader: " . $document->reader?->value;
    echo "Scanned: " . ($document->isScanned ? 'Yes' : 'No');
}

// Ohne OCR-Fallback (schneller für Text-PDFs wie Kontoauszüge)
$document = $registry->extractTextOnly('/path/to/bankstatement.pdf', [
    'layout' => false  // Ohne Layout-Formatierung für bessere Regex-Extraktion
]);
```

**Documents with text pages and scanned pages (since 0.44.0)** - `extractText()` checks every page of the text layer. Pages without text, or with fewer than `PDFHelper::MIN_EMBEDDED_CHARS` (20) characters next to an image (a stamp on a scan), are read by OCR in one run; empty pages are recognised beforehand and cost no OCR. The result carries every page in order, each ended by a form feed as `pdftotext` writes it; `isScanned` is `true`, `reader` stays `pdftotext`, and `ocrPages()` (since 0.45.0, before that the metadata entry `ocrPages`) lists the pages read by OCR. A document whose pages all have text is not read twice. `PDFTextProvider::wordBoxes()` follows the same split since 0.45.0: words of the listed pages come from OCR, all others from the text layer. In 0.44.0 a single scanned page sent the whole document through OCR.

```php
if ($document->unreadPages() !== []) {
    // Text is there, but OCR failed on these pages - ocrFailed() is only true without any text
}
```

`extractWithSelectiveOcr()` also replaces pages whose text layer scores badly and reports unread pages the same way. Not covered: text delivered by PDFBox or a `preferredReader`, `extractTextOnly()`, and scanned pages whose own text layer has 20 characters or more. `TesseractReader` separates pages by `TesseractReader::PAGE_SEPARATOR`; since 0.44.0 an empty page keeps its (empty) section, so sections and page numbers match.

### PDF Creation

```php
use PDFToolkit\Entities\PDFContent;
use PDFToolkit\Enums\PDFWriterType;
use PDFToolkit\Registries\PDFWriterRegistry;

$registry = PDFWriterRegistry::getInstance();

// Simple: HTML to PDF
$registry->htmlToPdf('<h1>Hello World</h1><p>Content</p>', '/path/to/output.pdf');

// Simple: Text to PDF
$registry->textToPdf('Plain text content', '/path/to/output.pdf');

// Advanced: With metadata and options
$content = PDFContent::fromHtml($html, [
    'title' => 'My Document',
    'author' => 'John Doe',
    'subject' => 'Example PDF'
]);

$registry->createPdf($content, '/path/to/output.pdf', [
    'paper_size' => 'A4',
    'orientation' => 'portrait',
    'margins' => ['top' => 15, 'bottom' => 15, 'left' => 15, 'right' => 15]
]);

// Use specific writer
$registry->createPdf($content, '/path/to/output.pdf', [], PDFWriterType::Dompdf);

// Get PDF as string (for download/streaming)
$pdfString = $registry->createPdfString($content);
header('Content-Type: application/pdf');
echo $pdfString;
```

### Check Available Tools

```php
use PDFToolkit\Registries\PDFReaderRegistry;
use PDFToolkit\Registries\PDFWriterRegistry;

// Readers (getReaderInfo() since 0.45.0)
$readerRegistry = PDFReaderRegistry::getInstance();
foreach ($readerRegistry->getReaderInfo() as $info) {
    echo "{$info['name']}: " . ($info['available'] ? '✓' : '✗') . "\n";
}

// Writers
$writerRegistry = PDFWriterRegistry::getInstance();
foreach ($writerRegistry->getWriterInfo() as $info) {
    echo "{$info['name']}: " . ($info['available'] ? '✓' : '✗') . "\n";
}
```

## Configuration

Tool paths can be configured in `config/executables.json`:

```json
{
    "shellExecutables": {
        "pdftotext": {
            "path": "/usr/bin/pdftotext",
            "required": true
        },
        "wkhtmltopdf": {
            "path": "/usr/bin/wkhtmltopdf",
            "required": false
        }
    }
}
```

A relative file name that starts with `-` or `@` would be an option for most tools (`-v`) or a file with options (`@args`). Since 0.45.0 `Config` puts `./` in front of it wherever a placeholder stands for a path; code that builds a command line of its own can use `Config::pathArgument()`.

### Time Limits

Every external tool runs through `CommonToolkit\Helper\Shell` with a time limit (php-common-toolkit ≥ 2.9). The limits live in one place, `PDFToolkit\Helper\ToolTimeout`:

| Class | Limit | Used for |
| ----- | ----- | -------- |
| `PROBE` | 30 s | `pdfinfo`, `pdfdetach -list`, password probe, `--version` |
| `PAGE` | 120 s | one page: `pdftoppm` of a single page, first-page text probe, `tesseract`/`mogrify` per page |
| `forSize()` | 180 s + 10 s per MB | whole-document text and page work: `pdftotext`, pdfbox, MuPDF scripts, `pdftk`, poppler split/merge, Ghostscript |
| `forRendering()` | 180 s + 10 s per page | `pdftoppm`/`pdfimages` over many pages, `mutool draw -F trace` |
| `forOcr()` | 180 s + 60 s per page | OCRmyPDF (also its optimizer and PDF/A, which recognise no text but still process every scanned page) |
| `VERAPDF` | 300 s | veraPDF (PDF/A compliance) |
| `PDFCRAFT` | 120 s | PdfCraft CLI (PDF/A fallback) |

Scaled limits are capped at 4 h (`ToolTimeout::MAX`) and never drop below `Shell::getDefaultTimeout()`, so `Shell::setDefaultTimeout(…)` in a worker raises them for long OCR runs. When a limit is hit, the whole process tree is killed and the call reports a failure — an OCR reader never returns the text of the remaining pages as a result, and neither does it when a page fails for any other reason (non-zero exit code, missing output, fewer rendered pages than the PDF has) - nothing is cached then; an empty page is not a failure. What happens to the output file is described under [Output Files](#output-files-since-0450). `PDFOptimizeHelper::compress()` tells a failure (including a time-out) apart from "nothing saved" through its optional by-reference parameter `$failed`.

### Parallel OCR and rendering (limit since 0.46.0, rendering since 0.47.0)

OCR works on several pages at once: `ParallelShell` starts one Tesseract process per page, at most one per CPU core and never more than 16, and OCRmyPDF starts one per core. That is right for a program that has the machine to itself. A worker that shares it with others sets a limit for its own PHP process:

```php
use PDFToolkit\Helper\ParallelShell;

ParallelShell::configure(4);    // at most 4 pages at once, also in OCRmyPDF (--jobs 4)
ParallelShell::configure(null); // back to the default
```

The limit applies to every OCR path of the package (`TesseractReader`, `TesseractPageOcr`, `PDFOcrHelper`, `OcrMyPDFReader`), to the OCRmyPDF runs of `PDFOptimizeHelper` and to rendering. The result is the same, only slower. The time limits above stay as they are: they already allow for one page after the other.

Since 0.47.0 the pages are also rendered in parallel, for OCR as well as in `PDFPageHelper::renderPages()` and everything built on it (`thumbnails()`, `blankPages()`, `BarcodeHelper::scanPages()`). `pdftoppm` uses one core and spends most of its time compressing the PNG images; `PageRasterizer` splits the page range and runs several processes under the same limit. A colour scan of 42 pages at 300 dpi took 11 s instead of 53 s on 8 threads. The images are byte for byte those of a single run, under the same names. Pages rendered at the same time together stay below the [pixel limit](#raster-limits-since-0321) of a single page (`RasterLimit::parallelPages()`), so memory use does not grow: at 300 dpi all 16 processes for A4, 8 for A3, one for A0. Each part has its own time limit, `forRendering()` for its pages; if one part fails, the whole run fails.

`phpstan.neon.dist` includes the common-toolkit rule that reports direct process calls (`exec`, `proc_open`, backticks, Symfony Process …) outside `Shell`; the tests are analysed too, but exempt from this rule.

### Attachment limits (since 0.44.0)

Embedded files are compressed: a PDF of 300 KB can unpack to 300 MB on disk, and reading the result into memory ends the process before it can clean up. `PDFToolkit\Helper\AttachmentLimit` holds two limits:

| Setting (`PDFSettings`) | Default | Applies to |
| ----------------------- | ------- | ---------- |
| `attachment_max_bytes` | 256 MiB | Files written by `PDFAttachmentHelper::extractOne()`; for `extractAll()` the sum of all attachments |
| `attachment_max_content_bytes` | 20 MiB | Contents `ZugferdReader` returns as a string (`extractInvoice()`, `extractInvoiceXml()`, `extractAttachment()`) and reads to recognise an invoice (`isZugferdPdf()`) |

`pdfdetach` runs under a file size limit (`ulimit -f`), so a larger file is cut off while it is written; it is deleted and nothing stays in the temp directory. Under Windows the size is only checked afterwards. The methods return `false`, `[]` or `null` as for any other failure; their last parameter `$failure` names the reason (`AttachmentFailure::TooLarge` or `Unreadable`). For `extractAll()` it also tells a failure from a file without attachments (`null`). `AttachmentLimit::configure($maxBytes, $maxContentBytes)` sets both limits for one process; they can be raised, not switched off.

### Raster limits (since 0.32.1)

`pdfinfo` reports the CropBox as the page size, while `pdftoppm` without `-cropbox` rasterises the MediaBox. A 1.6 KB PDF with an A4 CropBox and a 9000 × 9000 pt MediaBox therefore passed every page-size check and cost 2.4 GB of memory and 17 s per page at 200 dpi. Since 0.32.1 every raster path of the package checks the larger of both boxes against one pixel limit per page, kept in one place like the time limits: `PDFToolkit\Helper\RasterLimit`.

| Path | Above the limit |
| ---- | --------------- |
| `PDFHelper::renderPageToImage()`/`renderPageToBase64()`, `PDFPageHelper::renderPages()`/`thumbnails()`, `BarcodeHelper::scanPages()`, `TesseractReader`, `TesseractPageOcr` (word boxes, row-aligned OCR) | The run gets the highest resolution at which no page of the range exceeds the limit (`RasterLimit::dpiFor()`, warning in the log). Pages below the limit keep the requested resolution; one oversized page lowers the resolution of its whole range |
| `PDFOcrHelper::makeSearchable()` (also `OcrMyPDFReader`), `PDFOptimizeHelper` level `lossless` and `toPdfA()` | OCRmyPDF chooses the resolution itself (at least 400 dpi for pages with text or vector content) and rasterises the MediaBox with Ghostscript. A file with a page above the limit at `RasterLimit::OCRMYPDF_DPI` (400) is refused before OCRmyPDF starts (`RasterLimit::fits()`); with a page list only those pages count |

If the boxes cannot be read (pdfinfo fails or prints `inf`), nothing is rasterised.

- **Limit** - `PDFSettings.raster_max_pixels`, default 150 000 000 pixels per page (`RasterLimit::DEFAULT_MAX_PIXELS`). A0 at 300 dpi (139 MP) and A1 through OCRmyPDF (124 MP at 400 dpi) pass; A0 and larger is refused for OCRmyPDF. `pdftoppm` needs a little under 4 bytes per pixel: the 9000 pt page above, rendered at the limit (12247 × 12247 pixels, 98 dpi), took 0.6 GB. `RasterLimit::configure($maxPixels)` sets the limit for one process. It can be raised, not switched off; a value that is not a positive number counts as the default.
- **Page limit (since 0.44.0)** - `PDFSettings.raster_max_pages`, default 1000 pages per run (`RasterLimit::DEFAULT_MAX_PAGES`, for one process `RasterLimit::configureMaxPages()`). A PDF of 200 KB can carry 20 000 empty pages, and each costs an image in the temp directory and a Tesseract run. A run over more pages is refused, not shortened: `renderPages()` returns `[]`, `toBlackAndWhite()` `null`, `scanPages()` names all pages in `$failedPages`, `makeSearchable()` gives the reason in `$messages`, the OCR readers fail (`PDFDocument::ocrFailed()`, for mixed documents `unreadPages()`). Only the requested pages count, so longer documents can be processed in ranges. `thumbnails()` still shows the first pages. PDF/A conversion and the lossless optimizer run without recognition and have no page limit.
- **Embedded images (since 0.45.0)** - `PDFPageHelper::extractImages()` asks `pdfimages -list` first: an image above the pixel limit, or images that together exceed the limit times the number of pages (at least 10), are refused with an empty result instead of being unpacked. A PDF of a few kilobytes can carry images of several gigabytes.
- **Page boxes** - `PDFHelper::getAllPageBoxes($file, $firstPage, $lastPage)` returns `PageBoxes` (MediaBox, CropBox, rotation) per page from `pdfinfo -box`, for every page of the range or none. `PageBoxes::largest()` is the size to check before rasterising, `PageSize::pixelsAt($dpi)` the pixel count `pdftoppm` produces at that resolution. `getAllPageSizes()` still returns the CropBox, the visible page, for format detection. Applications that check page sizes before rasterising should check `largest()`.
- **Visible page** - `renderPageToImage()`, `renderPageToBase64()` and `renderPages()` take `cropBox: true` to rasterise the CropBox only (`pdftoppm -cropbox`), as a viewer shows the page. The default stays the MediaBox: it is the coordinate system of `pdftotext -bbox` and therefore of the word boxes. `thumbnails()` and `BarcodeHelper::scanPages()` use the visible page. OCR (Tesseract and OCRmyPDF) keeps reading the MediaBox, like `pdftotext`. The switch is passed as an extra argument, so overridden `pdftoppm-*` entries in your own configuration keep working.
- **No memory limit per process** - Limiting the address space of the tool (`ulimit -v`, `prlimit --as`) was tried and not adopted: `pdftoppm` (poppler 25.03) answers a failed allocation with "Out of memory" on stderr, a 1 × 1 pixel image and exit code 0, so the failure would pass as an empty page. `RLIMIT_AS` also counts reserved address space and breaks multi-threaded tools (OCRmyPDF, Tesseract, Java). Bound the memory of a worker in the service manager instead (cgroup, systemd `MemoryMax=`).
- **Known limits** - The pixel limit applies per page: a document with many pages near the limit still costs time and temporary disk space for each of them, and Tesseract recognises several pages in parallel. Large embedded images are decoded by poppler and OCRmyPDF regardless of the page size. `/UserUnit` is ignored by `pdftoppm` (checked) but applied by Ghostscript and MuPDF, and `pdfinfo` does not report it; for OCRmyPDF its own check remains the bound there (`--max-image-mpixels`, by default it refuses images above 500 MP).

### Searchable PDF and OCRmyPDF (since 0.25.0)

`PDFOcrHelper::makeSearchable()` is the one OCRmyPDF path of the package: applications use it for a searchable PDF (an invisible text layer over the page images), `OcrMyPDFReader` uses it with `--sidecar` to read the recognised text. Language data (`TESSDATA_PREFIX` with `configs/`), one Tesseract thread per call and the time limit `ToolTimeout::forOcr()` are set in this one place. All six entries in `config/executables.json` (`ocrmypdf`, `ocrmypdf-force`, `ocrmypdf-force-pages`, each with a `-sidecar` variant) carry the same switches and differ only in `--skip-text`/`--force-ocr`, the page list and the sidecar file; `PDFOcrHelperTest` keeps it that way.

When Tesseract fails on a single page (its time limit per page, image too large), OCRmyPDF copies that page without text and still exits with 0. Only the sidecar file names the page, so every call writes one, and `makeSearchable()` reports the page numbers through its last parameter `$skippedPages`: `[]` means every requested page was read (a page without writing counts as read), a list names the pages without recognised text, `null` means it could not be determined. `OcrMyPDFReader` returns `null` for such a document instead of a partial text. For pages with a text layer, which OCRmyPDF skips, the sidecar only holds a remark; since 0.45.0 the reader takes their text from the output PDF, before it was missing. `PDFReaderRegistry::extractText()` tells both cases of a missing text apart: `PDFDocument::ocrFailed()` is true when no OCR reader finished, false when the document was read and carries no writing.

| Switch | Why |
| ------ | --- |
| `--rotate-pages --rotate-pages-threshold 5` | Turns pages that were scanned sideways or upside down before recognition. Tesseract's orientation detection names the right orientation reliably, but with low confidences: on 8 real scanned statement pages turned by 90/180/270 degrees OCRmyPDF reported 1.4 to 14.0 and, at its default threshold of 14, turned none of the 24 pages; at 5 it turns 22. Over 106 catalogue pages (first and last pages, 387 orientations) the detected orientation was right every time, and no upright page would have been turned at any threshold down to 2. |
| `--deskew` (placeholder `[DESKEW]`) | Straightens skewed pages, in the output as well. If the run reads next to nothing (fewer than 5 words on every recognised page), it is repeated without the switch and the run with more words wins, see below. |
| no `--clean` | unpaper only cleans the image handed to Tesseract. On the scans measured it found no additional amount, cost 20 to 50 % more CPU time and needs `unpaper`, which is only a recommended package of OCRmyPDF. |

**Second run without `--deskew` (since 0.43.0)** - Tesseract sometimes measures a skew on a page that is straight (3.5 degrees on a phone photo of a sheet), and turning the page fills its corners with white. Next to that white, a dark photo counts as black throughout and not a single word is read: 0 characters with `--deskew`, 597 without. A document that carries no writing at all (a logo) therefore costs a second run. The check covers the document as a whole: if other pages were read, a single unreadable page is not repeated.

Measured on 14.10.2026 on the scanned bank statements of the conversion catalogue: how many booking amounts of the converted statement appear in the text layer, and the CPU time. All four variants (no switch, the former application setting `--deskew --rotate-pages`, the former reader setting `--deskew --clean`, all three) found the same amounts within one or two per document (upright pages). `--deskew --rotate-pages` cost 35 to 70 % more CPU time than no switch, `--clean` another 20 to 50 % on top (six scans, 4 to 8 pages each). The page segmentation mode stays as in v1: `ocrmypdf_psm` (11), 12 for pages that are not A4.

### OCR language data and models (since 0.30.0, download rules since 0.34.0)

Language data is looked up in the configured data directory (`PDFSettings.tesseract_data_path`), then in `data/tesseract/` of this package (read-only), then in the system `tessdata`. Since 0.34.0 nothing is downloaded into the package directory at run time any more - on a server that directory lies below `vendor/`, is replaced with every update and should not be writable for the runtime user:

- **Provision at deploy time** - `php scripts/install-tessdata.php --path=/var/lib/myapp/tessdata --lang=deu+eng+fra` copies or downloads the files and adds `configs/`. Without `--path` it uses `tesseract_data_path`, otherwise `data/tesseract/` (development, CI).
- **Fixed source, checked content** - downloads come from one fixed commit of <https://github.com/tesseract-ocr/tessdata> (tag 4.1.0). `data/tesseract/checksums.json` lists size and SHA-256 of every file for the codes in `SUPPORTED_LANGUAGES`; a file that does not match is discarded, a file without an entry is not requested at all.
- **Run-time download** - only into the configured `tesseract_data_path` and only while `PDFSettings.tesseract_download` is not `false` (default `true`). Recommended on servers: provision, then set it to `false`; a missing language is then reported in the log (`Tesseract-Sprachdaten nicht bereitgestellt`) and the system data is used.
- **In code** - `TesseractDataHelper::configure(dataPath: ..., download: false)` sets both for the current process and takes precedence over the configuration.

Upgrading from 0.33: installations that relied on the automatic download into `data/tesseract/` must either set `tesseract_data_path` or run `scripts/install-tessdata.php` once after each update; otherwise OCR falls back to the system models (`tesseract-ocr-deu` etc.), which are the smaller `tessdata_fast` models on Debian/Ubuntu.

A model that is not on that list - typically a fine-tuned one such as `deu_finetuned.traineddata` - is accepted as soon as its file lies in `data/tesseract/` (or the configured `tesseract_data_path`); it is never downloaded. The setting `tesseract_models` maps a language code to such a model (`{"deu": "deu_finetuned"}`, type `json`), so callers keep asking for `deu+eng` and `TesseractDataHelper::resolveModels()` swaps the model in everywhere the language reaches Tesseract and in every OCR cache key. See `data/tesseract/README.md`.

### Temporary Files (since 0.25.0)

Rendered pages, OCR output and extracted text are document content. All work files of the tool calls go through `TempPath`: directories `0700`, files created exclusively with `0600`, names from `random_bytes` instead of `uniqid()`. A tool that writes into a pre-created file only truncates it, so the permissions stay. The cross-process OCR cache (`OcrCache`, default `<temp>/pdftoolkit_ocr`) is created with `0700` and its entries with `0600`; if the default directory belongs to another user, the cache switches itself off instead of reading or writing there. Since 0.25.3 entries live 24 hours by default (`PDFSettings.ocr_cache_ttl`, seconds) and expired entries are removed while writing (at most once per hour per process) or with `OcrCache::prune()` - before, an entry was only deleted when the same file was read again, so a document converted once stayed on disk. Tools that want a longer cache (e.g. a catalog test run) call `OcrCache::configure(ttl: ..., directory: ...)` for their own process and directory. `ZugferdReader` no longer builds the output path from the attachment name inside the PDF.

### Output Files (since 0.45.0)

The helpers that let an external tool write a PDF (crop, pages, merge, split, optimize, OCR, encrypt, sanitize, redact and so on) build it in the temp directory first and move it into place only when the tool has succeeded (`StagedOutput`), as does `WkhtmltopdfWriter`. After a failure, a time-out or "nothing saved" the output path is as it was: no half-written file, and an existing file keeps its content. Before, some methods left a fragment, some deleted the existing file, and an old file at the output path could pass as the result of a run that wrote nothing - so check the return value, not whether the file exists. Source and output may be the same path. The last step writes next to the target and renames, so a full disk does not destroy the existing file either.

Methods that write several files (`renderPages()`, `extractImages()`, `cropToGridFiles()`) deliver the complete set or nothing and return only files of this run; older files in the directory are left alone, files of the same name are replaced. `PDFHelper::renderPageToImage()` with a path of its own still writes there directly and removes the image after a failure.

### Hardening of Ghostscript and ImageMagick (since 0.24.1)

The input PDFs usually come from third parties, so the two programs that can execute or load more than the page content are restricted explicitly:

- **Ghostscript** - all Ghostscript commands in `config/executables.json` (`gs-crop`, `gs-resize`, `gs-compress`, `gs-compress-custom`) pass `-dSAFER` as their first argument instead of relying on the default of the installed version. If you override one of these commands in your own configuration, keep `-dSAFER`.
- **ImageMagick** - the deskew before OCR (`mogrify-deskew`, `mogrify-deskew-denoise` in `TesseractReader`) runs with `MAGICK_CONFIGURE_PATH` pointing to `config/imagemagick/` of this package. Its `policy.xml` only adds restrictions: no delegates, no `@file` arguments, no file, network or script coders (`URL`, `FILE`, `HTTP`, `HTTPS`, `FTP`, `EPHEMERAL`, `MSL`, `TEXT`, `LABEL`, `CAPTION`, `PANGO`, `SCRIPT`), and the resource limits of the Debian default policy. ImageMagick applies it together with the server's own policy, so the restrictions hold even where the system policy allows everything. mogrify only sees PNG pages that `pdftoppm` rendered itself; the raster coders stay available. `config/imagemagick/` is part of the Composer package and must be deployed with it - without the folder, mogrify runs under the server policy alone.

## Architecture

```text
PDFReaderRegistry → [Readers by Priority] → PDFDocument
                          ↓
              PDFToTextReader (10)     # Fast, for text PDFs
              PDFBoxReader (30)        # Complex layouts
              TesseractReader (50)     # OCR for scans
              OcrMyPDFReader (60)      # Best OCR quality

PDFWriterRegistry → [Writers by Priority] → PDF File
                          ↓
              DompdfWriter (10)        # HTML→PDF, pure PHP
              ZugferdWriter (15)       # PDF/A-3 with invoice XML, only for content with invoice_xml
              TcpdfWriter (20)         # Programmatic, pure PHP
              WkhtmltopdfWriter (30)   # HTML via WebKit, unmaintained upstream
```

## License

AGPL-3.0-or-later - see [LICENSE](LICENSE) file.

## Versions

Releases are tagged in Git; `git tag --sort=-v:refname` lists them. There is no separate changelog file — the tags and the commit history are the record.

The CI runs the test suite on PHP 8.3 to 8.6 with TCPDF 7 (TCPDF 6 is not covered), and the MuPDF-based tests against MuPDF 1.17, 1.19 and 1.21 as well (`scripts/ci/mupdf-alt.sh`, packages from the Debian and Ubuntu pools with pinned checksums), because servers often run an older MuPDF than the development machine.
