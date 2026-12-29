import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { assign, type Dates, newAsset, newProject } from "../projects";
import { dbQuery, expect, test, type Session, type Tenant } from "../tenants";

/** The material list of a job: booking by quantity, choosing assets, sections, free text, prices, and the stock it takes from other jobs */

const DATES: Dates = { start: "2036-03-02 09:00:00", end: "2036-03-04 18:00:00" };
const run = Date.now().toString(36).toUpperCase();

/** A type of its own with some assets, 10.00 a day, 2 kg */
function newType(t: Tenant, name: string, assets: number) {
  dbQuery("INSERT INTO assetTypes (assetTypes_name, assetCategories_id, manufacturers_id, instances_id, assetTypes_dayRate, assetTypes_weekRate, assetTypes_mass, assetTypes_value) VALUES (?, ?, ?, ?, 1000, 0, 2, 5000)", [`${name} ${run}`, t.categoryId, t.manufacturerId, t.instanceId]);
  const id = dbQuery<{ id: number }>("SELECT MAX(assetTypes_id) id FROM assetTypes WHERE assetTypes_name = ?", [`${name} ${run}`])[0].id;
  for (let i = 1; i <= assets; i++) dbQuery("INSERT INTO assets (assets_tag, assetTypes_id, instances_id) VALUES (?, ?, ?)", [`${name}-${run}-${i}`, id, t.instanceId]);
  return { id, assets: dbQuery<{ assets_id: number }>("SELECT assets_id FROM assets WHERE assetTypes_id = ? ORDER BY assets_id", [id]).map((row) => row.assets_id) };
}
const on = (session: Session, t: Tenant, project: number) => ({
  post: async (endpoint: string, params: Record<string, unknown> = {}) => (await session.api(`/api/projects/material/${endpoint}.php`, { instances_id: t.instanceId, projects_id: project, ...params } as any)).json,
  edit: async (...changes: Record<string, unknown>[]) => (await session.api("/api/projects/material/edit.php", { instances_id: t.instanceId, projects_id: project, changes: JSON.stringify(changes) })).json,
});
const lines = (project: number) =>
  dbQuery<any>("SELECT projectsLines_id id, assetTypes_id type, projectsLines_quantity + 0 quantity, projectsLines_parent parent, projectsSections_id section, projectsLines_customPrice price, projectsLines_discount discount FROM projectsLines WHERE projects_id = ? AND projectsLines_deleted = 0 ORDER BY projectsLines_rank, projectsLines_id", [project]).map((row) => ({ ...row, quantity: Number(row.quantity) }));
const chosen = (line: number) => dbQuery<{ assets_id: number }>("SELECT assets_id FROM assetsAssignments WHERE projectsLines_id = ? AND assetsAssignments_deleted = 0 ORDER BY assets_id", [line]).map((row) => row.assets_id);
/** The stored totals, which lists and statistics read: [before discount, after discount, mass, value] */
const totals = (project: number) => {
  const row = dbQuery<any>("SELECT * FROM projectsFinanceCache WHERE projects_id = ? ORDER BY projectsFinanceCache_id DESC LIMIT 1", [project])[0];
  return [row.projectsFinanceCache_equipmentSubTotal, row.projectsFinanceCache_equiptmentTotal, row.projectsFinanceCache_mass, row.projectsFinanceCache_value].map(Number);
};
const status = (t: Tenant, effect: string) => {
  dbQuery("INSERT INTO projectsStatuses (instances_id, projectsStatuses_name, projectsStatuses_description, projectsStatuses_foregroundColour, projectsStatuses_backgroundColour, projectsStatuses_rank, projectsStatuses_assetsReleased, projectsStatuses_stockEffect, projectsStatuses_deleted) VALUES (?, ?, '', '#000000', '#ffffff', 90, 0, ?, 0)", [t.instanceId, `${effect} ${run}`, effect]);
  return dbQuery<{ id: number }>("SELECT MAX(projectsStatuses_id) id FROM projectsStatuses WHERE projectsStatuses_name = ?", [`${effect} ${run}`])[0].id;
};
const setStatus = async (session: Session, t: Tenant, project: number, statusId: number, confirmed = 0) =>
  (await session.api("/api/projects/changeStatus.php", { instances_id: t.instanceId, projects_id: project, projectsStatuses_id: statusId, confirmed })).json.response;

test("booking a quantity makes one line, more of it goes on the same line, and a shortage is told but allowed", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Cable", 3);
  const job = on(asA, a, await newProject(asA, a, a.users.full.id, DATES));
  const project = dbQuery<{ id: number }>("SELECT MAX(projects_id) id FROM projects WHERE instances_id = ?", [a.instanceId])[0].id;
  const first = await job.post("add", { assetTypes_id: type.id, quantity: 2 });
  expect(first).toMatchObject({ result: true, response: { short: [] } });
  // 3 days x 10.00 x 2
  expect(totals(project)).toEqual([6000, 6000, 4, 10000]);
  const second = await job.post("add", { assetTypes_id: type.id, quantity: 3 });
  expect(second.response.lines).toEqual(first.response.lines);
  expect(second.response.short).toEqual([{ id: first.response.lines[0], short: 2 }]);
  expect(lines(project)).toMatchObject([{ type: type.id, quantity: 5 }]);
  expect(totals(project)).toEqual([15000, 15000, 10, 25000]);
  const page = (await asA.page(`/project/?id=${project}`)).body;
  expect(page).toContain("2 short");

  for (const bad of [{ quantity: 0 }, { quantity: -1 }, { quantity: "x" }, { quantity: 10001 }, { quantity: "1.5" }]) expect(await job.post("add", { assetTypes_id: type.id, ...bad }), JSON.stringify(bad)).toMatchObject({ result: false });
  expect(lines(project)[0].quantity).toBe(5);
});

test("a business can refuse overbooking, for adding, higher quantities, dates and statuses", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Desk", 2);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const other = await newProject(asA, a, a.users.full.id, { start: "2036-04-02 09:00:00", end: "2036-04-04 18:00:00" });
  const book = status(a, "book");
  for (const id of [project, other]) expect(await setStatus(asA, a, id, book)).toMatchObject({ changed: true });
  const job = on(asA, a, project);
  dbQuery("UPDATE instances SET instances_blockOverbooking = 1 WHERE instances_id = ?", [a.instanceId]);
  try {
    expect((await job.post("add", { assetTypes_id: type.id, quantity: 3 })).error.message).toContain("1x Desk");
    expect(lines(project)).toEqual([]);
    const line = (await job.post("add", { assetTypes_id: type.id, quantity: 2 })).response.lines[0];
    expect(await job.edit({ id: line, quantity: 3 })).toMatchObject({ result: false });
    expect(lines(project)[0].quantity).toBe(2);
    await on(asA, a, other).post("add", { assetTypes_id: type.id, quantity: 1 });
    const move = { instances_id: a.instanceId, projects_id: other, projects_dates_deliver_start: "2036-03-03 09:00:00", projects_dates_deliver_end: "2036-03-05 09:00:00" };
    expect((await asA.api("/api/projects/changeProjectDeliverDates.php", { ...move, confirmed: 1 })).json.response).toMatchObject({ changed: false, blocked: true });
    dbQuery("UPDATE instances SET instances_blockOverbooking = 0 WHERE instances_id = ?", [a.instanceId]);
    // Allowed: asks first, names what is short, and goes ahead once confirmed
    const asked = (await asA.api("/api/projects/changeProjectDeliverDates.php", move)).json.response;
    expect(asked).toMatchObject({ changed: false, blocked: false });
    expect(asked.problems.join()).toContain("1x");
    expect(dbQuery<any>("SELECT projects_dates_deliver_start d FROM projects WHERE projects_id = ?", [other])[0].d).toContain("2036-04-02");
    expect((await asA.api("/api/projects/changeProjectDeliverDates.php", { ...move, confirmed: 1 })).json.response).toMatchObject({ changed: true });
  } finally {
    dbQuery("UPDATE instances SET instances_blockOverbooking = 0 WHERE instances_id = ?", [a.instanceId]);
  }
});

test("a job booked first takes stock from one booked later, and says so", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Case", 3);
  const book = status(a, "book");
  const first = await newProject(asA, a, a.users.full.id, DATES), later = await newProject(asA, a, a.users.full.id, DATES);
  for (const [id, when] of [[first, "2036-01-01 10:00:00"], [later, "2036-01-02 10:00:00"]] as const) {
    await setStatus(asA, a, id, book);
    dbQuery("UPDATE projects SET projects_booked = ? WHERE projects_id = ?", [when, id]);
  }
  expect(await on(asA, a, later).post("add", { assetTypes_id: type.id, quantity: 3 })).toMatchObject({ response: { short: [], othersShort: 0 } });
  dbQuery("UPDATE instances SET instances_blockOverbooking = 1 WHERE instances_id = ?", [a.instanceId]);
  try {
    expect(await on(asA, a, first).post("add", { assetTypes_id: type.id, quantity: 2 })).toMatchObject({ result: false });
  } finally {
    dbQuery("UPDATE instances SET instances_blockOverbooking = 0 WHERE instances_id = ?", [a.instanceId]);
  }
  expect(await on(asA, a, first).post("add", { assetTypes_id: type.id, quantity: 2 })).toMatchObject({ result: true, response: { short: [], othersShort: 2 } });
  expect((await asA.page(`/project/?id=${first}`)).body).toContain("Others 2 short");
  expect((await asA.page(`/project/?id=${later}`)).body).toContain("2 short");
});

test("assets are chosen, swapped and released on their line, and one asset is never on two booked jobs at once", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Mixer", 3);
  const otherType = newType(a, "Stand", 1);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const rival = await newProject(asA, a, a.users.full.id, DATES);
  const book = status(a, "book");
  for (const id of [project, rival]) await setStatus(asA, a, id, book);
  const job = on(asA, a, project);
  const line = (await job.post("add", { assetTypes_id: type.id, quantity: 2 })).response.lines[0];
  expect(await job.post("setUnits", { projectsLines_id: line, choose: [type.assets[0]] })).toMatchObject({ result: true });
  expect(chosen(line)).toEqual([type.assets[0]]);
  expect(await job.post("setUnits", { projectsLines_id: line, choose: [otherType.assets[0]] })).toMatchObject({ result: false });
  expect(await job.post("setUnits", { projectsLines_id: line, choose: [type.assets[1], type.assets[2]] }), "more than the line books").toMatchObject({ result: false });
  // Taken by this job, so neither bookable nor choosable on the rival
  expect((await assign(asA, a, rival, type.assets[0])).json).toMatchObject({ result: false });
  const units = (await job.post("units", { projectsLines_id: line })).response;
  expect(units.quantity).toBe(2);
  expect(units.units.map((unit: any) => [unit.assets_id, unit.reason, !!unit.assetsAssignments_id])).toEqual([[type.assets[0], null, true], [type.assets[1], null, false], [type.assets[2], null, false]]);
  const assignment = units.units[0].assetsAssignments_id;
  expect(await job.post("swapUnit", { assetsAssignments_id: assignment, assets_id: type.assets[2] })).toMatchObject({ result: true });
  expect(chosen(line)).toEqual([type.assets[2]]);
  expect((await assign(asA, a, rival, type.assets[0])).json).toMatchObject({ result: true });

  // Lowering the quantity lets go of assets still on the shelf, but not of packed ones
  dbQuery("UPDATE assetsAssignments SET assetsAssignmentsStatus_id = (SELECT assetsAssignmentsStatus_id FROM assetsAssignmentsStatus WHERE instances_id = ? AND assetsAssignmentsStatus_step = 'prepared' AND assetsAssignmentsStatus_deleted = 0 LIMIT 1) WHERE projectsLines_id = ? AND assetsAssignments_deleted = 0", [a.instanceId, line]);
  const packed = dbQuery<any>("SELECT assetsAssignmentsStatus_id s FROM assetsAssignments WHERE projectsLines_id = ? AND assetsAssignments_deleted = 0", [line])[0].s;
  await job.post("setUnits", { projectsLines_id: line, choose: [type.assets[1]] });
  expect(await job.edit({ id: line, quantity: 1 })).toMatchObject({ result: true });
  expect(chosen(line)).toEqual(packed ? [type.assets[2]] : [expect.any(Number)]);
  expect(await job.post("remove", { projectsLines_id: [line] })).toMatchObject({ result: true });
  expect(chosen(line)).toEqual([]);
  expect(totals(project)).toEqual([0, 0, 0, 0]);
});

test("what comes with a type is booked under it, follows its quantity and goes with it", async ({ asA, tenants: { a } }) => {
  const light = newType(a, "Light", 10), clamp = newType(a, "Clamp", 30), bolt = newType(a, "Bolt", 60);
  for (const [from, to, quantity] of [[light.id, clamp.id, 2], [clamp.id, bolt.id, 1], [bolt.id, light.id, 1]]) // The last one would go round forever
    dbQuery("INSERT INTO assetTypesLinkedTypes (instances_id, assetTypes_id, linkedAssetTypes_id, assetTypesLinkedTypes_quantity) VALUES (?, ?, ?, ?)", [a.instanceId, from, to, quantity]);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const job = on(asA, a, project);
  const line = (await job.post("add", { assetTypes_id: light.id, quantity: 4 })).response.lines[0];
  expect(lines(project)).toMatchObject([{ type: light.id, quantity: 4, parent: null }, { type: clamp.id, quantity: 8, parent: line }, { type: bolt.id, quantity: 8 }]);
  await job.post("add", { assetTypes_id: light.id, quantity: 1 });
  expect(lines(project).map((l) => l.quantity)).toEqual([5, 10, 10]);
  await job.edit({ id: line, quantity: 2 });
  expect(lines(project).map((l) => l.quantity)).toEqual([2, 4, 4]);
  await job.post("remove", { projectsLines_id: [line] });
  expect(lines(project)).toEqual([]);
});

test("free text, sections, prices and discounts", async ({ asA, tenants: { a, b } }) => {
  const type = newType(a, "Screen", 5);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const job = on(asA, a, project);
  const section = (await job.post("saveSection", { name: "Stage left" })).response.section;
  const second = (await job.post("saveSection", { name: "Stage right" })).response.section;
  // 2.5 x 49.99 = 124.975 -> 124.98, less 12.5% = 109.3575 -> 109.36; 3.2 kg each
  const text = (await job.post("addText", { name: "Rigging", quantity: "2,5", customPrice: "49.99", discount: "12.5", mass: "3.2", projectsSections_id: section })).response.line;
  expect(totals(project)).toEqual([12498, 10936, 8, 0]);
  const line = (await job.post("add", { assetTypes_id: type.id, quantity: 3, projectsSections_id: section })).response.lines[0];
  // 3 days x 10.00 less 33.33% = 20.001 -> 20.00 each
  expect(await job.edit({ id: line, discount: "33.33" })).toMatchObject({ result: true });
  expect(totals(project)).toEqual([12498 + 9000, 10936 + 6000, 14, 15000]);
  expect(await job.edit({ id: line, customPrice: "0", discount: "" }), "free of charge is a price, not 'no price'").toMatchObject({ result: true });
  expect(totals(project)).toEqual([12498, 10936, 14, 15000]);
  expect(await job.edit({ id: line, customPrice: "" })).toMatchObject({ result: true });
  expect(totals(project)[0]).toBe(12498 + 9000);

  expect(await job.post("move", { projectsLines_id: [line], projectsSections_id: second })).toMatchObject({ result: true });
  await job.post("sortSections", { order: [second, section] });
  expect(dbQuery<any>("SELECT projectsSections_id id FROM projectsSections WHERE projects_id = ? ORDER BY projectsSections_rank", [project]).map((s) => s.id)).toEqual([second, section]);
  await job.post("deleteSection", { projectsSections_id: section });
  expect(lines(project)).toMatchObject([{ id: text, section: null }, { id: line, section: second }]);

  // All changes of one save, or none
  expect(await job.edit({ id: line, quantity: 4 }, { id: text, discount: "101" })).toMatchObject({ result: false });
  for (const bad of [{ quantity: "1.5" }, { quantity: "0" }, { quantity: "" }, { customPrice: "abc" }, { discount: "-1" }, { comment: "x".repeat(501) }]) expect(await job.edit({ id: line, ...bad }), JSON.stringify(bad)).toMatchObject({ result: false });
  expect(lines(project)[1].quantity).toBe(3);

  // Lines and sections of another job are out of reach, also in another business
  const foreign = on(asA, a, await newProject(asA, a, a.users.full.id, DATES));
  expect(await foreign.edit({ id: line, comment: "x" })).toMatchObject({ result: false });
  expect(await foreign.post("remove", { projectsLines_id: [line] })).toMatchObject({ result: false });
  expect(await foreign.post("addText", { name: "x", projectsSections_id: second })).toMatchObject({ result: false });
  expect((await on(asA, a, b.projectId).post("addText", { name: "x" })) ?? { result: false }).toMatchObject({ result: false });
  expect(await job.post("add", { assetTypes_id: b.assetTypeId, quantity: 1 })).toMatchObject({ result: false });
  expect(await job.post("add", { assets_id: [b.spareAssetId] })).toMatchObject({ result: false });
  expect(await job.post("copy", { from: b.projectId })).toMatchObject({ result: false });
});

test("a duplicated job gets the material, without the chosen assets", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Amp", 4);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const job = on(asA, a, project);
  const section = (await job.post("saveSection", { name: "FOH" })).response.section;
  await job.post("add", { assets_id: type.assets.slice(0, 2), projectsSections_id: section });
  await job.post("addText", { name: "Truss", customPrice: "20" });
  const copy = (await asA.api("/api/projects/clone.php", { instances_id: a.instanceId, projects_id: project, projects_name: `Copy ${run}`, newStart: "2036-06-01 09:00:00" })).json.response;
  expect(copy).toMatchObject({ linesCopied: 2, short: 0, materialError: null });
  const copied = lines(copy.projects_id);
  expect(copied).toMatchObject([{ type: type.id, quantity: 2 }, { type: null, quantity: 1, price: 2000 }]);
  expect(copied[0].section).not.toBe(section);
  expect(chosen(copied[0].id)).toEqual([]);
  expect(totals(copy.projects_id)).toEqual(totals(project));
});

test("the list in the browser: adding, typing, choosing and the filter", async ({ page, tenants: { a, password }, asA }) => {
  const type = newType(a, "Lamp", 3);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await page.goto(`/project/?id=${project}#assets-view`);
  await page.locator('#nav-bar a[href="#assets-view"]').click();

  await page.getByRole("button", { name: "Section" }).click();
  await page.locator(".bootbox-input-text").fill("Stage");
  await page.locator(".bootbox-accept").click();
  await expect(page.locator(".materialSectionName")).toHaveText("Stage");

  // By name, with the number that is free
  await page.locator("#materialAddTo").selectOption({ label: "Stage" });
  await page.locator("#materialAddSearch").fill(`lamp ${run}`);
  await expect(page.locator("#materialAddResults .dropdown-item.active")).toContainText("3 of 3 free");
  await page.locator("#materialAddSearch").press("Enter");
  // Picking it asks how many first, in the section chosen above
  await expect(page.locator("#materialPickQuantity")).toBeFocused();
  await expect(page.locator(".materialLine")).toHaveCount(0);
  await expect(page.locator("#materialPickSection option:checked")).toHaveText("Stage");
  await page.locator("#materialPickQuantity").fill("2");
  await page.locator("#materialPickQuantity").press("Enter");
  const line = page.locator(".materialLine").first();
  await expect(line).toContainText(`Lamp ${run}`);
  await expect(line.locator('[data-field="quantity"]')).toHaveValue("2");
  // A scanner types the tag and presses Enter at once: this asset goes on the line
  await page.locator("#materialAddSearch").fill(`Lamp-${run}-1`);
  await page.locator("#materialAddSearch").press("Enter");
  await expect(line.locator('[data-field="quantity"]')).toHaveValue("3");
  await expect(line.locator(".materialToggle")).toHaveText("1 of 3");

  // Fields save on their own; a wrong value isn't sent
  await line.locator('[data-field="discount"]').fill("150");
  await line.locator('[data-field="discount"]').press("Enter");
  await expect(line.locator('[data-field="discount"]')).toHaveClass(/is-invalid/);
  await expect(line.locator('[data-field="discount"]')).toHaveValue("");
  await line.locator('[data-field="discount"]').fill("50");
  await line.locator('[data-field="comment"]').fill("<b>front</b>");
  await line.locator('[data-field="quantity"]').fill("4");
  await line.locator('[data-field="quantity"]').press("Tab");
  await expect(page.locator(".materialLine .materialShort")).toHaveText("1 short");
  await expect(page.locator(".materialLine .materialDiscountPrice")).toContainText("60.00");
  await expect(page.locator('.materialLine [data-field="comment"]')).toHaveValue("<b>front</b>");

  await page.locator(".materialChoose").click();
  await expect(page.locator("#materialUnitCount")).toHaveText("1 of 4 chosen");
  await page.locator("#materialUnitFind").fill(`Lamp-${run}-2`);
  await page.locator("#materialUnitFind").press("Enter");
  await expect(page.locator("#materialUnitCount")).toHaveText("2 of 4 chosen");
  await page.locator(".bootbox .btn-primary").click();
  await expect(page.locator(".materialToggle")).toHaveText("2 of 4");
  await page.locator(".materialToggle").click();
  await expect(page.locator(".materialUnit:visible")).toHaveCount(2);

  await page.locator("#materialTabTotal").click();
  await expect(page.locator(".materialTileValue").first()).toHaveText("4");
  await page.locator(".materialTotalsCategory").click();
  await expect(page.locator(".materialTotalsType:visible")).toContainText(`Lamp ${run}`);
  await page.screenshot({ path: "/tmp/ui_total.png", fullPage: true });
  await page.locator("#materialTabList").click();
  await page.screenshot({ path: "/tmp/ui_list.png", fullPage: true });

  await line.locator(".materialLineCheck").check();
  await page.locator("#materialRemove").click();
  await page.locator(".bootbox-accept").click();
  await expect(page.locator(".materialLine")).toHaveCount(0);
  expect(lines(project)).toEqual([]);
  expect(errors).toEqual([]);
});
