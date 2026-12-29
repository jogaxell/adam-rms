import { BASE_URL, TEST_USER } from "../env";
import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { dbQuery, expect, formData, newSession, succeeded, test, type Session, type Tenant } from "../tenants";

/**
 * Feedback round 4: a switched-off Vehicles module leaves no vehicle booking behind; every server setting is on
 * exactly one page; job settings have their own entry under the business settings.
 */

let admin: Session;
test.beforeAll(async ({ playwright }) => {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  admin = await newSession(request, TEST_USER.email, TEST_USER.password);
  await admin.page("/"); // A server admin without a business gets one picked, and is sent to Businesses, on the first page
});

const run = Date.now().toString(36).toUpperCase();
const call = (session: Session, t: Tenant) => (endpoint: string, params: Parameters<Session["api"]>[1]) => session.api(endpoint, { instances_id: t.instanceId, ...params });

test("with Vehicles switched off, jobs show and take no vehicle bookings, and nothing is lost", async ({ asA, tenants: { a } }) => {
  const api = call(asA, a);
  const ok = async (endpoint: string, params: Parameters<Session["api"]>[1]) => {
    const json = (await api(endpoint, params)).json;
    expect(json, endpoint).toMatchObject({ result: true });
    return json;
  };
  const vehicle = (await ok("/api/vehicles/save.php", { vehicles_name: `Lorry ${run}` })).response.vehicles_id;
  const project = (await ok("/api/projects/new.php", { projects_name: `Modules ${run}`, projects_manager: a.users.full.id, projectsType_id: a.projectTypeId })).response.projects_id;
  await asA.page(`/project/?id=${project}`); // The default resource types come with the first look
  const type = (kind: string) => dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = ? AND resourceTypes_deleted = 0 LIMIT 1", [a.instanceId, kind])[0].id;
  const booking = { projects_id: project, resourceTypes_id: type("vehicle"), vehicles_id: vehicle, projectsResources_title: `Run ${run}`, projectsResources_start: "2037-01-05 08:00", projectsResources_end: "2037-01-05 12:00" };
  const id = (await ok("/api/projects/resources/save.php", booking)).response.projectsResources_id;
  expect((await asA.page(`/project/?id=${project}`)).body).toContain(`Run ${run}`);
  dbQuery("UPDATE projects SET projects_dates_use_start = '2037-01-05 08:00', projects_dates_use_end = '2037-01-05 18:00' WHERE projects_id = ?", [project]);
  const timeline = async () => (await api("/api/dashboard/timeline.php", { start: "2037-01-05", days: 2 })).body;
  expect(await timeline()).toContain(`Run ${run}`);

  try {
    dbQuery("UPDATE instances SET instances_modules = ? WHERE instances_id = ?", [JSON.stringify({ vehicles: false }), a.instanceId]);
    const page = (await asA.page(`/project/?id=${project}`)).body;
    for (const gone of [`Run ${run}`, `Lorry ${run}`, 'id="resourceVehicle"', `data-typeid="${type("vehicle")}"`]) expect(page, gone).not.toContain(gone);
    expect(page).toContain('id="resourceForm"'); // Crew and the rest still book

    for (const [endpoint, params] of [
      ["/api/projects/resources/save.php", booking],
      ["/api/projects/resources/save.php", { ...booking, projectsResources_id: id, resourceTypes_id: type("appointment") }],
      ["/api/projects/resources/delete.php", { projectsResources_id: id }],
      ["/api/projects/transport/save.php", { projects_id: project, vehicles_id: vehicle, distanceKm: "10" }],
      ["/api/resourceTypes/save.php", { resourceTypes_name: "Van", resourceTypes_kind: "vehicle" }],
    ] as const) {
      expect((await api(endpoint, params)).json, endpoint).toMatchObject({ result: false, error: { code: "MODULE-OFF" } });
    }
    const off = await timeline();
    expect(off).toContain(`Modules ${run}`);
    for (const gone of [`Run ${run}`, `Lorry ${run}`]) expect(off, gone).not.toContain(gone);
  } finally {
    dbQuery("UPDATE instances SET instances_modules = NULL WHERE instances_id = ?", [a.instanceId]);
  }
  expect((await asA.page(`/project/?id=${project}`)).body).toContain(`Run ${run}`);
});

const sections = ["general", "branding", "email", "files", "signin", "providers", "security", "privacy"];
const serverPages = [...sections.map((s) => `/server/config.php?section=${s}`), "/server/backups.php", "/server/updates.php", "/server/instances.php", "/server/analytics/"];

test("every server setting is on exactly one page, and the old addresses still lead there", async ({ asA }) => {
  const seen = new Map<string, string[]>();
  for (const url of serverPages) {
    const { body, status } = await admin.page(url);
    expect(status, url).toBe(200);
    for (const [, key] of body.matchAll(/<(?:input|select)[^>]*\s(?:name|id)="([A-Z][A-Z0-9_]*(?:Key)?)"/g)) {
      if (!seen.get(key)?.includes(url)) seen.set(key, [...(seen.get(key) ?? []), url]);
    }
  }
  expect([...seen].filter(([, urls]) => urls.length > 1)).toEqual([]);
  const where = (key: string) => seen.get(key)?.[0];
  expect(where("BACKUPS_KEEP")).toBe("/server/backups.php");
  expect(where("UPDATES_REPOSITORY")).toBe("/server/updates.php");
  expect(where("NEW_INSTANCE_ENABLED")).toBe("/server/instances.php");
  expect(where("ANALYTICS_RETENTION_DAYS")).toBe("/server/analytics/");
  for (const key of ["ROOTURL", "BRANDING_TITLE", "EMAILS_PROVIDER", "FILES_ENABLED", "AUTH_SIGNUP_ENABLED", "AUTH_PROVIDERS_GOOGLE_KEYS_ID", "CSP_ENABLED", "TELEMETRY_MODE"]) expect(seen.has(key), key).toBe(true);

  for (const [old, now] of [["backups", "Backup settings"], ["updates", "Update settings"], ["accounts", "Sign-up &amp; sessions"]]) {
    expect((await admin.page(`/server/config.php?section=${old}`)).body, old).toContain(now);
  }
  for (const url of serverPages) expect((await asA.page(url)).body, url).not.toContain('id="configForm"');
});

test("a server page saves its own settings only", async ({ asA }) => {
  const value = (key: string) => dbQuery<{ v: string }>("SELECT config_value v FROM config WHERE config_key = ?", [key])[0]?.v ?? null;
  const before = dbQuery<{ config_key: string; config_value: string }>("SELECT * FROM config WHERE config_key IN ('BACKUPS_KEEP', 'BRANDING_TITLE')");
  const save = (session: Session) => session.api("/server/backups.php", { changingConfigUsingConfigFormTwig: "true", BACKUPS_KEEP: "9", BACKUPS_INTERVAL_HOURS: "24", BRANDING_TITLE: "Smuggled" });
  try {
    const keep = value("BACKUPS_KEEP");
    await save(asA);
    expect(value("BACKUPS_KEEP")).toBe(keep);
    await save(admin);
    expect(value("BACKUPS_KEEP")).toBe("9");
    expect(value("BRANDING_TITLE")).not.toBe("Smuggled");
  } finally {
    dbQuery("DELETE FROM config WHERE config_key IN ('BACKUPS_KEEP', 'BRANDING_TITLE')");
    for (const row of before) dbQuery("INSERT INTO config (config_key, config_value) VALUES (?, ?)", [row.config_key, row.config_value]);
  }
});

test("server pages have a sidebar of their own, one entry each", async ({ page }) => {
  await blockOtherSites(page.context());
  await login(page);
  const sidebar = page.locator(".main-sidebar .nav-sidebar");
  await page.goto("/");
  await sidebar.getByRole("link", { name: "Server settings" }).click();
  await expect(sidebar.locator(".nav-link.active")).toContainText("General");
  const labels = (await sidebar.locator("a.nav-link p").allTextContents()).map((t) => t.trim());
  expect(new Set(labels).size).toBe(labels.length);
  for (const label of ["Branding", "Sign-in providers", "Backups", "Updates", "Businesses", "Telemetry & errors"]) expect(labels).toContain(label);
  // A link from before (a #section of the one config page)
  await page.goto("/server/config.php#email");
  await page.waitForURL(/section=email/);
  await page.goto("/server/config.php#backups");
  await page.waitForURL(/server\/backups\.php/);
  await expect(sidebar.locator(".nav-link.active")).toContainText("Backups");
});

test("job settings are their own entry under Jobs, and save", async ({ page, tenants: { a, password } }) => {
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  const row = () => dbQuery<{ block: number; sort: string | null }>("SELECT instances_blockOverbooking block, instances_projectsSidebarSort sort FROM instances WHERE instances_id = ?", [a.instanceId])[0];
  const before = row();
  try {
    await page.goto("/instances/settings.php");
    await expect(page.locator("#allowOverbooking, #jobNumberFormat, #defaultPeriods, #defaultSections")).toHaveCount(0);
    await page.locator(".main-sidebar").getByRole("link", { name: "Job settings" }).click();
    for (const id of ["#jobNumberFormat", "#projectOrderForm", "#bookingForm", "#defaultPeriods", "#defaultSections"]) await expect(page.locator(id)).toBeVisible();
    await page.locator('label[for="allowOverbooking"]').click();
    await page.locator("#bookingForm").getByRole("button", { name: "Save" }).click();
    await expect.poll(() => row().block).toBe(before.block ? 0 : 1);
    await page.locator("#projectOrder").selectOption("name");
    await page.locator("#projectOrderForm").getByRole("button", { name: "Save" }).click();
    await expect.poll(() => row().sort).toBe("name");
  } finally {
    dbQuery("UPDATE instances SET instances_blockOverbooking = ?, instances_projectsSidebarSort = ? WHERE instances_id = ?", [before.block, before.sort, a.instanceId]);
  }
});
