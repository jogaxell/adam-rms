import type { Page } from "@playwright/test";
import { login } from "../fixtures";
import { blockOtherSites } from "../offline";
import { newProject, newType } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/** The scanner page's job list, item list and pen (packing.js, api/warehouse/pen.php), its sounds and the connection screen */

const day = (days: number) => new Date(Date.now() + days * 864e5).toISOString().slice(0, 10);
const run = Date.now().toString(36).toUpperCase();
const statusOf = (t: Tenant, step: string) => {
  const name = `${step} pack ${run}`;
  const find = () => dbQuery<{ id: number }>("SELECT assetsAssignmentsStatus_id id FROM assetsAssignmentsStatus WHERE assetsAssignmentsStatus_name = ? AND instances_id = ?", [name, t.instanceId])[0]?.id;
  if (!find()) dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, ?, ?, 60)", [t.instanceId, name, step]);
  return find()!;
};
const api = (session: Session, t: Tenant) => async (endpoint: string, params: Record<string, unknown>) =>
  (await session.api(`/api/${endpoint}.php`, { instances_id: t.instanceId, ...params } as any)).json;
const tagOf = (asset: number) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag;

let jobs = 0;
/** A job in three days with `quantity` of a new type that has `stock` assets */
async function job(session: Session, t: Tenant, stock: number, quantity: number) {
  const type = newType(t, `Pack${++jobs}`, stock);
  const project = await newProject(session, t, t.users.full.id, { start: `${day(3)} 09:00:00`, end: `${day(4)} 18:00:00` });
  const added = await api(session, t)("projects/material/add", { projects_id: project, assetTypes_id: type.id, quantity });
  expect(added.result, JSON.stringify(added)).toBe(true);
  const line = dbQuery<{ id: number }>("SELECT projectsLines_id id FROM projectsLines WHERE projects_id = ? AND projectsLines_deleted = 0", [project])[0].id;
  return { type, project, line };
}
async function open(page: Page, t: Tenant, password: string) {
  await blockOtherSites(page.context());
  await login(page, t.users.full.email, password);
  // Which sounds are played, by file
  await page.addInitScript(() => {
    (window as any).heard = [];
    let feedback: any;
    Object.defineProperty(window, "scanFeedback", { configurable: true, get: () => feedback, set: (play) => { feedback = (kind: string) => { (window as any).heard.push(kind); play(kind); }; } });
  });
  await page.goto("/maintenance/barcode.php");
}
const heard = (page: Page) => page.evaluate(() => (window as any).heard as string[]);

const onJob = (project: number) => dbQuery<any>("SELECT assets_id id, assetsAssignmentsStatus_id status FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0 ORDER BY assets_id", [project]);

test("the pen sets exactly the units given, never any by itself, and undo takes them off the job again", async ({ asA, tenants: { a } }) => {
  const call = api(asA, a), out = statusOf(a, "out"), back = statusOf(a, "back"), prepared = statusOf(a, "prepared");
  const { type, project, line } = await job(asA, a, 4, 3);
  const pen = (params: object) => call("warehouse/pen", { projects_id: project, projectsLines_id: line, ...params });

  // Asked for a number, or for nothing: refused, and nothing is on the job
  for (const params of [{ status: out }, { status: out, quantity: 2 }, { status: out, quantity: "all" }]) expect((await pen(params)).error.code).toBe("NOUNITS");
  expect(onJob(project)).toEqual([]);

  const list = (await call("warehouse/penUnits", { projects_id: project, projectsLines_id: line, status: out })).response;
  expect(list.open).toBe(3);
  expect(list.units.map((unit: any) => unit.assets_id).sort()).toEqual([...type.assets].sort());
  expect((await pen({ status: out, assets_id: type.assets })).error.message).toContain("Only 3 more");

  const first = await pen({ status: prepared, assets_id: [type.assets[2]] });
  expect(first.response, JSON.stringify(first)).toMatchObject({ count: 1, tags: [tagOf(type.assets[2])] });
  const second = await pen({ status: out, assets_id: [type.assets[2], type.assets[3]] });
  expect(onJob(project)).toEqual([{ id: type.assets[2], status: out }, { id: type.assets[3], status: out }]);

  // Undo: the one that was prepared is prepared again, the one chosen by this is off the job, and the line still wants three
  expect((await call("warehouse/penUndo", { undo: JSON.stringify(second.response.undo) })).response).toEqual({ failed: 0 });
  expect(onJob(project)).toEqual([{ id: type.assets[2], status: prepared }]);
  expect((await call("warehouse/job", { projects_id: project })).response.job).toMatchObject({ total: 3, picked: 1, out: 0 });
  expect((await call("warehouse/penUndo", { undo: JSON.stringify(second.response.undo) })).error.code).toBe("CONFLICT");

  // Back: also only those named, and only what is out
  await pen({ status: out, assets_id: [type.assets[2], type.assets[3]] });
  expect((await call("warehouse/penUnits", { projects_id: project, projectsLines_id: line, status: back })).response).toMatchObject({ open: 0, units: [{ assets_id: type.assets[2] }, { assets_id: type.assets[3] }] });
  expect((await pen({ status: back, quantity: "all" })).error.code).toBe("NOUNITS");
  expect((await pen({ status: back, assets_id: [type.assets[0]] })).error.code).toBe("CONFLICT");
  expect((await pen({ status: back, assets_id: [type.assets[3]] })).response.count).toBe(1);
  expect(onJob(project)).toEqual([{ id: type.assets[2], status: out }, { id: type.assets[3], status: back }]);
});

test("undoing a scan that chose the unit takes it off the job too", async ({ asA, tenants: { a } }) => {
  const call = api(asA, a), out = statusOf(a, "out");
  const { type, project } = await job(asA, a, 2, 1);
  const scan = await call("projects/assets/setStatusByTag", { projects_id: project, text: tagOf(type.assets[1]), assetsAssignments_status: out });
  expect(onJob(project)).toEqual([{ id: type.assets[1], status: out }]);
  expect((await call("projects/assets/undoStatus", { undo: JSON.stringify(scan.response.undo) })).result).toBe(true);
  expect(onJob(project)).toEqual([]);
  // The right one fits now
  expect((await call("projects/assets/setStatusByTag", { projects_id: project, text: tagOf(type.assets[0]), assetsAssignments_status: out })).result).toBe(true);
});

test("sub-hired units have no asset, so the pen counts them", async ({ asA, tenants: { a } }) => {
  const call = api(asA, a), out = statusOf(a, "out"), back = statusOf(a, "back");
  const { project, line } = await job(asA, a, 1, 3);
  dbQuery("INSERT INTO projectsSubHires (projects_id, projectsLines_id, projectsSubHires_quantity, projectsSubHires_added) VALUES (?, ?, 2, NOW())", [project, line]);
  const hired = () => dbQuery<any>("SELECT projectsSubHires_id id, projectsSubHires_prepared p, projectsSubHires_out o, projectsSubHires_back b FROM projectsSubHires WHERE projects_id = ?", [project])[0];
  const id = hired().id, pen = (params: object) => call("warehouse/pen", { projects_id: project, projectsLines_id: line, ...params });
  expect((await pen({ status: out, subHires: { [id]: 3 } })).error.message).toContain("Only 2 sub-hired");
  const sent = await pen({ status: out, subHires: { [id]: 2 } });
  expect(sent.response).toMatchObject({ count: 2, subHired: 2, tags: [] });
  expect(hired()).toMatchObject({ p: 2, o: 2, b: 0 });
  expect(onJob(project)).toEqual([]); // No own unit was taken for them
  expect((await call("warehouse/jobs", { mode: "checkin" })).response.jobs.find((entry: any) => entry.id === project)).toMatchObject({ out: 2, back: 0 });
  await pen({ status: back, subHires: { [id]: 1 } });
  expect(hired()).toMatchObject({ o: 2, b: 1 });
  expect((await call("warehouse/penUndo", { undo: JSON.stringify(sent.response.undo) })).error.code).toBe("CONFLICT");
});

test("an asset that maintenance blocks after it was chosen doesn't go out by scan, pen or status, and a flag warns", async ({ asA, tenants: { a } }) => {
  const call = api(asA, a), out = statusOf(a, "out"), prepared = statusOf(a, "prepared"), back = statusOf(a, "back");
  const { type, project, line } = await job(asA, a, 3, 3);
  const pen = (status: number, assets: number[]) => call("warehouse/pen", { projects_id: project, projectsLines_id: line, status, assets_id: assets });
  expect((await pen(prepared, type.assets.slice(0, 2))).result).toBe(true);
  const maintenance = (asset: number, block: number) =>
    dbQuery("INSERT INTO maintenanceJobs (maintenanceJobs_assets, maintenanceJobs_title, maintenanceJobs_timestamp_added, maintenanceJobs_user_creator, maintenanceJobs_priority, maintenanceJobs_deleted, maintenanceJobsStatuses_id, instances_id, maintenanceJobs_blockAssets, maintenanceJobs_flagAssets) VALUES (?, 'Broken fuse', NOW(), ?, 5, 0, 1, ?, ?, ?)",
      [String(asset), a.users.full.id, a.instanceId, block, 1 - block]);
  maintenance(type.assets[0], 1);
  maintenance(type.assets[1], 0);

  const scan = (asset: number, status: number) => call("projects/assets/setStatusByTag", { projects_id: project, text: tagOf(asset), assetsAssignments_status: status });
  expect((await scan(type.assets[0], out)).error).toMatchObject({ code: "BLOCKED", message: "Blocked by maintenance: Broken fuse" });
  expect((await pen(out, [type.assets[0]])).error.message).toContain("blocked by maintenance (Broken fuse)");
  const unit = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [project, type.assets[0]])[0].id;
  expect((await call("projects/assets/setStatus", { assetsAssignments_id: unit, assetsAssignments_status: out })).error.code).toBe("BLOCKED");
  expect(onJob(project).find((entry) => entry.id === type.assets[0]).status).toBe(prepared);

  expect((await scan(type.assets[1], out)).response.inspection).toBe("Flagged by maintenance: Broken fuse.");
  // What is out can always come back
  dbQuery("UPDATE assetsAssignments SET assetsAssignmentsStatus_id = ? WHERE assetsAssignments_id = ?", [out, unit]);
  expect((await scan(type.assets[0], back)).result).toBe(true);
});

test("another business gets nothing of a job", async ({ asA, tenants: { a, b, password }, playwright, baseURL }) => {
  const { type, project, line } = await job(asA, a, 1, 1);
  const request = await playwright.request.newContext({ baseURL });
  const other = api(await newSession(request, b.users.full.email, password), b);
  expect((await other("warehouse/job", { projects_id: project })).error.code).toBe("NOTFOUND");
  expect((await other("warehouse/pen", { projects_id: project, projectsLines_id: line, status: statusOf(b, "out"), assets_id: type.assets })).error.code).toBe("NOTFOUND");
  expect((await other("warehouse/jobs", {})).response.jobs.map((entry: any) => entry.id)).not.toContain(project);
  await request.dispose();
});

test("check out: choose a job, scan, use the pen, and hear when it is fully packed", async ({ page, asA, tenants: { a, password } }) => {
  const prepared = statusOf(a, "prepared");
  const { type, project, line } = await job(asA, a, 3, 3);
  dbQuery("UPDATE projectsLines SET projectsLines_comment = '<b>Black</b> only' WHERE projectsLines_id = ?", [line]);
  await open(page, a, password);
  await page.locator("[data-mode=checkout]").click();
  await expect(page.locator("#barcodeScannerBox")).toBeHidden(); // Nothing to scan for yet
  await page.locator(`.pkJob[data-job="${project}"]`).click();
  await page.locator("#checkOutStatus").selectOption(String(prepared));
  const row = page.locator(`.pkLine[data-line="${line}"]`);
  await expect(row.locator(".pkQuantity")).toHaveText("0/3");
  await expect(row.locator(".pkComment")).toHaveText("<b>Black</b> only");

  const input = page.locator("#barcodeScanTextInput");
  await expect(input).toBeFocused();
  await page.keyboard.type(tagOf(type.assets[0]));
  await page.keyboard.press("Enter");
  await expect(row.locator(".pkQuantity")).toHaveText("1/3");
  await expect(row).toHaveClass(/is-hit/);

  await expect(row.locator(".pkTag.is-there")).toHaveText([tagOf(type.assets[0])]);

  // The pen: which one is always chosen
  await page.locator("#packingPen").click();
  const dialog = page.locator(".bootbox"), confirm = dialog.locator(".dPickConfirm"), units = () => onJob(project).map((unit) => unit.id);
  await row.click();
  await expect(confirm).toBeDisabled();
  expect(units()).toEqual([type.assets[0]]);
  await dialog.getByLabel(tagOf(type.assets[2])).check();
  await expect(confirm).toHaveText("Pick 1");
  await confirm.click();
  await expect(row.locator(".pkQuantity")).toHaveText("2/3");
  expect(units()).toEqual([type.assets[0], type.assets[2]]);
  await expect(page.locator("#checkInLog .alert").first()).toContainText(tagOf(type.assets[2]));
  await page.locator("#checkInLog .alert").first().getByRole("button", { name: "Undo" }).click();
  await expect(row.locator(".pkQuantity")).toHaveText("1/3");
  expect(units()).toEqual([type.assets[0]]);

  // Scanned while the list is open: that one is ticked, and its Enter presses nothing
  await row.click();
  await expect(dialog).toBeVisible();
  await page.waitForTimeout(400);
  await page.keyboard.type(tagOf(type.assets[1]));
  await page.keyboard.press("Enter");
  await expect(dialog.getByLabel(tagOf(type.assets[1]))).toBeChecked();
  await dialog.getByLabel(tagOf(type.assets[2])).check();
  await confirm.click();
  await expect(page.locator(".pkFull")).toContainText("Fully packed");
  await expect(page.locator(".pkFull")).toContainText("3 of 3");
  await expect(row).toHaveCount(0); // Under Left
  await page.locator(".pkView[data-view=all]").click();
  await expect(row).toHaveClass(/is-done/);
  await expect.poll(() => heard(page)).toEqual(["done", "done", "undo", "done", "done", "finish"]);

  // Remembered on this device until another job is chosen
  await page.reload();
  await expect(page.locator("#packingCount")).toHaveText("3/3");
  await page.locator("#packingBack").click();
  await expect(page.locator(`.pkJob[data-job="${project}"]`)).toBeVisible();
});

test("without a connection the page says so, takes no scans, and goes on by itself", async ({ page, tenants: { a, password } }) => {
  await open(page, a, password);
  const screen = page.locator(".connectionLost");
  await page.route("**/api/**", (route) => route.abort());
  await page.locator("#barcodeScanTextInput").fill("ABC");
  await page.locator("#barcodeScanTextInput").press("Enter");
  await expect(screen).toContainText("Can't connect to server");
  expect(await heard(page)).toContain("lost");
  let asked = 0;
  page.on("request", (request) => { if (request.url().includes("lookup.php")) asked++; });
  await page.evaluate(() => { const field = document.querySelector("#barcodeScanTextInput") as HTMLInputElement; field.value = "DEF"; (document.querySelector("#barcodeScanTextButton") as HTMLElement).click(); });
  expect(asked).toBe(0);
  await page.unroute("**/api/**");
  await expect(screen).toHaveCount(0, { timeout: 15_000 });

  // The server refusing something is no lost connection
  await page.route("**/lookup.php", (route) => route.fulfill({ status: 500, body: "" }));
  await page.locator("#barcodeScanTextInput").fill("ABC");
  await page.locator("#barcodeScanTextInput").press("Enter");
  await expect(page.locator("#barcodeLookupResult")).toContainText("ABC");
  await expect(screen).toHaveCount(0);
});

test("each sound has its own switch, kept on the device", async ({ page, request, tenants: { a, password } }) => {
  await open(page, a, password);
  for (const file of ["success", "alert", "error", "done", "connection-lost"]) expect((await request.get(`/static-assets/sounds/${file}.mp3`)).ok(), file).toBe(true);
  const button = page.locator("[data-scan-sound-toggle]"), box = (value: string) => page.locator(`.scanSoundSwitch[value=${value}]`);
  const flip = (value: string) => page.locator(".scanSounds label").nth(["all", "success", "alert", "error", "finish", "lost"].indexOf(value)).click();
  await button.click();
  await flip("alert");
  await expect(box("alert")).not.toBeChecked();
  await page.reload();
  await button.click();
  await expect(box("alert")).not.toBeChecked();
  await expect(box("success")).toBeChecked();
  await flip("all"); // Partly on: all on
  await expect(box("alert")).toBeChecked();
  await flip("all");
  for (const value of ["success", "alert", "error", "finish", "lost"]) await expect(box(value)).not.toBeChecked();
  await expect(button.locator("i")).toHaveClass(/fa-volume-mute/);
  // From before, when there was one switch
  await page.evaluate(() => localStorage.setItem("adamrms.scanSounds", "off"));
  await page.reload();
  await expect(button.locator("i")).toHaveClass(/fa-volume-mute/);
});
