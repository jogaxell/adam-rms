import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { auditOpen, summarise } from "../contrast";
import { BASE_URL } from "../env";
import { login } from "../fixtures";
import { book, type Dates, linesOf, newProject, newType } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/** Asset Dispatch: picking from a list, another business's assets, the location default and a sub-hire's due date */

const DATES: Dates = { start: "2037-03-04 09:00:00", end: "2037-03-06 18:00:00" };
const PAST: Dates = { start: "2020-02-04 09:00:00", end: "2020-02-06 18:00:00" };
const run = Date.now().toString(36).toUpperCase();

function step(t: Tenant, name: "prepared" | "out") {
  const first = () => dbQuery<{ id: number }>("SELECT assetsAssignmentsStatus_id id FROM assetsAssignmentsStatus WHERE instances_id = ? AND assetsAssignmentsStatus_step = ? AND assetsAssignmentsStatus_deleted = 0 ORDER BY assetsAssignmentsStatus_order, assetsAssignmentsStatus_id LIMIT 1", [t.instanceId, name])[0];
  if (!first()) dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, ?, ?, 40)", [t.instanceId, `${name} P${run}`, name]);
  return first().id;
}
const units = (project: number) =>
  dbQuery<any>("SELECT a.assetsAssignments_id id, a.assets_id asset, a.assetsAssignmentsStatus_id status FROM assetsAssignments a WHERE a.projects_id = ? AND a.assetsAssignments_deleted = 0 ORDER BY a.assets_id", [project]);
const tagOf = (asset: number) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag;
function barcode(asset: number) {
  dbQuery("INSERT INTO assetsBarcodes (assets_id, assetsBarcodes_value, assetsBarcodes_type, assetsBarcodes_added, assetsBarcodes_deleted) VALUES (?, ?, 'CODE_128', NOW(), 0)", [asset, `BC${asset}`]);
}
const scans = (asset: number) => dbQuery<any>("SELECT s.locationsBarcodes_id location, s.assetsBarcodesScans_barcodeWasScanned scanned FROM assetsBarcodesScans s INNER JOIN assetsBarcodes b ON b.assetsBarcodes_id = s.assetsBarcodes_id WHERE b.assets_id = ? ORDER BY s.assetsBarcodesScans_id", [asset]);

async function open(page: Page, email: string, password: string, project: number, instance?: number) {
  await blockOtherSites(page.context());
  await login(page, email, password);
  if (instance) await page.request.post("/api/instances/switch.php", { form: { instances_id: String(instance) } });
  await page.goto(`/project/?id=${project}#assets-board`);
  await page.locator('#nav-bar a[href="#assets-board"]').click();
  await expect(page.locator("#dispatchList")).toBeVisible();
}
const line = (page: Page, id: number) => page.locator(`.dLine[data-line="${id}"]`);
const noSideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

async function contrast(page: Page, userId: number, prepare: () => Promise<void>) {
  try {
    for (const dark of [0, 1]) {
      dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, userId]);
      await page.reload();
      await page.locator('#nav-bar a[href="#assets-board"]').click();
      await page.addStyleTag({ content: "*, *::before, *::after { transition: none !important; animation: none !important; }" });
      await prepare();
      await page.mouse.move(0, 0);
      expect(summarise(await auditOpen(page, "dispatch", "open", "body")).filter((s: any) => /dPick|dSub|dBulk|dAction|dLine|dUnit/.test(JSON.stringify(s))), `dark=${dark}`).toEqual([]);
    }
  } finally {
    dbQuery("UPDATE users SET users_dark_mode = 0 WHERE users_userid = ?", [userId]);
  }
}

test("units are picked from a list without scanning, with their location recorded", async ({ page, asA, tenants: { a, password } }) => {
  const picked = step(a, "prepared");
  const type = newType(a, "Listpick", 4);
  type.assets.forEach(barcode);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 2);
  dbQuery("UPDATE projects SET locations_id = ? WHERE projects_id = ?", [a.locationId, project]);
  const id = linesOf(project)[0].id;
  await page.setViewportSize({ width: 390, height: 800 });
  await open(page, a.users.full.email, password, project);

  await line(page, id).locator(".dPick").click();
  const dialog = page.locator(".bootbox");
  await expect(dialog).toContainText("2 still to choose");
  await expect(dialog.locator(".dPickRow")).toHaveCount(4);
  await dialog.locator(".dPickRow", { hasText: tagOf(type.assets[0]) }).locator("input").check();
  await dialog.locator(".dPickRow", { hasText: tagOf(type.assets[1]) }).locator("input").check();
  // No more than the line wants
  await expect(dialog.locator(".dPickRow input:disabled")).toHaveCount(2);
  await dialog.getByRole("button", { name: "Pick 2" }).click();
  await expect(line(page, id).locator('.dStep[data-step="picked"] b')).toHaveText("2/2");
  await expect(line(page, id).locator(".dPick")).toHaveCount(0);
  expect(units(project).map((u) => [u.asset, u.status])).toEqual([[type.assets[0], picked], [type.assets[1], picked]]);
  await expect.poll(() => scans(type.assets[0])).toEqual([{ location: a.locationBarcodeId, scanned: 0 }]);
  expect(dbQuery<any>("SELECT COUNT(*) n FROM auditLog WHERE projects_id = ? AND auditLog_actionData LIKE '%picked from list%'", [project])[0].n).toBe(2);
  expect(await noSideways(page)).toBe(0);

  // Booked elsewhere at the same time: shown, but can't be ticked; the API refuses it too
  const other = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, other, type.id, 1);
  const otherLine = linesOf(other)[0].id;
  const list = (await asA.api("/api/projects/assets/pickList.php", { instances_id: a.instanceId, projects_id: other, projectsLines_id: otherLine })).json.response;
  expect(list.units.find((u: any) => u.assets_id === type.assets[0]).reason).toContain("picked on");
  const refused = await asA.api("/api/projects/assets/pickUnits.php", { instances_id: a.instanceId, projects_id: other, projectsLines_id: otherLine, assets_id: [type.assets[0]] });
  expect(refused.json.result).toBe(false);
  expect(units(other)).toEqual([]);
});

test("another business's assets on a job are changed only with the permission there too", async ({ page, playwright, asA, tenants: { a, b, sharedUser, password } }) => {
  const picked = step(b, "prepared");
  step(a, "prepared");
  const theirs = newType(b, "Theirs", 3);
  theirs.assets.forEach(barcode);
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const asShared = await newSession(request, sharedUser.email, password);
  const project = await newProject(asShared, a, sharedUser.id, DATES);
  expect((await book(asShared, a, project, theirs.id, 2, { stockInstance: b.instanceId })).json.result).toBe(true);
  const id = linesOf(project)[0].id;
  const api = (session: Session, endpoint: string, params: Record<string, unknown>) => session.api(`/api/projects/${endpoint}.php`, { instances_id: a.instanceId, projects_id: project, ...params } as any);
  const scan = (session: Session, asset: number) => api(session, "assets/setStatusByTag", { text: tagOf(asset), assetsAssignments_status: "next" });
  const selected = () => dbQuery<any>("SELECT users_selectedInstanceIDLast i FROM users WHERE users_userid = ?", [sharedUser.id])[0].i;

  // Someone with rights in both picks and scans them, and stays in the job's business
  expect((await api(asShared, "assets/pickUnits", { projectsLines_id: id, assets_id: [theirs.assets[0]] })).json.result).toBe(true);
  expect(units(project).map((u) => u.status)).toEqual([picked]);
  expect(selected()).toBe(a.instanceId);
  const unit = units(project)[0].id;

  // Someone only of the job's business can't: not by scan, barcode, status, list, location, swap or missing
  const refused = [
    await scan(asA, theirs.assets[0]),
    await api(asA, "assets/setStatusBarcode", { text: `BC${theirs.assets[0]}`, assetsAssignments_status: "next", locationType: "barcode", location: a.locationBarcodeId }),
    await api(asA, "assets/setStatus", { assetsAssignments_id: unit, assetsAssignments_status: picked }),
    await api(asA, "assets/pickList", { projectsLines_id: id }),
    await api(asA, "assets/pickUnits", { projectsLines_id: id, assets_id: [theirs.assets[1]] }),
    await api(asA, "material/swapUnit", { assetsAssignments_id: unit, assets_id: theirs.assets[1] }),
  ];
  for (const [i, answer] of refused.entries()) expect(answer.json.result, String(i)).toBe(false);
  expect(refused[0].json.error.code).toBe("NOPERMISSION");
  const moved = (await api(asA, "assets/setLocation", { assetsAssignments_id: [unit], strategy: "other", locations_id: a.locationId })).json.response;
  expect(moved.succeeded).toEqual([]);
  const missing = await asA.api("/api/warehouse/missing.php", { instances_id: a.instanceId, assignments: unit, missing: 1 } as any);
  expect(missing.json.result).toBe(false);
  expect(scans(theirs.assets[0])).toEqual([]);
  // A unit that isn't on the job stays unknown to them, and the line doesn't show the rest of the stock
  expect((await scan(asA, theirs.assets[2])).json.error.code).toBe("NOTFOUND");
  const seen = (await api(asA, "material/units", { projectsLines_id: id })).json.response.units;
  expect(seen.map((u: any) => u.assets_id)).toEqual([theirs.assets[0]]);
  expect(units(project)).toHaveLength(1);

  // Belonging to the owner without the permission there is not enough either
  const membership = dbQuery<{ id: number; position: number }>("SELECT userInstances_id id, instancePositions_id position FROM userInstances WHERE users_userid = ? AND instancePositions_id = ?", [sharedUser.id, b.positions.full])[0];
  dbQuery("UPDATE userInstances SET instancePositions_id = ? WHERE userInstances_id = ?", [b.positions.limited, membership.id]);
  try {
    expect((await scan(asShared, theirs.assets[0])).json.error.code).toBe("NOPERMISSION");
  } finally {
    dbQuery("UPDATE userInstances SET instancePositions_id = ? WHERE userInstances_id = ?", [membership.position, membership.id]);
  }
  expect(units(project)[0].status).toBe(picked);

  // The owner's users can't reach the job at all
  const requestB = await playwright.request.newContext({ baseURL: BASE_URL });
  const asB = await newSession(requestB, b.users.full.email, password);
  expect((await asB.api("/api/projects/assets/setStatus.php", { instances_id: b.instanceId, assetsAssignments_id: unit, assetsAssignments_status: picked } as any)).json.result).toBe(false);
  expect((await asB.api("/api/projects/assets/pickList.php", { instances_id: b.instanceId, projects_id: project, projectsLines_id: id } as any)).json.result).toBe(false);

  // On the page they are locked, without a link into the other business
  await open(page, a.users.full.email, password, project);
  await expect(line(page, id).locator(".dPick")).toHaveCount(0);
  await line(page, id).locator("button.dToggle").click();
  await expect(line(page, id).locator(".dUnit[data-unit] .dUnitCheck, .dUnit[data-unit] .dUnitMenu, .dUnit[data-unit] a")).toHaveCount(0);
  await expect(line(page, id).locator(".fa-lock")).toHaveCount(1);
});

test("the scan location starts at the job's venue, and another choice is kept for the visit", async ({ page, browser, asA, tenants: { a, password } }) => {
  step(a, "prepared");
  const type = newType(a, "Venue", 1);
  barcode(type.assets[0]);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 1);
  dbQuery("UPDATE projects SET locations_id = ? WHERE projects_id = ?", [a.locationId, project]);
  await open(page, a.users.full.email, password, project);
  await expect(page.locator("#dScanLocation")).toHaveValue("project");
  const input = page.locator("#barcodeScanTextInputDispatch");
  await input.fill(`BC${type.assets[0]}`);
  await input.press("Enter");
  await expect.poll(() => scans(type.assets[0]).map((s: any) => s.location)).toEqual([a.locationBarcodeId]);

  await page.locator("#dScanLocation").selectOption("storage", { force: true });
  await page.reload();
  await page.locator('#nav-bar a[href="#assets-board"]').click();
  await expect(page.locator("#dScanLocation")).toHaveValue("storage");
  const context = await browser.newContext({ baseURL: BASE_URL });
  const fresh = await context.newPage();
  await open(fresh, a.users.full.email, password, project);
  await expect(fresh.locator("#dScanLocation")).toHaveValue("project");
  await context.close();
});

test("a sub-hire is due back only when a date was entered", async ({ page, asA, tenants: { a, password } }) => {
  step(a, "prepared");
  const type = newType(a, "Dueback", 1);
  const project = await newProject(asA, a, a.users.full.id, PAST);
  await book(asA, a, project, type.id, 3);
  const id = linesOf(project)[0].id;
  const due = () => dbQuery<any>("SELECT DATE_FORMAT(projectsSubHires_return, '%Y-%m-%d %H:%i') d FROM projectsSubHires WHERE projects_id = ?", [project])[0].d;
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}#assets-view`);
  await page.locator(".materialSubHire").first().click();
  const dialog = page.locator(".bootbox");
  await expect(dialog.locator("#materialSubHirereturnShown")).toHaveValue("");
  await dialog.locator("#materialSubHirequantity").fill("2");
  await dialog.getByRole("button", { name: "Save" }).click();
  await expect(page.locator(".materialSubHireRow")).toBeVisible();
  expect(due()).toBeNull();

  // The job is long over, yet nothing says it is due
  await page.goto(`/project/?id=${project}#assets-board`);
  await page.locator('#nav-bar a[href="#assets-board"]').click();
  await expect(line(page, id)).toContainText("1 own + 2 sub-hired");
  await expect(line(page, id)).not.toContainText(/due back/i);
  await expect(page.locator('.dFilter[data-filter="problem"] b')).toHaveText("0");

  await page.goto(`/project/?id=${project}#assets-view`);
  await page.locator('#nav-bar a[href="#assets-view"]').click();
  await page.locator(".materialSubHireEdit").click();
  await dialog.locator("#materialSubHirereturnShown").fill("07.02.2020 12:30");
  await dialog.locator("#materialSubHirereturnShown").press("Tab");
  await dialog.getByRole("button", { name: "Save" }).click();
  await expect.poll(due).toBe("2020-02-07 12:30");
  await expect(page.locator(".materialSubHireRow")).toContainText("due back 07.02. 12:30");
  // Kept when changed again
  await page.locator(".materialSubHireEdit").click();
  await expect(dialog.locator("#materialSubHirereturnShown")).toHaveValue("07.02.2020 12:30");
  await dialog.getByRole("button", { name: "Cancel" }).click();

  await page.goto(`/project/?id=${project}#assets-board`);
  await page.locator('#nav-bar a[href="#assets-board"]').click();
  await expect(line(page, id).locator(".badge-danger", { hasText: "Due back 07.02. 12:30" })).toBeVisible();
});

test("the sub-hire row and the selection bar cover nothing, on desktop and phone, light and dark", async ({ page, asA, tenants: { a, password } }) => {
  step(a, "prepared");
  const type = newType(a, "A speaker with a rather long name for a small phone", 3);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 3);
  const id = linesOf(project)[0].id;
  const supplier = `Long supplier name events and rental ${run}`;
  dbQuery("INSERT INTO clients (clients_name, instances_id, clients_supplier) VALUES (?, ?, 1)", [supplier, a.instanceId]);
  const clientId = dbQuery<{ id: number }>("SELECT MAX(clients_id) id FROM clients WHERE clients_name = ?", [supplier])[0].id;
  await asA.api("/api/projects/material/subHire.php", { instances_id: a.instanceId, projects_id: project, projectsLines_id: id, quantity: 2, clients_id: clientId, return: "2037-03-07T12:00" } as any);
  await open(page, a.users.full.email, password, project);
  const the = line(page, id);

  for (const [name, width, height] of [["desktop", 1366, 850], ["phone", 360, 740]] as const) {
    await page.setViewportSize({ width, height });
    await contrast(page, a.users.full.id, async () => {
      await the.locator("button.dToggle").click();
      await the.locator(".dLineCheck").check();
      await expect(page.locator("#dBulk")).toBeVisible();
    });
    await page.reload();
    await page.locator('#nav-bar a[href="#assets-board"]').click();
    await the.locator("button.dToggle").click();
    await the.locator(".dLineCheck").check();
    // No two controls of the sub-hire overlap
    const boxes = await the.locator(".dSubHire").locator(".dCheck, .dUnitName, .dStepper, .dReturned").evaluateAll((all) => all.map((el) => el.getBoundingClientRect().toJSON()));
    for (const [i, x] of boxes.entries()) for (const y of boxes.slice(i + 1)) expect(x.right <= y.left + 1 || y.right <= x.left + 1 || x.bottom <= y.top + 1 || y.bottom <= x.top + 1, `${name} ${JSON.stringify([x, y])}`).toBe(true);
    // At the end of the page the bar is below the list, not on it
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    const list = (await page.locator("#dispatchList").boundingBox())!;
    const bar = (await page.locator("#dBulk").boundingBox())!;
    expect(bar.y, name).toBeGreaterThanOrEqual(list.y + list.height - 1);
    expect(await noSideways(page), name).toBe(0);
  }
});

test("columns line up on every line, every line with units offers them, and they are picked and checked in all at once", async ({ page, asA, tenants: { a, password } }) => {
  step(a, "prepared");
  const out = step(a, "out");
  const back = dbQuery<{ id: number }>("SELECT assetsAssignmentsStatus_id id FROM assetsAssignmentsStatus WHERE instances_id = ? AND assetsAssignmentsStatus_step = 'back' AND assetsAssignmentsStatus_deleted = 0 ORDER BY assetsAssignmentsStatus_order, assetsAssignmentsStatus_id LIMIT 1", [a.instanceId])[0]?.id
    ?? (dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, ?, 'back', 50)", [a.instanceId, `back P${run}`]),
      dbQuery<{ id: number }>("SELECT MAX(assetsAssignmentsStatus_id) id FROM assetsAssignmentsStatus WHERE instances_id = ?", [a.instanceId])[0].id);
  const types = [newType(a, "Alignall", 3), newType(a, "Alignout", 2), newType(a, "Alignopen", 2)];
  const project = await newProject(asA, a, a.users.full.id, DATES);
  for (const type of types) await book(asA, a, project, type.id, 2);
  await open(page, a.users.full.email, password, project);
  const [first, second, third] = types.map((type) => line(page, linesOf(project).find((l) => l.type === type.id)!.id));

  // With more units than the line wants, the box says how many it ticks
  await first.locator(".dPick").click();
  const dialog = page.locator(".bootbox");
  await dialog.getByLabel("Select 2").check();
  await expect(dialog.locator(".dPickRow input:checked")).toHaveCount(2);
  await dialog.getByLabel("Select 2").uncheck();
  await expect(dialog.locator(".dPickRow input:checked")).toHaveCount(0);
  await dialog.getByLabel("Select 2").check();
  await dialog.getByRole("button", { name: "Pick 2" }).click();
  await expect(first.locator('.dStep[data-step="picked"] b')).toHaveText("2/2");

  await second.locator(".dPick").click();
  await dialog.getByLabel("Select all").check();
  await dialog.getByRole("button", { name: "Pick 2" }).click();
  await expect(second.locator('.dStep[data-step="picked"] b')).toHaveText("2/2");
  dbQuery("UPDATE assetsAssignments SET assetsAssignmentsStatus_id = ? WHERE projects_id = ? AND assets_id IN (?, ?)", [out, project, types[1].assets[0], types[1].assets[1]]);
  await page.reload();
  await page.locator('#nav-bar a[href="#assets-board"]').click();

  // All out: still a chevron and a button, and one unit can come back on its own
  await expect(second.locator("button.dToggle")).toBeVisible();
  await expect(second.locator(".dPick")).toHaveCount(0);
  await second.locator(".dCheckIn").click();
  await expect(dialog.locator(".dPickRow")).toHaveCount(2);
  await dialog.locator(".dPickRow", { hasText: tagOf(types[1].assets[0]) }).locator("input").check();
  await dialog.getByRole("button", { name: "Check in 1" }).click();
  await expect(second.locator('.dStep[data-step="back"] b')).toHaveText("1/2");
  await second.locator(".dCheckIn").click();
  await dialog.getByLabel("Select all").check();
  await dialog.getByRole("button", { name: "Check in 1" }).click();
  await expect(second.locator('.dStep[data-step="back"] b')).toHaveText("2/2");
  expect(units(project).filter((u) => types[1].assets.includes(u.asset)).map((u) => u.status)).toEqual([back, back]);

  // All back: the units are still one click away
  await second.locator(".dShow").click();
  await expect(second.locator(".dUnit[data-unit]").first()).toBeVisible();

  for (const width of [1440, 1100]) {
    await page.setViewportSize({ width, height: 900 });
    const left = [];
    for (const the of [first, second, third]) left.push(Math.round((await the.locator(".dProgress").boundingBox())!.x));
    expect(new Set(left).size, `${width}: ${left}`).toBe(1);
  }
});
