# Labels

*Barcode Scanner → Labels*

![Printing labels](../images/labels.png)

## Printing

1. Choose a template.
2. Choose assets, by tag or type.
3. *Open PDF*, and print it at **100 %** (not *fit to page*). For a label printer, choose the same label size in the print dialog.

*Start at* skips labels that are already used on a sheet. *Table of barcodes* prints a list with code, name and storage location instead.

Assets that have no code yet get one when you open the PDF.

## Designing

*New template*, or *Edit* on one that exists.

![The label designer](../images/label-designer.png)

- Choose a size: common label printers and A4 sheets are there, or enter your own.
- Add **Code**, **Text**, **Image** or **Box** and drag them into place.
- Text can contain fields such as the asset's tag, name or storage location.
- `Ctrl`+`Z` undoes.

For very small labels use *Micro QR* or *Data Matrix*, and set the printer's resolution (dpi) correctly. The designer warns when a code is too small to scan.

## Cable colours

*Cable colours by length* at the bottom of the page: one or two colours for each length. The length is the asset's custom field *Length*; one that isn't listed gets the colours of its digits, or else those of the nearest length. A box on a label can take the colour of the cable it is for.

The length comes from the type's custom field named *Length* (or *Länge*).
