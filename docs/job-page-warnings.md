# Job page: what is shown above the material list, and where it went

The material list used to start about two thirds down a 1080p screen. Above it there is now one job header
(name, number, status, dates, client, venue), one slim "Needs attention" line and the tabs.

A chip in the "Needs attention" line either filters the material list to the lines it counts, or opens a short
panel for what doesn't belong to a line. It follows every change made to the list.

| Item | Before | Decision | Now |
|---|---|---|---|
| "Needs attention" card | Card with one sentence per topic | Slim bar | One line of count chips |
| "N short" (card and red banner above the list) | Shown twice, plus the line badge | Banner dropped | "N short" chip (filters) and the line badge |
| Units still to choose | Card | Chip | "N to choose", filters |
| Units to pick (job starts soon) | Card | Chip | "N to pick", filters |
| Overdue units | Card | Chip | "N overdue", filters |
| "Assets not locked - assets are released" alert, and the "doesn't hold any stock" notice | Two alerts saying the same | Merged | "Stock not held" chip with panel |
| "Reserved only" notice | Alert above the list | Chip | "Reserved only" chip with panel |
| Missing and written-off units | Table in the card | Chip | "N missing" chip; panel with Found and Write off |
| Sub-hire return reminders | Card | Chip | "N sub-hires due back" chip with panel |
| Maintenance blocked / flagged | Card above the tabs and again above the list | Line | "N blocked" / "N flagged" chips and line badges; unit badges kept |
| Inspections due before the job ends | Card | Line | "N inspections due" chip and line badge; unit badges kept |
| Double-booked units | Card | Line | "N double-booked" chip and line badge |
| Other jobs short because of this one, tight turnaround | Line badges | Keep | Unchanged |
| Quote out of date | Card | Chip | "Quote out of date" opens the documents tab (the badge there stays) |
| Archived | Alert on the overview | Also in header | "Archived" badge in the header |
| Sub-job follows its parent's status | Alert on the overview | Keep | Unchanged |
| Development mode banner | Top of every page | Not changed | Only shown in development mode |
| Tabs | Large card header with the job name as first tab | Compact | Name moved to the header, first tab is "Overview" |
| "Add Assets" (tab bar), "Browse" (beside the search), "Add assets" (overview) | Other ways to book | Removed | Material is added on the list. The assets page with `?project=` and its API still exist |
