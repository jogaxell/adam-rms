import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { auditOpen, summarise } from "../contrast";
import { BASE_URL } from "../env";
import { login } from "../fixtures";
import { book, linesOf, newProject, newType, type Dates } from "../projects";
import { dbQuery, expect, newSession, test, type Tenant } from "../tenants";

/** Feedback round 9: Check out on Asset Dispatch, the scanner on a handheld, chart scales, the asset calendar, zooming */

const DATES: Dates = { start: "2032-03-04 09:00:00", end: "2032-03-06 18:00:00" };
const tagOf = (asset: number) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag;
const businessName = (t: Tenant) => dbQuery<{ name: string }>("SELECT instances_name name FROM instances WHERE instances_id = ?", [t.instanceId])[0].name;
const sideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

function step(t: Tenant, name: "prepared" | "out" | "back") {
  const first = () => dbQuery<{ id: number; name: string }>("SELECT assetsAssignmentsStatus_id id, assetsAssignmentsStatus_name name FROM assetsAssignmentsStatus WHERE instances_id = ? AND assetsAssignmentsStatus_step = ? AND assetsAssignmentsStatus_deleted = 0 ORDER BY assetsAssignmentsStatus_order, assetsAssignmentsStatus_id LIMIT 1", [t.instanceId, name])[0];
  if (!first()) dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, ?, ?, 40)", [t.instanceId, `${name} round 9`, name]);
  return first();
}

async function open(page: Page, email: string, password: string, url: string, instance?: number) {
  await blockOtherSites(page.context());
  await login(page, email, password);
  if (instance) await page.request.post("/api/instances/switch.php", { form: { instances_id: String(instance) } });
  await page.goto(url);
}

test("another business's picked units are checked out from their line", async ({ page, playwright, tenants: { a, b, sharedUser, password } }) => {
  step(b, "prepared"); step(b, "back"); step(a, "prepared"); step(a, "out");
  const out = step(b, "out");
  const theirs = newType(b, "R9theirs", 2);
  const asShared = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), sharedUser.email, password);
  const project = await newProject(asShared, a, sharedUser.id, DATES);
  expect((await book(asShared, a, project, theirs.id, 2, { stockInstance: b.instanceId })).json.result).toBe(true);
  const id = linesOf(project)[0].id;
  expect((await asShared.api("/api/projects/assets/pickUnits.php", { instances_id: a.instanceId, projects_id: project, projectsLines_id: id, assets_id: theirs.assets } as any)).json.result).toBe(true);
  await open(page, sharedUser.email, password, `/project/?id=${project}#assets-board`, a.instanceId);
  const line = page.locator(`.dLine[data-line="${id}"]`);
  await expect(line.locator(".dShow")).toHaveCount(0);
  await line.locator(".dCheckOut").click();
  await page.locator(".bootbox").getByLabel("Select all").check();
  await page.locator(".bootbox").getByRole("button", { name: "Check out 2" }).click();
  await expect(line.locator('.dStep[data-step="out"] b')).toHaveText("2/2");
  await expect(line.locator(".dCheckOut")).toHaveCount(0);
  await expect(line.locator(".dCheckIn")).toBeVisible();
  expect(dbQuery<any>("SELECT DISTINCT assetsAssignmentsStatus_id s FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0", [project])).toEqual([{ s: out.id }]);
});

test("a sub-hire without a supplier names none", async ({ page, asA, tenants: { a, password } }) => {
  const type = newType(a, "R9hire", 1);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 3);
  const line = linesOf(project)[0].id;
  expect((await asA.api("/api/projects/material/subHire.php", { instances_id: a.instanceId, projects_id: project, projectsLines_id: line, quantity: 2, return: "2020-12-28T19:00" })).json.result).toBe(true);
  await open(page, a.users.full.email, password, `/project/?id=${project}#assets-board`);
  await expect(page.locator(".dDue")).toHaveText("Due back 28.12. 19:00");
  await expect(page.locator(".dSplit")).toHaveText("1 own + 2 sub-hired");
  expect(await page.locator("body").innerText()).not.toContain("no supplier");
  await page.locator('#nav-bar a[href="#assets-view"]').click();
  await expect(page.locator(".materialSubHireText").first()).toContainText("2× sub-hired · ");
});

test("the scanner fits a handheld, keeps scans short and warns of a code two businesses have", async ({ page, playwright, tenants: { a, b, sharedUser, password } }) => {
  step(a, "prepared"); step(b, "prepared");
  const out = step(a, "out"), back = step(a, "back");
  const mine = newType(a, "R9scan", 2), theirs = newType(b, "R9same", 1);
  dbQuery("UPDATE assets SET assets_tag = ? WHERE assets_id = ?", [tagOf(mine.assets[0]), theirs.assets[0]]);
  const asShared = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), sharedUser.email, password);
  // Running now, so the scanner offers it
  const project = await newProject(asShared, a, sharedUser.id, DATES);
  dbQuery("UPDATE projects SET projects_dates_deliver_start = DATE_SUB(NOW(), INTERVAL 1 DAY), projects_dates_deliver_end = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE projects_id = ?", [project]);
  await book(asShared, a, project, mine.id, 1);
  await page.setViewportSize({ width: 320, height: 450 });
  await open(page, sharedUser.email, password, "/maintenance/barcode.php", a.instanceId);
  const scan = async (code: string) => { await page.locator("#barcodeScanTextInput").fill(code); await page.locator("#barcodeScanTextInput").press("Enter"); };
  const latest = page.locator("#checkInLog .alert").first();
  const same = `Same code at ${businessName(b)}`;

  await scan(tagOf(mine.assets[0]));
  await expect(page.locator("#barcodeLookupResult")).toContainText(same);

  await page.locator("[data-mode=checkout]").click();
  await page.evaluate((id) => { (window as any).$("#checkOutJob").val(id).trigger("change"); }, project);
  await page.locator("#checkOutStatus").selectOption(String(out.id));
  await scan(tagOf(mine.assets[0]));
  await expect(latest.locator(".scanText")).toContainText(out.name);
  await expect(latest.locator(".scanSub")).toContainText("chosen");
  await expect(latest.locator(".scanOther")).toHaveText(same);
  // The whole message is on the screen, below the controls
  const box = (await latest.boundingBox())!;
  expect(box.y).toBeLessThan(200);
  expect(box.height).toBeLessThan(150); // With the offer to register the tag as its barcode
  await scan(tagOf(mine.assets[1]));
  await expect(latest).toContainText("Not on this job");
  await expect(latest.locator(".scanOther")).toHaveCount(0);
  // The setting for those who have the same codes everywhere
  await page.locator("[data-scanner-settings]").click();
  await page.locator("label[for=scannerSetting-sameCode]").click();
  await page.locator(".bootbox .btn-primary").click();
  await scan(tagOf(mine.assets[0]));
  await expect(latest).toContainText("Already");
  await expect(latest.locator(".scanOther")).toHaveCount(0);
  await scan("R9-NOBODY");
  await expect(latest).toContainText("Unknown code");

  await page.locator("[data-mode=checkin]").click();
  await page.locator("#checkInStatus").selectOption(String(back.id));
  await scan(tagOf(mine.assets[0]));
  await expect(latest).toContainText(back.name);
  await expect(latest.locator(".ci-undo")).toBeVisible();
  expect(await sideways(page)).toBe(0);
  for (const dark of [0, 1]) {
    await page.evaluate((on) => document.body.classList.toggle("dark-mode", !!on), dark);
    expect(summarise(await auditOpen(page, "scanner", "log", "#checkInLog")), `dark=${dark}`).toEqual([]);
  }
  // Someone in one business only learns nothing of the other
  const other = await asShared.api("/api/assets/barcodes/lookup.php", { instances_id: a.instanceId, text: tagOf(mine.assets[1]) });
  expect(other.json.response.sameCode).toEqual([]);
});

test("the code of a business the user isn't in is not mentioned", async ({ asA, tenants: { a, b } }) => {
  const mine = newType(a, "R9own", 1), theirs = newType(b, "R9foreign", 1);
  dbQuery("UPDATE assets SET assets_tag = ? WHERE assets_id = ?", [tagOf(mine.assets[0]), theirs.assets[0]]);
  const found = await asA.api("/api/assets/barcodes/lookup.php", { instances_id: a.instanceId, text: tagOf(mine.assets[0]) });
  expect(found.json.response).toMatchObject({ kind: "asset", sameCode: [] });
});

test("the availability charts have scales, and an asset's calendar fills its box", async ({ page, asA, tenants: { a, password } }) => {
  const type = newType(a, "R9chart", 7);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 2);
  await open(page, a.users.full.email, password, `/asset.php?id=${type.id}&from=2032-03-01&to=2032-03-28`);
  await expect(page.locator(".typeChart .typeTickY")).toHaveText(["0", "2", "4", "6", "8"]);
  await expect(page.locator(".typeChart .typeTickX")).toHaveText(["01.03.", "08.03.", "15.03.", "22.03."]);
  await expect(page.locator(".typeJobHead .typeTickX")).toHaveCount(4);
  await page.goto(`/asset.php?id=${type.id}&from=2032-01-15&to=2032-12-31`);
  await expect(page.locator(".typeChart .typeTickX").first()).toHaveText("Feb 2032");

  // Booked, but no unit chosen yet: outlined on each unit's calendar
  await page.goto(`/asset.php?id=${type.id}&asset=${type.assets[0]}`);
  await page.locator("#calendar .fc-listYear-button").click();
  const width = () => page.evaluate(() => {
    const box = document.querySelector("#calendar")!, body = document.querySelector("#calendar .fc-daygrid-body") as HTMLElement;
    return Math.abs(box.clientWidth - body.offsetWidth);
  });
  await page.locator("#calendar .fc-dayGridMonth-button").click();
  await page.locator('[data-widget="pushmenu"]').first().click();
  await expect.poll(width).toBeLessThan(5);
  expect(await page.content()).toContain("not chosen yet");
});

test("timelines zoom with their buttons around the middle and with a pinch; the wheel scrolls the page", async ({ page, asA, tenants: { a, password } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("UPDATE projects SET projects_dates_deliver_start = DATE_SUB(NOW(), INTERVAL 1 DAY), projects_dates_deliver_end = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE projects_id = ?", [project]);
  await open(page, a.users.full.email, password, "/instances/calendar.php#timeline");
  const tl = page.locator("#timeline");
  await expect(tl.locator(".tl-row").nth(1)).toBeVisible();
  await tl.evaluate((el) => { el.scrollLeft += 700; });
  const box = (await tl.boundingBox())!, x = box.x + 240 + (box.width - 240) / 2;
  const under = () => tl.evaluate((el, at) => { const track = el.querySelector(".tl-track")!.getBoundingClientRect(); return (at - track.left) / parseFloat((el as HTMLElement).style.getPropertyValue("--tl-day")); }, x); // In days
  const day = async () => (await tl.locator(".tl-day").first().boundingBox())!.width;
  const [before, place] = [await day(), await under()];
  await page.mouse.move(x, (await tl.boundingBox())!.y + 15);
  await page.mouse.wheel(0, -200);
  await page.waitForTimeout(200);
  expect(await day()).toBe(before);
  const button = (kind: string) => page.locator(`.timelineZoom[data-zoom=${kind}]`);
  await button("in").click();
  await expect.poll(day).toBeGreaterThan(before * 1.2);
  expect(Math.abs((await under()) - place)).toBeLessThan(0.05);
  // A trackpad's pinch comes as ctrl + wheel
  const zoomed = await day();
  await page.mouse.move(x, (await tl.boundingBox())!.y + 15);
  await page.keyboard.down("Control");
  await page.mouse.wheel(0, -30);
  await page.keyboard.up("Control");
  await expect.poll(day).toBeGreaterThan(zoomed);
  for (let i = 0; i < 20 && await button("out").isEnabled(); i++) await button("out").click();
  await expect(button("out")).toBeDisabled();
  // Several months
  const least = await day();
  expect(box.width / least).toBeGreaterThan(60);
});
