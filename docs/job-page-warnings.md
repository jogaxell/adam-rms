# Job page: what is shown where

The top of a job is a plain tab bar: the job's name (opens the overview), Material, Asset Dispatch, the documents tab,
Finance, Crew, Resources, Comments & History. Status, dates, client and venue are on the overview.

Each warning is on the page where something can be done about it.

| Warning | Where | How |
|---|---|---|
| Stock not held, reserved only | Material | Chip with a panel; "not held" is also said on Asset Dispatch |
| Short, to choose, to pick, overdue | Material | Chip that filters the list; badges on the lines |
| Missing and written-off units | Material and Asset Dispatch | Chip with a panel / table, both with Found and Write off |
| Blocked, flagged, inspection due, double-booked | Material | Chip that filters; line and asset badges |
| Units to pick, overdue units | Asset Dispatch | Sentences above the board |
| Sub-hires due back | Asset Dispatch | Sentences above the board |
| Quote out of date | Finance and the documents tab | Notice at the top; the badge on the quote stays |
| Outstanding money | Finance, overview | "Grand Total Outstanding" and At a glance |
| Crew places still to assign, clashes of a person | Crew | Notice above the bookings; the rows say which |
| Vehicle and person clashes | Resources | On the booking, as before |
| Archived, sub-job follows its parent | Overview | As before |

The "Needs attention" line above the material list is sent again with the list, so it follows every change.
The other tabs are loaded again when opened after a change to the material.

Material is added on the list; the assets page with `?project=` and its API still exist.
