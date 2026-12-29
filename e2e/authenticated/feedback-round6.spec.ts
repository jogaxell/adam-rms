import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { auditOpen, summarise } from "../contrast";
import { login } from "../fixtures";
import { book, linesOf, newProject, newType, type Dates } from "../projects";
import { BASE_URL } from "../env";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/**
 * v2 feedback round 6: sessions that survive a new address and say when they end, the compact sidebar, material warnings
 * about shortages only, sub-hire counting towards a line, stock from another business, default periods edited as a list,
 * and the job overview's list of dates.
 */

const DATES: Dates = { start: "2036-03-02 09:00:00", end: "2036-03-04 18:00:00" };

async function open(page: Page, email: string, password: string, url: string) {
  await blockOtherSites(page.context());
  await login(page, email, password);
  await page.goto(url);
}
const material = async (session: Session, t: Tenant, endpoint: string, project: number, values: Record<string, unknown> = {}) =>
  (await session.api(`/api/projects/material/${endpoint}.php`, { instances_id: t.instanceId, projects_id: project, ...values } as any));

test("a session isn't tied to an address unless that is switched on", async ({ playwright, tenants: { a, password } }) => {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const saved = dbQuery<{ config_value: string }>("SELECT config_value FROM config WHERE config_key = 'AUTH_SESSION_BIND_IP'");
  const ask = async (ip: string) => (await (await request.post("/api/account/basicDetails.php", { headers: { "X-Forwarded-For": ip } })).json()) as any;
  try {
    dbQuery("DELETE FROM config WHERE config_key = 'AUTH_SESSION_BIND_IP'");
    await newSession(request, a.users.full.email, password);
    expect((await ask("203.0.113.9")).error?.code).not.toBe("AUTH");
    dbQuery("INSERT INTO config (config_key, config_value) VALUES ('AUTH_SESSION_BIND_IP', 'Enabled')");
    expect((await ask("203.0.113.9")).error).toMatchObject({ code: "AUTH" });
  } finally {
    dbQuery("DELETE FROM config WHERE config_key = 'AUTH_SESSION_BIND_IP'");
    for (const row of saved) dbQuery("INSERT INTO config (config_key, config_value) VALUES ('AUTH_SESSION_BIND_IP', ?)", [row.config_value]);
    await request.dispose();
  }
});

test("a session that has ended is said so, and signing in leads back to the page", async ({ page, asA, tenants: { a, password } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await open(page, a.users.full.email, password, `/project/?id=${project}#assets-view`);
  await expect(page.locator("#materialAddSearch")).toBeVisible();
  await page.context().clearCookies();
  await page.locator("#materialAddSearch").fill("anything");
  await expect(page.locator("#sessionEnded")).toContainText("Your session has ended");
  await expect(page.locator("body")).not.toContainText("AUTH FAIL");
  // Neither a second dialog nor the "encountered an error" one
  await page.evaluate("ajaxcall('account/basicDetails.php', {}, function () {})");
  await page.waitForTimeout(500);
  await expect(page.locator("#sessionEnded")).toHaveCount(1);
  await expect(page.locator(".bootbox")).toHaveCount(0);
  await page.locator("#sessionEndedSignIn").click();
  await page.locator("#emailInput").fill(a.users.full.email);
  await page.locator("#passwordInput").fill(password);
  await page.getByRole("button", { name: "Login" }).click();
  await page.waitForURL(new RegExp(`/project/\\?id=${project}#assets-view$`));
});

test("signing in only ever leads back to a page of this site", async ({ playwright, tenants: { a, password } }) => {
  const redirect = async (returnTo: string) => {
    const request = await playwright.request.newContext({ baseURL: BASE_URL });
    await request.get(`/login/?return=${encodeURIComponent(returnTo)}`);
    const response = await (await request.post("/api/login/login.php", { form: { formInput: a.users.full.email, password } })).json();
    await request.dispose();
    return response.response.redirect as string;
  };
  expect(await redirect(`${BASE_URL}/assets.php?page=2`)).toBe(`${BASE_URL}/assets.php?page=2`);
  for (const bad of ["https://attacker.example/", `${BASE_URL}.attacker.example/`, "//attacker.example", "javascript:alert(1)"]) {
    expect(await redirect(bad), bad).not.toContain("attacker");
    expect(await redirect(bad), bad).not.toContain("javascript");
  }
});

test("projects in the sidebar are one compact line, finger sized on touch screens", async ({ browser, page, asA, tenants: { a, password } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("UPDATE projects SET projects_name = 'A job with a very long name that would not fit into the side menu on one line at all' WHERE projects_id = ?", [project]);
  const height = (p: Page) => p.locator(`.nav-sidebar a[href$="/project/?id=${project}"]`).evaluate((e) => e.getBoundingClientRect().height);
  await open(page, a.users.full.email, password, "/");
  expect(await height(page)).toBeGreaterThanOrEqual(25);
  expect(await height(page)).toBeLessThanOrEqual(29);
  // The long name is cut off inside the menu rather than widening its row past it
  expect(await page.locator(`.nav-sidebar a[href$="/project/?id=${project}"]`).evaluate((e) => e.getBoundingClientRect().right - e.closest(".sidebar")!.getBoundingClientRect().right)).toBeLessThanOrEqual(0);
  const touch = await browser.newContext({ baseURL: BASE_URL, viewport: { width: 1200, height: 800 }, hasTouch: true, isMobile: true });
  const phone = await touch.newPage();
  await open(phone, a.users.full.email, password, "/");
  expect(await height(phone)).toBeGreaterThanOrEqual(36);
  await touch.close();
});

test("only lines whose asset decides what else is booked are marked to choose", async ({ page, asA, tenants: { a, password } }) => {
  const rack = newType(a, "Choose rack", 2), amp = newType(a, "Choose amp", 1), plain = newType(a, "Choose plain", 2);
  expect((await asA.api("/api/assets/linkAsset.php", { instances_id: a.instanceId, assets_id: amp.assets[0], assets_linkedTo: rack.assets[0], fixed: 1 })).json.result).toBe(true);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, rack.id, 1);
  await book(asA, a, project, plain.id, 1);
  await open(page, a.users.full.email, password, `/project/?id=${project}#assets-view`);
  await expect(page.locator(".materialLine", { hasText: "Choose rack" }).locator(".materialChooseAhead")).toBeVisible();
  await expect(page.locator(".materialLine", { hasText: "Choose plain" }).locator(".materialChooseAhead")).toHaveCount(0);
  await expect(page.locator('#needsAttention [data-attention="choose"]')).toHaveCount(0);
});

test("sub-hired units count towards the line: enough, more than needed, or still short", async ({ page, asA, tenants: { a, password } }) => {
  const type = newType(a, "Supply", 8);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 10);
  const line = linesOf(project)[0].id;
  const hire = async (quantity: number, id?: number) => (await material(asA, a, "subHire", project, { projectsLines_id: line, quantity, ...(id ? { projectsSubHires_id: id } : {}) })).json.response.projectsSubHires_id as number;
  const id = await hire(2);
  await open(page, a.users.full.email, password, `/project/?id=${project}#assets-view`);
  const supply = page.locator(".materialSupply");
  await expect(supply).toHaveText("8 own + 2 sub-hired");
  await expect(supply).not.toContainText("more");
  await expect(supply).toHaveClass(/text-success/);
  await expect(page.locator('#needsAttention [data-attention="short"]')).toHaveCount(0);

  await hire(3, id);
  await page.reload();
  await expect(supply).toHaveText("8 own + 3 sub-hired · +1 more sub-hired than needed");

  await hire(1, id);
  await page.reload();
  await expect(supply).toHaveText("8 own + 1 sub-hired");
  await expect(supply).toHaveClass(/text-danger/);
  await expect(page.locator('#needsAttention [data-attention="short"]')).toHaveText("1 short");
});

test("stock is booked from another business only by those who belong to it", async ({ page, playwright, asA, tenants: { a, b, sharedUser, password } }) => {
  const theirs = newType(b, "Borrowed light", 3);
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const asShared = await newSession(request, sharedUser.email, password);
  const project = await newProject(asShared, a, sharedUser.id, DATES);

  // Someone who only belongs to A can't see or book B's stock
  for (const [endpoint, values] of [["search", { term: "Borrowed" }], ["pick", { assetTypes_id: theirs.id }], ["add", { assetTypes_id: theirs.id, quantity: 1 }]] as const) {
    const refused = (await material(asA, a, endpoint, project, { ...values, stockInstance: b.instanceId })).json;
    expect(refused.result, endpoint).toBe(false);
    expect(refused.error.message, endpoint).toContain("business");
  }
  expect((await material(asA, a, "add", project, { assetTypes_id: theirs.id, quantity: 1 })).json.result, "without saying whose").toBe(false);
  expect(linesOf(project)).toHaveLength(0);

  // Without the choice, only the job's own stock is found
  expect((await material(asShared, a, "search", project, { term: "Borrowed light" })).json.response.types).toEqual([]);
  const found = (await material(asShared, a, "search", project, { term: "Borrowed light", stockInstance: b.instanceId })).json.response;
  expect(found.types).toMatchObject([{ id: theirs.id, free: 3, owned: 3 }]);
  expect(found.packages).toEqual([]);

  await open(page, sharedUser.email, password, "/");
  await page.goto(`/api/instances/switch.php?instances_id=${a.instanceId}`);
  await page.goto(`/project/?id=${project}#assets-view`);
  await page.locator("#materialStockFrom").selectOption(String(b.instanceId));
  await page.locator("#materialAddSearch").fill("Borrowed light");
  await page.locator("#materialAddResults .dropdown-item").first().click();
  const dialog = page.locator(".bootbox");
  await expect(dialog).toContainText("3 of 3 free");
  await dialog.locator("#materialPickQuantity").fill("2");
  await dialog.getByRole("button", { name: "Add" }).click();
  const name = dbQuery<{ n: string }>("SELECT instances_name n FROM instances WHERE instances_id = ?", [b.instanceId])[0].n;
  await expect(page.locator(".materialLine .badge-info")).toHaveText(name);
  await expect(page.locator("#materialStockFrom")).toHaveValue(String(b.instanceId));
  expect(dbQuery<any>("SELECT projectsLines_stockInstance s FROM projectsLines WHERE projects_id = ?", [project])[0].s).toBe(b.instanceId);
  // Choosing offers that business's assets
  const line = linesOf(project)[0].id;
  const units = (await material(asShared, a, "units", project, { projectsLines_id: line })).json.response.units;
  expect(units.map((u: any) => u.assets_id).sort()).toEqual([...theirs.assets].sort());
  // Client documents don't say whose stock it is
  expect((await asShared.page(`/project/projectInvoice.php?id=${project}&type=quote&assets=1`)).body).not.toContain(name);
  await request.dispose();
});

test("default periods are a list like the default sections", async ({ page, tenants: { a, password } }) => {
  try {
    dbQuery("UPDATE instances SET instances_defaultPeriods = ? WHERE instances_id = ?", ['["Load-in","Show"]', a.instanceId]);
    await open(page, a.users.full.email, password, "/instances/jobSettings.php");
    const list = page.locator("#defaultPeriodList");
    await list.getByRole("button", { name: "Add a period" }).click();
    await list.locator("ol input").last().fill("Load-out");
    await list.locator("ol li").nth(1).getByRole("button", { name: "Move up" }).click();
    await list.locator("ol input").first().fill("Concert");
    await list.locator("ol li").nth(1).getByRole("button", { name: "Remove" }).click();
    await page.locator("#defaultPeriods").getByRole("button", { name: "Save" }).click();
    await expect.poll(() => dbQuery<any>("SELECT instances_defaultPeriods p FROM instances WHERE instances_id = ?", [a.instanceId])[0].p).toBe('["Concert","Load-out"]');
  } finally {
    dbQuery("UPDATE instances SET instances_defaultPeriods = NULL WHERE instances_id = ?", [a.instanceId]);
  }
});

test("the overview lists each period once, and a sub-job shows its main job", async ({ page, asA, tenants: { a, password } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-03-01 07:00:00", end: "2036-03-05 18:00:00" });
  dbQuery("UPDATE projects SET projects_name = 'Main festival', projects_dates_use_start = '2036-03-02 12:00:00', projects_dates_use_end = '2036-03-03 23:00:00' WHERE projects_id = ?", [project]);
  const sub = await newProject(asA, a, a.users.full.id, { start: "2036-03-03 08:00:00", end: "2036-03-03 20:00:00" });
  dbQuery("UPDATE projects SET projects_name = 'Side stage', projects_parent_project_id = ? WHERE projects_id = ?", [project, sub]);

  // A booking in two periods with a gap is listed at each of them, not as one long stretch
  await asA.page(`/instances/resourceTypes.php`); // A business gets its resource types when first looked at
  const saved = (await asA.api("/api/projects/crewmail/periods.php", { instances_id: a.instanceId, projects_id: project, periods: [
    { name: "Rigging", start: "2036-03-01 07:00", end: "2036-03-01 18:00" }, { name: "Get-out", start: "2036-03-05 08:00", end: "2036-03-05 14:00" },
  ] } as any)).json;
  const crew = dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 LIMIT 1", [a.instanceId])[0].id;
  const booked = (await asA.api("/api/projects/resources/save.php", { instances_id: a.instanceId, projects_id: project, resourceTypes_id: crew,
    projectsResources_title: "Stagehand", periods: saved.response.periods.map((p: any) => p.projectsPeriods_id).join(",") } as any)).json;
  expect(booked.result).toBe(true);

  await open(page, a.users.full.email, password, `/project/?id=${project}#calendar-view`);
  const schedule = page.locator("#jobSchedule");
  await expect(schedule).toBeVisible();
  await expect(page.locator('#nav-bar a[href="#calendar-view"]')).toHaveCount(0);
  // Each period once, with what is booked for it
  const periods = schedule.locator("#periodsTable tbody tr");
  await expect(periods).toHaveCount(2);
  await expect(periods.locator(".periodBookings")).toHaveText(["1 crew", "1 crew"]);
  // A period added on the page stays in the one list
  await page.locator("#periodAdd").click();
  const inputs = periods.last().locator("input:not(.datesShown)");
  await inputs.nth(1).fill("2036-03-04T08:00");
  await inputs.nth(2).fill("2036-03-04T12:00");
  await inputs.nth(0).fill("Strike");
  await expect(page.locator("#periodsStatus")).toHaveText("Saved.");
  await expect(periods).toHaveCount(3);
  // Bookings outside the periods stay on the Crew and Resources tabs
  const appointment = dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'appointment' AND resourceTypes_deleted = 0 LIMIT 1", [a.instanceId])[0].id;
  await asA.api("/api/projects/resources/save.php", { instances_id: a.instanceId, projects_id: project, resourceTypes_id: appointment,
    projectsResources_title: "Site visit", projectsResources_start: "2036-02-20 10:00", projectsResources_end: "2036-02-20 11:00" } as any);
  await page.reload();
  await expect(schedule.locator("#periodsTable tbody tr")).toHaveCount(3);
  await expect(schedule).not.toContainText("Site visit");

  await page.locator("#subJobsOverview").getByRole("link", { name: /Side stage/ }).click();
  await expect(page.locator(".jobDatesParent")).toContainText("Main job: Main festival");
  await page.locator(".jobDatesParent a").click();
  await page.waitForURL(new RegExp(`id=${project}$`));
});

test("the overview's dates and the material marks are readable in light and dark", async ({ page, asA, tenants: { a, password } }) => {
  const rack = newType(a, "Read rack", 1), amp = newType(a, "Read amp", 1), supply = newType(a, "Read supply", 1);
  await asA.api("/api/assets/linkAsset.php", { instances_id: a.instanceId, assets_id: amp.assets[0], assets_linkedTo: rack.assets[0], fixed: 1 });
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const sub = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("UPDATE projects SET projects_parent_project_id = ? WHERE projects_id = ?", [project, sub]);
  await book(asA, a, project, rack.id, 1);
  // One line with too many sub-hired, one still short
  for (const [quantity, hired] of [[1, 1], [4, 1]]) {
    const other = quantity === 1 ? supply : newType(a, "Read short", 1);
    await book(asA, a, project, other.id, quantity);
    await material(asA, a, "subHire", project, { projectsLines_id: linesOf(project).find((l) => l.type === other.id)!.id, quantity: hired });
  }
  try {
    await open(page, a.users.full.email, password, "/");
    for (const dark of [0, 1]) {
      dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, a.users.full.id]);
      for (const [id, root] of [[project, "#jobSchedule"], [sub, "#jobSchedule"]] as const) {
        await page.goto(`/project/?id=${id}`);
        await expect(page.locator(root)).toBeVisible();
        expect(summarise(await auditOpen(page, "job", "dates", root)), `dark=${dark}`).toEqual([]);
      }
      await page.goto(`/project/?id=${project}#assets-view`);
      await expect(page.locator(".materialSupply")).toHaveCount(2);
      expect(summarise(await auditOpen(page, "job", "material", "#assets-view")), `dark=${dark}`).toEqual([]);
    }
  } finally {
    dbQuery("UPDATE users SET users_dark_mode = 0 WHERE users_userid = ?", [a.users.full.id]);
  }
});
