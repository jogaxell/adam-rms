# Labels

*Barcode Scanner → Labels* (a button on the scanner page) (`maintenance/barcodeGenerator.php`): choose assets and a template, open the PDF, print it with
the system's dialog. Every page of the PDF is as large as the label or sheet, and asks to be printed at 100 %.

| Part | File |
|---|---|
| Drawing, for the screen (SVG) and the PDF | `static-assets/js/labels.js` |
| Print page, designer | `static-assets/js/labelPrint.js`, `labelDesigner.js` |
| Sizes, layouts, checks, values and codes | `common/libs/Booking/LabelTemplates.php` |
| API | `api/labels/data.php`, `save.php`, `delete.php` |
| Camera scanner | `static-assets/js/cameraReader.js` |

## A template

`labelTemplates.labelTemplates_design`, JSON, all lengths in millimetres:

- `page` {w, h}: the paper. `cell` {w, h}: one label. `grid` {cols, rows, left, top, gapX, gapY}: where they are on it.
  A label printer's label is one cell as large as the page; tiny codes and A4 sheets are grids.
- `dpi`: the printer's. Codes are made of whole dots of it.
- `elements`: in drawing order, each with `kind`, `x`, `y`, `w`, `h` (the box on the label) and `turn` (0, 90, 180, 270).
  - `code`: `format`, `content` (`{Code}` is the asset's registered code, otherwise a text with fields), `stretch`
  - `text`: `text` with fields such as `{Asset ID}`, `size` in pt, `bold`, `align`, `colour`. Made smaller where it doesn't fit
  - `image`: `source` (`logo` or a data URI), `mono`
  - `box`: `fill`, `border`. `length` as a colour is the colour of the cable's length: the asset's
    field whose name has "length" or "Länge" in it, otherwise its first field. The colours are on the Labels page.
    A length without its own gets those of its digits, drawn as bands (1 m yellow, 5 m blue: 15 m yellow and blue), otherwise the nearest one's

A business that never had templates gets five when it first opens the page, existing businesses too. Deleted ones don't come
back, and changed ones stay as they are. Own images are stored in the template itself. Adding one
is refused while file uploads are off for the server or the business, or its storage is full; images already on templates stay.

Creating, changing and deleting templates needs `ASSETS:ASSET_BARCODES:LABEL_TEMPLATES:EDIT`, printing `ASSETS:ASSET_BARCODES:VIEW`.

## Codes that scan

- A module is a whole number of printer dots. With `stretch` ("Use the full width") bars fill the box: each edge goes to
  the printer dot that keeps the widths scanners measure closest to the right ones (`spread()`). Below 1.3 dots a module the
  designer warns that the code may not scan.
- Printers blacken every dot a shape touches. In the PDF, edges are therefore drawn 0.3 dots inside, or each bar would
  come out a dot too wide.
- Micro QR holds up to 21 capitals, digits and `-./:` or 15 other characters. Assets with longer codes are left out and named.
- Exporting registers a code of the label's types for assets that have none. The preview registers nothing.

## Libraries

In `static-assets/libs`: bwip-js (writes codes, MIT), jsPDF (MIT), zxing-wasm (reads them, MIT, with zxing-cpp under
Apache 2.0), DejaVu Sans (free licence). They are loaded when needed.
