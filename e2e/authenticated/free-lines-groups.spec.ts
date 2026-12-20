import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { assign, documentSummary, type Dates, expectFinances, type Finances, newAsset, newProject } from "../projects";
import { dbQuery, expect, test, type Session, type Tenant } from "../tenants";

/**
 * Free text lines and booking groups in a project's material list (fork), like easyjob: a line with its own amount,
 * unit price, discount, comment and mass that counts towards the equipment totals, and the project's own groups
 * that assets and lines are sorted into - on the project page, in the running totals, on documents and when
 * duplicating.
 */

const DATES: Dates = { start: "2037-03-02 09:00:00", end: "2037-03-04 18:00:00" };
const run = Date.now().toString(36).toUpperCase();
const call = (session: Session, t: Tenant) => (endpoint: string, params: Parameters<Session["api"]>[1]) => session.api(endpoint, { instances_id: t.instanceId, ...params });
async function ok(response: Promise<{ json: any }>, what: string) {
  const json = (await response).json;
  expect(json, what).toMatchObject({ result: true });
  return json;
}
async function worked(session: Session, t: Tenant, projectId: number): Promise<Finances> {
  const f = (await call(session, t)("/api/projects/data.php", { id: projectId })).json.response.FINANCIALS;
  const amount = (money: { amount: string }) => Number(money.amount);
  return {
    subTotal: amount(f.prices.subTotal), discounts: amount(f.prices.discounts), total: amount(f.prices.total),
    received: amount(f.payments.received.total), sales: amount(f.payments.sales.total), subHire: amount(f.payments.subHire.total),
    staff: amount(f.payments.staff.total), grandTotal: amount(f.payments.total), value: amount(f.value), mass: Number(f.mass),
  };
}
const plus = (base: Finances, price: number, discountPrice: number, mass: number): Finances => ({
  ...base, subTotal: base.subTotal + price, discounts: base.discounts + (price - discountPrice), total: base.total + discountPrice,
  grandTotal: base.grandTotal + discountPrice, mass: Math.round((base.mass + mass) * 100) / 100,
});

test("a free text line counts towards the equipment totals, the running totals and the documents", async ({ asA, tenants: { a } }) => {
  const api = call(asA, a);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  expect(await assign(asA, a, project, await newAsset(asA, a))).toMatchObject({ json: { result: true } });
  const base = await worked(asA, a, project);
  await expectFinances(asA, a, project, base);

  // 2.5 x 49.99 = 124.975 -> 124.98, less 12.5% = 109.3575 -> 109.36; 3.2kg each = 8kg
  const id = (await ok(api("/api/projects/freeLines/save.php", { projects_id: project, projectsFreeLines_name: `Cable package ${run}`, projectsFreeLines_quantity: "2,5", projectsFreeLines_unitPrice: "49.99", projectsFreeLines_discount: "12.5", projectsFreeLines_mass: "3.2", projectsFreeLines_comment: "Stage left" }), "adding")).response.projectsFreeLines_id;
  await expectFinances(asA, a, project, plus(base, 12498, 10936, 8));
  const page = (await asA.page(`/project/?id=${project}`)).body;
  expect(page).toContain(`Cable package ${run}`);
  expect(page).toContain("Stage left");
  expect(page).toContain('class="freeLineRow"');

  // A credit: a negative price, amount 1, no discount, no mass
  await ok(api("/api/projects/freeLines/save.php", { projects_id: project, projectsFreeLines_id: id, projectsFreeLines_name: `Credit ${run}`, projectsFreeLines_quantity: "1", projectsFreeLines_unitPrice: "-10", projectsFreeLines_discount: "" }), "changing");
  await expectFinances(asA, a, project, plus(base, -1000, -1000, 0));
  expect((await documentSummary(asA, project, "invoice"))["Equipment SubTotal"]).toBe(`£${((base.subTotal - 1000) / 100).toFixed(2)}`);
  const invoice = (await asA.page(`/project/projectInvoice.php?id=${project}&type=invoice&finance=1&assets=1&prices=1`)).body;
  expect(invoice).toContain(`"1x Credit ${run}"`);

  for (const bad of [
    { projectsFreeLines_name: "" }, { projectsFreeLines_quantity: "0" }, { projectsFreeLines_quantity: "-1" }, { projectsFreeLines_quantity: "1.234" },
    { projectsFreeLines_unitPrice: "abc" }, { projectsFreeLines_unitPrice: "1.999" }, { projectsFreeLines_discount: "101" }, { projectsFreeLines_mass: "heavy" },
    { projectsFreeLines_name: "x".repeat(201) }, { projectsBookingGroups_id: 999999999 },
  ]) {
    const response = await api("/api/projects/freeLines/save.php", { projects_id: project, projectsFreeLines_name: "Valid", ...bad });
    expect(response.json?.result, JSON.stringify(bad).slice(0, 60)).toBe(false);
  }
  await expectFinances(asA, a, project, plus(base, -1000, -1000, 0));

  await ok(api("/api/projects/freeLines/delete.php", { projectsFreeLines_id: id }), "removing");
  await expectFinances(asA, a, project, base);
  expect((await api("/api/projects/freeLines/delete.php", { projectsFreeLines_id: id })).json?.result).toBe(false);
});

test("booking groups sort assets and free text lines, and survive duplicating the project", async ({ asA, tenants: { a } }) => {
  const api = call(asA, a);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const assets = [await newAsset(asA, a), await newAsset(asA, a)];
  for (const asset of assets) expect(await assign(asA, a, project, asset)).toMatchObject({ json: { result: true } });
  const assignment = (asset: number, p = project) => dbQuery<{ id: number; g: number | null }>("SELECT assetsAssignments_id id, projectsBookingGroups_id g FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [p, asset])[0];

  const stage = (await ok(api("/api/projects/bookingGroups/save.php", { projects_id: project, projectsBookingGroups_name: `Stage ${run}` }), "group 1")).response.projectsBookingGroups_id;
  const foh = (await ok(api("/api/projects/bookingGroups/save.php", { projects_id: project, projectsBookingGroups_name: `FOH ${run}` }), "group 2")).response.projectsBookingGroups_id;
  await ok(api("/api/projects/assets/setGroup.php", { projects_id: project, assetsAssignments: [assignment(assets[0]).id], projectsBookingGroups_id: foh }), "moving");
  expect(assignment(assets[0]).g).toBe(foh);
  expect(assignment(assets[1]).g).toBe(null);
  await ok(api("/api/projects/freeLines/save.php", { projects_id: project, projectsFreeLines_name: `Truss ${run}`, projectsFreeLines_quantity: "4", projectsFreeLines_unitPrice: "25", projectsBookingGroups_id: stage }), "line in a group");

  let page = (await asA.page(`/project/?id=${project}`)).body;
  const order = (html: string) => [html.indexOf(`>Stage ${run}<`), html.indexOf(`>FOH ${run}<`)];
  expect(order(page)[0]).toBeGreaterThan(0);
  expect(order(page)[0]).toBeLessThan(order(page)[1]);
  expect(page).toContain("Not in a group");
  // The type split across sections keeps its rows apart
  expect(page).toMatch(/data-typeid="s0t\d+"/);
  expect(page).toMatch(new RegExp(`data-typeid="s${foh}t\\d+"`));

  await ok(api("/api/projects/bookingGroups/sort.php", { projects_id: project, order: [foh, stage] }), "sorting");
  page = (await asA.page(`/project/?id=${project}`)).body;
  expect(order(page)[1]).toBeLessThan(order(page)[0]);
  await ok(api("/api/projects/bookingGroups/save.php", { projects_id: project, projectsBookingGroups_id: stage, projectsBookingGroups_name: `Bühne ${run}` }), "renaming");
  const pdf = (await asA.page(`/project/projectInvoice.php?id=${project}&type=deliveryNote&assets=1`)).body;
  expect(pdf).toContain(`"FOH ${run}"`);
  expect(pdf).toContain(`"4x Truss ${run}"`);

  // Duplicating: groups, lines and which asset sat in which group come along
  const before = await worked(asA, a, project);
  const clone = (await ok(api("/api/projects/clone.php", { projects_id: project, projects_name: `Groups copy ${run}`, newStart: "2037-04-06 09:00" }), "duplicating")).response;
  expect(clone).toMatchObject({ bookingGroupsCopied: 2, freeLinesCopied: 1 });
  expect((await ok(api("/api/projects/assets/assign.php", { projects_id: clone.projects_id, assets_id: clone.assets }), "booking the kit")).response.failed ?? []).toEqual([]);
  expect((await ok(api("/api/projects/bookingGroups/copyFromProject.php", { projects_id: clone.projects_id, from_projects_id: project }), "grouping the kit")).response.grouped).toBe(1);
  const copyGroups = dbQuery<{ id: number; name: string }>("SELECT projectsBookingGroups_id id, projectsBookingGroups_name name FROM projectsBookingGroups WHERE projects_id = ? AND projectsBookingGroups_deleted = 0 ORDER BY projectsBookingGroups_rank", [clone.projects_id]);
  expect(copyGroups.map((g) => g.name)).toEqual([`FOH ${run}`, `Bühne ${run}`]);
  expect(assignment(assets[0], clone.projects_id).g).toBe(copyGroups[0].id);
  expect(assignment(assets[1], clone.projects_id).g).toBe(null);
  expect(dbQuery<{ g: number }>("SELECT projectsBookingGroups_id g FROM projectsFreeLines WHERE projects_id = ?", [clone.projects_id])[0].g).toBe(copyGroups[1].id);
  const copied = await worked(asA, a, clone.projects_id);
  expect(copied.total).toBe(before.total);
  await expectFinances(asA, a, clone.projects_id, copied);

  // Removing a group keeps what was in it, ungrouped
  await ok(api("/api/projects/bookingGroups/delete.php", { projectsBookingGroups_id: foh }), "removing a group");
  expect(assignment(assets[0]).g).toBe(null);
  expect((await asA.page(`/project/?id=${project}`)).body).not.toContain(`FOH ${run}`);
  await expectFinances(asA, a, project, before);
});

test("another business's projects, groups and lines are out of reach, and the permission is needed", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const api = call(asA, a);
  dbQuery("INSERT INTO projectsBookingGroups (projects_id, instances_id, projectsBookingGroups_name) VALUES (?, ?, ?)", [b.projectId, b.instanceId, `${b.marker} group`]);
  const bGroup = dbQuery<{ id: number }>("SELECT MAX(projectsBookingGroups_id) id FROM projectsBookingGroups WHERE instances_id = ?", [b.instanceId])[0].id;
  dbQuery("INSERT INTO projectsFreeLines (projects_id, instances_id, projectsFreeLines_name, projectsFreeLines_unitPrice) VALUES (?, ?, ?, 100)", [b.projectId, b.instanceId, `${b.marker} line`]);
  const bLine = dbQuery<{ id: number }>("SELECT MAX(projectsFreeLines_id) id FROM projectsFreeLines WHERE instances_id = ?", [b.instanceId])[0].id;
  const bAssignment = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0 LIMIT 1", [b.projectId])[0]?.id ?? 999999999;
  const aAssignment = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0 LIMIT 1", [a.projectId])[0]?.id;

  for (const [endpoint, params] of [
    ["freeLines/save.php", { projects_id: b.projectId, projectsFreeLines_name: "x" }],
    ["freeLines/save.php", { projects_id: a.projectId, projectsFreeLines_id: bLine, projectsFreeLines_name: "x" }],
    ["freeLines/save.php", { projects_id: a.projectId, projectsFreeLines_name: "x", projectsBookingGroups_id: bGroup }],
    ["freeLines/delete.php", { projectsFreeLines_id: bLine }],
    ["bookingGroups/save.php", { projects_id: b.projectId, projectsBookingGroups_name: "x" }],
    ["bookingGroups/save.php", { projects_id: a.projectId, projectsBookingGroups_id: bGroup, projectsBookingGroups_name: "x" }],
    ["bookingGroups/delete.php", { projectsBookingGroups_id: bGroup }],
    ["bookingGroups/sort.php", { projects_id: b.projectId, order: [bGroup] }],
    ["assets/setGroup.php", { projects_id: a.projectId, assetsAssignments: [bAssignment], projectsBookingGroups_id: "" }],
    ["assets/setGroup.php", { projects_id: a.projectId, assetsAssignments: [aAssignment], projectsBookingGroups_id: bGroup }],
    ["bookingGroups/copyFromProject.php", { projects_id: a.projectId, from_projects_id: b.projectId }],
    ["freeLines/editMany.php", { changes: JSON.stringify([{ id: bLine, name: "x" }]) }],
  ] as const) {
    expect((await api(`/api/projects/${endpoint}`, params)).json?.result, `${endpoint} ${JSON.stringify(params).slice(0, 80)}`).toBe(false);
  }
  expect(dbQuery<Record<string, any>>("SELECT projectsBookingGroups_name n, projectsBookingGroups_deleted d FROM projectsBookingGroups WHERE projectsBookingGroups_id = ?", [bGroup])[0]).toEqual({ n: `${b.marker} group`, d: 0 });
  expect(dbQuery<Record<string, any>>("SELECT projectsFreeLines_name n, projectsFreeLines_deleted d FROM projectsFreeLines WHERE projectsFreeLines_id = ?", [bLine])[0]).toEqual({ n: `${b.marker} line`, d: 0 });

  const limited = call(asLimitedA, a);
  expect((await limited("/api/projects/freeLines/save.php", { projects_id: a.projectId, projectsFreeLines_name: "Nope" })).json?.result).toBe(false);
  expect((await limited("/api/projects/bookingGroups/save.php", { projects_id: a.projectId, projectsBookingGroups_name: "Nope" })).json?.result).toBe(false);
  expect((await asLimitedA.page(`/project/?id=${a.projectId}`)).body).not.toContain('id="addFreeLine"');
  expect((await limited("/api/projects/freeLines/editMany.php", { changes: JSON.stringify([{ id: bLine, name: "x" }]) })).json?.result).toBe(false);
  dbQuery("DELETE FROM projectsFreeLines WHERE projectsFreeLines_id = ?", [bLine]);
  dbQuery("DELETE FROM projectsBookingGroups WHERE projectsBookingGroups_id = ?", [bGroup]);
});

test("free text lines are edited in the list like assets: several at once, all or nothing", async ({ asA, tenants: { a } }) => {
  const api = call(asA, a);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const base = await worked(asA, a, project);
  const add = async (name: string, quantity: string, price: string) => (await ok(api("/api/projects/freeLines/save.php", { projects_id: project, projectsFreeLines_name: name, projectsFreeLines_quantity: quantity, projectsFreeLines_unitPrice: price, projectsFreeLines_mass: "2" }), "adding")).response.projectsFreeLines_id;
  const one = await add(`Line one ${run}`, "1", "10");
  const two = await add(`Line two ${run}`, "2", "5");
  await expectFinances(asA, a, project, plus(base, 2000, 2000, 6));
  const page = (await asA.page(`/project/?id=${project}`)).body;
  expect(page).toContain(`data-field="name" data-freelineid="${one}"`);
  expect(page).toContain(`data-field="quantity" data-freelineid="${two}"`);

  // 3 x 12.50 less 10% = 33.75; 2 x 5 = 10; mass 3 x 2 + 2 x 2 = 10
  await ok(api("/api/projects/freeLines/editMany.php", { changes: JSON.stringify([{ id: one, name: `Renamed ${run}`, quantity: "3", unitPrice: "12,50", discount: "10", comment: "Inline" }, { id: two, comment: "" }]) }), "saving both");
  const rows = dbQuery<Record<string, any>>("SELECT projectsFreeLines_name n, projectsFreeLines_quantity q, projectsFreeLines_unitPrice p, projectsFreeLines_discount d, projectsFreeLines_comment c FROM projectsFreeLines WHERE projectsFreeLines_id IN (?, ?) ORDER BY projectsFreeLines_id", [one, two]);
  expect(rows[0]).toMatchObject({ n: `Renamed ${run}`, p: 1250, c: "Inline" });
  expect(Number(rows[0].q)).toBe(3);
  expect(Number(rows[0].d)).toBe(10);
  expect(rows[1]).toMatchObject({ n: `Line two ${run}`, p: 500, c: null });
  await expectFinances(asA, a, project, plus(base, 4750, 4375, 10));

  // One bad field stops the whole save
  for (const bad of [{ name: "" }, { quantity: "0" }, { unitPrice: "1.234" }, { discount: "120" }, { comment: "x".repeat(501) }, { mass: "3" }]) {
    const response = await api("/api/projects/freeLines/editMany.php", { changes: JSON.stringify([{ id: two, name: "Should not save" }, { id: one, ...bad }]) });
    expect(response.json?.result, JSON.stringify(bad).slice(0, 40)).toBe(false);
  }
  expect(dbQuery<{ n: string }>("SELECT projectsFreeLines_name n FROM projectsFreeLines WHERE projectsFreeLines_id = ?", [two])[0].n).toBe(`Line two ${run}`);
  // Lines from two projects at once are refused
  const other = await newProject(asA, a, a.users.full.id, DATES);
  const elsewhere = (await ok(api("/api/projects/freeLines/save.php", { projects_id: other, projectsFreeLines_name: "Elsewhere" }), "other project")).response.projectsFreeLines_id;
  expect((await api("/api/projects/freeLines/editMany.php", { changes: JSON.stringify([{ id: one, comment: "a" }, { id: elsewhere, comment: "b" }]) })).json?.result).toBe(false);
  await expectFinances(asA, a, project, plus(base, 4750, 4375, 10));
});

test("in the browser, an asset's and a free text line's fields are saved together by the Save bar", async ({ page, asA, tenants: { a, password } }) => {
  const api = call(asA, a);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  expect(await assign(asA, a, project, await newAsset(asA, a))).toMatchObject({ json: { result: true } });
  const line = (await ok(api("/api/projects/freeLines/save.php", { projects_id: project, projectsFreeLines_name: `Browser line ${run}`, projectsFreeLines_quantity: "1", projectsFreeLines_unitPrice: "20" }), "adding")).response.projectsFreeLines_id;
  const assignmentId = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0", [project])[0].id;
  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}`);
  await page.locator('a.nav-link[href="#assets-view"]').click();
  await page.locator("#asset-list-tab-thisinstance").click();
  const field = (name: string) => page.locator(`.freeLineInlineField[data-field="${name}"][data-freelineid="${line}"]`);
  await field("quantity").fill("4");
  await field("discount").fill("25");
  // The totals follow what's typed: 4 x 20 = 80, less 25% = 60
  await expect(page.locator(`.freeLineInlineTotal[data-freelineid="${line}"]`)).toHaveText("£80.00");
  await expect(page.locator(`.freeLineInlineDiscounted[data-freelineid="${line}"]`)).toHaveText("£60.00");
  await field("name").fill(`Browser line renamed ${run}`);
  // A type with one asset shows the asset's row straight under its category
  await page.locator("#asset-list-tabs-thisinstance .assetListCategoryRow").first().click();
  await page.locator(`.assetInlineField[data-field="comment"][data-assignmentid="${assignmentId}"]:visible`).fill("Asset comment");
  await expect(page.locator("#assetInlineSaveCount")).toHaveText("2 items changed");
  await page.locator("#assetInlineSave").click();
  await page.waitForLoadState("load");
  await expect.poll(() => dbQuery<{ n: string }>("SELECT projectsFreeLines_name n FROM projectsFreeLines WHERE projectsFreeLines_id = ?", [line])[0].n).toBe(`Browser line renamed ${run}`);
  expect(Number(dbQuery<{ q: string }>("SELECT projectsFreeLines_quantity q FROM projectsFreeLines WHERE projectsFreeLines_id = ?", [line])[0].q)).toBe(4);
  expect(dbQuery<{ c: string }>("SELECT assetsAssignments_comment c FROM assetsAssignments WHERE assetsAssignments_id = ?", [assignmentId])[0].c).toBe("Asset comment");
  // An invalid amount is marked and nothing is sent
  await page.locator('a.nav-link[href="#assets-view"]').click();
  await page.locator("#asset-list-tab-thisinstance").click();
  await field("quantity").fill("0");
  await page.locator("#assetInlineSave").click();
  await expect(field("quantity")).toHaveClass(/is-invalid/);
  expect(errors).toEqual([]);
});
