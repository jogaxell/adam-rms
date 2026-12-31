import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { book, linesOf, newProject, newType, unassign, type Dates } from "../projects";
import { dbQuery, expect, test, type Session, type Tenant } from "../tenants";

/** v2 feedback round 3: a unit chosen or scanned after its type was booked brings its case contents and linked items */

const DATES: Dates = { start: "2036-09-04 09:00:00", end: "2036-09-06 18:00:00" };
const run = Date.now().toString(36).toUpperCase();

const post = (session: Session, t: Tenant, endpoint: string, project: number, values: Record<string, unknown>) =>
  session.api(`/api/projects/material/${endpoint}.php`, { instances_id: t.instanceId, projects_id: project, ...values } as any);
const choose = (session: Session, t: Tenant, project: number, line: number, asset: number) =>
  post(session, t, "setUnits", project, { projectsLines_id: line, "choose[]": asset });
const onJob = (project: number) =>
  dbQuery<any>("SELECT assetsAssignments_id id, assets_id asset, projectsLines_id line, assetsAssignmentsStatus_id status FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0 ORDER BY assets_id", [project]);
const assetsOn = (project: number) => onJob(project).map((row) => row.asset);
const bookingOf = (project: number, asset: number) => onJob(project).find((row) => row.asset === asset)!.id as number;
const sorted = (ids: number[]) => [...ids].sort((x, y) => x - y);
const quantityOf = (project: number, type: number) => linesOf(project).filter((line) => line.type === type).reduce((sum, line) => sum + line.quantity, 0);
const tagOf = (asset: number) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag;
function status(t: Tenant, step: string) {
  dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, ?, ?, 60)", [t.instanceId, `${step} U${run}`, step]);
  return dbQuery<{ id: number }>("SELECT MAX(assetsAssignmentsStatus_id) id FROM assetsAssignmentsStatus WHERE assetsAssignmentsStatus_name = ?", [`${step} U${run}`])[0].id;
}

/** A type of two racks: each holds one amplifier fixed inside and comes with two cables */
async function racks(session: Session, t: Tenant, name: string) {
  const rack = newType(t, `${name} rack`, 2);
  const amp = newType(t, `${name} amp`, 2);
  const cable = newType(t, `${name} cable`, 3);
  expect((await session.api("/api/assets/caseType.php", { instances_id: t.instanceId, assetTypes_id: rack.id, isCase: 1, fixed: 1, contents: JSON.stringify([{ id: amp.id, quantity: 1 }]) })).json.result).toBe(true);
  for (const i of [0, 1]) {
    expect((await session.api("/api/assets/linkAsset.php", { instances_id: t.instanceId, assets_id: amp.assets[i], assets_linkedTo: rack.assets[i], fixed: 1 })).json.result).toBe(true);
    expect((await session.api("/api/assets/linkType.php", { instances_id: t.instanceId, assets_id: rack.assets[i], assetTypes_id: cable.id, quantity: 2 })).json.result).toBe(true);
  }
  return { rack, amp, cable };
}

test("choosing a unit later adds what comes with it, swapping replaces it, unchoosing takes it off", async ({ asA, tenants: { a } }) => {
  const { rack, amp, cable } = await racks(asA, a, "Later");
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, rack.id, 1);
  const line = linesOf(project)[0].id;
  // The case's listed contents are booked with it, before any asset is chosen
  expect(linesOf(project).map((l) => [l.type, l.quantity])).toEqual([[rack.id, 1], [amp.id, 1]]);

  expect((await choose(asA, a, project, line, rack.assets[0])).json).toMatchObject({ result: true, response: { short: [], kept: [] } });
  expect(assetsOn(project)).toEqual(sorted([rack.assets[0], amp.assets[0]]));
  expect(linesOf(project).filter((l) => l.parent === line).map((l) => [l.type, l.quantity]).sort()).toEqual([[amp.id, 1], [cable.id, 2]].sort());
  const page = (await asA.page(`/project/?id=${project}`)).body;
  expect(page).toContain(`Comes with ${tagOf(rack.assets[0])}`);

  expect((await post(asA, a, "swapUnit", project, { assetsAssignments_id: bookingOf(project, rack.assets[0]), assets_id: rack.assets[1] })).json).toMatchObject({ result: true });
  expect(assetsOn(project)).toEqual(sorted([rack.assets[1], amp.assets[1]]));
  expect([quantityOf(project, amp.id), quantityOf(project, cable.id)]).toEqual([1, 2]);

  expect((await post(asA, a, "releaseUnits", project, { "assetsAssignments_id[]": bookingOf(project, rack.assets[1]) })).json.result).toBe(true);
  expect(assetsOn(project)).toEqual([]);
  // The listed contents stay with the case line
  expect(linesOf(project).map((l) => [l.type, l.quantity])).toEqual([[rack.id, 1], [amp.id, 1]]);

  // Added directly, then removed with its line: nothing stays behind
  await post(asA, a, "add", project, { assets_id: rack.assets[0] });
  expect([quantityOf(project, rack.id), quantityOf(project, amp.id), quantityOf(project, cable.id)]).toEqual([2, 2, 2]);
  // More racks don't multiply what the chosen one brought, and taking the chosen one off the job takes only that
  expect((await post(asA, a, "edit", project, { changes: JSON.stringify([{ id: line, quantity: 3 }]) })).json.result).toBe(true);
  expect(quantityOf(project, rack.id)).toBe(3);
  expect([quantityOf(project, amp.id), quantityOf(project, cable.id)]).toEqual([3, 2]);
  await unassign(asA, a, project, [rack.assets[0]]);
  expect([quantityOf(project, rack.id), quantityOf(project, amp.id), quantityOf(project, cable.id)]).toEqual([2, 2, 0]);
  await post(asA, a, "remove", project, { "projectsLines_id[]": line });
  expect(dbQuery<any>("SELECT COUNT(*) n FROM projectsUnitContents WHERE projects_id = ?", [project])[0].n).toBe(0);
});

test("scanning brings the contents, and what is out stays when the unit is swapped", async ({ asA, tenants: { a } }) => {
  const { rack, amp, cable } = await racks(asA, a, "Scanned");
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const out = status(a, "out");
  await book(asA, a, project, rack.id, 1);
  const scanned = (await asA.api("/api/projects/assets/setStatusByTag.php", { instances_id: a.instanceId, projects_id: project, text: tagOf(rack.assets[0]), assetsAssignments_status: out })).json;
  expect(scanned.response).toMatchObject({ bound: true, inside: 1 });
  expect(onJob(project).find((row) => row.asset === amp.assets[0])!.status).toBe(out);

  const swapped = (await post(asA, a, "swapUnit", project, { assetsAssignments_id: bookingOf(project, rack.assets[0]), assets_id: rack.assets[1] })).json;
  expect(swapped.response.kept).toEqual([tagOf(amp.assets[0])]);
  expect(assetsOn(project)).toEqual(sorted([rack.assets[1], amp.assets[0], amp.assets[1]]));
  expect([quantityOf(project, amp.id), quantityOf(project, cable.id)]).toEqual([2, 2]);
});

test("contents that aren't free are booked short, and a copied job doesn't get them twice", async ({ asA, tenants: { a } }) => {
  const { rack, amp, cable } = await racks(asA, a, "Short");
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, cable.id, 2);
  await book(asA, a, project, rack.id, 1);
  const line = linesOf(project).find((l) => l.type === rack.id)!.id;
  const chosen = (await choose(asA, a, project, line, rack.assets[0])).json.response;
  expect(chosen.short.map((s: any) => s.short)).toEqual([1]);

  const copy = await newProject(asA, a, a.users.full.id, { start: "2036-10-04 09:00:00", end: "2036-10-06 18:00:00" });
  expect((await post(asA, a, "copy", copy, { from: project })).json.result).toBe(true);
  expect([quantityOf(copy, amp.id), quantityOf(copy, cable.id)]).toEqual([1, 4]);
  const copied = linesOf(copy).find((l) => l.type === rack.id)!.id;
  await choose(asA, a, copy, copied, rack.assets[0]);
  expect([quantityOf(copy, amp.id), quantityOf(copy, cable.id)]).toEqual([1, 4]);
  expect(assetsOn(copy)).toEqual(sorted([rack.assets[0], amp.assets[0]]));
  await post(asA, a, "releaseUnits", copy, { "assetsAssignments_id[]": bookingOf(copy, rack.assets[0]) });
  expect([quantityOf(copy, amp.id), quantityOf(copy, cable.id)]).toEqual([1, 2]);
});

test("in the browser: picking an asset by name lists what comes with it, a typed tag adds at once, and swapping shows every asset", async ({ asA, page, tenants: { a, password } }) => {
  const { rack, amp, cable } = await racks(asA, a, "Ui");
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}#assets-view`);
  const search = page.locator("#materialAddSearch");
  await search.fill(tagOf(rack.assets[0]));
  await page.locator("#materialAddResults .dropdown-item").first().click();
  const list = page.locator("#materialComesWith");
  await expect(list).toContainText(`(${tagOf(amp.assets[0])})`);
  await expect(list).toContainText("2× Ui cable");
  // Looking at it saves nothing
  expect(assetsOn(project)).toEqual([]);
  expect(linesOf(project)).toEqual([]);
  await page.locator(".bootbox").getByRole("button", { name: "Add" }).click();
  await expect.poll(() => assetsOn(project)).toEqual(sorted([rack.assets[0], amp.assets[0]]));
  await expect(page.locator(".swal2-title")).toContainText("With it:");

  await page.locator(".materialToggle").first().click();
  await page.locator(".materialSwap:visible").first().click();
  const dialog = page.locator(".bootbox");
  await expect(dialog.locator(".materialUnitOption")).toHaveCount(2);
  await expect(dialog).toContainText("to be replaced");
  await dialog.locator("#materialUnitFind").fill(tagOf(rack.assets[1]));
  await dialog.locator("#materialUnitFind").press("Enter");
  await dialog.getByRole("button", { name: "Swap" }).click();
  await expect.poll(() => assetsOn(project)).toEqual(sorted([rack.assets[1], amp.assets[1]]));
  await expect(dialog).toHaveCount(0);

  // Typed (as a scanner does): added without asking
  await search.fill(tagOf(rack.assets[0]));
  await expect(page.locator("#materialAddResults .dropdown-item.active")).toBeVisible();
  await search.press("Enter");
  await expect.poll(() => assetsOn(project).length).toBe(4);
  await expect(page.locator("#materialComesWith")).toHaveCount(0);
  expect(quantityOf(project, cable.id)).toBe(4);
});
