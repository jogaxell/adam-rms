# Document settings

Inventory of everything that shapes a business's documents (quote, invoice, delivery note, picking list, return note,
Crewmail), and what was decided for each. Page: *Settings → Documents & invoices*
(`instances/configuration/invoices.php`).

## Kept

| Setting | Stored in | Used by |
|---|---|---|
| Name, address, phone, email, website | `instances_*` | Head of quote, invoice, delivery note, picking list, return note; company footer. Name also in page headers and the Crewmail file name. Edited under General; shown read-only here |
| Logo | `instances_logo` | All documents (per document on/off), the Crewmail (on/off, `instances_crewmailSettings.showLogo`), location labels. Uploaded on *Logo & email header*; shown here with a link |
| Invoice footer, quote footer | `instances_termsAndPayment`, `instances_quoteTerms` | Grey box at the end. Now takes placeholders and `{due_date}` |
| Title, text before the details, page footer | `instances_documentTexts` | All five |
| Text at the end | `instances_documentTexts` | Delivery note, picking list, return note |
| Headings and labels | `instances_documentTexts` | Collapsed; each document lists only the ones it prints (`bCMS::PROJECT_DOCUMENT_TEXT_TYPES`) |
| Printed by default | `instances_documentDefaults` | The ticks in the Create dialog on a job, and the preview. Now on each document's tab |
| Crewmail texts and labels, email subject and text | `instances_crewmailSettings.texts` | All used by `crewmail.js` or the send dialog |

## Merged

| What | Into | Upgrade |
|---|---|---|
| Invoice/quote *Text at the end* (printed directly after the footer box) | The footer | Appended to the footer. Where the footer has text but is not printed by default, both stay as they were and the old field stays editable |
| Crewmail colour | One accent colour for all documents | A colour other than the default is taken over |

Old columns and keys are left in place.

## Removed

| What | Why |
|---|---|
| Delivery note: print additional hires, sales, staff, transport, jobs, footer | Did nothing: a delivery note never shows money |
| Crewmail *Colour* as it was | Did nothing: `crewmail.js` never used it. Replaced by the accent colour, which is used |
| A logo of the Crewmail's own | One logo for the business; the Crewmail prints it or not. An uploaded file stays stored |
| Text fields a document never prints (e.g. a picking list's *Grand total*) | Did nothing |
| The HTML imitation of a document, and the link to the latest job's PDF | Replaced by the live preview |

Stored values of removed fields are kept.

## Added (all optional; nothing changes while empty)

| Setting | Where it prints |
|---|---|
| VAT ID, tax number, managing director, company registration | Footer of every page of quote, invoice, delivery note |
| IBAN, BIC, bank, account holder | Same footer, quote and invoice, once there is an account number |
| Tax note | Quote and invoice |
| Days to pay | Invoice: *Due date* |
| Days a quote is valid | Quote: *Valid until* |
| Invoice number (job number and version) | Invoice |
| Date format, time format, weekday names | All documents, the Crewmail and emails, and the screens of users who haven't chosen their own |
| Accent colour | Titles and headings, darkened if too light to read |

One change shows without any setting: quote, invoice and delivery note now print their date (set the label to `-` to
leave it out). A tax invoice needs one.

New settings are in `instances.instances_documentSettings` (JSON).

## Not done

- **VAT calculation.** Documents don't add or show VAT. A business that charges VAT needs net, rate, VAT and gross on
  its invoices; that touches totals and payments, so it needs its own step.
- **A separate, sequential invoice number series.** The number offered here is unique (job number and version), not
  consecutive across jobs. Kept like this for now. Without file storage nothing is stored, so the version stays 1.

## Preview

`api/instances/documentPreview.php` takes the unsaved form, overlays it on the business in memory and renders
`project/pdf/definition.twig` (the same template as the real document) for a sample job
(`common/libs/bCMS/documentSample.php`) or the latest job. The Crewmail uses `crewmail.js`.
