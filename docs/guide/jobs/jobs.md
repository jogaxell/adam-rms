# Jobs

A job (or project) holds everything for one event, hire or sale: dates, material, crew, vehicles, documents and money.

![A job's overview](../images/job-overview.png)

## Creating a job

*New Project* in the menu. Only the name, project manager and type are needed; the rest can follow.

- **Job number**: filled in by itself if your business has a [number format](../business/job-settings.md#job-numbers). Leave it, or type your own.
- **Type** decides which parts a job has, e.g. a dry hire without crew. See [project types](../business/job-settings.md#project-types).
- **Client** and **Venue**: type a new name to add one on the spot.
- **Parent project** makes it a [sub-job](#sub-jobs).

## The tabs

| Tab | For |
|---|---|
| The job's name | Overview: client, venue, status, dates |
| [Material](material.md) | What is booked |
| [Asset Dispatch](dispatch.md) | Picking, checking out and in |
| [Files, Notes, Invoices & Quotes](documents.md) | Documents and files |
| [Finance](finance.md) | Prices, payments, costs |
| [Crew](crew.md) | People and the schedule |
| [Resources](resources.md) | Vehicles, appointments, deliveries |
| Comments & History | Comments, and who changed what |

## Dates

- **Event dates**: when the event is.
- **Dates assets in use**: from when until when the material is away. These dates decide what is free, so include loading and the way back.
- **Periods**: parts of the job such as *Load-in*, *Show* and *Load-out*. Crew and vehicles can be booked for a period and move with it. Periods lie within the job's dates.
- **Project duration for asset pricing**: how many days and weeks are charged. By default it comes from the dates.

Moving the job's dates moves the periods too. If something doesn't fit afterwards, you are told what before anything is saved.

## Status

*Change Status* on the overview. A status can do something with the stock:

- **Reserves**: others can still book the material, e.g. while a quote is open.
- **Books**: the material is taken.
- **Gives back**: the job no longer counts, e.g. when cancelled.

The job that was booked first keeps the stock. *Status history* shows every change. Which statuses there are is set under [Project statuses](../business/job-settings.md#project-statuses).

## Sub-jobs

For a big event with several parts, or an after-show party with its own material: *Actions → New Sub-Project*, or *Assign Parent Project* for a job that exists.

- The main job lists its sub-jobs with their totals and what is outstanding. Payments on a sub-job count towards the main job.
- A new status or new dates can be passed on to the sub-jobs you choose.
- Quotes, invoices and picking lists can cover the sub-jobs, each in its own section.

## Actions

- **Duplicate Project** copies a job to a new start date. All dates move along; you choose whether material, crew roles, people and costs come with it. What isn't free on the new dates is listed. Client, venue, description, notes and discounts always come along; the copy starts with the first project status.
- **Archive** hides a finished job from the lists. It can be brought back.
- **Delete** removes it for everyone.

## The list of jobs

*List* in the menu shows all jobs with status and money. *View* switches to archived ones, *Sort by* changes the order. The order in the menu is the same for the whole business, see [Job settings](../business/job-settings.md#project-order).
