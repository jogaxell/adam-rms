# Asset Dispatch

Getting a job's material out of the warehouse and back. The tab lists every line with three counts: *Picked*, *Out* and *Back*.

![Asset Dispatch](../images/job-dispatch.png)

## Scanning

Put the cursor in the field at the top and scan. Each scan moves a unit one step on: to pick → prepared → out → back.

- **Scan sets**: choose a status there if every scan should set exactly that one.
- **Location**: where the units are recorded at the same time, e.g. the venue. You can also scan a location's barcode.
- The latest scan appears on top with *Undo*.
- A unit that isn't on the list can be added with one tap. If it is out on another job, you are told which.

Handheld scanners work without tapping anything: the field keeps the cursor, and fast scans are queued. The loudspeaker has a switch for each [sound](../assets/barcode-scanner.md#sounds). The camera button scans with a phone; it needs an [https address](../install/https.md).

## Without scanning

- *Pick units…*, *Check out…* and *Check in…* on a line open a list to tick. It has a scan field too.
- Tick lines or units, then set a status or location for all of them at the bottom.
- The assets are recorded at the **Location** chosen beside the scan field, as if they had been scanned. What comes back is recorded at its storage location instead of the venue. With *No location* only the status changes.
- Every change is in the job's history with who made it.
- The counts of sub-hired material and free text lines can be typed.

## Filters

*To pick*, *To check out*, *Out*, *To check in*, *Done* and *Problems* show only those lines, with how many there are.

## Sub-hired material

Each supplier has a row of its own below the line. When everything is back, return it to the supplier there. A badge reminds you when it is due.

## Missing units

What didn't come back can be marked *missing* while checking in. Missing units can't be booked until they are found or written off; writing off retires the unit and can charge the replacement value to the job.

## Papers for the warehouse

A picking list sorted by shelf, a delivery note and a return note are under [Documents](documents.md).
