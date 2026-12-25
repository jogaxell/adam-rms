# Job page: what is shown where

The top of a job is a plain tab bar: the job's name (opens the overview), Material, Asset Dispatch, the documents tab,
Finance, Crew, Resources, Comments & History. Status, dates, client and venue are on the overview.

Each warning is on the page where something can be done about it.

| Warning | Where | How |
|---|---|---|
| Stock not held, reserved only | Material | Chip with a panel; "not held" is also said on Asset Dispatch |
| Short, overdue | Material | Chip that filters the list; badges on the lines |
| Choose in advance | Material | A small "choose" mark on the line only, no chip: only where which asset goes out decides what else is booked (case contents, linked items) |
| Sub-hire: enough, too many, short | Material | On the line: "10 booked · 8 own + 2 sub-hired". Sub-hired units count, so they are not short |
| Missing and written-off units | Material and Asset Dispatch | Chip with a panel / table, both with Found and Write off |
| Blocked, flagged, inspection due, double-booked | Material | Chip that filters; line and asset badges |
| Units to pick, to check out, to check in | Asset Dispatch | Filter buttons with counts. Picking is not said on Material |
| Overdue units, sub-hires due back | Asset Dispatch | *Problems* and *To return* filters; badges on the lines |
| Quote out of date | Finance and the documents tab | Notice at the top; the badge on the quote stays |
| Outstanding money | Finance, overview | "Grand Total Outstanding" and At a glance |
| Crew places still to assign, clashes of a person | Crew | Notice above the bookings; the rows say which |
| Vehicle and person clashes | Resources | On the booking, as before |
| Archived, sub-job follows its parent | Overview | As before |

The "Needs attention" line above the material list is sent again with the list, so it follows every change.
The other tabs are loaded again when opened after a change to the material.

Dates are on the overview, in one list: the job's own, its periods, resource bookings and sub-jobs, and the main job
above a sub-job's. Each entry leads to where it is changed.

Material is added on the list; the assets page with `?project=` and its API still exist.
