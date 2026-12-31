# Pickers

Every dropdown that picks a record is the same searchable box (select2 behind one module).

## Using it

```twig
{% import 'common/macros/pickers.twig' as picker %}
{{ picker.location(locations, project.locations_id, {name: 'locations_id', empty: 'No venue yet'}) }}
```

- Macros (`src/common/macros/pickers.twig`): `client`, `location`, `user`, `position`, `project`, `manufacturer`, `category`,
  `vehicle`, `list` (ready-made items) and `search` (asks the server while typing). The options are listed at the top of the file.
- `src/static-assets/js/pickers.js` initialises every `select[data-picker]`, also ones added later (dialogs, redrawn lists,
  bootbox select prompts). A page with its own needs marks the select `manual` and calls `Pickers.init(select, options)`.
  New server searches are one line in `Pickers.sources`.
- Setting a value with `$(select).val(x)` redraws the picker; nothing else is needed.
- Locations are listed in tree order, indented under their parent; searching shows "Parent › Child". Pass rows with
  `locations_id`, `locations_name`, `locations_subOf`. In PHP the same order comes from `$bCMS->locationTree()`.
  Asset categories are grouped and show as "Group › Category".
- The second line is: client email or phone, location address, a person's role, project client, asset maker and category,
  vehicle licence plate.
- Lists only contain what the page or endpoint already scopes to the business; the module adds no endpoint of its own.

## What there was, and what uses the module now

"Plain" is a browser `<select>`; "static" and "AJAX" are select2 with its own setup code on each page.

| Picks | Pages | Was | Endpoint |
|---|---|---|---|
| Client | new project (create new), project, location dialogs, sub-hire dialog | static, plain | `clients/new.php` for new ones |
| Supplier | sub-hire dialog | plain (built in JS) | - |
| Location / venue | new project (create new), project, location dialogs ("sub location of"), asset, new asset, resources, location dispatch, barcode dispatch, set asset location prompt | plain, static, each indenting differently or not at all | `locations/new.php` for new ones |
| Person | project manager, new project, maintenance job (assigned, watching), asset fault report, add crew (add by name), add users, crew vacancy visibility | static, AJAX | `maintenance/searchUser.php`, `projects/crew/searchUser.php`, `instances/searchUser.php` |
| Role group, server role | users, signup codes, trusted domains, training, CMS pages, crew vacancies, user page | plain, static | - |
| Crew role, resource type | resources, vehicles | plain | - |
| Project, parent project | new project, asset search, scanner check-out, parent project prompt | static, plain | - |
| Project type and status | new project, change type/status prompts | static, plain | - |
| Asset type | new asset, asset (change type, transfer), accessories, packages, inspection templates | AJAX | `assets/searchType.php` |
| Asset | maintenance jobs, barcode assign and labels, set location inside an asset, comes with | AJAX | `assets/searchAssets.php`, `maintenance/searchAsset.php`, `barcodes/searchAsset.php` |
| Manufacturer | new asset, asset type edit, asset search, transfer | static, AJAX | `manufacturer/search.php` |
| Category | new asset, asset type edit, asset search, transfer | static, AJAX | `categories/search.php` |
| Business | asset search, transfer | static, AJAX | `instances/list.php` |
| Vehicle | resources, transport on a job | plain | - |
| CMS page | CMS pages, custom dashboards | static | - |
| Unit, section | material list prompts | plain (bootbox) | - |

There is no package or supplier picker apart from the ones above; the box that adds material to a job is a search field with
its own results list (quantities, availability and packages in one), not a picker of a form value.

Left as plain selects on purpose: fixed choices (status filters, priorities, payment method, printing options, settings,
currency). The icon pickers (CMS pages, project statuses, categories) keep their own select2 setup, and the people on a crew
booking stay a list of checkboxes.

## Other candidates

| Element | How often | Status |
|---|---|---|
| Date and time / range boxes | 8 set-ups with their own copies of the options | Done for job dates, asset search and vacancy deadlines: `Pickers.dateTime()`. Maintenance due dates (24 h format) and the payment date still have their own |
| "Are you sure?" dialogs | about 60 `bootbox.confirm`, half with the same red Yes / green No | Candidate: one `confirmDelete(message, action)` |
| Project status badge | project page, scanner, status settings, sidebar, calendars | Candidate: one macro and one JS function for the status colours |
| Money inputs | about 25 currency-symbol input groups | Candidate: `money(name, value)` macro |
| Toasts | `Swal.mixin` repeated per page | Candidate: one global `toast(type, message)` |
| Empty states | about 40 "No … yet" rows and cards | Candidate: one macro |
| Icon pickers | 3 near-identical set-ups | Candidate: a picker source for icons |
