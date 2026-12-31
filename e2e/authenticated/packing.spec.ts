import type { Page } from "@playwright/test";
import { BASE_URL } from "../env";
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

test("free text lines are packed by quantity, on the scanner page and on Asset Dispatch", async ({ page, playwright, asA, tenants: { a, b, password } }) => {
  const call = api(asA, a), out = statusOf(a, "out"), back = statusOf(a, "back");
  const { type, project, line } = await job(asA, a, 1, 1);
  const text = async (name: string, more = {}) => {
    const added = await call("projects/material/addText", { projects_id: project, name, ...more });
    expect(added.result, JSON.stringify(added)).toBe(true);
    return dbQuery<{ id: number }>("SELECT projectsLines_id id FROM projectsLines WHERE projects_id = ? AND projectsLines_name = ? AND projectsLines_deleted = 0", [project, name])[0].id;
  };
  const tape = await text("Tape", { quantity: 4 }), hours = await text("Hours", { quantity: "1.5" }), fee = await text("Fee", { dispatch: 0 });
  const steps = (id: number) => dbQuery<any>("SELECT projectsLines_prepared p, projectsLines_out o, projectsLines_back b FROM projectsLines WHERE projectsLines_id = ?", [id])[0];
  const pen = (id: number, status: number, count: number) => call("warehouse/pen", { projects_id: project, projectsLines_id: id, status, subHires: { [-id]: count } });
  const jobOf = async () => (await call("warehouse/job", { projects_id: project })).response;

  // One asset, four tapes, and one of what has no whole number. The fee isn't packed
  let state = await jobOf();
  expect(state.job).toMatchObject({ total: 6, picked: 0 });
  expect(state.sections.flatMap((section: any) => section.rows).find((row: any) => row.id === fee).total).toBe(0);
  const listed = async (mode: string) => (await call("warehouse/jobs", { mode })).response.jobs.find((entry: any) => entry.id === project);
  expect(await listed("checkout")).toMatchObject({ total: 6, picked: 0 });

  expect((await pen(tape, out, 5)).error.message).toContain("Only 4");
  expect((await pen(fee, out, 1)).result).toBe(false);
  const done = await pen(tape, out, 3);
  expect(done.response).toMatchObject({ count: 3, subHired: 0 });
  expect(steps(tape)).toEqual({ p: 3, o: 3, b: 0 });
  expect(await listed("checkin")).toMatchObject({ out: 3, back: 0 });
  // Undo, and not twice
  expect((await call("warehouse/penUndo", { undo: JSON.stringify(done.response.undo) })).result).toBe(true);
  expect(steps(tape)).toEqual({ p: 0, o: 0, b: 0 });
  expect((await call("warehouse/penUndo", { undo: JSON.stringify(done.response.undo) })).result).toBe(false);

  // What is out can't be removed, made fewer or taken off dispatch
  await pen(tape, out, 3);
  expect((await call("projects/material/remove", { projects_id: project, "projectsLines_id[]": tape })).error.message).toContain("still out");
  for (const change of [{ quantity: "2" }, { dispatch: 0 }]) expect((await call("projects/material/edit", { projects_id: project, changes: JSON.stringify([{ id: tape, ...change }]) })).result, JSON.stringify(change)).toBe(false);
  expect((await call("projects/material/textSteps", { projects_id: project, projectsLines_id: tape, back: 5 })).result).toBe(false);

  const asB = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), b.users.full.email, password);
  expect((await asB.api("/api/projects/material/textSteps.php", { projects_id: project, projectsLines_id: tape, out: 1 })).json?.result ?? false).toBe(false);
  expect(steps(tape)).toEqual({ p: 3, o: 3, b: 0 });

  // On the scanner page: the line, its count in the dialog, fully packed when it is all there
  await page.setViewportSize({ width: 320, height: 450 });
  await open(page, a, password);
  await page.locator("[data-mode=checkout]").click();
  await page.locator("#checkOutStatus").selectOption(String(out));
  await page.locator(`.pkJob[data-job="${project}"]`).click();
  await page.locator("#packingPen").click();
  const row = (id: number) => page.locator(`.pkLine[data-line="${id}"]`);
  await expect(row(tape)).toContainText("3/4");
  const pack = async (id: number) => {
    await row(id).click();
    await page.locator(".dPickCount button").last().click();
    await page.locator(".dPickConfirm").click();
    await expect(page.locator(".bootbox")).toHaveCount(0);
  };
  await pack(tape);
  await expect(row(tape)).toHaveCount(0); // Nothing left of it
  await pack(hours);
  expect((await call("warehouse/pen", { projects_id: project, projectsLines_id: line, status: out, assets_id: [type.assets[0]] })).result).toBe(true);
  await page.reload();
  await expect(page.locator(".pkFull")).toBeVisible();

  // Asset Dispatch: counted there too, and set together with the rest
  await page.setViewportSize({ width: 1200, height: 900 });
  await page.goto(`/project/?id=${project}#assets-board`);
  const line2 = page.locator(`.dLine[data-line="${tape}"]`);
  await expect(line2.locator(".dStep[data-step=out]")).toContainText("4/4");
  await line2.locator(".dShow").click();
  await line2.locator(".dSubStep[data-step=back][data-change='1']").click();
  await expect.poll(() => steps(tape)).toEqual({ p: 4, o: 4, b: 1 });
  await expect(page.locator(`.dLine[data-line="${fee}"] .dStep`)).toHaveCount(0);

  // All back: it can go. The copy of a job starts unpacked
  for (const id of [tape, hours]) expect((await pen(id, back, id === tape ? 3 : 1)).result).toBe(true);
  expect(steps(tape)).toEqual({ p: 4, o: 4, b: 4 });
  const copy = await newProject(asA, a, a.users.full.id, { start: `${day(5)} 09:00:00`, end: `${day(6)} 18:00:00` });
  expect((await call("projects/material/copy", { projects_id: copy, from: project })).result).toBe(true);
  expect(dbQuery<any>("SELECT SUM(projectsLines_prepared + projectsLines_out + projectsLines_back) n, SUM(projectsLines_dispatch = 0) fee FROM projectsLines WHERE projects_id = ? AND projectsLines_kind = 'text'", [copy])[0]).toMatchObject({ n: "0", fee: "1" });
  expect((await call("projects/material/remove", { projects_id: project, "projectsLines_id[]": tape })).result).toBe(true);
});

test("each sound has its own switch, kept on the device", async ({ page, asA, request, tenants: { a, password } }) => {
  await open(page, a, password);
  // Asset Dispatch and the inspections open the switches with their loudspeaker, the scanner page in its settings
  for (const file of ["success", "alert", "error", "done", "connection-lost"]) expect((await request.get(`/static-assets/sounds/${file}.mp3`)).ok(), file).toBe(true);
  const button = page.locator("[data-scanner-settings]"), box = (value: string) => page.locator(`.scanSoundSwitch[value=${value}]`);
  const flip = (value: string) => box(value).locator("xpath=../label").click();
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
  // From before, when there was one switch
  await page.evaluate(() => localStorage.setItem("adamrms.scanSounds", "off"));
  await page.reload();
  await button.click();
  await expect(box("success")).not.toBeChecked();
  const { project } = await job(asA, a, 1, 1);
  await page.goto(`/project/?id=${project}#assets-board`);
  await expect(page.locator("[data-scan-sound-toggle] i")).toHaveClass(/fa-volume-mute/);
});

const scan = async (page: Page, code: string) => { await page.locator("#barcodeScanTextInput").fill(code); await page.locator("#barcodeScanTextInput").press("Enter"); };
const setting = (page: Page, name: string) => page.locator(`label[for=scannerSetting-${name}]`);
async function settings(page: Page, change: () => Promise<unknown>) {
  await page.locator("[data-scanner-settings]").click();
  await change();
  await page.locator(".bootbox .btn-primary").click();
  await expect(page.locator(".bootbox")).toHaveCount(0);
}

test("the scanner's settings apply at once and stay on the device", async ({ page, asA, tenants: { a, password } }) => {
  const out = statusOf(a, "out");
  const { type, project, line } = await job(asA, a, 3, 2);
  expect((await api(asA, a)("warehouse/pen", { projects_id: project, projectsLines_id: line, status: out, assets_id: [type.assets[0]] })).result).toBe(true);
  await page.setViewportSize({ width: 320, height: 450 });
  await open(page, a, password);
  await expect(page.locator("#main-footer")).toBeHidden();
  await page.locator("[data-mode=checkout]").click();
  await page.locator("#checkOutStatus").selectOption(String(out));
  await page.locator(`.pkJob[data-job="${project}"]`).click();
  await expect(page.locator(".pkTag")).toHaveCount(1);
  const size = () => page.evaluate(() => parseFloat(getComputedStyle(document.documentElement).fontSize)), before = await size();
  await settings(page, async () => {
    await setting(page, "tags").click();
    await setting(page, "camera").click();
    await page.locator("#scannerSetting-view").selectOption("all");
    await page.locator("#scannerSetting-size").selectOption("large");
    await page.locator("#scannerSetting-start").selectOption("checkin");
  });
  const applied = async () => {
    await expect(page.locator("#barcodeScanCameraButton")).toBeHidden();
    expect(await size()).toBeGreaterThan(before);
  };
  await expect(page.locator(".pkTag")).toHaveCount(0);
  await expect(page.locator(".pkView[data-view=all]")).toHaveAttribute("aria-pressed", "true");
  await applied();
  await page.reload();
  await expect(page.locator("#barcodeMode [data-mode=checkin]")).toHaveClass(/btn-primary/);
  await applied();
  // Back to how it was
  await page.locator("[data-scanner-settings]").click();
  await page.locator(".bootbox button:has-text('Reset')").click();
  await expect(page.locator("#scannerSetting-camera")).toBeChecked();
  await expect(page.locator("#scannerSetting-start")).toHaveValue("last");
  expect(await size()).toBe(before);
  // Other pages, and this one on a large screen, keep their footer
  await page.locator(".bootbox .btn-primary").click();
  await page.setViewportSize({ width: 1200, height: 800 });
  await expect(page.locator("#footerSourceLink")).toBeVisible();
});

test("a code that is only an asset's tag can be registered from check out and check in", async ({ page, asA, tenants: { a, password } }) => {
  const out = statusOf(a, "out"), back = statusOf(a, "back");
  const { type, project } = await job(asA, a, 2, 2), [first, second] = type.assets;
  const codes = (asset: number) => dbQuery<{ value: string }>("SELECT assetsBarcodes_value value FROM assetsBarcodes WHERE assets_id = ? AND assetsBarcodes_deleted = 0", [asset]).map((row) => row.value);
  await open(page, a, password);
  await page.locator("[data-mode=checkout]").click();
  await page.locator("#checkOutStatus").selectOption(String(out));
  await page.locator(`.pkJob[data-job="${project}"]`).click();
  const latest = page.locator("#checkInLog .alert").first(), note = latest.locator(".scanTagNote");
  await scan(page, tagOf(first));
  await expect(note).toContainText("Found by its tag. Not a registered barcode yet.");
  expect(codes(first)).toEqual([]);
  await note.locator("button").click();
  await expect(note).toHaveText("Barcode registered");
  expect(codes(first)).toEqual([tagOf(first)]);
  // Its barcode now
  await scan(page, tagOf(first));
  await expect(latest).toContainText("Already");
  await expect(note).toHaveCount(0);

  await scan(page, tagOf(second));
  await expect(note).toBeVisible();
  await page.locator("[data-mode=checkin]").click();
  await page.locator("#checkInStatus").selectOption(String(back));
  await scan(page, tagOf(second));
  await expect(latest).toContainText(`back pack ${run}`);
  await expect(note.locator("button")).toBeVisible();
  await settings(page, () => setting(page, "byTag").click());
  await scan(page, tagOf(second));
  await expect(latest).toContainText("already back");
  await expect(note).toHaveCount(0);
});

test("a line of another business's stock says whose it is", async ({ page, playwright, tenants: { a, b, sharedUser, password } }) => {
  const shared = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), sharedUser.email, password);
  const theirs = newType(b, "PackTheirs", 2), project = await newProject(shared, a, sharedUser.id, { start: `${day(3)} 09:00:00`, end: `${day(4)} 18:00:00` });
  const added = await api(shared, a)("projects/material/add", { projects_id: project, assetTypes_id: theirs.id, quantity: 1, stockInstance: b.instanceId });
  expect(added.result, JSON.stringify(added)).toBe(true);
  const owner = dbQuery<{ name: string }>("SELECT instances_name name FROM instances WHERE instances_id = ?", [b.instanceId])[0].name;
  const rows = (await api(shared, a)("warehouse/job", { projects_id: project })).response.sections.flatMap((section: any) => section.rows);
  expect(rows.map((row: any) => row.owner)).toEqual([owner]);
  await blockOtherSites(page.context());
  await login(page, sharedUser.email, password);
  await page.request.post("/api/instances/switch.php", { form: { instances_id: String(a.instanceId) } });
  await page.goto("/maintenance/barcode.php");
  await page.locator("[data-mode=checkout]").click();
  await page.locator(`.pkJob[data-job="${project}"]`).click();
  await expect(page.locator(".pkLine .subHireBadge")).toHaveText(owner);
});
