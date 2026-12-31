# Job settings

![Job settings](../images/job-settings.png)

## Job numbers

How new jobs are numbered. An empty field uses AdamRMS's own number.

| Part | Becomes |
|---|---|
| `{N}`, `{NNN}` | The counter: `1`, `001` |
| `{YYYY}`, `{YY}` | The year: `2026`, `26` |
| `{MM}`, `{DD}` | Month and day |
| anything else | Stays as it is |

`{YYYY}-{NNN}` gives `2026-001`. The counter can restart every year or month, and continue from any number. Sub-jobs get a number of their own, or the main job's with a letter or number. Existing jobs keep theirs.

## Project order

The order of jobs in everybody's menu. The list of jobs starts with it as well.

## Overbooking

On: you can book more than you have, and the job shows what is short. Off: it is refused.

## Default periods and sections

What new jobs start with, e.g. *Load-in*, *Show*, *Load-out*, and *Light*, *Sound* on the material list.

## Project types

Kinds of jobs and which parts they have. A dry hire may need no crew or venue, a service no assets. New jobs of that type then only show what they need.

## Project statuses

![Project statuses](../images/project-statuses.png)

The steps a job goes through, with colour and icon. Drag them into order. The most important setting is **what it does with the stock**:

| Setting | Meaning | Example |
|---|---|---|
| Reserves it | Shown, but others can still book it | Quote sent |
| Books it | Taken | Confirmed |
| Gives it back | Not counted any more | Cancelled, Completed |

*These jobs are closed or cancelled* leaves them out of calendars, the dashboard and totals.

*Add standard statuses* adds a complete set.

## Resource types

What can be booked on a job's [Resources tab](../jobs/resources.md): name, icon, colour, usual length, and a price that is flat, per hour, per day or per km. Priced vehicles stand under *Transport* on quotes and invoices, the rest under *Services*.
