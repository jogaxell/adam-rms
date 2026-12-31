import { blockOtherSites } from "../offline";
import { BASE_URL, TEST_USER } from "../env";
import { login } from "../fixtures";
import { dbQuery, expect, mentions, newSession, test, type Session, type Tenant } from "../tenants";

/**
 * v2 step 10: the telemetry question on the first setup screen, asset tags per business, what a new business starts
 * with, the "Add standard ..." buttons and the list of roles.
 */

const TYPES = ["Full Service", "Dry Hire", "Service without material", "Material Sale"];
const STATUSES = ["Added to RMS", "Potential project", "Planning in progress", "Quote sent", "Confirmed", "Prep", "Checked out", "Check-in overdue",
  "Returned", "Material missing", "Checked in", "Cancelled", "Awaiting payment", "Completed", "Sale completed"];
const ASSET_STATUSES = ["Pending pick", "Prepping", "Dispatched", "Back"];
const CREW_ROLES = ["Sound engineer (FOH)", "Monitor engineer", "Lighting technician", "Lighting operator", "Video technician",
  "Rigger", "Stagehand", "Stage manager", "Driver", "Project lead"];

const names = (table: string, instance: number, order: string) =>
  dbQuery<{ n: string }>(`SELECT ${table}_name n FROM ${table} WHERE instances_id = ? AND ${table}_deleted = 0 ORDER BY ${order}`, [instance]).map((row) => row.n);

async function newBusiness(session: Session): Promise<number> {
  const created = (await session.api("/api/instances/new.php", { instances_name: `Defaults ${Date.now()}`, instances_website: "", instances_email: "", instances_phone: "", role: "Owner" })).json;
  expect(created.result).toBe(true);
  return created.response.instanceid;
}
const removeBusiness = (id: number) => dbQuery("UPDATE instances SET instances_deleted = 1 WHERE instances_id = ?", [id]);

test("a new business starts with the standard types, statuses, asset statuses and crew roles; others stay as they are", async ({ asA, tenants: { a } }) => {
  const counts = () => ["projectsTypes", "projectsStatuses", "assetsAssignmentsStatus", "crewRoles"].map((table) => names(table, a.instanceId, `${table}_name`));
  const before = counts();
  const id = await newBusiness(asA);
  try {
    const types = dbQuery<Record<string, any>>("SELECT * FROM projectsTypes WHERE instances_id = ? ORDER BY projectsTypes_id", [id]);
    expect(types.map((t) => t.projectsTypes_name)).toEqual(TYPES);
    const off = (t: Record<string, any>) => ["finance", "files", "assets", "client", "venue", "notes", "crew"].filter((o) => !Number(t[`projectsTypes_config_${o}`]));
    expect(types.map(off)).toEqual([[], ["venue", "crew"], ["assets"], ["crew"]]);

    const statuses = dbQuery<Record<string, any>>("SELECT * FROM projectsStatuses WHERE instances_id = ? ORDER BY projectsStatuses_rank", [id]);
    expect(statuses.map((s) => s.projectsStatuses_name)).toEqual(STATUSES);
    expect(statuses.map((s) => s.projectsStatuses_stockEffect)).toEqual([...Array(4).fill("hold"), ...Array(6).fill("book"), ...Array(5).fill("release")]);
    // Releasing stock closes the job, except Awaiting payment: its money is still outstanding
    expect(statuses.map((s) => Number(s.projectsStatuses_assetsReleased))).toEqual(statuses.map((s) => (s.projectsStatuses_stockEffect === "release" && s.projectsStatuses_name !== "Awaiting payment" ? 1 : 0)));

    expect(dbQuery<any>("SELECT assetsAssignmentsStatus_name n, assetsAssignmentsStatus_step s FROM assetsAssignmentsStatus WHERE instances_id = ? ORDER BY assetsAssignmentsStatus_order", [id]))
      .toEqual(ASSET_STATUSES.map((n, i) => ({ n, s: ["pick", "prepared", "out", "back"][i] })));
    expect(names("crewRoles", id, "crewRoles_rank")).toEqual(CREW_ROLES);
    expect(counts()).toEqual(before);
  } finally {
    removeBusiness(id);
  }
});

const sets = [
  { endpoint: "instances/projectTypes/addDefaults.php", page: "instances/projectTypes.php", table: "projectsTypes", order: "projectsTypes_id", all: TYPES },
  { endpoint: "instances/projectStatus/addDefaults.php", page: "instances/projectStatuses.php", table: "projectsStatuses", order: "projectsStatuses_rank", all: STATUSES },
  { endpoint: "instances/assetAssignmentStatus/addDefaults.php", page: "instances/configuration/asset-status.php", table: "assetsAssignmentsStatus", order: "assetsAssignmentsStatus_order", all: ASSET_STATUSES },
  { endpoint: "crewRoles/addDefaults.php", page: "instances/crewRoles.php", table: "crewRoles", order: "crewRoles_rank", all: CREW_ROLES },
];
for (const set of sets) {
  test(`"Add standard ..." of ${set.table} adds only the missing ones, at the end, once`, async ({ asA }) => {
    const id = await newBusiness(asA);
    try {
      const column = `${set.table}_name`;
      // One renamed in another case (still counts as there), one deleted and one of the business's own
      dbQuery(`UPDATE ${set.table} SET ${column} = UPPER(${column}) WHERE instances_id = ? AND ${column} = ?`, [id, set.all[0]]);
      dbQuery(`UPDATE ${set.table} SET ${set.table}_deleted = 1 WHERE instances_id = ? AND ${column} = ?`, [id, set.all[1]]);
      dbQuery(`UPDATE ${set.table} SET ${column} = 'Our own' WHERE instances_id = ? AND ${column} = ?`, [id, set.all[2]]);
      const add = async () => (await asA.api(`/api/${set.endpoint}`, { instances_id: id })).json;
      const first = await add();
      expect(first.result).toBe(true);
      expect(first.response.added).toEqual([set.all[1], set.all[2]]);
      const after = names(set.table, id, set.order);
      expect(after.slice(-2)).toEqual([set.all[1], set.all[2]]);
      expect(after).toContain(set.all[0].toUpperCase());
      expect(after).toContain("Our own");
      expect(after).toHaveLength(set.all.length + 1);
      expect((await add()).response.added).toEqual([]);
      expect(names(set.table, id, set.order)).toEqual(after);
      expect(dbQuery<any>("SELECT COUNT(*) n FROM auditLog WHERE auditLog_actionTable = ? AND auditLog_actionData LIKE ?", [set.table, `Standard %${set.all[1]}%`])[0].n).toBeGreaterThan(0);
    } finally {
      removeBusiness(id);
    }
  });

  test(`${set.page} has the "Add standard ..." button`, async ({ asA }) => {
    expect((await asA.page(`/${set.page}`)).body).toContain(`data-endpoint="${set.endpoint}"`);
  });
}

test("\"Add standard ...\" needs the permission that adds to that list", async ({ asLimitedA, tenants: { a } }) => {
  const counts = () => sets.map((set) => names(set.table, a.instanceId, set.order));
  const before = counts();
  for (const set of sets) {
    expect((await asLimitedA.api(`/api/${set.endpoint}`, { instances_id: a.instanceId })).json?.error?.code, set.endpoint).toBe("AUTH-ERROR");
  }
  expect(counts()).toEqual(before);
});

test("asset tags count up within each business", async ({ asA, tenants: { a, b } }) => {
  const highest = () => Math.max(0, ...dbQuery<{ t: string }>("SELECT assets_tag t FROM assets WHERE instances_id = ? AND assets_tag LIKE 'A-%'", [a.instanceId])
    .map((row) => Number(row.t.slice(2)) || 0));
  const create = async () => (await asA.api("/api/assets/newAssetFromType.php", { instances_id: a.instanceId, formData: [{ name: "assetTypes_id", value: a.assetTypeId }] })).json.response;
  const tag = (n: number) => `A-${String(n).padStart(4, "0")}`;
  const made: number[] = [];
  const insert = (instance: number, type: number, value: string, deleted: number) => {
    dbQuery("INSERT INTO assets (assets_tag, assetTypes_id, instances_id, assets_deleted) VALUES (?, ?, ?, ?)", [value, type, instance, deleted]);
    made.push(dbQuery<{ id: number }>("SELECT MAX(assets_id) id FROM assets")[0].id);
  };
  try {
    insert(a.instanceId, a.assetTypeId, `A-${highest() + 50}`, 1); // Deleted ones count: an old sticker never matches a new asset
    const next = highest() + 1;
    insert(b.instanceId, b.assetTypeId, `A-${next + 100}`, 0); // Another business's tags don't count
    // Business B already uses the next tag as a code: that doesn't stop A using it
    dbQuery("INSERT INTO assetsBarcodes (assetsBarcodes_value, assetsBarcodes_type, assets_id, users_userid, assetsBarcodes_added) VALUES (?, 'QR_CODE', ?, ?, NOW())", [tag(next), made[1], b.users.full.id]);
    const first = await create();
    made.push(first.assets_id);
    expect(first.assets_tag).toBe(tag(next));
    expect(dbQuery<any>("SELECT assetsBarcodes_value v FROM assetsBarcodes WHERE assets_id = ?", [first.assets_id])).toEqual([{ v: tag(next) }]);
    const second = await create();
    made.push(second.assets_id);
    expect(second.assets_tag).toBe(tag(next + 1));
  } finally {
    for (const id of made) {
      dbQuery("DELETE FROM assetsBarcodes WHERE assets_id = ?", [id]);
      dbQuery("DELETE FROM assets WHERE assets_id = ?", [id]);
    }
  }
});

test("a scan on a job takes the asset that is on it when another business has the same tag", async ({ playwright, tenants: { a, b, sharedUser, password } }) => {
  dbQuery("UPDATE assets SET assets_tag = ? WHERE assets_id = ?", [a.assetTag, b.assetId]);
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const shared = await newSession(request, sharedUser.email, password);
  const scan = await shared.api("/api/projects/assets/setStatusByTag.php", { instances_id: b.instanceId, projects_id: b.projectId, assetsAssignments_status: b.assignmentStatusId, text: a.assetTag });
  expect(scan.json?.response?.assets_id, scan.body.slice(0, 300)).toBe(b.assetId);
  await request.dispose();
});

test("roles are listed with their users, can be renamed and reordered, and deleted once nobody has them", async ({ asA, asLimitedA, tenants: { a } }) => {
  const id = await newBusiness(asA);
  const roles = () => dbQuery<{ id: number; n: string }>("SELECT instancePositions_id id, instancePositions_displayName n FROM instancePositions WHERE instances_id = ? AND instancePositions_deleted = 0 ORDER BY instancePositions_rank, instancePositions_id", [id]);
  const call = async (params: Record<string, string | number>) => (await asA.api("/api/permissions/instancePosition.php", { instances_id: id, ...params })).json;
  try {
    const [admin, manager] = roles();
    const viewer = roles().at(-1)!;
    expect((await call({ action: "edit", position: viewer.id, name: "Guest", order: 2 })).result).toBe(true);
    expect(roles().map((r) => r.n)).toEqual(["Administrator", "Guest", "Project manager", "Warehouse", "Technician", "Finance"]);
    expect((await call({ action: "edit", position: viewer.id, name: " ", order: 1 })).result).toBe(false);
    expect((await call({ action: "delete", position: admin.id })).error.code).toBe("IN-USE");
    expect((await call({ action: "delete", position: manager.id })).result).toBe(true);
    expect(roles().map((r) => r.id)).not.toContain(manager.id);
    expect((await call({ action: "delete", position: manager.id })).result).toBe(false);
    // Another business's role, and a user without the permission
    expect((await call({ action: "delete", position: a.positions.limited })).result).toBe(false);
    expect((await asLimitedA.api("/api/permissions/instancePosition.php", { action: "delete", position: a.positions.limited })).json.result).toBe(false);
  } finally {
    removeBusiness(id);
  }
  const page = await asA.page("/instances/permissions.php");
  expect(page.body).toContain('id="rolesTable"');
  expect(mentions(page, `${a.marker} limited`)).toBe(true);
});

test("the roles list edits and deletes in the browser", async ({ page, context }) => {
  await blockOtherSites(context);
  const admin = await newSession(page.request, TEST_USER.email, TEST_USER.password);
  const id = await newBusiness(admin);
  try {
    await admin.api("/api/instances/switch.php", { instances_id: id });
    await page.goto("/instances/permissions.php");
    const row = (name: string) => page.locator("#rolesTable tbody tr").filter({ has: page.locator(".roleName", { hasText: name }) });
    await expect(row("Administrator").locator(".roleUsers")).toHaveText("1");
    await row("Viewer").locator(".editRole").click();
    await page.locator("#roleName").fill("Guests");
    await page.locator("#roleOrder").selectOption("2");
    await page.locator("#roleForm button[type=submit]").click();
    await expect(page.locator("#rolesTable tbody tr").nth(1).locator(".roleName")).toHaveText("Guests");
    await row("Guests").locator(".deleteRole").click();
    await page.locator(".bootbox").getByRole("button", { name: "Delete" }).click();
    await expect(page.locator("#rolesTable tbody tr")).toHaveCount(5);
  } finally {
    removeBusiness(id);
  }
});

test.describe("first setup screen", () => {
  type Row = { config_key: string; config_value: string };
  // The only settings these tests change: the required ones the form saves, and telemetry's. Each is put back as it was
  const KEYS = ["AUTH_JWTKey", "AUTH_SIGNUP_ENABLED", "AUTH_SESSION_LIFETIME_DAYS", "AUTH_SESSION_BIND_IP", "TIMEZONE",
    "TELEMETRY_MODE", "TELEMETRY_SHOW_URL", "TELEMETRY_NOTES", "TELEMETRY_NANOID", "TELEMETRY_LAST_SENT"];
  let saved: Row[] = [];
  const forget = (...keys: string[]) => keys.forEach((key) => dbQuery("DELETE FROM config WHERE config_key = ?", [key]));
  test.beforeEach(() => {
    saved = dbQuery<Row>("SELECT config_key, config_value FROM config");
    forget("AUTH_JWTKey", "TELEMETRY_MODE", "TELEMETRY_NANOID", "TELEMETRY_LAST_SENT", "TELEMETRY_NOTES");
  });
  test.afterEach(() => {
    for (const key of KEYS) {
      const row = saved.find((r) => r.config_key === key);
      if (row) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, row.config_value]);
      else forget(key);
    }
  });
  const value = (key: string) => dbQuery<Row>("SELECT config_value FROM config WHERE config_key = ?", [key])[0]?.config_value;

  test("asks about telemetry (Off unless chosen) and not for a NanoID; one is made only once something is sent", async ({ page, context, playwright }) => {
    await blockOtherSites(context);
    await page.goto("/");
    const mode = page.locator("select[name=TELEMETRY_MODE]");
    await expect(page.getByText("Send anonymous usage statistics to Bithell Studios?")).toBeVisible();
    await expect(mode).toHaveValue("Off");
    await expect(mode.locator("option")).toHaveText(["Off", "Limited", "Standard"]);
    await expect(page.locator('a[href="https://telemetry.bithell.studio/privacy-and-security"]')).toBeVisible();
    await expect(page.locator("[name=TELEMETRY_NANOID]")).toHaveCount(0);
    await expect(page.locator("[name=TELEMETRY_NOTES]")).toBeHidden();
    await expect(page.locator("[name=TELEMETRY_SHOW_URL]")).toBeHidden();
    await mode.selectOption("Limited");
    await expect(page.locator("[name=TELEMETRY_NOTES]")).toBeVisible();
    await expect(page.locator("[name=TELEMETRY_SHOW_URL]")).toBeVisible();
    await Promise.all([page.waitForResponse((response) => response.request().method() === "POST"), page.locator("input[type=submit]").first().click()]);
    await page.goto("/login/");
    await expect(page.locator("#emailInput")).toBeVisible();
    expect(value("TELEMETRY_MODE")).toBe("Limited");
    expect(value("TELEMETRY_NANOID")).toBeUndefined();

    const signIn = async () => {
      const request = await playwright.request.newContext({ baseURL: BASE_URL });
      await newSession(request, TEST_USER.email, TEST_USER.password);
      await request.dispose();
    };
    dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('TELEMETRY_MODE', 'Off')");
    await signIn();
    expect(value("TELEMETRY_NANOID")).toBeUndefined();
    dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('TELEMETRY_MODE', 'Limited')");
    await signIn();
    const nanoid = value("TELEMETRY_NANOID");
    expect(nanoid).toMatch(/^[A-Za-z0-9_-]{21}$/);
    dbQuery("DELETE FROM config WHERE config_key = 'TELEMETRY_LAST_SENT'");
    await signIn();
    expect(value("TELEMETRY_NANOID")).toBe(nanoid);
  });

  test("server config hides the show-url and notes settings while telemetry is off", async ({ page }) => {
    dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('AUTH_JWTKey', ?)", [saved.find((r) => r.config_key === "AUTH_JWTKey")!.config_value]);
    await blockOtherSites(page.context());
    await login(page);
    await page.goto("/server/config.php#privacy");
    await expect(page.locator("#TELEMETRY_MODE")).toHaveValue("Off");
    await expect(page.locator("#TELEMETRY_NOTES")).toBeHidden();
    await expect(page.locator("#TELEMETRY_NANOID")).toHaveCount(0);
    await page.locator("#TELEMETRY_MODE").selectOption("Standard");
    await expect(page.locator("#TELEMETRY_NOTES")).toBeVisible();
    await expect(page.locator("#TELEMETRY_SHOW_URL")).toBeVisible();
  });
});
