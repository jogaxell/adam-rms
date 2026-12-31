import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { auditPage, summarise } from "../contrast";
import { BASE_URL } from "../env";
import { login } from "../fixtures";
import { assign, newProject, newType, type Dates } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/** Feedback round 13: switching business on a record's page, codes of other businesses, the endless timeline, periods within the job's dates */

const run = Date.now().toString(36).toUpperCase();
const DATES: Dates = { start: "2034-05-10 08:00:00", end: "2034-05-13 20:00:00" };
const businessName = (t: Tenant) => dbQuery<{ name: string }>("SELECT instances_name name FROM instances WHERE instances_id = ?", [t.instanceId])[0].name;
const tagOf = (asset: number) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag;
const typeId = (t: Tenant, kind: string) => dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = ? AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank, resourceTypes_id LIMIT 1", [t.instanceId, kind])[0].id;
const api = (session: Session, t: Tenant) => async (endpoint: string, params: Record<string, unknown>) => (await session.api(endpoint, { instances_id: t.instanceId, ...params } as any)).json;
const periodsOf = (project: number) => dbQuery<{ id: number; name: string; s: string; e: string }>("SELECT projectsPeriods_id id, projectsPeriods_name name, projectsPeriods_start s, projectsPeriods_end e FROM projectsPeriods WHERE projects_id = ? AND projectsPeriods_deleted = 0 ORDER BY projectsPeriods_rank", [project]);
const booking = (id: number) => { const row = dbQuery<{ s: string; e: string }>("SELECT projectsResources_start s, projectsResources_end e FROM projectsResources WHERE projectsResources_id = ?", [id])[0]; return [row.s, row.e]; };
const slotsOf = (id: number) => dbQuery<{ s: string; e: string }>("SELECT projectsResourcesPeriods_start s, projectsResourcesPeriods_end e FROM projectsResourcesPeriods WHERE projectsResources_id = ? ORDER BY 1", [id]).map((x) => [x.s, x.e]);

async function open(page: Page, email: string, password: string, url: string, instance?: number) {
  await blockOtherSites(page.context());
  await login(page, email, password);
  if (instance) await page.request.post("/api/instances/switch.php", { form: { instances_id: String(instance) } });
  await page.goto(url);
}

test("switching business on a record's page goes to its list, elsewhere it stays", async ({ page, playwright, tenants: { a, b, sharedUser, password } }) => {
  const asShared = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), sharedUser.email, password);
  const project = await newProject(asShared, a, sharedUser.id, DATES);
  await open(page, sharedUser.email, password, `/project/?id=${project}`, a.instanceId);
  const change = (to: Tenant) => page.evaluate((id) => (document.querySelector(`.changeInstanceActionButton[data-newinstance="${id}"]`) as HTMLElement).click(), to.instanceId);
  await Promise.all([page.waitForURL(/\/project\/list\.php/), change(b)]);
  await expect(page.locator("#notFound")).toHaveCount(0);
  await Promise.all([page.waitForEvent("load"), change(a)]);
  expect(page.url()).toMatch(/\/project\/list\.php/);
  // A page that would show the first business again doesn't
  await page.goto(`/assets.php?instance_id=${a.instanceId}`);
  await Promise.all([page.waitForURL((url) => !url.search.includes("instance_id")), change(b)]);
  await expect(page.locator("#notFound")).toHaveCount(0);
});

test("a code is only said to be at businesses where the user may see asset codes", async ({ playwright, tenants: { a, b, sharedUser, password } }) => {
  const asShared = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), sharedUser.email, password);
  const mine = newType(a, "R13own", 1), theirs = newType(b, "R13same", 1);
  dbQuery("UPDATE assets SET assets_tag = ? WHERE assets_id = ?", [tagOf(mine.assets[0]), theirs.assets[0]]);
  const same = async () => (await api(asShared, a)("/api/assets/barcodes/lookup.php", { text: tagOf(mine.assets[0]) })).response.sameCode;
  expect(await same()).toEqual([businessName(b)]);
  const [membership] = dbQuery<{ id: number; position: number; extra: string | null }>("SELECT userInstances_id id, userInstances.instancePositions_id position, userInstances_extraPermissions extra FROM userInstances JOIN instancePositions USING (instancePositions_id) WHERE users_userid = ? AND instances_id = ? AND userInstances_deleted = 0", [sharedUser.id, b.instanceId]);
  dbQuery("INSERT INTO instancePositions (instances_id, instancePositions_displayName, instancePositions_rank, instancePositions_actions, instancePositions_deleted) VALUES (?, 'R13 no codes', 99, 'PROJECTS:VIEW', 0)", [b.instanceId]);
  const [{ id: position }] = dbQuery<{ id: number }>("SELECT MAX(instancePositions_id) id FROM instancePositions WHERE instances_id = ?", [b.instanceId]);
  try {
    dbQuery("UPDATE userInstances SET instancePositions_id = ?, userInstances_extraPermissions = NULL WHERE userInstances_id = ?", [position, membership.id]);
    expect(await same()).toEqual([]);
  } finally {
    dbQuery("UPDATE userInstances SET instancePositions_id = ?, userInstances_extraPermissions = ? WHERE userInstances_id = ?", [membership.position, membership.extra, membership.id]);
    dbQuery("UPDATE instancePositions SET instancePositions_deleted = 1 WHERE instancePositions_id = ?", [position]);
  }
});

test("periods stay within the job's dates, and what is booked for them follows", async ({ page, asA, tenants: { a, password } }) => {
  const call = api(asA, a);
  await asA.page("/instances/resourceTypes.php");
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const save = (periods: { id?: number | string; name: string; start: string; end: string }[]) => call("/api/projects/crewmail/periods.php", { projects_id: project, periods: periods.map((p) => ({ id: "", ...p })) });
  const refused = await save([{ name: "Rigging", start: "2034-05-09 08:00", end: "2034-05-10 12:00" }]);
  expect(refused.result).toBe(false);
  expect(refused.error.message).toContain(`"Rigging" is outside the job's dates`);
  expect(periodsOf(project)).toEqual([]);

  const saved = (await save([{ name: "Load-in", start: "2034-05-10 08:00", end: "2034-05-10 12:00" }, { name: "Show", start: "2034-05-12 18:00", end: "2034-05-12 23:00" }])).response.periods;
  const [loadIn, show] = saved.map((p: any) => p.projectsPeriods_id as number);
  const book = async (values: Record<string, unknown>) => { const made = await call("/api/projects/resources/save.php", { projects_id: project, resourceTypes_id: typeId(a, "crew"), projectsResources_title: `Hand ${run}`, ...values }); expect(made.result).toBe(true); return made.response.projectsResources_id as number; };
  const both = await book({ periods: `${loadIn},${show}`, users_userid: a.users.limited.id });
  const early = await book({ periods: String(show), projectsResources_start: "2034-05-12T16:00", projectsResources_end: "2034-05-12T23:00" }); // Two hours before it
  const free = await book({ projectsResources_start: "2034-05-11T09:00", projectsResources_end: "2034-05-11T17:00" });
  const visit = await book({ resourceTypes_id: typeId(a, "appointment"), projectsResources_start: "2034-05-11T09:00", projectsResources_end: "2034-05-11T10:00" });

  // A period's new time takes its bookings along, each as far from it as it was
  const moved = await save([{ id: loadIn, name: "Load-in", start: "2034-05-10 08:00", end: "2034-05-10 12:00" }, { id: show, name: "Show", start: "2034-05-12 19:00", end: "2034-05-13 01:00" }]);
  expect(moved.response.bookingsMoved).toBe(true);
  expect(slotsOf(both)).toEqual([["2034-05-10 08:00:00", "2034-05-10 12:00:00"], ["2034-05-12 19:00:00", "2034-05-13 01:00:00"]]);
  expect(booking(both)).toEqual(["2034-05-10 08:00:00", "2034-05-13 01:00:00"]);
  expect(booking(early)).toEqual(["2034-05-12 17:00:00", "2034-05-13 01:00:00"]);
  expect(booking(free)).toEqual(["2034-05-11 09:00:00", "2034-05-11 17:00:00"]);

  // The job moves over a change of the clocks: its periods and crew by as much as its start, on the clock; an appointment stays
  const dates = (start: string, end: string) => call("/api/projects/changeProjectDeliverDates.php", { projects_id: project, projects_dates_deliver_start: start, projects_dates_deliver_end: end });
  expect((await dates("2034-12-10 08:00:00", "2034-12-13 20:00:00")).response.changed).toBe(true);
  expect(periodsOf(project).map((p) => [p.s, p.e])).toEqual([["2034-12-10 08:00:00", "2034-12-10 12:00:00"], ["2034-12-12 19:00:00", "2034-12-13 01:00:00"]]);
  expect(booking(both)).toEqual(["2034-12-10 08:00:00", "2034-12-13 01:00:00"]);
  expect(booking(early)).toEqual(["2034-12-12 17:00:00", "2034-12-13 01:00:00"]);
  expect(booking(free)).toEqual(["2034-12-11 09:00:00", "2034-12-11 17:00:00"]);
  expect(booking(visit)).toEqual(["2034-05-11 09:00:00", "2034-05-11 10:00:00"]);

  // Shorter only: nothing moves, and what no longer fits is marked but can stay
  await dates("2034-12-10 08:00:00", "2034-12-12 20:00:00");
  expect(periodsOf(project)[1].s).toBe("2034-12-12 19:00:00");
  await open(page, a.users.full.email, password, `/project/?id=${project}`);
  const rows = page.locator("#ownPeriods tr");
  await expect(rows.locator(".periodOutside")).toHaveText("Outside the job's dates");
  const input = (row: number, field: number) => rows.nth(row).locator("input:not(.datesShown)").nth(field);
  await input(0, 0).fill("Build");
  await expect(page.locator("#periodsStatus")).toHaveText("Saved.");
  await input(0, 1).fill("2034-12-09T08:00");
  await expect(page.locator("#periodsStatus")).toContainText(`"Build" is outside the job's dates`);
  await input(0, 1).fill("2034-12-10T09:00");
  await expect.poll(() => booking(both)[0]).toBe("2034-12-10 09:00:00");
  // The Crew tab has the new times without loading the page again
  await expect(page.locator("#crewBookingsTable")).toContainText("09:00");
  await page.locator('#nav-bar a[href="#crew-view"]').click();
  await page.locator(`.crewEditButton[data-resourceid="${both}"], .crewBookingRow[data-resourceid="${both}"] .crewEditButton`).first().click();
  await expect(page.locator("#resourceModal")).toBeVisible();
  for (const dark of [1, 0]) {
    dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, a.users.full.id]);
    expect(summarise(await auditPage(page, `/project/?id=${project}`, `periods, dark=${dark}`))).toEqual([]);
  }
});

test("a sub-job's crew from the main job follows the sub-job's dates; use dates move a job without delivery dates", async ({ asA, tenants: { a } }) => {
  const call = api(asA, a);
  await asA.page("/instances/resourceTypes.php");
  const parent = await newProject(asA, a, a.users.full.id, DATES), child = await newProject(asA, a, a.users.full.id, DATES);
  await call("/api/projects/changeSubProject.php", { projects_id: child, projects_parent_project_id: parent });
  dbQuery("UPDATE projects SET projects_dates_use_start = projects_dates_deliver_start, projects_dates_use_end = projects_dates_deliver_end, projects_dates_deliver_start = NULL, projects_dates_deliver_end = NULL WHERE projects_id = ?", [child]);
  const period = (await call("/api/projects/crewmail/periods.php", { projects_id: child, periods: [{ id: "", name: "Party", start: "2034-05-11 18:00", end: "2034-05-11 23:00" }] })).response.periods[0].projectsPeriods_id;
  const id = (await call("/api/projects/resources/save.php", { projects_id: parent, resourceTypes_id: typeId(a, "crew"), periods: String(period) })).response.projectsResources_id;
  // The main job alone moves: the booking is for the sub-job's period, which didn't
  await call("/api/projects/changeProjectDeliverDates.php", { projects_id: parent, projects_dates_deliver_start: "2034-05-12 08:00:00", projects_dates_deliver_end: "2034-05-15 20:00:00" });
  expect(booking(id)).toEqual(["2034-05-11 18:00:00", "2034-05-11 23:00:00"]);
  expect((await call("/api/projects/changeProjectDates.php", { projects_id: child, projects_dates_use_start: "2034-05-12 08:00:00", projects_dates_use_end: "2034-05-15 20:00:00" })).result).toBe(true);
  expect(booking(id)).toEqual(["2034-05-13 18:00:00", "2034-05-13 23:00:00"]);
});

test("the timeline goes on in both directions and fetches a month when it comes into view", async ({ page, asA, tenants: { a, password } }) => {
  const now = new Date();
  const at = (months: number, day: number) => { const d = new Date(now.getFullYear(), now.getMonth() + months, day, 9); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")} 09:00:00`; };
  await asA.page("/instances/resourceTypes.php");
  const named = async (name: string, start: string, end: string) => { const id = await newProject(asA, a, a.users.full.id, { start, end }); dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [`${name} ${run}`, id]); return id; };
  // Over the change of the month: once, not once for each
  const over = await named("Over", at(3, 1), at(4, 3));
  await named("Past", at(-4, 10), at(-4, 12));
  // Crew booked away from the job's dates: the job is there too
  const away = await named("Away", at(9, 1), at(9, 3));
  await api(asA, a)("/api/projects/resources/save.php", { projects_id: away, resourceTypes_id: typeId(a, "crew"), projectsResources_title: `Prep ${run}`, users_userid: a.users.limited.id, projectsResources_start: at(3, 25).slice(0, 16), projectsResources_end: at(3, 26).slice(0, 16) });

  const asked: string[] = [], errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await open(page, a.users.full.email, password, "/project/list.php"); // Signing in passes the dashboard, which has a timeline too
  page.on("request", (r) => { if (r.url().includes("dashboard/timeline.php")) asked.push(new URLSearchParams(r.postData()!).get("start")!); });
  await page.goto("/instances/calendar.php#timeline");
  const tl = page.locator("#timeline"), row = (name: string) => tl.locator(".tl-row", { hasText: `${name} ${run}` });
  await expect(tl.locator(".tl-row").first()).toBeVisible();
  await page.waitForTimeout(500);
  expect(asked.length).toBeLessThanOrEqual(1); // This month came with the page; the next only when today is near its end
  await expect(row("Over")).toHaveCount(0);
  const day = (await tl.locator(".tl-day").first().boundingBox())!.width;
  const scrollTo = async (date: string) => {
    const by = Math.round((Date.parse(`${date.slice(0, 10)}T00:00:00Z`) - Date.UTC(now.getFullYear(), now.getMonth(), now.getDate())) / 86400000) * day;
    await page.locator(".timelineMove[data-move='0']").click();
    await tl.evaluate((el, x) => { el.scrollLeft += x; }, by);
  };
  await scrollTo(at(3, 24));
  await expect(row("Over")).toHaveCount(1);
  await expect(row("Over")).toBeVisible();
  await expect(row("Away").locator(".tl-bar.is-booked")).toHaveCount(1);
  await expect(row("Away").locator(".tl-bar.is-slot")).toHaveCount(0);
  await scrollTo(at(4, 1));
  await expect(tl.locator(".tl-day.is-month").first()).toBeAttached();
  await expect(row("Over").locator(".tl-bar.is-slot")).toHaveCount(1);
  expect(asked).not.toContain(at(2, 1).slice(0, 10)); // Passed, not fetched
  expect(new Set(asked).size).toBe(asked.length); // None twice
  await page.locator('.timelineMode[data-mode="lanes"]').click();
  await expect(tl.locator(`.tl-bar[title*="Prep ${run}"], .tl-beside[title*="Prep ${run}"]`).first()).toBeAttached();
  await page.locator('.timelineMode[data-mode="jobs"]').click();
  await scrollTo(at(-4, 9));
  await expect(row("Past")).toBeVisible();
  await expect(row("Over")).toHaveCount(0);
  // Years away
  for (let i = 0; i < 45; i++) await page.locator(".timelineMove[data-move='1']").click();
  await expect(page.locator("#timelineTitle")).toHaveText(new Date(now.getFullYear(), now.getMonth() + 41, 1).toLocaleDateString("en-GB", { month: "long", year: "numeric" }));
  expect(errors).toEqual([]);
  expect(over).toBeGreaterThan(0);
});

test("staff on days apart is written with those days, on the Finance tab and the documents", async ({ asA, tenants: { a } }) => {
  const call = api(asA, a);
  await asA.page("/instances/resourceTypes.php");
  const project = await newProject(asA, a, a.users.full.id, { start: "2034-12-01 06:00:00", end: "2034-12-25 23:00:00" });
  dbQuery("INSERT INTO crewRoles (instances_id, crewRoles_name, crewRoles_dayRate, crewRoles_rank, crewRoles_deleted) VALUES (?, ?, 20000, 0, 0)", [a.instanceId, `Driver ${run}`]);
  const [{ id: role }] = dbQuery<{ id: number }>("SELECT MAX(crewRoles_id) id FROM crewRoles WHERE instances_id = ?", [a.instanceId]);
  try {
    const periods = (await call("/api/projects/crewmail/periods.php", { projects_id: project, periods: [{ id: "", name: "Load in", start: "2034-12-01 06:00", end: "2034-12-01 22:00" }, { id: "", name: "Load out", start: "2034-12-24 06:00", end: "2034-12-25 22:00" }] })).response.periods;
    const made = await call("/api/projects/resources/save.php", { projects_id: project, resourceTypes_id: typeId(a, "crew"), crewRoles_id: role, periods: periods.map((p: any) => p.projectsPeriods_id).join(",") });
    expect(Number(made.response.price)).toBe(60000);
    const page = (await asA.page(`/project/?id=${project}`)).body;
    expect(page.slice(page.indexOf("crewFinanceRow"))).toMatch(/3 days, 01\.12\., 24\.12\. &ndash; 25\.12\./);
    const invoice = (await asA.page(`/project/projectInvoice.php?id=${project}&type=invoice&finance=1&staff=1&prices=1`)).body;
    const written = invoice.replace(/\\u([0-9A-Fa-f]{4})|\\x([0-9A-Fa-f]{2})/g, (_, long, short) => String.fromCharCode(parseInt(long || short, 16)));
    expect(written).toContain(`Driver ${run}, 3 days (01.12., 24.12. - 25.12.)`);
  } finally {
    dbQuery("UPDATE crewRoles SET crewRoles_deleted = 1 WHERE crewRoles_id = ?", [role]);
  }
});

test("the units of a type show where each one is: out on a job, scanned somewhere, or unknown", async ({ asA, tenants: { a } }) => {
  await asA.page("/instances/resourceTypes.php");
  const type = newType(a, "R13where", 3);
  const cell = async (unit: number) => {
    const body = (await asA.page(`/asset.php?id=${type.id}`)).body, row = body.split("<tr>").find((part) => part.includes(`&asset=${type.assets[unit]}&`))!;
    return row.split('class="currentLocation">')[1].split("</td>")[0].replace(/<[^>]*>/g, "").trim();
  };
  expect(await cell(0)).toBe("-");
  dbQuery("INSERT INTO assetsBarcodes (assetsBarcodes_value, assetsBarcodes_type, assets_id, users_userid, assetsBarcodes_added) VALUES (?, 'CODE_128', ?, ?, NOW())", [`R13W${run}`, type.assets[1], a.users.full.id]);
  const [{ id: code }] = dbQuery<{ id: number }>("SELECT MAX(assetsBarcodes_id) id FROM assetsBarcodes WHERE assets_id = ?", [type.assets[1]]);
  dbQuery("INSERT INTO assetsBarcodesScans (assetsBarcodes_id, assetsBarcodesScans_timestamp, users_userid, assetsBarcodes_customLocation) VALUES (?, NOW(), ?, 'Truck 2')", [code, a.users.full.id]);
  expect(await cell(1)).toBe("Truck 2");
  const project = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [`Where ${run}`, project]);
  expect((await assign(asA, a, project, type.assets[1])).json.result).toBe(true);
  expect(await cell(1)).toBe("Truck 2"); // Booked, but still here
  dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, 'out round 13', 'out', 99)", [a.instanceId]);
  dbQuery("UPDATE assetsAssignments SET assetsAssignmentsStatus_id = (SELECT MAX(assetsAssignmentsStatus_id) FROM assetsAssignmentsStatus WHERE instances_id = ?) WHERE projects_id = ?", [a.instanceId, project]);
  expect(await cell(1)).toBe(`Where ${run}`);
  dbQuery("UPDATE assetsAssignments SET assetsAssignments_missing = NOW() WHERE projects_id = ?", [project]);
  expect(await cell(1)).toBe(`Where ${run} Missing`);
  expect(await cell(2)).toBe("-");
  dbQuery("UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_deleted = 1 WHERE assetsAssignmentsStatus_name = 'out round 13'");
});

test("the 404 page's lamps switch, and the calendar has its own place in the sidebar", async ({ page, tenants: { a, password } }) => {
  await open(page, a.users.full.email, password, "/404.php");
  const lamps = page.locator(".lamp"), say = page.locator("#lampsSay");
  for (const lamp of await lamps.all()) if ((await lamp.getAttribute("aria-pressed")) === "false") await lamp.dispatchEvent("click");
  await expect(say).toHaveText("All lamps on. Still no page.");
  for (const lamp of await lamps.all()) await lamp.dispatchEvent("click");
  await expect(say).toHaveText("Blackout. Now nobody will find it.");
  await expect(page.locator(".main-sidebar .nav-link[href$='/instances/calendar.php']")).toHaveCount(1);
  await expect(page.locator(".main-sidebar .nav-treeview .nav-link[href$='/instances/calendar.php']")).toHaveCount(0);
  for (const dark of [1, 0]) {
    dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, a.users.full.id]);
    expect(summarise(await auditPage(page, "/404.php", `404, dark=${dark}`))).toEqual([]);
  }
});
