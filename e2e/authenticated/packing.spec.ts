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
const units = (project: number) => dbQuery<any>("SELECT assetsAssignmentsStatus_id status FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0", [project]);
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

test("the pen sets chosen, sub-hired and free units, only as many as there are, and can be undone", async ({ asA, tenants: { a } }) => {
  const call = api(asA, a), out = statusOf(a, "out"), back = statusOf(a, "back"), prepared = statusOf(a, "prepared");
  const { project, line } = await job(asA, a, 3, 5);
  dbQuery("INSERT INTO projectsSubHires (projects_id, projectsLines_id, projectsSubHires_quantity, projectsSubHires_added) VALUES (?, ?, 2, NOW())", [project, line]);
  const hired = () => dbQuery<any>("SELECT projectsSubHires_prepared p, projectsSubHires_out o, projectsSubHires_back b FROM projectsSubHires WHERE projects_id = ?", [project])[0];
  const pen = (params: object) => call("warehouse/pen", { projects_id: project, projectsLines_id: line, ...params });

  // Sub-hired ones have no codes, so they go first; then free ones are chosen
  const first = await pen({ status: prepared, quantity: 3 });
  expect(first.response, JSON.stringify(first)).toMatchObject({ count: 3, subHired: 2 });
  expect(hired()).toEqual({ p: 2, o: 0, b: 0 });
  expect(units(project)).toEqual([{ status: prepared }]);
  expect((await call("warehouse/job", { projects_id: project })).response.job).toMatchObject({ total: 5, picked: 3, out: 0, back: 0 });

  const rest = await pen({ status: out, quantity: "all" });
  expect(rest.response).toMatchObject({ count: 5, subHired: 2 });
  expect(hired()).toEqual({ p: 2, o: 2, b: 0 });
  expect(units(project).every((unit) => unit.status === out)).toBe(true);
  expect((await pen({ status: out, quantity: 1 })).error.message).toBe("Nothing left to do here");

  // The list counts the same
  const listed = (await call("warehouse/jobs", {})).response.jobs.find((entry: any) => entry.id === project);
  expect(listed).toMatchObject({ total: 5, picked: 5, out: 5, back: 0, group: "gone" });
  expect((await call("warehouse/jobs", { mode: "checkin" })).response.jobs.find((entry: any) => entry.id === project)).toMatchObject({ out: 5, back: 0, group: "out" });

  // Undo: the one that was prepared is prepared again, the two that were free have no status
  expect((await call("warehouse/penUndo", { undo: JSON.stringify(rest.response.undo) })).response).toEqual({ failed: 0 });
  expect(hired()).toEqual({ p: 2, o: 0, b: 0 });
  expect(units(project).filter((unit) => unit.status === prepared)).toHaveLength(1);
  expect(units(project).filter((unit) => unit.status === out)).toHaveLength(0);
  expect((await call("warehouse/penUndo", { undo: JSON.stringify(rest.response.undo) })).error.code).toBe("CONFLICT");

  // Back: only what is out
  expect((await pen({ status: back, quantity: "all" })).error.message).toBe("Nothing of this is out");
  await pen({ status: out, quantity: "all" });
  expect((await pen({ status: back, quantity: 4 })).response.count).toBe(4);
  expect((await call("warehouse/job", { projects_id: project })).response.job).toMatchObject({ out: 5, back: 4 });
});

test("the pen takes exactly the units ticked, and another business gets nothing", async ({ asA, tenants: { a, b, password }, playwright, baseURL }) => {
  const call = api(asA, a), out = statusOf(a, "out");
  const { type, project, line } = await job(asA, a, 3, 1);
  const list = await call("warehouse/penUnits", { projects_id: project, projectsLines_id: line, status: out });
  expect(list.response.units.map((unit: any) => unit.assets_id).sort()).toEqual([...type.assets].sort());
  expect((await call("warehouse/pen", { projects_id: project, projectsLines_id: line, status: out, assets_id: type.assets.slice(0, 2) })).error.message).toContain("Only 1 more");
  expect((await call("warehouse/pen", { projects_id: project, projectsLines_id: line, status: out, assets_id: [type.assets[2]] })).response.count).toBe(1);
  expect(dbQuery("SELECT assets_id id FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0", [project])).toEqual([{ id: type.assets[2] }]);

  const request = await playwright.request.newContext({ baseURL });
  const other = api(await newSession(request, b.users.full.email, password), b);
  expect((await other("warehouse/job", { projects_id: project })).error.code).toBe("NOTFOUND");
  expect((await other("warehouse/pen", { projects_id: project, projectsLines_id: line, status: statusOf(b, "out") })).error.code).toBe("NOTFOUND");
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

  await page.locator("#packingPen").click();
  await row.click();
  await expect(row.locator(".pkQuantity")).toHaveText("2/3");
  await page.locator("#checkInLog .alert").first().getByRole("button", { name: "Undo" }).click();
  await expect(row.locator(".pkQuantity")).toHaveText("1/3");
  await page.locator("[data-amount=all]").click();
  await row.click();
  await expect(page.locator(".pkFull")).toContainText("Fully packed");
  await expect(page.locator(".pkFull")).toContainText("3 of 3");
  await expect(row).toHaveCount(0); // Under Left
  await page.locator(".pkView[data-view=all]").click();
  await expect(row).toHaveClass(/is-done/);
  await expect.poll(() => heard(page)).toEqual(["done", "done", "undo", "done", "finish"]);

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
