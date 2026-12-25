# AdamRMS Open Source

[![GitHub release (latest by date)](https://img.shields.io/github/v/release/adam-rms/adam-rms)](https://github.com/adam-rms/adam-rms/releases)
[![GitHub](https://img.shields.io/github/license/adam-rms/adam-rms)](LICENSE)
[![GitHub issues](https://img.shields.io/github/issues/adam-rms/adam-rms)](https://github.com/adam-rms/adam-rms/issues)
[![GitHub stars](https://img.shields.io/github/stars/adam-rms/adam-rms)](https://github.com/adam-rms/adam-rms/stargazers)
[![GitHub contributors](https://img.shields.io/github/contributors/adam-rms/adam-rms)](https://github.com/adam-rms/adam-rms/graphs/contributors)

## Fork Improvements

This is a fork of [adam-rms/adam-rms](https://github.com/adam-rms/adam-rms). Everything below is added on top of upstream:

- **A new login page and sign-up without leaving it** — a dark stage with a lighting truss and slowly sweeping moving heads (still if your device asks for less motion), light and dark, with username and password first, then Google/Microsoft, then *Create account*. After signing up the card asks for a 6-digit code; the email holds that code and a link, either of which verifies the address. Codes allow five tries, and resending replaces the earlier code and link.
- **Shared manufacturers and categories you can make your own** — every business starts with the server's list and can rename or remove any entry for itself; only what it changes is copied, and nobody else is affected.
- **Login sessions that last** — sessions no longer die after 24 minutes of inactivity: the length is set server-wide in the config UI (7 days by default), the clock resets while you work, logins survive container restarts, and sessions are no longer tied to one IP address unless you switch that on (it signed people out behind Cloudflare, on mobile data and on dynamic connections). When a session does end, a dialog says so and brings you back to the page after signing in.
- **Instant asset search** — one keyword box searches asset name, description, tag, category, manufacturer and group as you type, the *Advanced filters* combine with it, and the project you're booking for stays in view. Find kit in seconds instead of building a query; results, pagination and the URL update without a page reload, and old search links keep their keywords.
- **Asset Groups in search results** — matching Asset Groups appear as result cards with a preview table (switchable with *Show asset groups*). With a project selected, book a whole pre-defined kit set in one click, or pick single items out of it, without leaving the search.
- **Location Dispatch** — a button on the project asset board bulk-assigns a location to selected project assets: the project's venue, each asset's own storage location, or any other location. Filterable by status, tabbed per sub-business, and skipped assets are reported back. Check a whole truckload in or out without scanning every barcode.
- **Storage Location on every asset list** — replaces the Notes column on asset, project-asset and search-result tables, and is preferred over the last scan on the asset page. See where an item lives without opening it.
- **Storage Location and quantity when adding assets** — the *Add Asset* page has a Storage Location picker (sub-locations indented), which stays selected for *Add Another*, and a Quantity field that adds up to 500 identical assets at once, each with its own tag and barcode, with a link to print their labels. A batch of new kit is filed where it lives straight away, without editing or adding each asset one by one.
- **Barcode Dispatch sets location as well as status** — in a project's *Barcode Dispatch*, choose a location (any location, the project venue or each asset's own storage location), or just scan a location barcode, and every scanned asset gets the status *and* is recorded there. With no location chosen only the status changes, so dispatching no longer resets an asset's location to *Unknown*. Built for handheld scanners: fills a small screen, never pops up the keyboard, keeps the scan field focused after stray taps, queues fast scans instead of dropping them, and shows a compact result log instead of pop-ups.
- **Booking by quantity** — every asset type is booked as a number: "25× XLR cable" is one line on the job. Which 25 go out is chosen by scanning them, or beforehand with *Choose*. Booking more than is free is possible and shown as "2 short", unless the business turns *Allow overbooking* off.
- **What a job status does with the stock** — each project status reserves the stock (others can still book it, e.g. for quotes), books it, or gives it back. The job booked first keeps the stock; the later one shows what it is short of.
- **Maintenance jobs that are easy to work with** — the jobs list names what each job is about ("Par Can 2× A-0001, A-0002"), who has it, when it's due (overdue in red), when its kit is next needed on a project, flags, blocks and messages, with quick filters (overdue, nobody assigned, mine, flagging/blocking kit) a search that also finds jobs by asset tag or name, an *All jobs* view, and a per-asset view (`?asset=ID`) reached from the asset's *In job list* button, and the whole row opens the job. The job page warns when an asset on it is booked on a project soon, and shows each asset's storage location and next booking. A job page has the status, priority and a *Close job* button up top; assignee, priority, due date (now removable), flag/block switches and watchers save in place without reloading; messages post instantly; and the activity log names assets ("A-0002 Par Can") and priorities instead of ids. Assets on a job can be marked **fixed** one by one or several at once: the job stops flagging or blocking them (so they can go back out) while it stays open for the rest, and when the last one is fixed it offers to close the job. Closing a job asks how it ended (one click: *Fixed*, *Beyond repair – retire it*, … or own words), for an optional note and which assets are fixed; skipping the reason gets one gentle reminder, the reason goes into the discussion, the emails and the activity log, and the outcome shows in the jobs list and the asset's history. Editing a job no longer resets its *Reported* date (an upstream bug; the migration restores the real dates from the activity log). *New job* takes a due date, assignee and flag/block straight away and can be opened pre-filled from an asset (`job.php?asset=ID`). On an asset's page, the *Maintenance* tab shows its open jobs at a glance (status, priority, who has it, due/overdue, messages) with closed jobs as a compact one-line-per-job history (10 at a time), a tab badge coloured by flag/block, a quick *Report a fault* form that can flag or block straight away (`#report-fault` opens it), and block/flag banners that say what they mean and link to the job. Elsewhere: projects show one card listing their blocked and flagged assets with links to the jobs (upstream's per-asset warnings never actually appeared), the asset search shows block/flag icons instead of a stray "1", the dashboard's *My maintenance jobs* lists assigned and watched jobs with their assets and due dates, the *Maintenance* tile counts overdue jobs, and notification emails name the job, its assets, status, priority and due date.
- **Fuller barcode table** — *Generate Table of Barcodes* also lists each asset's category, manufacturer and full storage-location path (Warehouse › Shelf 3). The printed sheet is enough to find and label kit without looking each tag up.
- **Barcode Lookup** — the *Barcode Scanner* page's *Look up* mode is read-only: scan an asset to see blocks/flags, where it is and where it's stored, its current or last project and dispatch status, open maintenance jobs, notes and fields; scan a location to see what is there and which of the assets stored there are actually elsewhere right now. Looking something up never changes an asset's location.
- **Check-in and missing units** — the *Barcode Scanner* page has *Check out* (pick a job and a status, then scan; units the job has no line for can be added in one tap) and *Check in* modes. In Check in: scan anything that comes back and it is checked in on whichever job it was out on, with undo, a list of what came with it to mark missing in one tap, and a warning instead of a guess when it's out on two jobs. Missing units can't be booked until found or written off (optionally charging the replacement value to the job), and each job shows what still needs attention. Different sounds for done, already scanned, unknown and problem, so nobody has to look at the screen.
- **Several codes per asset** — add, edit and remove codes on the asset page and mark one as the main code that labels print. A code must be unique in the business (other assets' codes and tags, location codes), so a scan can never mean two things. Cable colours now live on the label printing page.
- **Reference items, packages and cases** — a type's reference items are booked with it (each one pre-ticked or not, and removable line by line). Adding material by name opens a dialog with the quantity, free stock day by day, the reference items (and what particular assets bring along) and, when short, alternative types: the suggested ones or any other found by search, all booked with one *Add*. Scanning still adds at once. Packages ("Small PA": 2 tops, 2 stands, 1 mixer) replace asset groups: one line with its contents below, charged by contents or at its own price, and its code adds it on a job scan. Any asset can be a case: scanning it sends or brings back everything inside, fixed contents only go out with it, and maintenance on them shows on the case.
- **Sub-hire and margin** — cover a shortage from a supplier on the line itself: quantity, supplier, your cost and a comment. The client sees only the line; sub-hired units are ticked off by quantity in the warehouse, a reminder shows when they're due back, and the material list, its Total tab and the Finance tab count them and show costs and margin to those allowed to see them.
- **Contents follow the unit** — picking an asset by name lists what comes with it, swapping shows every asset of the type, and a case's contents and the items linked to a unit are booked whether you add the unit itself or choose or scan it later, and leave again when it is swapped, unchosen or removed (what is already packed or out stays).
- **Warehouse documents** — picking list (by storage location, what's still to pick), delivery note by case, return note (back, missing, still out), and quotes marked when the job changed after they were made.
- **Inspections (DGUV V3 and others)** — checklists with yes/no (optionally *N/A*), single choice, text and readings with limits, intervals per type or unit, a due list and inspecting one unit after another by scan. The form shows while you type whether each reading and the whole inspection will pass, and afterwards lists the other units of that type that are due. Records can't be changed and their PDF is made whenever you want it (download or print). Checks can also be a dropdown (e.g. your test devices' serial numbers), judged or just recorded. A failed unit is blocked until it passes again — or, with a *warn only* template, just shows a warning — and goes on a new or an already open maintenance job, which can only be completed by re-inspecting it; one due before a job ends warns or is refused when scanned out. Ships with a DGUV V3 sample for your electrician to complete.
- **Smarter job scanning** — scanning a unit that is out on another job names that job; a unit the job has no line for can be added with one tap.
- **Dispatch scans labelled in history** — a location set by Location Dispatch or Barcode Dispatch is noted as *Dispatched from Project …* in the asset's scan log, so the audit trail shows where each location came from.
- **Choosable project order** — in *Business Settings → Basic Settings*, admins choose how projects are sorted in the sidebar (delivery start date, event start date, name, newest or oldest first), so the projects that matter most are at the top for the whole team. The Projects page starts in the same order and has a sort menu to switch it.
- **A compact project list in the sidebar** — one line per job in small type (finger sized on touch screens).
- **Sidebar keeps its scroll position** — opening a page from the sidebar no longer jumps the menu back to the top. Each browser window remembers where you were, so a long project list doesn't need scrolling again after every click.
- **Projects page tidy-ups** — project and sub-project titles now link to the project, not just the `#id`, and the "Archived Projects" divider is readable in dark mode (it used to be white text on a white background).
- **Document defaults** — in *Business Settings → Invoices*, choose which options (logo, equipment list, prices, footer…) are ticked by default when printing a project invoice, quote or delivery note, separately for each document. No more unticking the same boxes every time.
- **Preview before you create** — *Create Invoice / Quote / Delivery Note* opens a preview of the finished document first, with its options and notes editable beside it. Nothing is stored until you press *Create*, so trial runs no longer pile up as numbered versions in the project's files and storage.
- **Editable finance entries** — sales items, additional hires and staff costs on a project's *Finance* tab have an edit button, so a changed price, quantity or description is corrected in place instead of deleted and re-added, and a duplicate button copies a line to add a similar one in seconds. The supplier headings in those tables are now readable in dark mode.
- **Duplicate a project** — *Duplicate Project…* in the project menu copies a repeat job to a new start date: every date moves along, crew roles (optionally with the same people), sales items, hires and staff costs come along, and so does the material list at today's rates. What isn't free on the new dates is marked as short.
- **Warehouse locations** — mark a location as a storage location (its shelves count too): storage pickers then list only warehouses and shelves (with *show all*), venue pickers list venues first, the locations list shows *N stored · M out now*, and a warehouse page shows every shelf's kit and which project each missing item is on.
- **Day rate multipliers** — *Business Settings → Pricing* charges a number of day rates per hire length (e.g. 3 day rates for 5–7 days) and can hide weekly rates; every project is repriced on save (port of upstream PR #1064).
- **Free vs. owned in the asset search** — with a project or dates chosen, each type reads *3 of 8 free · 5 on this project*, so you see at a glance what you can still book.
- **Client and venue on the New Project form** — pick them while creating a project, or type a new name to create the client or venue on the spot.
- **Asset Types page** — lists your asset types with asset counts and an *Unused* filter, and deletes types nobody has assets of, so the *New Asset* picker stays tidy.
- **H&B Branch 2.0.0 and version numbers** — the footer and the login page show the H&B Branch logo with the version (`VERSION` file, `MAJOR.MINOR.PATCH`), next to the Bithell Studios copyright. Each feature raises MINOR, each bug fix PATCH, a major release MAJOR; CI checks that a pull request raises `VERSION` and that a release is tagged with it, so the number on screen always says which build is running.
- **Readable text everywhere** — every text, field and placeholder has at least WCAG AA contrast (4.5:1, 3:1 for large text) in dark and light mode: greys, links, badges, coloured buttons, the active sidebar item, calendars and dialogs. A test (`e2e/authenticated/dark-mode-contrast.spec.ts`) checks a set of representative pages; `CONTRAST_FULL=1` checks every page.
- **True black dark mode, one look everywhere** — dark mode is black (#000) instead of AdminLTE's greys, so OLED and mini-LED screens switch those pixels off, with cards, menus, fields, modals and every plugin (Select2, date picker, SweetAlert, DataTables, FullCalendar, Summernote) a few steps above it. One set of colour variables (`hb-theme.css`) drives every page; the sidebar is black in both modes, phones can zoom again and the browser bar takes the theme colour.
- **Custom job numbers** — give a project its own job number (e.g. `2026-014`) on the New Project form or under its name: it replaces the project ID as the *Our Reference* on invoices, quotes and delivery notes, in PDF file names, the project list and in front of each project in the sidebar, and projects can be found by it. The sidebar is sorted by job number (shorter numbers first, so 99 comes before 100) – the new default, and for businesses that were on the old default; any other order can still be chosen in Business Settings. Numbers are unique within a business, a duplicated project never copies it, and projects without one keep showing their ID.
- **Job number formats** — *Business settings → Job settings* numbers new projects automatically: `{N}` is a counter (`{NNN}` = 001), `{YYYY}`, `{YY}`, `{MM}` and `{DD}` are the day the project is created, anything else is kept (`DV-{YY}{NNN}`). The counter runs on, or restarts every year or month (`{YYYY}-{MM}-{NNN}` gives 2026-12-001, then 2027-01-001), and can be set to continue from any value. Sub-jobs get their own number or the parent's with a letter or number (`2026-014-A`). One-click examples and a preview of the next number sit beside the field. The New Project form shows the number; keep it, or type another with the permission to set job numbers. Numbers are taken when the project is saved, so two people never get the same one, and ones already in use are skipped. No format (the default, also after upgrading) keeps the project ID, and existing projects don't change.
- **Comments you can correct** — your own project comments and maintenance messages can be edited in place (marked *edited*, with when and by whom) and deleted; those who can edit the project's description, or edit maintenance jobs, can delete other people's. Earlier and deleted text stays in the audit log.
- **Drop images anywhere** — on a page with an image uploader (an asset type's thumbnail, a user's picture, the business logo, a CMS page, a training module), an image can be dragged onto any part of the page, not just the upload box: the uploader's tab or dialog opens with the image added, ready to upload. A page with a single file uploader takes dropped files the same way.
- **Editable document texts** — *Settings → Invoices → Document Texts* changes the wording of invoices, quotes and delivery notes, each on its own tab: the document title, a text before the details and one at the end, every heading, the labels of the details box and the totals, and the page footer. Texts can use placeholders (`{job_number}`, `{project}`, `{client}`, `{business}`, `{date}`, `{document}`, and `{page}`/`{pages}` in the page footer). A live preview shows the result while typing, and a button opens the real PDF preview for the latest project. An empty field keeps the default, and a single `-` leaves a text out. The payment terms stay in the footers above it.
- **Document settings in one place, with a live preview** — *Settings → Documents & invoices* holds what documents say about your business (address, contact, VAT ID, tax number, register, bank details, a tax note with the § 19 UStG wording), their look (logo, accent colour) and, per document, texts, footer, days to pay or a quote's validity, an invoice number (for now the job number and the version, e.g. `2026-042-1`, not one consecutive series) and what is printed by default. All are optional. A preview of the quote, invoice, delivery note, picking list, return note or Crewmail updates while you type, made by the same templates as the real PDF. See `docs/document-settings.md`.
- **Server-wide branding** — *Server settings → Branding* has a header title, an accent colour and a logo: dropped onto the page or chosen from a file (stored as an image in the config, scaled down to fit), or given as an https link or a path on the server. They apply to every business and the login page: the title in the header, browser tab and login box, the logo in the header and on the login page, and the accent on the active menu item, primary buttons, pills, switches, progress bars and focus rings, with black or white text on it, whichever reads better. Links take the accent only where it is readable against the background. Left empty, everything keeps the AdamRMS look. They can also be set with the `CONFIG_BRANDING_TITLE`, `CONFIG_BRANDING_ACCENT_COLOUR` and `CONFIG_BRANDING_LOGO` environment variables. The H&B Branch footer and the Bithell copyright are not affected.
- **A dashboard you arrange yourself** — *Edit dashboard* drags cards into order (or moves them with arrow buttons), sets each to a quarter, half or the full width, hides and adds them, and has settings on several (the timeline's days, statuses and *only my jobs*, how many jobs a list shows, the calendar's view). It is saved per user and business, and *Reset to default* brings back the default for your role: project managers start with the timeline and the jobs needing attention, the warehouse with today's work and a quick scan, finance with outstanding payments. Cards include *My next jobs*, *Jobs needing attention*, *Today in the warehouse*, *Inspections due*, *Outstanding payments*, *Quick scan* and *Quick links*; you only see those your role and the business's modules allow, and widgets you had removed before stay removed.
- **Tiles, repeated cards and a side menu that stays put** — *At a glance* is a card of small tiles that are dragged or moved with arrows, removed and added: active jobs, starting soon, jobs this week, overdue jobs, quotes awaiting confirmation (you choose the statuses; those named *Quote…* otherwise), assets out now, overdue returns, short lines, inspections due, open maintenance, outstanding payments, open crew places, resource clashes, assets, storage and users. Each tile opens its page or lists the jobs behind it, and only those your role and modules allow are offered. Any card, *At a glance* and the timeline included, can be added more than once, each with its own settings. Saved dashboards keep what they showed. The side menu stays collapsed or open as you left it (per user and browser), and the login page's moving heads carry on where they are when you switch between logging in and signing up.
- **Classic or timeline calendar** — each user picks how the calendars look, on their account page: in the style of the dashboard timeline (the default) or the classic FullCalendar look.
- **Dates and times as you write them** — each user picks a date format (DD.MM.YYYY, the default, DD/MM/YYYY, MM/DD/YYYY or YYYY-MM-DD) and a 24 (default) or 12 hour clock on their account page. Pages, date pickers (also the browser's own date fields), calendars and the timeline follow it; quotes, invoices, other documents and messages sent to others always use DD.MM.YYYY and 24 hours.
- **Dashboard resource view** — like easyjob's resource view, the dashboard opens with "riders": ongoing jobs (now is within the job's delivery dates, or its dates in use when it has no delivery dates), jobs starting in the next 10 days, overdue jobs (ended but still holding their kit), open maintenance jobs, unfilled crew roles and resource clashes, each in its own colour (purple, blue, pink, orange, grey, red; faded at 0). Clicking one lists the jobs behind it. Below them is a timeline of the next 10 days, with the arrows moving it 10 days at a time: *Jobs* shows each job's timeslot (coloured by status, with its dates in use inside) and its resources, and *People & vehicles* shows who and what is booked when, with clashes outlined in red. On a phone the same days are shown as a list.
- **Project status history** — every status change is kept with its time and who made it. The job page shows the latest under the status and all of them under *Status history*; the timelines (dashboard and business calendar) mark them on each job's row with a diamond in the status's colour (hover for status, time and name), which the dashboard card's *Mark status changes* setting turns off. Upgrading recovers older changes and project creations from the audit log.
- **Resource management** — like easyjob, a project's *Resources* tab books crew, vehicles, appointments, material deliveries and pick-ups, each with its own date and time independent of the project's dates. They are booked from the business's resource types: five presets to start with, and *Settings → Resource Types* adds, renames, re-colours, re-orders and deletes them, each with an icon and a default length. A crew resource is booked in a crew role and filled with people (see *Crew roles and day rates*), and a vehicle resource is linked to a vehicle; if a person or vehicle is already booked at an overlapping time on another project, it is still saved but the clash is flagged, with a link to the other project. Resources can be planned, confirmed or cancelled, show in the person's calendar feed, and move with the dates when a project is duplicated.
- **Crew roles and day rates** — *Settings → Crew Roles* sets up the roles crew is booked in (e.g. *Sound engineer*, *Stagehand*), each with a day rate, instead of typing a role as free text. On a job's *Crew* tab, crew is booked as a resource: a role and how many people, from a start to an end; its price is the day rate × the people × the calendar days the booking spans (one ending at midnight doesn't count the next day), it counts towards the job's staff costs on the *Finance* tab, the running totals, invoices and quotes, and the day rate can be changed per booking (a later change of the role's rate leaves jobs already priced alone). People are then assigned to the booking, up to its number; the tab shows who is still missing, anyone booked elsewhere at the same time, and the crew total. Cancelled bookings cost nothing, duplicating a job keeps its crew bookings (and, if chosen, the people), and the dashboard's *Unfilled crew roles* counts the open places. The crew list from before stays visible on jobs that have one. People without an account (freelancers, hired-in crew) are kept under *Settings → External Crew* with their company, phone and email, or added on the spot from a booking's *Assign people* dialog, and fill crew bookings like users (clashes, duplicating and the timeline included). Users enter the company they work for on their account page; every crew picker shows *Name · Company*, so you see at a glance who's from where.
- **Periods and Crewmail** — a job's periods (*Load-in*, *Show*, *Load-out* for new businesses; each business sets its own) are kept on the job page, and crew and vehicles are booked for them. The *Crew* tab shows the job's schedule as a timeline and makes the crew PDF (cover, details, your own text fields in portrait; the timeline in landscape). *Create* saves a numbered version in the job's files; *Send* shows who gets it, lets you remove or add addresses, and sends one email with everyone in blind copy, with a default text you set. Never shows prices.
- **Crew vacancies** — *Find crew* on an open crew booking advertises it with role, period, dates and place filled in; accepted people are booked onto it, places count down, full or expired ones close, and applicants are accepted or rejected straight from the job. *Crew applications* is a module: switched off, open places are still shown but nobody can apply.
- **Drivers with vehicles** — a vehicle's settings name the crew role its driver is booked in. Booking the vehicle as a resource then offers *Also book a driver* (ticked by default): a crew booking for one person in that role, at the same times and place, with nobody assigned yet, priced like any crew booking and filled on the *Crew* tab.
- **Sub-jobs in the parent's finances** — each sub-job's total (equipment after discounts, sales, additional hires, staff and transport, before its own payments) counts towards its parent job as *Jobs*, like transport: in the parent's Finance overview, its subtotal and grand total, the projects list, and the totals of its invoices and quotes, with an optional *Jobs* section listing each sub-job and its total (no kit). Changes on a sub-job, adding, moving or deleting one, or a type without finance update the parent straight away; the clients page still counts each job once. New jobs start with zeroed running totals.
- **Vehicles and transport costs** — vans and trucks get their own *Vehicles* page (Business menu), apart from assets: name, licence plate (unique per business), make, model, carrying capacity and a price per km, with how far each has been charged. On a project's *Finance* tab, *Add Transport* charges km driven with a vehicle: the price per km is copied onto the line (so repricing a vehicle never changes old invoices) and can be overridden, the total (price × km, to the cent) is a *Transport* line in the overview, the grand total, the running totals and the invoice/quote (with a *Transport* option in the document dialog), and duplicating a project copies it.
- **Material list in sections** — a job's material is sorted into its own sections (*Stage left*, *FOH*), with free text lines for things that aren't in stock. Material is added straight from the list by typing a name, a tag or scanning a barcode, with how many are free next to it. Quantity, comment, price and discount are typed into the list and each saves on its own.
- **Stock from other businesses** — whoever belongs to more than one business picks *Stock from* next to the add-material search; those lines carry that business's name on the job and the picking list, never on client documents.
- **Sub-hire counts towards the line** — *10 booked · 8 own + 2 sub-hired*, and whether more is sub-hired than needed. Only shortages warn on the Material tab; a line is marked *choose* only where the asset chosen decides what else is booked.
- **Dates on the overview** — one short list of the job's dates, periods, bookings and sub-jobs, and the main job on a sub-job.
- **A compact material list** — the job page keeps a plain tab bar, each tab saying what is its own to sort out, and one "Needs attention" line of counts (click one to see just those lines) sits above a list that scrolls inside the page, with dense rows and the actions for selected lines always in view. Keyboard shortcuts add, select and remove without the mouse.
- **Start a list from what you have** — new jobs get the business's default sections, sections can be copied from another job (shortages are told), and the list goes out and comes back in as CSV with a preview of what matches.
- **Clean loading bar** — the loading animation is a thin bar across the top in the interface's accent colour, with the percentage beside it.
- **Status filter on a project's asset list** — show only assets in chosen statuses (remembered per project), and *select all* only picks what's shown.
- **One picker everywhere** — choosing a client, location, person, project, asset type, asset, manufacturer or category is the same searchable box on every page and in every dialog, with a second line (email, address, role ...). Sub-locations sit indented under their location, and searching shows them as *Parent › Child*
- **Smaller fixes** — *Add all* books only the assets the search found; barcode labels print the asset's current tag after a tag change; cable lengths can have decimals (1,5 m); removing a crew member frees their vacancy place; permission ticks save without jumping to the top; the camera scanner says why it's unavailable (e.g. no HTTPS); PDFs download in Safari; crew roles show the parent project of sub-projects.
- **API locked to your own site** — the wildcard CORS header is gone and cross-site browser calls to the API are refused, so other websites can't act with a logged-in user's session (allow extra origins with `CORS_ALLOWED_ORIGINS`; app logins via JWT keep working).
- **Project asset totals** — the *Total* tab of a project's asset list is now an overview: assets, mass, replacement value, price and discounted price, a bar of how many assets are in each status, and a table by business and category (each category opens to its asset types) with a grand total. Each business's list shows sums on every category heading and a total row, and the last tab you used is reopened.
- **Project overview at a glance** — when the job is out, how much kit (with its status bar), what's outstanding and how many crew roles are still to fill, each linking to its tab. The project's *Actions* menu (duplicate, rename, archive, delete…) is now at the top of the card instead of hidden behind a caret, the name renames on click, and *Add a description* appears when there's none.
- **Light visual refresh** — softer cards, clearer headings and table headers, outlined row actions with tooltips and visible focus rings, in light and dark mode. Every list page has the same header: a *View* menu (archived, sort, filters), search, and a labelled *+ New …* button; empty lists say what to do next. The project list opens a project from anywhere on its row, shows dates in readable size and hides the Client column when no project has one; a location's name opens its edit form; the dashboard's number widgets are one row of compact tiles that link to their pages.
- **Container starts reliably** — the Docker image waits for the database before migrating and exits on a failed migration instead of quietly serving an unmigrated schema after a host reboot, and shell scripts are pinned to LF so a Windows checkout no longer boot-loops the container.
- **Modules** — each business switches Crew & resources, Vehicles, Finance, Barcodes & scanning, Maintenance, Inspections, Training, Pages and Crew applications on or off under *Business settings → Modules*; a module that is off takes its permissions from everyone, so its menus, tabs, prices and API disappear (with Vehicles off, also vehicle bookings on jobs and timelines), and nothing is deleted.
- **Business settings with their own menu** — settings, people, jobs and assets settings in one grouped sidebar (Locations, Manufacturers and Statistics moved there); one documents page with a picker and shared settings for every document; the main menu loses Support, keeps full job names and shows which jobs have sub-jobs.
- **Server roles** — server positions and permission groups are one thing now: a server role holds its permissions itself, and *Server roles* lists, adds, renames, reorders and deletes them (unused ones) with one permission grid. The upgrade gives each role what its groups gave it, so nobody's permissions change. Super-admin, Support and Read only ship.
- **Standard roles** — new businesses start with Administrator, Project manager, Warehouse, Technician, Finance and Viewer (server admins change these templates); existing businesses add them with one click. *Roles & permissions* lists every role with its number of users, to rename, reorder or delete (unused ones); permissions are grouped by area with a description each; changes to server roles that would lock you or everyone out are refused.
- **Calendar in the dashboard's style** — the business, user and asset calendars look like the dashboard timeline (light and dark), and the business calendar gets the timeline (jobs or people & vehicles, 10 days or a month) as a view.
- **Standard setup for new businesses** — new businesses start with four project types, fifteen project statuses (stock effects set), four asset statuses and ten crew roles; existing businesses add the missing ones with *Add standard …* in the matching settings page. Asset tags count up per business.
- **Shared categories and manufacturers** — server admins rename or remove the shared ones (only when unused); manufacturers can be deleted when unused.
- **Privacy switches** — telemetry is Off unless chosen on the first setup screen, and page-view analytics disabled; the footer and login page link to the source code, as the AGPL asks.
- **Backups and updates from the web** — AdamRMS backs up its own database into the file storage on a schedule, before every update that changes the database, and on *Back up now*; *Server settings → Backups* sets how often and how many, lists, downloads and deletes them, and `php bin/backup.php restore` restores one. *Server settings → Updates* shows new releases with their notes and updates with one click through Watchtower (only the AdamRMS container, only within the chosen major version).
- **One page per topic** — server settings have their own sidebar with each setting in one place (Backups, Updates, Businesses and Analytics keep theirs); job numbers, project order, overbooking and what a new job starts with are under *Business settings → Job settings*; tighter project lists, and one Calendar | Timeline switch on the business calendar.
- **Settings from environment variables** — every server setting can be given as `CONFIG_<NAME>`, which wins over the database and shows as locked in the server settings (secrets are never shown), so a Docker Compose file can ship a set-up server.
- **One client form** — creating a client asks for everything editing does (name, email, phone, address, website, notes, supplier), also when it's created from the New Project form or a job's page. The settings menu lists Clients, Vehicles, Payments, the job calendar and Pages too.

AdamRMS Open Source is a free rental management system for theatre, AV and broadcast, which you run on your own server. It helps hire businesses track assets, manage projects, handle client relationships and bill for their work, all from one web-based platform.

> **Looking for hosted AdamRMS?** Create an account at [adam-rms.com](https://adam-rms.com).

## Self-hosting with Docker

```sh
cp .env.example .env                           # set DB_PASSWORD and DB_ROOT_PASSWORD, and CONFIG_ROOTURL if it isn't http://localhost:8080
cp docker-compose.example.yml docker-compose.yml   # your own copy (git ignores it), to change as you like
docker compose up -d                           # app on port 8080, MySQL 8, uploaded files on a volume
```

To keep files in an S3 bucket (MinIO, included: Pigsty's maintained `pgsty/silo` build, with bucket versioning) instead, also set the `MINIO_` passwords and run `docker compose -f docker-compose.yml -f docker-compose.s3.example.yml up -d`. If browsers aren't on the same machine, set `CONFIG_AWS_S3_BROWSER_ENDPOINT` to an address of port 9000 that they can reach (HTTPS if the app uses HTTPS).

- The database is migrated on every start.
- Sign in as `test@example.com` with the password `password!` and change both straight away.
- [`.env.example`](.env.example) lists every setting, including email (SMTP and others). Set `CONFIG_AUTH_JWTKey` there (and `CONFIG_ROOTURL`) to skip the first-run setup form.
- The image is built from this repository; `docker-compose.example.yml` shows how to use `ghcr.io/jogaxell/adam-rms:latest` instead.

> **License note**: AdamRMS is licensed under AGPLv3, which means any changes you make to the source code must be kept open source.

## About this project

From 2019 to 2026 this codebase ran two things: the hosted AdamRMS service, and the installations people hosted themselves. The hosted service now runs on a new version of AdamRMS at [adam-rms.com](https://adam-rms.com), which is a separate product built on different code. This repository carries on as AdamRMS Open Source.

- **Self-hosted.** You install it on your own server from a pre-built Docker image. See the [self-hosting guide](https://open-source.adam-rms.com/self-hosting).
- **Maintained by its community.** Fixes, features and documentation come from the people who use it. See [Contributing](#contributing).
- **Supported by its community.** Ask questions in [GitHub Discussions](https://github.com/adam-rms/adam-rms/discussions) and report bugs in [issues](https://github.com/adam-rms/adam-rms/issues). There is no email support.
- **Free and open source**, under the [AGPLv3](LICENSE).

The `main` branch is AdamRMS Open Source. The [`dash.adam-rms.com`](https://github.com/adam-rms/adam-rms/tree/dash.adam-rms.com) branch is the version that ran the hosted service, kept while its customers move to the new version.

🌐 **Website**: [open-source.adam-rms.com](https://open-source.adam-rms.com) · 📖 **Docs**: [User Guide](https://open-source.adam-rms.com/docs/v1) · 📊 **Usage Stats**: [Telemetry Dashboard](https://telemetry.bithell.studio/projects/adam-rms)

## Key Features

- **Asset Management** — Track equipment with barcode/QR code scanning support, categorisation, and maintenance scheduling
- **Project Management** — Plan and manage rental projects, assign assets, and track their dispatch status
- **Client Management** — Maintain client records and associate them with projects
- **Crew & Training** — Manage crew assignments and training records
- **Multi-tenancy** — Support for multiple independent business instances on a single deployment
- **CMS** — Built-in content management for custom dashboard pages
- **Search** — Global search across projects, clients, locations, users, and CMS pages
- **File Storage** — documents and images kept on the server, or in S3-compatible cloud storage
- **Email Providers** — Pluggable email via SendGrid, Mailgun, Postmark, or SMTP
- **API** — RESTful JSON API with [OpenAPI documentation](https://open-source.adam-rms.com/api)

## Technology Stack

| Layer | Technology |
|---|---|
| **Backend** | PHP 8.3, Apache |
| **Templating** | Twig v3.31 |
| **Database** | MySQL 8.0 |
| **File Storage** | Local folder, or AWS S3 (or S3-compatible) |
| **Containerisation** | Docker (multi-arch: amd64, arm64) |
| **Dependency Management** | Composer |
| **Database Migrations** | Phinx |
| **Website & Docs** | Docusaurus v3, React |
| **CI/CD** | GitHub Actions |
| **Error Tracking** | Sentry |

## Project Structure

```
├── src/                    # Application source code
│   ├── api/                #   RESTful API endpoints (JSON)
│   ├── common/             #   Shared utilities & initialisation
│   │   ├── head.php        #     Public page bootstrap (config, DB, Twig)
│   │   ├── headSecure.php  #     Authenticated page bootstrap
│   │   └── libs/           #     Auth, Config, Email, Search, Telemetry
│   ├── assets/             #   Asset management module
│   ├── project/            #   Project management module
│   ├── clients/            #   Client management module
│   ├── maintenance/        #   Maintenance & service tracking
│   ├── instances/          #   Multi-tenant instance configuration
│   ├── login/              #   Authentication (including OAuth)
│   ├── server/             #   Server administration
│   └── ...                 #   CMS, training, locations, etc.
├── db/
│   ├── migrations/         #   Phinx database migrations
│   └── seeds/              #   Database seed data
├── website/                # Docusaurus website & documentation
│   ├── docs/               #   User guide, self-hosting, contributor docs
│   └── src/                #   React components & custom pages
├── .devcontainer/          # VS Code / Codespaces dev environment
├── Dockerfile              # Production Docker image definition
└── composer.json           # PHP dependencies
```

## Architecture Overview

AdamRMS follows a server-rendered architecture with a JSON API layer:

1. **Web Pages**: PHP controller → `headSecure.php` (auth & setup) → Twig template rendering
2. **API Endpoints**: PHP handler → `apiHeadSecure.php` (auth) → JSON response via `finish()`
3. **Multi-tenancy**: All data is scoped to an "instance" (business), and users can belong to multiple instances with different permissions in each
4. **Permissions**: Two-tier system — *server permissions* (global admin actions) and *instance permissions* (per-business actions)
5. **Database**: All entities use soft deletes (`*_deleted` flags) rather than hard deletes

## Contributing

[![Open in GitHub Codespaces](https://github.com/codespaces/badge.svg)](https://github.com/codespaces/new?ref=main&repo=217888995)

Contributions are very welcome! Please see the [contributing guide](https://open-source.adam-rms.com/contributing) for full details.

### Development Environment

This repo includes a pre-configured [devcontainer](https://code.visualstudio.com/docs/devcontainers/tutorial) that sets up everything you need:

| Service | Port | Purpose |
|---|---|---|
| PHP/Apache | 8080 | Application server |
| MySQL 8.0 | 3306 | Database |
| S3 Mock | 8081 | Local file storage emulation |
| phpMyAdmin | 8082 | Database admin UI |
| Mailpit | 8083 | Email testing (captures all outbound mail) |

**Getting started:**

1. **GitHub Codespaces** (recommended) — click the badge above to launch a ready-to-use cloud environment
2. **VS Code** — clone the repo, open it in VS Code, and use the "Reopen in Container" command

The devcontainer will automatically install dependencies, run database migrations, and seed test data.

## License

AdamRMS is licensed under the [GNU Affero General Public License v3.0](LICENSE).
