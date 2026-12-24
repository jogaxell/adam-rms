import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { dbQuery, expect, newSession, seedTenants, succeeded, test, type Session, type Tenant } from "../tenants";
import { BASE_URL } from "../env";

/**
 * v2 step 12: the dashboard is made of cards each user arranges per business, with a default that depends on their
 * role; the old add/remove choice (users_widgets) carries over; and the calendar's look is a user setting.
 */

test.afterEach(() => {
  seedTenants(); // Roles, layouts and calendar style back to how they were
});

type Card = { id: string; size: string; hidden?: boolean; settings?: Record<string, unknown> };

/** The cards on the dashboard page, in order, as "id:size" */
async function cards(session: Session, instanceId?: number) {
  // Any API call naming a business makes it the session's current one
  if (instanceId) await session.api("/api/dashboard/timeline.php", { instances_id: instanceId, start: "2030-01-01" });
  const html = (await session.page("/")).body;
  return [...html.matchAll(/class="dashCard size-([sml])" data-card="(\w+)"/g)].map(([, size, id]) => `${id}:${size}`);
}
const ids = (list: string[]) => list.map((card) => card.split(":")[0]);
const save = (session: Session, t: Tenant, list: Card[]) => session.api("/api/dashboard/layout.php", { instances_id: t.instanceId, cards: JSON.stringify(list) });
const stored = (user: number, t: Tenant): Card[] | null => {
  const row = dbQuery<{ data: string }>("SELECT usersDashboards_data AS data FROM usersDashboards WHERE users_userid = ? AND instances_id = ?", [user, t.instanceId])[0];
  return row ? JSON.parse(row.data).cards ?? null : null;
};
/** Gives A's limited user exactly these permissions */
const role = (t: Tenant, permissions: string[]) => dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [permissions.join(","), t.positions.limited]);

test("a new user's dashboard depends on what their role can do", async ({ asLimitedA, tenants: { a } }) => {
  const see = ["PROJECTS:VIEW", "ASSETS:ASSET_TYPES:VIEW"];

  role(a, see); // A viewer: nothing to manage, pick or bill
  expect(ids(await cards(asLimitedA))).toEqual(["glance", "nextJobs", "calendar"]);

  role(a, [...see, "PROJECTS:CREATE", "PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS"]); // A project manager
  expect(ids(await cards(asLimitedA))).toEqual(["glance", "timeline", "attention", "nextJobs", "calendar"]);

  role(a, [...see, "PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS", "ASSETS:ASSET_BARCODES:VIEW", "MAINTENANCE_JOBS:VIEW"]); // Warehouse
  expect(ids(await cards(asLimitedA))).toEqual(["glance", "warehouse", "scan", "nextJobs", "myMaintenance"]);

  role(a, [...see, "PROJECTS:PROJECT_PAYMENTS:VIEW", "FINANCE:PAYMENTS_LEDGER:VIEW"]); // Finance
  expect(ids(await cards(asLimitedA))).toEqual(["glance", "nextJobs", "payments", "calendar"]);

  expect(stored(a.users.limited.id, a), "looking saves nothing, so the default follows the role").toBeNull();
});

test("cards need their permission and module, and hidden ones keep their place when they can't be seen", async ({ asA, asLimitedA, tenants: { a } }) => {
  const everything: Card[] = ["glance", "warehouse", "scan", "payments", "inspections", "maintenanceOutstanding", "userCount", "inventoryTotal", "calendar", "myCalendar", "links", "nonsense"].map((id) => ({ id, size: "m" }));
  role(a, ["PROJECTS:VIEW"]);
  expect(succeeded(await save(asLimitedA, a, everything))).toBe(true);
  expect(stored(a.users.limited.id, a)!.map((card) => card.id), "cards the role doesn't allow aren't saved").toEqual(["glance", "calendar", "myCalendar", "links"]);
  const html = (await asLimitedA.page("/")).body;
  for (const id of ["warehouse", "payments", "userCount", "inventoryTotal"]) expect(html).not.toContain(`"${id}":{`);

  expect(succeeded(await save(asA, a, everything))).toBe(true);
  expect(ids(await cards(asA))).toContain("payments");
  try {
    dbQuery("UPDATE instances SET instances_modules = ? WHERE instances_id = ?", [JSON.stringify({ finance: false, maintenance: false, inspections: false, scanning: false, crew: false }), a.instanceId]);
    expect(ids(await cards(asA))).toEqual(["glance", "warehouse", "userCount", "inventoryTotal", "calendar", "links"]);
    expect(succeeded(await save(asA, a, [{ id: "links", size: "s" }, { id: "glance", size: "l" }]))).toBe(true);
  } finally {
    dbQuery("UPDATE instances SET instances_modules = NULL WHERE instances_id = ?", [a.instanceId]);
  }
  const after = ids(await cards(asA));
  expect(after.slice(0, 2)).toEqual(["links", "glance"]);
  for (const id of ["payments", "scan", "inspections", "maintenanceOutstanding", "myCalendar"]) expect(after).toContain(id);
});

test("a layout is saved per user and business, with sizes and settings checked, and can be reset", async ({ playwright, asA, tenants: { a, b, sharedUser, password } }) => {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const shared = await newSession(request, sharedUser.email, password);
  const defaults = await cards(shared, b.instanceId);

  expect(succeeded(await save(shared, a, [
    { id: "links", size: "s", settings: { pages: ["account", "evil"] } },
    { id: "timeline", size: "s", settings: { days: "21", mine: true, statuses: [String(a.projectStatusIds.first), String(b.projectStatusIds.first)], extra: "x" } },
    { id: "nextJobs", size: "m", hidden: true, settings: { count: "9999" } },
  ]))).toBe(true);
  const saved = stored(sharedUser.id, a)!;
  expect(saved.map((card) => [card.id, card.size, card.hidden])).toEqual([["links", "s", false], ["timeline", "l", false], ["nextJobs", "m", true]]);
  expect(saved[0].settings).toEqual({ pages: ["account"] });
  expect(saved[1].settings).toEqual({ days: "21", mine: true, statuses: [String(a.projectStatusIds.first)] });
  expect(saved[2].settings).toEqual([]);
  expect(await cards(shared, a.instanceId)).toEqual(["links:s", "timeline:l"]);

  expect(await cards(shared, b.instanceId), "the other business keeps its own").toEqual(defaults);
  expect(stored(sharedUser.id, b)).toBeNull();
  await cards(asA);
  expect(stored(a.users.full.id, a), "and so does another user").toBeNull();

  // Somebody else's business can't be named
  await save(asA, b, [{ id: "links", size: "s" }]);
  expect(stored(a.users.full.id, b)).toBeNull();

  expect(succeeded(await shared.api("/api/dashboard/layout.php", { instances_id: a.instanceId, reset: 1 }))).toBe(true);
  expect(stored(sharedUser.id, a)).toBeNull();
  expect(ids(await cards(shared, a.instanceId))).toContain("glance");
  await request.dispose();
});

test("widgets removed before the change stay removed, and the statistics page's buttons still work", async ({ asA, tenants: { a } }) => {
  dbQuery("UPDATE users SET users_widgets = 'userCount,myCalendar' WHERE users_userid = ?", [a.users.full.id]);
  expect(ids(await cards(asA))).toEqual(["glance", "timeline", "inventoryTotal", "maintenanceOutstanding", "storageUsage", "myMaintenance", "calendar"]);

  const toggle = (name: string) => asA.api("/api/account/widgetToggle.php", { widgetName: name });
  expect(succeeded(await toggle("userCount"))).toBe(true);
  expect(succeeded(await toggle("storageUsage"))).toBe(true);
  const now = ids(await cards(asA));
  expect(now).toContain("userCount");
  expect(now).not.toContain("storageUsage");
  expect(now).not.toContain("myCalendar");
  const [{ widgets }] = dbQuery<{ widgets: string }>("SELECT users_widgets AS widgets FROM users WHERE users_userid = ?", [a.users.full.id]);
  expect(widgets.split(",").sort()).toEqual(["myCalendar", "storageUsage"]);
});

test("a role's custom page still replaces the dashboard", async ({ asLimitedA, tenants: { a } }) => {
  dbQuery("UPDATE instancePositions SET cmsPages_id = ? WHERE instancePositions_id = ?", [a.cmsPageId, a.positions.limited]);
  const html = (await asLimitedA.page("/")).body;
  expect(html).toContain(`${a.marker} page`);
  expect(html).not.toContain('id="dashboard"');
});

async function open(page: Page, email: string, password: string) {
  await cacheCdn(page.context());
  await login(page, email, password);
  await page.goto("/");
}
const shown = (page: Page) => page.locator("#dashboard > .dashCard").evaluateAll((nodes) => nodes.map((node) => (node as HTMLElement).dataset.card));
const saved = (page: Page) => expect(page.locator("#dashboard")).not.toHaveAttribute("data-saving", "true");

test("edit mode moves, drags, resizes, hides, adds, sets up and resets cards", async ({ page, tenants: { a, password } }) => {
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await open(page, a.users.full.email, password);
  const start = await shown(page);
  expect(start.slice(0, 2)).toEqual(["glance", "timeline"]);
  await expect(page.locator(".dashControls").first()).toBeHidden();
  await page.getByRole("button", { name: "Edit dashboard" }).click();

  await page.getByRole("button", { name: "Move Timeline earlier" }).click();
  await saved(page);
  expect((await shown(page)).slice(0, 2)).toEqual(["timeline", "glance"]);

  await page.locator('[data-card="glance"] .dashHandle').dragTo(page.locator('[data-card="timeline"] .dashHandle'));
  await saved(page);
  expect((await shown(page)).slice(0, 2)).toEqual(["glance", "timeline"]);

  await page.getByRole("combobox", { name: "Size of Timeline" }).selectOption("m");
  await page.getByRole("button", { name: "Hide At a glance" }).click();
  await saved(page);
  await page.reload();
  await expect(page.locator('[data-card="timeline"]')).toHaveClass(/size-m/);
  expect(await shown(page)).not.toContain("glance");

  await page.getByRole("button", { name: "Edit dashboard" }).click();
  await page.getByRole("button", { name: "Add card" }).click();
  await page.locator('.dashAddCard[data-card="glance"]').click();
  await expect(page.locator('[data-card="glance"]')).toBeVisible();
  await expect(page.locator("body")).toHaveClass(/dashEditing/);

  await page.getByRole("button", { name: "Settings of Timeline" }).click();
  await page.locator(".dashSettingsForm [name='days']").selectOption("21");
  await page.locator(".dashSettingsForm [name='mine']").check({ force: true });
  await page.locator(".bootbox").getByRole("button", { name: "Save" }).click();
  await expect.poll(() => stored(a.users.full.id, a)?.find((card) => card.id === "timeline")?.settings).toMatchObject({ days: "21", mine: true });
  await page.waitForLoadState("load");
  await page.getByRole("button", { name: "Settings of Timeline" }).click();
  await expect(page.locator(".dashSettingsForm [name='days']")).toHaveValue("21");
  await expect(page.locator(".dashSettingsForm [name='mine']")).toBeChecked();
  await page.locator(".bootbox").getByRole("button", { name: "Cancel" }).click();

  await page.getByRole("button", { name: "Reset to default" }).click();
  await page.locator(".bootbox").getByRole("button", { name: "OK" }).click();
  await expect.poll(() => stored(a.users.full.id, a)).toBeNull();
  await expect.poll(() => shown(page).catch(() => [])).toEqual(start);
  expect(errors).toEqual([]);
});

test("the calendar is Timeline or Classic as each user chooses, everywhere", async ({ page, asA, asLimitedA, tenants: { a, password } }) => {
  const style = (id: number) => dbQuery<{ style: string }>("SELECT users_calendarStyle AS style FROM users WHERE users_userid = ?", [id])[0].style;
  expect(style(a.users.full.id)).toBe("timeline");
  await open(page, a.users.full.email, password);
  await expect(page.locator('[data-card="calendar"] .fc.fc-style-timeline')).toBeVisible();

  await page.goto("/instances/calendar.php");
  await page.locator('.calendarStyle[data-style="classic"]').click();
  await expect.poll(() => style(a.users.full.id)).toBe("classic");
  await expect(page.locator(".fc.fc-style-classic")).toBeVisible();
  await page.goto("/");
  await expect(page.locator('[data-card="calendar"] .fc.fc-style-classic')).toBeVisible();
  await page.goto(`/user.php?id=${a.users.full.id}`);
  await expect(page.locator("#users_calendarStyle")).toHaveValue("classic");
  expect(style(a.users.limited.id)).toBe("timeline");

  expect(succeeded(await asA.api("/api/account/calendarStyle.php", { style: "purple" }))).toBe(false);
  expect(style(a.users.full.id)).toBe("classic");
  expect(succeeded(await asLimitedA.api("/api/account/calendarStyle.php", { style: "classic", users_userid: a.users.full.id }))).toBe(true);
  expect([style(a.users.limited.id), style(a.users.full.id)]).toEqual(["classic", "classic"]);
});
