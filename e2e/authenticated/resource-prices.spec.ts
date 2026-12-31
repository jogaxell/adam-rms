import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { auditOpen, summarise } from "../contrast";
import { login } from "../fixtures";
import { newProject, type Dates } from "../projects";
import { dbQuery, expect, formData, test, type Session, type Tenant } from "../tenants";

/**
 * Feedback round 7: priced resources (flat, per hour, per day, per km) in a job's totals, Finance tab and invoice; the
 * Resources tab with crew as one group; and sub-jobs shown as paid when the main job's payments cover them.
 */

const DATES: Dates = { start: "2037-09-01 08:00:00", end: "2037-09-03 20:00:00" };
const run = Date.now().toString(36).toUpperCase();

const api = (session: Session, t: Tenant) => async (endpoint: string, params: Record<string, unknown>) =>
  (await session.api(endpoint, { instances_id: t.instanceId, ...params } as any)).json;
async function done(response: Promise<any>, what: string) {
  const json = await response;
  expect(json, what).toMatchObject({ result: true });
  return json.response;
}
const typeId = (t: Tenant, kind: string) => dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = ? AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank, resourceTypes_id LIMIT 1", [t.instanceId, kind])[0].id;
const cache = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM projectsFinanceCache WHERE projects_id = ? ORDER BY projectsFinanceCache_timestamp DESC, projectsFinanceCache_id DESC LIMIT 1", [id])[0];
const money = async (session: Session, t: Tenant, id: number) => (await session.api("/api/projects/data.php", { instances_id: t.instanceId, id })).json.response.FINANCIALS.payments;

/** The totals rows of a document, by their label */
async function totals(session: Session, query: string) {
  const body = (await session.page(`/project/projectInvoice.php?${query}`)).body;
  const source = body.slice(body.indexOf("var docDefinition = ") + "var docDefinition = ".length, body.indexOf("// Safari cancels"));
  const doc = new Function(`return ${source.trim().replace(/;$/, "")}`)();
  const amounts: Record<string, string> = {};
  const walk = (node: any) => {
    if (Array.isArray(node)) {
      if (node.length === 2 && typeof node[0]?.text === "string" && node[1]?.style?.alignment === "right") amounts[node[0].text] = node[1].text;
      node.forEach(walk);
    } else if (node && typeof node === "object") Object.values(node).forEach(walk);
  };
  walk(doc.content);
  return amounts;
}
async function open(page: Page, email: string, password: string, url: string) {
  await blockOtherSites(page.context());
  await login(page, email, password);
  await page.goto(url);
}
async function contrast(page: Page, userId: number, url: string, name: string, root: string) {
  try {
    for (const dark of [1, 0]) {
      dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, userId]);
      await page.goto(url);
      await page.reload(); // A change of only the #tab doesn't load the page again
      await expect(page.locator(root)).toBeVisible();
      const findings = await auditOpen(page, name, dark ? "dark" : "light", root);
      expect.soft(summarise(findings)).toEqual([]);
    }
  } finally {
    dbQuery("UPDATE users SET users_dark_mode = 0 WHERE users_userid = ?", [userId]);
  }
}

test("vehicles, appointments and deliveries can be priced, and are part of the totals, Finance tab and invoice", async ({ page, asA, tenants: { a, b, password } }) => {
  const call = api(asA, a);
  await asA.page(`/instances/resourceTypes.php`); // A business gets its resource types when first looked at
  const [appointment, vehicleType, delivery, crew] = ["appointment", "vehicle", "delivery", "crew"].map((kind) => typeId(a, kind));
  const before = dbQuery<Record<string, any>>("SELECT * FROM resourceTypes WHERE resourceTypes_id IN (?, ?, ?)", [appointment, vehicleType, delivery]);
  const typeRow = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM resourceTypes WHERE resourceTypes_id = ?", [id])[0];
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const save = (extra: Record<string, unknown>) => call("/api/projects/resources/save.php", { projects_id: project, projectsResources_start: "2037-09-01T10:00", projectsResources_end: "2037-09-01T11:30", ...extra });
  try {
    const type = (id: number, kind: string, extra: Record<string, unknown>) => call("/api/resourceTypes/save.php", { resourceTypes_id: id, resourceTypes_name: typeRow(id).resourceTypes_name, resourceTypes_kind: kind, ...extra });
    await done(type(appointment, "appointment", { resourceTypes_priceMethod: "hour", resourceTypes_rate: "45" }), "appointment per hour");
    await done(type(vehicleType, "vehicle", { resourceTypes_priceMethod: "km" }), "vehicles per km");
    await done(type(delivery, "delivery", { resourceTypes_priceMethod: "none" }), "delivery without a price");
    expect(typeRow(appointment)).toMatchObject({ resourceTypes_priceMethod: "hour", resourceTypes_rate: 4500 });
    expect((await type(appointment, "appointment", { resourceTypes_priceMethod: "km" })).result && typeRow(appointment).resourceTypes_priceMethod === "km").toBeFalsy();
    // Not another business's type
    await asA.page(`/instances/resourceTypes.php`);
    dbQuery("INSERT INTO resourceTypes (instances_id, resourceTypes_name, resourceTypes_kind, resourceTypes_rank) VALUES (?, ?, 'appointment', 99)", [b.instanceId, `Theirs ${run}`]);
    const theirs = dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE resourceTypes_name = ?", [`Theirs ${run}`])[0].id;
    expect((await call("/api/resourceTypes/save.php", { resourceTypes_id: theirs, resourceTypes_name: "Taken", resourceTypes_kind: "appointment", resourceTypes_priceMethod: "flat", resourceTypes_rate: "1" })).result).toBe(false);
    expect(typeRow(theirs)).toMatchObject({ resourceTypes_name: `Theirs ${run}`, resourceTypes_priceMethod: "none" });
    dbQuery("DELETE FROM resourceTypes WHERE resourceTypes_id = ?", [theirs]);

    const van = (await done(call("/api/vehicles/save.php", { vehicles_name: `Priced van ${run}` }), "vehicle")).vehicles_id;
    dbQuery("UPDATE vehicles SET vehicles_pricePerKm = 90 WHERE vehicles_id = ?", [van]);
    const visit = (await done(save({ resourceTypes_id: appointment, projectsResources_title: `Visit ${run}`, projectsResources_link: "https://example.com/meet" }), "the type's price")).projectsResources_id;
    const drive = (await done(save({ resourceTypes_id: vehicleType, vehicles_id: van, projectsResources_km: "84" }), "the vehicle's price per km")).projectsResources_id;
    const brought = (await done(save({ resourceTypes_id: delivery, projectsResources_priceMethod: "flat", projectsResources_rate: "60" }), "own price")).projectsResources_id;
    const row = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM projectsResources WHERE projectsResources_id = ?", [id])[0];
    expect(row(visit)).toMatchObject({ projectsResources_priceMethod: "hour", projectsResources_rate: 4500, projectsResources_link: "https://example.com/meet" });
    expect(row(drive)).toMatchObject({ projectsResources_priceMethod: "km", projectsResources_rate: 90 });
    for (const bad of [
      { resourceTypes_id: appointment, projectsResources_priceMethod: "km" },
      { resourceTypes_id: delivery, projectsResources_priceMethod: "flat" },
      { resourceTypes_id: delivery, projectsResources_priceMethod: "flat", projectsResources_rate: "-1" },
      { resourceTypes_id: delivery, projectsResources_priceMethod: "yearly", projectsResources_rate: "1" },
    ]) expect((await save(bad)).result, JSON.stringify(bad)).toBe(false);

    const sum = await money(asA, a, project);
    expect(sum.services.total.amount).toBe("12750"); // 1.5 h x 45 + 60
    expect(sum.transport.total.amount).toBe("7560"); // 84 km x 0.90
    expect(sum.total.amount).toBe("20310");
    expect(cache(project)).toMatchObject({ projectsFinanceCache_servicesTotal: 12750, projectsFinanceCache_grandTotal: 20310 });
    expect(await totals(asA, `id=${project}&type=invoice&finance=1&prices=1&transport=1`)).toMatchObject({ Transport: "£75.60", Services: "£127.50", "Grand Total Outstanding": "£203.10" });

    // A cancelled booking costs nothing, and a duplicate keeps the prices
    await done(save({ projectsResources_id: brought, resourceTypes_id: delivery, projectsResources_status: "cancelled" }), "cancelling");
    expect(cache(project).projectsFinanceCache_servicesTotal).toBe(6750);
    const clone = await done(call("/api/projects/clone.php", { projects_id: project, projects_name: `Priced copy ${run}`, copyResources: 1 }), "duplicating");
    expect(dbQuery<{ n: number }>("SELECT COUNT(*) n FROM projectsResources WHERE projects_id = ? AND projectsResources_rate IN (4500, 90)", [clone.projects_id])[0].n).toBe(2);

    await done(call("/api/projects/resources/save.php", { projects_id: project, resourceTypes_id: crew, projectsResources_start: "2037-09-01T08:00", projectsResources_end: "2037-09-01T18:00", projectsResources_quantity: 2, crewRoles_id: "" }), "crew");
    await open(page, a.users.full.email, password, `/project/?id=${project}#resources-view`);
    // Crew is one line with a link to the Crew tab
    const summary = page.locator("#resourcesCrew");
    await expect(summary).toContainText("1 booking");
    await expect(summary).toContainText("0 of 2 places filled");
    await expect(page.locator("#resourcesTable tbody tr:visible")).toHaveCount(3);
    await expect(page.locator("#resourcesCard .resourceCharge").filter({ hasText: "£75.60" })).toContainText("84 km");
    await expect(page.locator('.resourceLink a[href="https://example.com/meet"]')).toBeVisible();
    await contrast(page, a.users.full.id, `/project/?id=${project}#resources-view`, "resources", "#resources-view");
    await summary.locator(".resourcesCrewLink").click();
    await expect(page.locator("#crew-view")).toBeVisible();

    await page.goto(`/project/?id=${project}#payments-view`);
    await expect(page.locator("#financeServicesTotal")).toHaveText("£67.50");
    await expect(page.locator("#servicesCard")).toContainText(`Visit ${run}`);
    await contrast(page, a.users.full.id, `/project/?id=${project}#payments-view`, "finance with services", "#payments-view");
  } finally {
    for (const type of before) dbQuery("UPDATE resourceTypes SET resourceTypes_priceMethod = ?, resourceTypes_rate = ? WHERE resourceTypes_id = ?", [type.resourceTypes_priceMethod, type.resourceTypes_rate, type.resourceTypes_id]);
  }
});

test("what the main job is paid beyond its own total shows as paid on its sub-jobs, without counting twice", async ({ page, asA, tenants: { a, password } }) => {
  const call = api(asA, a);
  const parent = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("INSERT INTO clients (instances_id, clients_name) VALUES (?, ?)", [a.instanceId, `Family payer ${run}`]);
  const client = dbQuery<{ id: number }>("SELECT MAX(clients_id) id FROM clients WHERE clients_name = ?", [`Family payer ${run}`])[0].id;
  const sub = async (day: string) => {
    const id = (await done(call("/api/projects/new.php", { projects_name: `Part ${day} ${run}`, projects_manager: a.users.full.id, projectsType_id: a.projectTypeId, projects_parent_project_id: parent }), "sub-job")).projects_id as number;
    await done(call("/api/projects/changeProjectDeliverDates.php", { projects_id: id, projects_dates_deliver_start: `2037-09-${day} 10:00:00`, projects_dates_deliver_end: `2037-09-${day} 23:00:00` }), "dates");
    return id;
  };
  const later = await sub("02"), earlier = await sub("01");
  for (const [id, price] of [[parent, "100"], [earlier, "50"], [later, "70"]] as const) {
    await done(call("/api/projects/changeClient.php", { projects_id: id, clients_id: client }), "client");
    await done(call("/api/projects/material/addText.php", { projects_id: id, name: "Kit", quantity: "1", customPrice: price }), "line");
  }
  const pay = (id: number, amount: string) => done(call("/api/projects/newPayment.php", { formData: formData({ projects_id: id, payments_amount: amount, payments_type: 1, payments_date: "2037-09-01" }) }), "payment");
  await pay(parent, "180.00");

  // The earlier sub-job first, then the rest on the next; each job's outstanding amount counts once
  expect((await money(asA, a, parent)).total.amount).toBe("4000");
  expect(await money(asA, a, earlier)).toMatchObject({ total: { amount: "0" }, viaParent: { total: { amount: "5000" }, parent: { projects_id: parent } } });
  expect(await money(asA, a, later)).toMatchObject({ total: { amount: "4000" }, viaParent: { total: { amount: "3000" } } });
  const own = (id: number) => Number(cache(id).projectsFinanceCache_grandTotal) - Number(cache(id).projectsFinanceCache_subJobsTotal);
  expect([parent, earlier, later].map(own)).toEqual([0, 0, 4000]);
  expect((await asA.page(`/clients.php?future&q=${encodeURIComponent(`Family payer ${run}`)}`)).body).toContain("£40.00");
  expect(await totals(asA, `id=${later}&type=invoice&finance=1&prices=1`)).toMatchObject({ "Paid via main job": "-£30.00", "Grand Total Outstanding": "£40.00" });

  await open(page, a.users.full.email, password, `/project/?id=${later}#payments-view`);
  await expect(page.locator("#financeViaParent")).toContainText("Paid via main job");
  await expect(page.locator("#financeViaParent")).toContainText(/.£30\.00/);
  await contrast(page, a.users.full.id, `/project/?id=${later}#payments-view`, "sub-job paid via main job", "#payments-view");
  await page.goto(`/project/?id=${parent}#payments-view`);
  await expect(page.locator(".subJobViaParent")).toHaveText([/£50.00 paid via this job/, /£30.00 paid via this job/]);
  await expect(page.locator("#financeOutstandingTotal")).toHaveText("£40.00");

  // What is paid on a sub-job itself leaves more for the next; without the main job's payment nothing is passed on
  await pay(earlier, "20.00");
  expect((await money(asA, a, earlier)).viaParent.total.amount).toBe("3000");
  expect((await money(asA, a, later)).viaParent.total.amount).toBe("5000");
  expect((await money(asA, a, parent)).total.amount).toBe("2000");
  const payment = dbQuery<{ id: number }>("SELECT payments_id id FROM payments WHERE projects_id = ? AND payments_deleted = 0", [parent])[0].id;
  await done(call("/api/projects/deletePayment.php", { payments_id: payment }), "deleting");
  for (const id of [earlier, later]) expect(Number(cache(id).projectsFinanceCache_allocated)).toBe(0);
  expect((await money(asA, a, parent)).total.amount).toBe("20000");
});

test("the overview's Schedule lists each period once, with what is booked for it", async ({ page, asA, tenants: { a, password } }) => {
  const call = api(asA, a);
  await asA.page(`/instances/resourceTypes.php`);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const periods = (await done(call("/api/projects/crewmail/periods.php", { projects_id: project, periods: [{ name: "Load-in", start: "2037-09-01 08:00", end: "2037-09-01 12:00" }] }), "period")).periods;
  await done(call("/api/projects/resources/save.php", { projects_id: project, resourceTypes_id: typeId(a, "crew"), projectsResources_quantity: 2, crewRoles_id: "", periods: String(periods[0].projectsPeriods_id) }), "crew");
  await done(call("/api/projects/resources/save.php", { projects_id: project, resourceTypes_id: typeId(a, "vehicle"), periods: String(periods[0].projectsPeriods_id) }), "vehicle");

  await open(page, a.users.full.email, password, `/project/?id=${project}`);
  const schedule = page.locator("#jobSchedule");
  await expect(schedule.locator("#periodsTable tbody tr")).toHaveCount(1);
  await expect(schedule.locator("#periodsTable .periodBookings")).toHaveText("2 crew · 1 vehicle");
  // In the period's row, level with its name and times
  const row = schedule.locator("#periodsTable tbody tr");
  const middle = async (selector: string) => { const box = (await row.locator(selector).first().boundingBox())!; return box.y + box.height / 2; };
  expect(Math.abs((await middle(".periodBookings")) - (await middle(".periodName-input")))).toBeLessThan(3);
  // On a phone the name and the counts share a line without overlapping
  await page.setViewportSize({ width: 390, height: 844 });
  expect(Math.abs((await middle(".periodBookings")) - (await middle(".periodName-input")))).toBeLessThan(3);
  const name = (await row.locator(".periodName-input").boundingBox())!, counts = (await row.locator(".periodBookings").boundingBox())!;
  expect(counts.x).toBeGreaterThanOrEqual(name.x + name.width);
  await page.setViewportSize({ width: 1280, height: 720 });
  await contrast(page, a.users.full.id, `/project/?id=${project}`, "overview schedule", "#jobSchedule");
});
