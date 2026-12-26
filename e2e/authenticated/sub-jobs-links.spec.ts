import { execFileSync } from "child_process";
import path from "path";
import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { auditOpen, auditPage, summarise } from "../contrast";
import { APP_ENV, PHP_BINARY } from "../env";
import { login } from "../fixtures";
import { book, effectStatus, newProject, newType, releasedStatus, type Dates } from "../projects";
import { dbQuery, expect, formData, test, type Session, type Tenant } from "../tenants";

/**
 * What links a main job and its sub-jobs: their money on the Finance tab, the table on the overview, offering a change
 * of status or dates to the sub-jobs, documents with a section for each, and shared periods.
 */

const DATES: Dates = { start: "2037-03-01 08:00:00", end: "2037-03-03 20:00:00" };
const run = Date.now().toString(36).toUpperCase();
let count = 0;

async function ok(response: Promise<{ json: any }>, what: string) {
  const json = (await response).json;
  expect(json, what).toMatchObject({ result: true });
  return json.response;
}
const api = (session: Session, t: Tenant) => (endpoint: string, params: Record<string, unknown>, what = endpoint) =>
  ok(session.api(endpoint, { instances_id: t.instanceId, ...params } as any), what);
const column = <T = any>(project: number, name: string) => dbQuery<{ v: T }>(`SELECT ${name} v FROM projects WHERE projects_id = ?`, [project])[0].v;
const rename = (project: number, name: string) => dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [name, project]);

/** A main job with two sub-jobs, the first and second on their own days within it */
async function family(session: Session, t: Tenant) {
  await session.page(`/instances/resourceTypes.php`); // A business gets its resource types when first looked at
  const tag = `${run}${++count}`;
  const parent = await newProject(session, t, t.users.full.id, DATES);
  rename(parent, `Festival ${tag}`);
  const sub = async (name: string, start: string, end: string) => {
    const id = (await api(session, t)("/api/projects/new.php", { projects_name: `${name} ${tag}`, projects_manager: t.users.full.id, projectsType_id: t.projectTypeId, projects_parent_project_id: parent })).projects_id as number;
    await api(session, t)("/api/projects/changeProjectDeliverDates.php", { projects_id: id, projects_dates_deliver_start: start, projects_dates_deliver_end: end });
    return id;
  };
  const one = await sub("Stage", "2037-03-01 10:00:00", "2037-03-01 23:00:00");
  const two = await sub("Foyer", "2037-03-02 10:00:00", "2037-03-02 23:00:00");
  return { parent, one, two, tag };
}
const line = (session: Session, t: Tenant, project: number, name: string, price: string) =>
  api(session, t)("/api/projects/material/addText.php", { projects_id: project, name, quantity: "1", customPrice: price });
const pay = (session: Session, t: Tenant, project: number, amount: string, type = 1) =>
  api(session, t)("/api/projects/newPayment.php", { formData: formData({ projects_id: project, payments_amount: amount, payments_type: type, payments_date: "2037-03-01", payments_method: "Cash", payments_comment: `ref ${amount}` }) });

async function open(page: Page, email: string, password: string, url: string) {
  await cacheCdn(page.context());
  await login(page, email, password);
  await page.goto(url);
}
async function contrast(page: Page, userId: number, url: string, name: string, state?: () => Promise<string>) {
  for (const dark of [1, 0]) {
    dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, userId]);
    let findings = await auditPage(page, url, `${name}, ${dark ? "dark" : "light"}`);
    if (state) findings = findings.concat(await auditOpen(page, name, dark ? "dark" : "light", await state()));
    expect.soft(summarise(findings)).toEqual([]);
  }
}

test("the Finance tab lists each sub-job with what was paid and is outstanding; clients aren't charged twice", async ({ page, asA, tenants: { a, password } }) => {
  const { parent, one, two, tag } = await family(asA, a);
  dbQuery("INSERT INTO clients (instances_id, clients_name) VALUES (?, ?)", [a.instanceId, `Payer ${tag}`]);
  const client = dbQuery<{ id: number }>("SELECT MAX(clients_id) id FROM clients WHERE clients_name = ?", [`Payer ${tag}`])[0].id;
  for (const id of [parent, one, two]) await api(asA, a)("/api/projects/changeClient.php", { projects_id: id, clients_id: client });
  await line(asA, a, parent, "Rig", "100");
  await line(asA, a, one, "PA", "200");
  await line(asA, a, two, "Lights", "400");
  await pay(asA, a, parent, "10.00");
  await pay(asA, a, one, "50.00");

  const data = (await asA.api("/api/projects/data.php", { instances_id: a.instanceId, id: parent })).json.response.FINANCIALS;
  expect(data.payments.total.amount).toBe("64000"); // 700 - 10 - 50
  expect(data.payments.subJobs).toMatchObject({ total: { amount: "60000" }, paid: { amount: "5000" }, outstanding: { amount: "55000" } });
  expect(data.payments.subJobs.ledger[0]).toMatchObject({ projects_id: one, outstanding: { amount: "15000" }, payments: [expect.objectContaining({ payments_method: "Cash" })] });
  // Each job's own outstanding amount once: 90 + 150 + 400
  const clients = (await asA.page(`/clients.php?future&q=${encodeURIComponent(`Payer ${tag}`)}`)).body;
  expect(clients).toContain("£640.00");
  expect(clients).toContain("£60.00"); // Paid altogether

  await open(page, a.users.full.email, password, `/project/?id=${parent}#payments-view`);
  const rows = page.locator("#subJobsTable tbody tr");
  await expect(rows).toHaveCount(2);
  await expect(rows.first()).toContainText(`Stage ${tag}`);
  await expect(rows.first().locator(".subJobTotal")).toHaveText("£200.00");
  await expect(rows.first().locator(".subJobPaid")).toHaveText("£50.00");
  await expect(rows.first().locator(".subJobOutstanding")).toHaveText("£150.00");
  await expect(rows.first().locator(".subJobPayment")).toContainText("£50.00 · Cash");
  await expect(page.locator(".subJobLine")).toHaveText([new RegExp(`Stage ${tag}\\s+£200.00`), new RegExp(`Foyer ${tag}\\s+£400.00`)]);
  await expect(page.locator("#financePaidTotal")).toContainText("£60.00");
  await expect(page.locator("#financeOutstandingTotal")).toHaveText("£640.00");
  await expect(page.locator("#subJobsOutstanding")).toHaveText("£550.00");
  await contrast(page, a.users.full.id, `/project/?id=${parent}#payments-view`, "finance with sub-jobs");
});

test("the main job's overview has a table of its sub-jobs, and a button for a new one", async ({ page, asA, tenants: { a, password } }) => {
  const { parent, one, two, tag } = await family(asA, a);
  const type = newType(a, `Sub${tag}`, 1);
  await ok(book(asA, a, one, type.id, 3), "booking more than there is");
  await line(asA, a, two, "Lights", "400");
  await pay(asA, a, two, "100.00");
  await api(asA, a)("/api/projects/resources/save.php", { projects_id: one, resourceTypes_id: dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 LIMIT 1", [a.instanceId])[0].id,
    projectsResources_start: "2037-03-01T10:00", projectsResources_end: "2037-03-01T18:00", projectsResources_quantity: 3, people: [String(a.users.full.id)], crewRoles_id: "" });

  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await open(page, a.users.full.email, password, `/project/?id=${parent}`);
  const rows = page.locator("#subJobsOverview tbody tr");
  await expect(rows).toHaveCount(2);
  await expect(rows.first().locator(".subJobsName")).toContainText(`Stage ${tag}`);
  await expect(rows.first()).toContainText("01.03.2037");
  await expect(rows.first().locator(".subJobsMaterial")).toContainText("1 line, 3 units");
  await expect(rows.first().locator(".subJobsMaterial .badge-danger")).toHaveText("2 short");
  await expect(rows.first().locator(".subJobsCrew")).toContainText("1 booked");
  await expect(rows.first().locator(".subJobsCrew .badge-warning")).toHaveText("2 open");
  await expect(rows.nth(1).locator(".subJobsTotal")).toHaveText("£400.00");
  await expect(rows.nth(1).locator(".subJobsOutstanding")).toHaveText("£300.00");
  await page.locator("#subJobsNew").click();
  await expect(page.locator(".bootbox")).toContainText("Select Sub-Project Type");
  await page.locator(".bootbox .close").click();
  await contrast(page, a.users.full.id, `/project/?id=${parent}`, "overview with sub-jobs");
  await rows.first().locator(".subJobsName a").click();
  await expect(page).toHaveURL(new RegExp(`id=${one}$`));
  // A sub-job has no such table
  await expect(page.locator("#subJobsOverviewCard")).toHaveCount(0);
  expect(errors).toEqual([]);
});

test("a new status is offered to the sub-jobs, each changed on its own; a refused one is reported", async ({ page, asA, tenants: { a, password } }) => {
  const { parent, one, two, tag } = await family(asA, a);
  const booking = effectStatus(a, "book"), released = releasedStatus(a);
  const type = newType(a, `Cas${tag}`, 1);
  const status = (project: number, id: number) => api(asA, a)("/api/projects/changeStatus.php", { projects_id: project, projectsStatuses_id: id, confirmed: 1 });
  const before = column(one, "projectsStatuses_id");
  // The second sub-job's asset is booked by another job while it has released it
  await status(two, released);
  await ok(book(asA, a, two, type.id, 1), "booking on the released sub-job");
  const other = await newProject(asA, a, a.users.full.id, DATES);
  await status(other, booking);
  await ok(book(asA, a, other, type.id, 1), "booking on another job");
  dbQuery("UPDATE instances SET instances_blockOverbooking = 1 WHERE instances_id = ?", [a.instanceId]);
  try {
    const errors: string[] = [];
    page.on("pageerror", (e) => errors.push(e.message));
    await open(page, a.users.full.email, password, `/project/?id=${parent}`);
    await page.locator("#editProjectStatus").click();
    await page.locator(".bootbox select").selectOption(String(booking));
    await page.locator(".bootbox .btn-primary").click();
    const dialog = page.locator(".bootbox", { has: page.locator("#cascadeDialog") });
    await expect(dialog.locator(".cascadeJob")).toHaveCount(2);
    await expect(dialog.locator(".cascadeJob:checked")).toHaveCount(2);
    expect(column(one, "projectsStatuses_id")).toBe(before);
    await page.waitForTimeout(600); // The dialog fades in
    await page.screenshot({ path: `/tmp/w19d_shots/cascade_status.png` });
    await dialog.getByRole("button", { name: "Apply to sub-jobs" }).click();
    await expect(page.locator("#cascadeRefused")).toContainText(`Foyer ${tag}`);
    await expect(page.locator("#cascadeRefused")).toContainText("short");
    await expect(page.locator(".bootbox", { has: page.locator("#cascadeRefused") })).toContainText("1 of 2 sub-jobs changed");
    expect(column(parent, "projectsStatuses_id")).toBe(booking);
    expect(column(one, "projectsStatuses_id")).toBe(booking);
    expect(column(two, "projectsStatuses_id")).toBe(released);
    expect(dbQuery<{ n: number }>("SELECT COUNT(*) n FROM projectsStatusChanges WHERE projects_id = ? AND projectsStatusChanges_to = ?", [one, booking])[0].n).toBe(1);
    expect(errors).toEqual([]);
  } finally {
    dbQuery("UPDATE instances SET instances_blockOverbooking = 0 WHERE instances_id = ?", [a.instanceId]);
    dbQuery("UPDATE projectsStatuses SET projectsStatuses_deleted = 1 WHERE projectsStatuses_id IN (?, ?)", [booking, released]);
  }
  // Another job's job isn't a sub-job
  const refused = (await asA.api("/api/projects/cascade.php", { instances_id: a.instanceId, projects_id: parent, kind: "status", subJobs: [other] } as any)).json;
  expect(refused.result).toBe(false);
});

test("moving the main job offers to move its sub-jobs by as much, or give them its dates", async ({ page, asA, tenants: { a, password } }) => {
  const { parent, one, two } = await family(asA, a);
  await open(page, a.users.full.email, password, `/project/?id=${parent}`);
  const move = (start: string, end: string) => page.evaluate(([from, to]) => {
    const jq = (window as any).jQuery, picker = jq("#datePickerInputDeliver").data("daterangepicker");
    picker.setStartDate((window as any).moment(from));
    picker.setEndDate((window as any).moment(to));
    jq("#datePickerInputDeliver").trigger("apply.daterangepicker", [picker]);
  }, [start, end]);
  const dates = (project: number) => [column(project, "projects_dates_deliver_start"), column(project, "projects_dates_deliver_end")];
  const dialog = page.locator(".bootbox", { has: page.locator("#cascadeDialog") });

  await move("2037-04-05T08:00:00", "2037-04-07T20:00:00"); // Over the start of summer time: 35 days on, the clock stays
  await expect(dialog).toContainText("Move each by the same amount (35 days later)");
  await expect(dialog.locator(".cascadeJob:checked")).toHaveCount(2);
  await page.waitForTimeout(600); // The dialog fades in
  await page.screenshot({ path: `/tmp/w19d_shots/cascade_dates.png` });
  await dialog.locator(`label[for="cascadeJob${two}"]`).click();
  await Promise.all([page.waitForEvent("load"), dialog.getByRole("button", { name: "Apply to sub-jobs" }).click()]);
  expect(dates(one)).toEqual(["2037-04-05 10:00:00", "2037-04-05 23:00:00"]);
  expect(dates(two)).toEqual(["2037-03-02 10:00:00", "2037-03-02 23:00:00"]);

  // Only the end: nothing is ticked, as nothing moved
  await move("2037-04-05T08:00:00", "2037-04-09T20:00:00");
  await expect(dialog.locator(".cascadeJob")).toHaveCount(2);
  await expect(dialog.locator(".cascadeJob:checked")).toHaveCount(0);
  await dialog.locator(`label[for="cascadeJob${two}"]`).click();
  await Promise.all([page.waitForEvent("load"), dialog.getByRole("button", { name: "Apply to sub-jobs" }).click()]);
  expect(dates(two)).toEqual(["2037-04-05 08:00:00", "2037-04-09 20:00:00"]);
  expect(dates(one)).toEqual(["2037-04-05 10:00:00", "2037-04-05 23:00:00"]);
});

/** The document's definition, as the browser would read it */
async function definition(session: Session, query: string) {
  const body = (await session.page(`/project/projectInvoice.php?${query}`)).body;
  const source = body.slice(body.indexOf("var docDefinition = ") + "var docDefinition = ".length, body.indexOf("// Safari cancels"));
  const doc = new Function(`return ${source.trim().replace(/;$/, "")}`)();
  const texts: string[] = [];
  const amounts: Record<string, string> = {};
  const walk = (node: any) => {
    if (typeof node === "string") texts.push(node);
    else if (Array.isArray(node)) {
      if (node.length === 2 && typeof node[0]?.text === "string" && node[1]?.style?.alignment === "right") amounts[node[0].text] = node[1].text;
      node.forEach(walk);
    } else if (node && typeof node === "object") Object.values(node).forEach(walk);
  };
  walk(doc.content);
  return { texts, amounts, all: texts.join("\n") };
}

test("quotes, invoices and picking lists can have a section per sub-job with combined totals", async ({ page, asA, tenants: { a, password } }) => {
  const { parent, one, two, tag } = await family(asA, a);
  await line(asA, a, parent, "Rig", "100");
  await line(asA, a, one, "PA", "200");
  await line(asA, a, two, "Lights", "400");
  await pay(asA, a, one, "50.00");
  await pay(asA, a, two, "30.00", 2); // A sales item on the second
  const base = `id=${parent}&type=invoice&finance=1&prices=1&assets=1&subJobs=1&sales=1`;

  const all = await definition(asA, `${base}&withSections=1&sections[]=${one}&sections[]=${two}`);
  for (const name of [`Festival ${tag}`, `Stage ${tag}`, `Foyer ${tag}`]) expect(all.texts.some((t) => t.startsWith("#") && t.endsWith(name)), name).toBe(true);
  for (const name of ["Rig", "PA", "Lights"]) expect(all.texts).toContain(name);
  expect(all.amounts).toMatchObject({ "Equipment SubTotal": "£700.00", Sales: "£30.00", SubTotal: "£730.00", "Payments Received to Date": "-£50.00", "Grand Total Outstanding": "£680.00" });
  expect(all.amounts.Jobs).toBeUndefined();
  expect(all.all).toMatch(new RegExp(`Total #\\S+ Foyer ${tag}: £430.00`));
  expect(all.texts).toContain("01.03.2037 10:00 - 01.03.2037 23:00");

  // Only the chosen ones, and only they count
  const some = await definition(asA, `${base}&withSections=1&sections[]=${one}`);
  expect(some.all).not.toContain(`Foyer ${tag}`);
  expect(some.amounts).toMatchObject({ "Equipment SubTotal": "£300.00", "Grand Total Outstanding": "£250.00" });
  // Without sections, as before: the sub-jobs as their totals
  const without = await definition(asA, base);
  expect(without.texts).not.toContain("PA");
  expect(without.amounts).toMatchObject({ "Equipment SubTotal": "£100.00", Jobs: "£630.00", "Grand Total Outstanding": "£680.00" });
  // A picking list, without money
  const picking = await definition(asA, `id=${parent}&type=pickingList&withSections=1&sections[]=${one}&sections[]=${two}`);
  for (const name of ["Rig", "PA", "Lights"]) expect(picking.all).toContain(name);
  expect(picking.all).not.toContain("£");
  // Another job can't be put into it
  const other = await newProject(asA, a, a.users.full.id, DATES);
  await line(asA, a, other, "Elsewhere", "1");
  expect((await definition(asA, `${base}&withSections=1&sections[]=${other}`)).all).not.toContain("Elsewhere");

  // The dialog: ticked for all to start with; not for delivery notes
  await open(page, a.users.full.email, password, `/project/?id=${parent}#file-view`);
  await page.locator('[data-target="#pdfGenerateModal"][data-quote]').first().click();
  const modal = page.locator("#pdfGenerateModal");
  await expect(modal.locator("#pdfWithSections")).toBeChecked();
  await expect(modal.locator(".pdfSection:checked")).toHaveCount(2);
  await page.waitForTimeout(600); // The dialog fades in
  await page.screenshot({ path: `/tmp/w19d_shots/document_dialog.png` });
  await modal.locator(`label[for="pdfSection${two}"]`).click();
  const [preview] = await Promise.all([page.context().waitForEvent("page"), modal.locator('button[name="preview"]').click()]);
  await preview.waitForURL(/withSections=1/);
  expect(preview.url()).toContain(`sections%5B%5D=${one}`);
  expect(preview.url()).not.toContain(`sections%5B%5D=${two}`);
  await expect(preview.locator(`input[name="sections[]"][value="${two}"]`)).not.toBeChecked();
});

test("a sub-job books for its main job's periods, and the main job for its sub-jobs'", async ({ page, asA, tenants: { a, password } }) => {
  const { parent, one, two } = await family(asA, a);
  const crewType = dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 LIMIT 1", [a.instanceId])[0].id;
  const periods = async (project: number, name: string, day: string) =>
    (await api(asA, a)("/api/projects/crewmail/periods.php", { projects_id: project, periods: [{ id: "", name, start: `${day} 10:00`, end: `${day} 18:00` }] })).periods[0].projectsPeriods_id as number;
  const main = await periods(parent, "Main show", "2037-03-01");
  expect(column(one, "projects_useParentPeriods")).toBe(1);
  expect(dbQuery<{ n: number }>("SELECT COUNT(*) n FROM projectsPeriods WHERE projects_id = ?", [one])[0].n).toBe(0);
  const party = await periods(two, "Party", "2037-03-02");
  const save = (project: number, chosen: number | string) =>
    asA.api("/api/projects/resources/save.php", { instances_id: a.instanceId, projects_id: project, resourceTypes_id: crewType, periods: String(chosen) } as any).then((r) => r.json);

  // A sub-job that was made one later keeps its own periods until switched on
  const later = await newProject(asA, a, a.users.full.id, DATES);
  await api(asA, a)("/api/projects/changeSubProject.php", { projects_id: later, projects_parent_project_id: parent });
  expect(column(later, "projects_useParentPeriods")).toBe(0);
  expect((await save(later, main)).result).toBe(false);
  // A sub-job can't have another sub-job's
  expect((await save(one, party)).result).toBe(false);

  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await open(page, a.users.full.email, password, `/project/?id=${one}`);
  await expect(page.locator("#useParentPeriods")).toBeChecked();
  await expect(page.locator("#parentPeriods")).toContainText("Main show");
  await page.goto(`/project/?id=${one}#resources-view`);
  await page.reload(); // Only the hash differs
  await page.locator("#newResourceButton").click();
  const modal = page.locator("#resourceModal");
  await page.evaluate((type) => (window as any).jQuery("#resourceType").val(String(type)).trigger("change"), crewType);
  await expect(modal.locator(".resourcePeriodJob")).toContainText(["Festival"]);
  await expect(modal.getByText("Party", { exact: true })).toHaveCount(0);
  await modal.getByText("Main show", { exact: true }).click();
  await expect(page.locator("#resourceStart")).toHaveValue("2037-03-01T10:00");
  await Promise.all([page.waitForEvent("load"), page.locator("#resourceSave").click()]);
  await expect(page.locator("#resourcesTable .periodName")).toHaveText("Main show");

  // Switched off, the booking keeps its time and can be saved again
  await page.goto(`/project/?id=${one}`);
  await Promise.all([page.waitForEvent("load"), page.locator('label[for="useParentPeriods"]').click()]);
  expect(column(one, "projects_useParentPeriods")).toBe(0);
  await page.goto(`/project/?id=${one}#resources-view`);
  await page.reload();
  // Crew is handled on the Crew tab: on the Resources tab it's one line, its rows kept hidden
  await expect(page.locator("#resourcesCrew")).toContainText("1 booking");
  await page.locator(".editResourceButton").dispatchEvent("click");
  await expect(modal.getByText("Main show", { exact: true })).toBeVisible();
  await Promise.all([page.waitForEvent("load"), page.locator("#resourceSave").click()]);
  expect(dbQuery("SELECT s.projectsPeriods_id p, s.projectsResourcesPeriods_start s FROM projectsResourcesPeriods s JOIN projectsResources r USING (projectsResources_id) WHERE r.projects_id = ?", [one])).toEqual([{ p: main, s: "2037-03-01 10:00:00" }]);

  // On the main job, its own and its sub-jobs' periods by job
  await page.goto(`/project/?id=${parent}#resources-view`);
  await page.locator("#newResourceButton").click();
  await page.evaluate((type) => (window as any).jQuery("#resourceType").val(String(type)).trigger("change"), crewType);
  await expect(modal.locator(".resourcePeriodJob")).toContainText(["This job", "Foyer"]);
  await modal.getByText("Main show", { exact: true }).click();
  await modal.getByText("Party", { exact: true }).click();
  await page.screenshot({ path: `/tmp/w19d_shots/booking_parent_periods.png` });
  await Promise.all([page.waitForEvent("load"), page.locator("#resourceSave").click()]);
  await expect(page.locator("#resourcesTable .periodName")).toHaveText(["Main show", "Party"]);
  await expect(page.locator("#resourcesTable .resourceTime")).toHaveCount(2);
  expect(errors).toEqual([]);
});

test("the Crewmail has a section for each chosen sub-job", async ({ page, asA, tenants: { a, password } }) => {
  const { parent, one, two, tag } = await family(asA, a);
  await api(asA, a)("/api/projects/crewmail/fields.php", { projects_id: two, fields: [{ id: "", title: "Parking", body: `Behind the hall ${tag}` }] });
  const data = async (subJobs?: string) => (await api(asA, a)("/api/projects/crewmail/data.php", { projects_id: parent, ...(subJobs === undefined ? {} : { subJobs }) }));
  const all = await data();
  expect(all.sections.map((s: any) => s.projects_id)).toEqual([one, two]);
  expect(all.sections[1]).toMatchObject({ start: "2037-03-02 10:00:00", fields: [{ title: "Parking", body: `Behind the hall ${tag}` }] });
  expect((await data(String(two))).sections.map((s: any) => s.projects_id)).toEqual([two]);
  expect((await data("0")).sections).toEqual([]);

  await page.route(/cdnjs\.cloudflare\.com\/ajax\/libs\/pdfmake\//, (route) => route.fulfill({ contentType: "application/javascript", body: "" }));
  await open(page, a.users.full.email, password, `/project/?id=${parent}#crew-view`);
  const list = page.locator("#crewmailCard .cmSubList .cmSubJob");
  await expect(list).toHaveCount(2);
  await expect(page.locator("#crewmailCard .cmSubList .cmSubJob:checked")).toHaveCount(2);
  const text = await page.evaluate((d) => JSON.stringify((window as any).CrewmailPdf.docDefinition(d).content), all);
  expect(text).toContain(`Stage ${tag}`);
  expect(text).toContain(`Behind the hall ${tag}`);
  expect(text).toContain("02.03.2037 10:00");
});

test("upgrading works out again what main jobs have outstanding, and leaves sub-jobs on their own periods", async () => {
  const name = `${APP_ENV.DB_DATABASE}_subjobs`;
  const phinx = (args: string[]) => execFileSync(PHP_BINARY, ["vendor/bin/phinx", ...args, "-q"], { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV, DB_DATABASE: name } });
  dbQuery(`DROP DATABASE IF EXISTS ${name}`);
  dbQuery(`CREATE DATABASE ${name} CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci`);
  try {
    phinx(["migrate", "-t", "20261226110000"]);
    // Rows without their businesses: the check is only of the upgrade's own statements
    const insert = `$db = new PDO("mysql:host=" . getenv("DB_HOSTNAME") . ";port=" . getenv("DB_PORT") . ";dbname=" . getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
      $db->exec("SET FOREIGN_KEY_CHECKS = 0");
      $db->exec("INSERT INTO projectsTypes (projectsTypes_id, instances_id, projectsTypes_name, projectsTypes_config_finance) VALUES (1, 1, 'Job', 1)");
      $db->exec("INSERT INTO projects (projects_id, instances_id, projects_name, projects_manager, projectsTypes_id, projectsStatuses_id, projects_parent_project_id) VALUES (1, 1, 'Main', 1, 1, 1, NULL), (2, 1, 'Sub', 1, 1, 1, 1)");
      $cache = $db->prepare("INSERT INTO projectsFinanceCache (projects_id, projectsFinanceCache_timestamp, projectsFinanceCache_equipmentSubTotal, projectsFinanceCache_equiptmentDiscounts, projectsFinanceCache_salesTotal, projectsFinanceCache_staffTotal, projectsFinanceCache_externalHiresTotal, projectsFinanceCache_transportTotal, projectsFinanceCache_paymentsReceived, projectsFinanceCache_subJobsTotal, projectsFinanceCache_grandTotal) VALUES (?, NOW(), ?, 0, 0, 0, 0, 0, ?, ?, ?)");
      $cache->execute([1, 10000, 1000, 20000, 29000]);
      $cache->execute([2, 20000, 5000, 0, 15000]);`;
    execFileSync(PHP_BINARY, ["-r", insert], { env: { ...process.env, ...APP_ENV, DB_DATABASE: name } });
    phinx(["migrate"]);
    expect(dbQuery(`SELECT projects_id p, projectsFinanceCache_subJobsTotal s, projectsFinanceCache_grandTotal g FROM ${name}.projectsFinanceCache ORDER BY projects_id`).map((r: any) => [r.p, Number(r.s), Number(r.g)]))
      .toEqual([[1, 15000, 24000], [2, 0, 15000]]);
    expect(dbQuery(`SELECT projects_useParentPeriods u FROM ${name}.projects`).map((r: any) => r.u)).toEqual([0, 0]);
  } finally {
    dbQuery(`DROP DATABASE IF EXISTS ${name}`);
  }
});
