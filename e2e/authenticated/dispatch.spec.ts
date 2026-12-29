import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { auditOpen, summarise } from "../contrast";
import { login } from "../fixtures";
import { book, type Dates, linesOf, newProject, newType } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/** Asset Dispatch: one list of the job's lines, a scan field that moves units on a step, filters, bulk changes and sub-hire on its line */

const DATES: Dates = { start: "2036-10-04 09:00:00", end: "2036-10-06 18:00:00" };
const PAST: Dates = { start: "2020-05-04 09:00:00", end: "2020-05-06 18:00:00" };
const run = Date.now().toString(36).toUpperCase();

/** The status a step gets from "next": the business's first of that step */
function steps(t: Tenant) {
  const ids = {} as Record<"prepared" | "out" | "back", number>;
  for (const step of ["prepared", "out", "back"] as const) {
    const first = () => dbQuery<{ id: number }>("SELECT assetsAssignmentsStatus_id id FROM assetsAssignmentsStatus WHERE instances_id = ? AND assetsAssignmentsStatus_step = ? AND assetsAssignmentsStatus_deleted = 0 ORDER BY assetsAssignmentsStatus_order, assetsAssignmentsStatus_id LIMIT 1", [t.instanceId, step])[0];
    if (!first()) dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, ?, ?, 40)", [t.instanceId, `${step} D${run}`, step]);
    ids[step] = first().id;
  }
  return ids;
}
const units = (project: number) =>
  dbQuery<any>("SELECT a.assetsAssignments_id id, a.assets_id asset, a.assetsAssignmentsStatus_id status, a.assetsAssignments_missing missing, s.assets_tag tag FROM assetsAssignments a INNER JOIN assets s ON s.assets_id = a.assets_id WHERE a.projects_id = ? AND a.assetsAssignments_deleted = 0 ORDER BY a.assets_id", [project]);
const statusOf = (project: number) => units(project).map((unit) => unit.status);
const tagOf = (asset: number) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag;
const scanApi = async (session: Session, t: Tenant, project: number, asset: number, status: string | number = "next") =>
  (await session.api("/api/projects/assets/setStatusByTag.php", { instances_id: t.instanceId, projects_id: project, text: tagOf(asset), assetsAssignments_status: status })).json;

async function open(page: Page, t: Tenant, password: string, project: number) {
  await blockOtherSites(page.context());
  await login(page, t.users.full.email, password);
  await page.goto(`/project/?id=${project}#assets-board`);
  await page.locator('#nav-bar a[href="#assets-board"]').click();
  await expect(page.locator("#dispatchList")).toBeVisible();
}
/** Types a code into the scan field and waits for its line in the log */
async function scan(page: Page, code: string) {
  const before = await page.locator("#dLog .dLogLine").count();
  const input = page.locator("#barcodeScanTextInputDispatch");
  await input.fill(code);
  await input.press("Enter");
  await expect(page.locator("#dLog .dLogLine")).toHaveCount(before + 1);
  return page.locator("#dLog .dLogLine").first();
}
const counts = async (page: Page) => Object.fromEntries(await page.locator(".dFilter").evaluateAll((all) =>
  all.map((el) => [(el as HTMLElement).dataset.filter || "all", Number(el.querySelector("b")!.textContent)])));
const line = (page: Page, id: number) => page.locator(`.dLine[data-line="${id}"]`);

test("next step moves a unit from picked to out to back, and the last scan can be undone", async ({ asA, request, tenants }) => {
  const { a, b } = tenants;
  const status = steps(a);
  const type = newType(a, "Next", 2);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 1);
  const asset = type.assets[0];

  // Not on the job yet: chosen for the line, and picked
  const first = (await scanApi(asA, a, project, asset)).response;
  expect(first).toMatchObject({ bound: true, already: false });
  expect(statusOf(project)).toEqual([status.prepared]);
  await scanApi(asA, a, project, asset);
  expect(statusOf(project)).toEqual([status.out]);
  const back = (await scanApi(asA, a, project, asset)).response;
  expect(statusOf(project)).toEqual([status.back]);
  expect((await scanApi(asA, a, project, asset)).response).toMatchObject({ already: true, undo: null });

  const undo = (session: Session, t: Tenant) => session.api("/api/projects/assets/undoStatus.php", { instances_id: t.instanceId, undo: JSON.stringify(back.undo) });
  // Another business can't undo it
  const asB = await newSession(request, b.users.full.email, tenants.password);
  expect((await undo(asB, b)).json.result).toBe(false);
  expect((await undo(asA, a)).json.result).toBe(true);
  expect(statusOf(project)).toEqual([status.out]);
  expect((await undo(asA, a)).json.result).toBe(false); // Changed since
});

test("scanning on the page shows progress per step, filter counts and problems, and ignores a double scan", async ({ page, asA, tenants: { a, password } }) => {
  const status = steps(a);
  const type = newType(a, "Progress", 3);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 3);
  const id = linesOf(project)[0].id;
  await open(page, a, password, project);

  await expect(page.locator("#barcodeScanTextInputDispatch")).toBeFocused();
  expect(await counts(page)).toMatchObject({ all: 3, pick: 3, checkout: 0, out: 0, done: 0, problem: 0 });
  await expect(await scan(page, tagOf(type.assets[0]))).toContainText("chosen");
  await expect(line(page, id).locator('.dStep[data-step="picked"] b')).toHaveText("1/3");
  await expect.poll(async () => (await counts(page)).checkout).toBe(1);

  // Again at once: nothing changes, unless asked to
  const repeat = await scan(page, tagOf(type.assets[0]));
  await expect(repeat).toContainText("just scanned");
  expect(statusOf(project)).toEqual([status.prepared]);
  await repeat.getByRole("button", { name: "Next step" }).click();
  await expect(line(page, id).locator('.dStep[data-step="out"] b')).toHaveText("1/3");
  await expect(line(page, id).locator(".dStatus .dChip")).toHaveText("Partly out");
  await page.locator("#dLog .dUndo").first().click();
  await expect(line(page, id).locator('.dStep[data-step="out"] b')).toHaveText("0/3");

  await expect(await scan(page, `NOPE-${run}`)).toContainText("not a known code");
  await expect(page.locator("#barcodeScanTextInputDispatch")).toBeFocused();

  // A filter shows only its units, and the choice stays after a reload
  await scan(page, tagOf(type.assets[1]));
  await expect.poll(async () => (await counts(page)).checkout).toBe(2);
  await page.locator('.dFilter[data-filter="checkout"]').click();
  await line(page, id).locator("button.dToggle").click();
  await expect(line(page, id).locator(".dUnit[data-unit]:visible")).toHaveCount(2);
  await page.reload();
  await page.locator('#nav-bar a[href="#assets-board"]').click();
  await expect(page.locator('.dFilter[data-filter="checkout"]')).toHaveClass(/active/);
  await page.locator('.dFilter[data-filter="done"]').click();
  await expect(page.locator(".dLine:visible")).toHaveCount(0);
  await expect(page.locator(".dEmpty")).toBeVisible();

  // A chosen status is set instead of the next step
  await page.locator('.dFilter[data-filter="done"]').click();
  await page.locator("#dScanStatus").selectOption(String(status.back));
  await scan(page, tagOf(type.assets[2]));
  await expect.poll(async () => (await counts(page)).done).toBe(1);
});

test("bulk set, missing, write off and what is overdue", async ({ page, asA, tenants: { a, password } }) => {
  const status = steps(a);
  const type = newType(a, "Bulk", 3);
  const other = newType(a, "Bulkother", 1);
  const project = await newProject(asA, a, a.users.full.id, PAST);
  await book(asA, a, project, type.id, 3);
  await book(asA, a, project, other.id, 1);
  for (const asset of [...type.assets, ...other.assets]) await scanApi(asA, a, project, asset, status.prepared);
  const [bulk] = linesOf(project);
  await open(page, a, password, project);

  // Everything of a line at once
  await line(page, bulk.id).locator(".dLineCheck").check();
  await expect(page.locator("#dBulkCount")).toHaveText("3 selected");
  await page.locator("#dBulkSet").click();
  await page.locator(`.dBulkStatus[data-status="${status.out}"]`).click();
  await expect(page.locator("#dBulk")).toBeHidden();
  await expect(line(page, bulk.id).locator('.dStep[data-step="out"] b')).toHaveText("3/3");
  expect(statusOf(project).filter((id) => id === status.out)).toHaveLength(3);
  // The job is over, so what is out is to be checked in and a problem
  await expect.poll(() => counts(page)).toMatchObject({ checkout: 1, out: 0, checkin: 3, problem: 3 });
  await expect(line(page, bulk.id)).toContainText("3 overdue");

  // "Select all shown" takes only what the filter shows
  await page.locator('.dFilter[data-filter="checkout"]').click();
  await page.locator("#dSelectAll").check();
  await expect(page.locator("#dBulkCount")).toHaveText("1 selected");
  await page.locator('.dFilter[data-filter="checkout"]').click();
  await page.locator("#dBulkClear").click();

  await line(page, bulk.id).locator("button.dToggle").click();
  const unit = line(page, bulk.id).locator(".dUnit[data-unit]").first();
  await unit.locator(".dUnitMenu").click();
  await unit.locator(".dMissing").click();
  await expect(line(page, bulk.id)).toContainText("1 missing");
  await expect(page.locator("#dispatchAttention")).toContainText("1 missing");
  await unit.locator(".dUnitMenu").click();
  await unit.locator(".dFound").click();
  await expect(line(page, bulk.id)).not.toContainText("1 missing");
  await unit.locator(".dUnitMenu").click();
  await unit.locator(".dMissing").click();
  await expect(line(page, bulk.id)).toContainText("1 missing");
  await unit.locator(".dUnitMenu").click();
  await unit.locator(".dWriteOff").click();
  await page.locator(".bootbox").getByRole("button", { name: "Write off" }).click();
  await expect(page.locator("#dispatchAttention")).toContainText("written off");
  expect(dbQuery<any>("SELECT COUNT(*) n FROM assets WHERE assets_id = ? AND assets_endDate IS NOT NULL", [type.assets[0]])[0].n).toBe(1);

  // One unit, set from its menu
  const second = line(page, bulk.id).locator(".dUnit[data-unit]").nth(1);
  // Writing off loads the page again, which folds the line up
  await expect(async () => {
    await line(page, bulk.id).locator("button.dToggle[aria-expanded=false]").click({ timeout: 1000 }).catch(() => {});
    await second.locator(".dUnitMenu").click({ timeout: 1000 });
  }).toPass();
  await second.locator(`.dSetStatus[data-status="${status.back}"]`).click();
  await expect.poll(() => units(project).find((u) => u.asset === type.assets[1]).status).toBe(status.back);
});

test("sub-hired units count on their line and are returned to the supplier there", async ({ page, asA, tenants: { a, password } }) => {
  const status = steps(a);
  const type = newType(a, "Hired", 2);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 5);
  const id = linesOf(project)[0].id;
  const supplier = `Supplier ${run}`;
  dbQuery("INSERT INTO clients (clients_name, instances_id, clients_supplier) VALUES (?, ?, 1)", [supplier, a.instanceId]);
  const clientId = dbQuery<{ id: number }>("SELECT MAX(clients_id) id FROM clients WHERE clients_name = ?", [supplier])[0].id;
  const subHire = (await asA.api("/api/projects/material/subHire.php", { instances_id: a.instanceId, projects_id: project, projectsLines_id: id, quantity: 3, clients_id: clientId } as any)).json.response.projectsSubHires_id;
  for (const asset of type.assets) await scanApi(asA, a, project, asset, status.prepared);
  const row = () => dbQuery<any>("SELECT projectsSubHires_prepared prepared, projectsSubHires_out gone, projectsSubHires_back back, projectsSubHires_returned IS NOT NULL returned FROM projectsSubHires WHERE projectsSubHires_id = ?", [subHire])[0];
  await open(page, a, password, project);

  const the = line(page, id);
  await expect(the.locator(".dSplit")).toContainText(`2 own + 3 from`);
  await expect(the.locator(".dSupplier")).toContainText(supplier);
  await expect(page.locator("#subHiredCard")).toHaveCount(0);
  await expect(the.locator('.dStep[data-step="picked"] b')).toHaveText("2/5");

  // One more out means it was picked too
  await the.locator("button.dToggle").click();
  await the.locator('.dSubStep[data-step="out"][data-change="1"]').click();
  await expect(the.locator('.dStep[data-step="out"] b')).toHaveText("1/5");
  await expect(the.locator('.dStep[data-step="picked"] b')).toHaveText("3/5");
  expect(row()).toMatchObject({ prepared: 1, gone: 1, back: 0 });

  // In bulk with the own units
  await the.locator(".dLineCheck").check();
  await expect(page.locator("#dBulkCount")).toHaveText("5 selected");
  await page.locator("#dBulkSet").click();
  await page.locator(`.dBulkStatus[data-status="${status.back}"]`).click();
  await expect(the.locator('.dStep[data-step="back"] b')).toHaveText("5/5");
  expect(row()).toMatchObject({ prepared: 3, gone: 3, back: 3, returned: 0 });
  await expect.poll(async () => (await counts(page)).return).toBe(3);

  // The line says it once; the supplier's row has the button, and typing into a count saves it
  await expect(the.locator(".dDue")).toContainText(`Return to ${supplier}`);
  await expect(the.locator(".dRow .dReturned")).toHaveCount(0);
  const back = the.locator('.dSubCount[data-step="back"]');
  await back.fill("1");
  await back.press("Enter");
  await expect.poll(row).toMatchObject({ prepared: 3, gone: 3, back: 1 });
  await back.fill("9");
  await back.press("Enter");
  await expect(page.locator(".swal2-title")).toContainText("Enter 0 to 3");
  await expect(back).toHaveValue("1");
  await back.fill("3");
  await the.locator('.dSubCount[data-step="out"]').focus(); // Leaving the box saves too
  await expect.poll(row).toMatchObject({ back: 3 });

  await the.locator(".dSubHire .dReturned").click();
  await expect(the.locator(".dSubHire .dReturned")).toHaveText("Returned to supplier");
  expect(row().returned).toBe(1);
  await expect.poll(async () => (await counts(page)).return).toBe(0);
});

test("a case takes its contents along when scanned or set, on a phone without sideways scrolling, readable light and dark", async ({ page, asA, tenants: { a, password } }) => {
  const status = steps(a);
  const rack = newType(a, "Dispatchrack", 1);
  const amp = newType(a, "Dispatchamp", 1);
  expect((await asA.api("/api/assets/linkAsset.php", { instances_id: a.instanceId, assets_id: amp.assets[0], assets_linkedTo: rack.assets[0], fixed: 1 })).json.result).toBe(true);
  const project = await newProject(asA, a, a.users.full.id, PAST);
  await book(asA, a, project, rack.id, 1);
  await book(asA, a, project, newType(a, `Dispatch with a really long name that has to wrap somewhere on a small phone screen`, 1).id, 4);
  await page.setViewportSize({ width: 360, height: 740 });
  await open(page, a, password, project);

  await expect(await scan(page, tagOf(rack.assets[0]))).toContainText("with 1 inside");
  await expect.poll(() => statusOf(project)).toEqual([status.prepared, status.prepared]);
  await expect(page.locator(".dFilter[data-filter=checkout] b")).toHaveText("2"); // The list is in
  const lines = linesOf(project);
  const the = line(page, lines.find((l) => l.type === rack.id)!.id);
  await the.locator(".dToggle").first().click();
  const unit = the.locator(".dUnit[data-unit]").first();
  await unit.locator(".dUnitMenu").click();
  await unit.locator(`.dSetStatus[data-status="${status.out}"]`).click();
  await expect.poll(() => statusOf(project)).toEqual([status.out, status.out]);

  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0);
  try {
    for (const dark of [0, 1]) {
      dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, a.users.full.id]);
      await page.reload();
      await page.locator('#nav-bar a[href="#assets-board"]').click();
      await page.addStyleTag({ content: "*, *::before, *::after { transition: none !important; animation: none !important; }" });
      await page.locator(".dOptionsToggle").click();
      await scan(page, `NOPE-${run}`);
      await scan(page, tagOf(rack.assets[0]));
      await the.locator(".dToggle").first().click();
      await page.locator(".dLineCheck:enabled").first().check();
      await page.mouse.move(0, 0);
      expect(summarise(await auditOpen(page, "dispatch", "open", "#dispatch")), `dark=${dark}`).toEqual([]);
      dbQuery("UPDATE assetsAssignments SET assetsAssignmentsStatus_id = ? WHERE projects_id = ?", [status.out, project]);
    }
  } finally {
    dbQuery("UPDATE users SET users_dark_mode = 0 WHERE users_userid = ?", [a.users.full.id]);
  }
});
