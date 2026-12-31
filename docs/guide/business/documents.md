# Documents and invoices

*Business settings → Documents & invoices* decides how quotes, invoices and other papers look. The preview beside it changes while you type.

![Documents and invoices](../images/document-settings.png)

## For all documents

- **Your business**: VAT ID, tax number, managing director, company register and bank details. They are printed at the foot of quotes and invoices. Everything is optional.
- **Tax note**: a sentence such as the one for small businesses in Germany (§ 19 UStG). AdamRMS doesn't add or calculate VAT.
- **Look**: logo, accent colour, date and time format. The formats here are for documents; everybody chooses their own for the screen.

## For each document

- **Title**, text before the details, and footer (your terms).
- **Days to pay** for invoices, and how long a quote is valid.
- **Printed by default**: what is ticked when somebody creates the document. It can be changed each time.
- **Headings and labels**: every word on the document, for example to translate it. A single `-` leaves a text out.

Placeholders are filled in for each job:

| Placeholder | Becomes |
|---|---|
| `{job_number}` | The job's number |
| `{project}` | The job's name |
| `{client}` | The client |
| `{business}` | Your business |
| `{date}` | Today |
| `{due_date}` | When an invoice is due or a quote ends |
| `{document}` | The kind of document |
| `{page}`, `{pages}` | Page numbers, only in the page footer |

## Invoice numbers

The invoice number is made from the job number and the version, e.g. `2026-042-1`. That is unique, but **not a consecutive series**. Ask your tax adviser whether that is enough for you.

## Crewmail

The Crewmail tab has its standard texts, the wording of the email and the logo switch.
