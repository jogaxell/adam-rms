import { execFileSync } from "child_process";
import path from "path";
import { APP_ENV, PHP_BINARY, TEST_USER } from "../env";
import { dbQuery, expect, newSession, test, type Session } from "../tenants";

/** v2 step 8: settings from the environment, modules, the roles new businesses start with, telemetry and analytics */

/** Runs the Config class with extra environment variables and returns what it says about a setting */
function config(key: string, env: Record<string, string>) {
  const script = `
    require "vendor/autoload.php"; require "src/common/libs/Config/Config.php";
    $DBLIB = new MysqliDb(["host" => getenv("DB_HOSTNAME"), "username" => getenv("DB_USERNAME"), "password" => getenv("DB_PASSWORD"), "db" => getenv("DB_DATABASE"), "port" => getenv("DB_PORT") ?: 3306, "charset" => "utf8mb4"]);
    $c = new Config; $form = $c->formArrayBuild()[$argv[1]];
    echo json_encode(["value" => $c->get($argv[1]), "cached" => $c->getConfigArray()[$argv[1]] ?? null, "locked" => $form["locked"], "names" => $form["environmentNames"],
      "saved" => $c->formArrayProcess([$argv[1] => "from-the-form@example.com"])]);`;
  return JSON.parse(execFileSync(PHP_BINARY, ["-r", script, key], { cwd: path.resolve(__dirname, "../.."), encoding: "utf8", env: { ...process.env, ...APP_ENV, ...env } }));
}

test("a setting from the environment wins over the database and can't be changed in the form", () => {
  dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('EMAILS_FROMEMAIL', 'database@example.com')");
  try {
    // Every setting has a CONFIG_ name; older names still work
    const locked = config("EMAILS_FROMEMAIL", { CONFIG_EMAILS_FROMEMAIL: "env@example.com" });
    expect(locked).toMatchObject({ value: "env@example.com", locked: "CONFIG_EMAILS_FROMEMAIL" });
    expect(locked.names).toEqual(["CONFIG_EMAILS_FROMEMAIL", "CONFIG_EMAILS_FROM_EMAIL"]);
    expect(config("EMAILS_FROMEMAIL", { CONFIG_EMAILS_FROM_EMAIL: "legacy@example.com" })).toMatchObject({ value: "legacy@example.com", locked: "CONFIG_EMAILS_FROM_EMAIL" });
    // The form leaves a locked setting alone
    expect(dbQuery<any>("SELECT config_value v FROM config WHERE config_key = 'EMAILS_FROMEMAIL'")[0].v).toBe("database@example.com");
    // Without the variable, the database decides again
    expect(config("EMAILS_FROMEMAIL", {})).toMatchObject({ locked: null });
    // Settings loaded up front (the CONFIG array pages use) come from the environment too
    expect(config("PROJECT_NAME", { CONFIG_PROJECT_NAME: "H&B Rental" })).toMatchObject({ value: "H&B Rental", cached: "H&B Rental" });
    // Enabled/Disabled settings take true/false; a value that isn't an option is ignored
    expect(config("EMAILS_ENABLED", { CONFIG_EMAILS_ENABLED: "true" })).toMatchObject({ value: "Enabled", locked: "CONFIG_EMAILS_ENABLED" });
    expect(config("EMAILS_PROVIDER", { CONFIG_EMAILS_PROVIDER: "Pigeon" })).toMatchObject({ locked: null });
    expect(config("EMAILS_SMTP_USERNAME", { CONFIG_EMAILS_SMTP_USERNAME: "mailer" })).toMatchObject({ value: "mailer", locked: "CONFIG_EMAILS_SMTP_USERNAME" });
  } finally {
    dbQuery("DELETE FROM config WHERE config_key = 'EMAILS_FROMEMAIL'");
  }
});

test("a module switched off takes its permissions away from everyone in the business, and back on gives them back", async ({ asA, tenants: { a } }) => {
  const modules = (values: Record<string, number>) => asA.api("/api/instances/modules.php", { instances_id: a.instanceId, modules: values } as any);
  try {
    expect((await asA.api("/api/inspections/lookup.php", { instances_id: a.instanceId, text: "x" })).json?.error?.code).not.toBe("AUTH-ERROR");
    const off = (await modules({ inspections: 0, finance: 0 })).json;
    expect(off.result).toBe(true);
    expect(off.response.modules).toMatchObject({ inspections: false, finance: false, crew: true });
    // The same session, next request: the permissions are gone, so pages and API refuse
    expect((await asA.api("/api/inspections/lookup.php", { instances_id: a.instanceId, text: "x" })).json?.result).not.toBe(true);
    expect((await asA.page("/inspections/")).body).not.toContain("inspectionDue");
    const project = (await asA.page(`/project/?id=${a.projectId}`)).body;
    expect(project).not.toContain('href="#payments-view"');
    expect((await modules({ nonsense: 1 })).json.result).toBe(false);
    expect((await modules({ inspections: 1, finance: 1 })).json.response.modules).toMatchObject({ inspections: true, finance: true });
    expect((await asA.api("/api/inspections/lookup.php", { instances_id: a.instanceId, text: "x" })).json?.error?.code).not.toBe("AUTH-ERROR");
  } finally {
    dbQuery("UPDATE instances SET instances_modules = NULL WHERE instances_id = ?", [a.instanceId]);
  }
});

test("only settings editors can switch modules", async ({ asLimitedA, tenants: { a } }) => {
  expect((await asLimitedA.api("/api/instances/modules.php", { instances_id: a.instanceId, modules: { finance: 0 } } as any)).json.result).toBe(false);
  expect(dbQuery<any>("SELECT instances_modules m FROM instances WHERE instances_id = ?", [a.instanceId])[0].m).toBeNull();
});

test("a new business starts with the standard roles and modules; an existing one can add the roles it lacks", async ({ asA, tenants: { a } }) => {
  const name = `Roles ${Date.now()}`;
  const created = (await asA.api("/api/instances/new.php", { instances_name: name, instances_website: "", instances_email: "", instances_phone: "", role: "Owner" })).json;
  expect(created.result).toBe(true);
  const id = created.response.instanceid;
  try {
    const roles = dbQuery<any>("SELECT instancePositions_displayName n, instancePositions_actions a FROM instancePositions WHERE instances_id = ? ORDER BY instancePositions_rank", [id]);
    expect(roles.map((r) => r.n)).toEqual(["Administrator", "Project manager", "Warehouse", "Technician", "Finance", "Viewer"]);
    const actions = Object.fromEntries(roles.map((r) => [r.n, r.a.split(",")]));
    expect(actions["Administrator"]).toContain("BUSINESS:ROLES_AND_PERMISSIONS:EDIT");
    expect(actions["Viewer"]).toContain("PROJECTS:VIEW");
    expect(actions["Viewer"]).not.toContain("PROJECTS:PROJECT_PAYMENTS:VIEW");
    expect(actions["Finance"]).toContain("PROJECTS:PROJECT_PAYMENTS:VIEW");
    expect(actions["Technician"]).toContain("PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN");
    expect(actions["Warehouse"]).not.toContain("PROJECTS:PROJECT_ASSETS:EDIT:CUSTOM_PRICE");
    // Its creator is its Administrator; training and pages start off
    expect(dbQuery<any>("SELECT p.instancePositions_displayName n FROM userInstances u JOIN instancePositions p ON p.instancePositions_id = u.instancePositions_id WHERE p.instances_id = ?", [id]).map((r) => r.n)).toEqual(["Administrator"]);
    expect(JSON.parse(dbQuery<any>("SELECT instances_modules m FROM instances WHERE instances_id = ?", [id])[0].m)).toMatchObject({ training: false, cmsPages: false, finance: true });

    // Tenant A has its own roles only: adding the standard ones adds those it lacks, once
    const before = dbQuery<any>("SELECT COUNT(*) n FROM instancePositions WHERE instances_id = ? AND instancePositions_deleted = 0", [a.instanceId])[0].n;
    const added = (await asA.api("/api/permissions/addDefaultRoles.php", { instances_id: a.instanceId })).json;
    expect(added.result).toBe(true);
    expect(added.response.added).toEqual(["Administrator", "Project manager", "Warehouse", "Technician", "Finance", "Viewer"]);
    expect((await asA.api("/api/permissions/addDefaultRoles.php", { instances_id: a.instanceId })).json.response.added).toEqual([]);
    dbQuery("DELETE FROM instancePositions WHERE instances_id = ? AND instancePositions_displayName IN ('Administrator', 'Project manager', 'Warehouse', 'Technician', 'Finance', 'Viewer')", [a.instanceId]);
    expect(dbQuery<any>("SELECT COUNT(*) n FROM instancePositions WHERE instances_id = ? AND instancePositions_deleted = 0", [a.instanceId])[0].n).toBe(before);
  } finally {
    dbQuery("UPDATE instances SET instances_deleted = 1 WHERE instances_id = ?", [id]);
  }
});

test("someone who can't create roles can't add the standard ones", async ({ asLimitedA, tenants: { a } }) => {
  expect((await asLimitedA.api("/api/permissions/addDefaultRoles.php", { instances_id: a.instanceId })).json?.result).not.toBe(true);
});

test("page views aren't recorded when analytics are off, and the footer links to the source code", async ({ asA }) => {
  const count = () => dbQuery<any>("SELECT COUNT(*) n FROM analyticsEvents WHERE analyticsEvents_path = '/maintenance/'")[0].n;
  dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('ANALYTICS_ENABLED', 'Disabled')");
  try {
    const before = count();
    const page = (await asA.page("/maintenance/")).body;
    expect(count()).toBe(before);
    expect(page).toContain('id="footerSourceLink"');
    expect(page).not.toContain("All rights");
  } finally {
    dbQuery("DELETE FROM config WHERE config_key = 'ANALYTICS_ENABLED'");
  }
  const before = count();
  await asA.page("/maintenance/");
  expect(count()).toBe(before + 1);
});

test("the login page links to the source code", async ({ request }) => {
  const page = await (await request.get("/login/")).text();
  expect(page).toContain('id="loginSourceLink"');
});

test.describe("shared categories and manufacturers", () => {
  // Made by this test in the test database, so nothing real is renamed or removed
  function shared() {
    const stamp = Date.now();
    dbQuery("INSERT INTO assetCategories (assetCategories_name, assetCategories_fontAwesome, assetCategories_rank, assetCategoriesGroups_id, instances_id) SELECT ?, 'fas fa-box', 999, assetCategoriesGroups_id, NULL FROM assetCategoriesGroups WHERE instances_id IS NULL LIMIT 1", [`Shared cat ${stamp}`]);
    dbQuery("INSERT INTO manufacturers (manufacturers_name, instances_id) VALUES (?, NULL)", [`Shared maker ${stamp}`]);
    return {
      category: dbQuery<{ id: number }>("SELECT MAX(assetCategories_id) id FROM assetCategories")[0].id,
      manufacturer: dbQuery<{ id: number }>("SELECT MAX(manufacturers_id) id FROM manufacturers")[0].id,
    };
  }
  const form = (values: Record<string, unknown>) => Object.entries(values).map(([name, value]) => ({ name, value }));

  test("a business only changes shared ones for itself; a server admin can for every business, while unused", async ({ asA, request, tenants: { a } }) => {
    const { category, manufacturer } = shared();
    try {
      // Without server rights it can't be changed for everyone (e2e/authenticated/shared-lists.spec.ts has the rest)
      expect((await asA.api("/api/categories/edit.php", { everyBusiness: 1, formData: form({ assetCategories_id: category, assetCategories_name: "Hijacked" }) } as any)).json.result).toBe(false);
      expect((await asA.api("/api/manufacturer/delete.php", { everyBusiness: 1, manufacturers_id: manufacturer })).json.result).toBe(false);
      expect(dbQuery<any>("SELECT assetCategories_name n FROM assetCategories WHERE assetCategories_id = ?", [category])[0].n).not.toBe("Hijacked");

      const admin = await newSession(request, TEST_USER.email, TEST_USER.password);
      await admin.page("/");
      // Only the listed columns can be written: instances_id can't move it into a business
      const renamed = await admin.api("/api/categories/edit.php", { everyBusiness: 1, formData: form({ assetCategories_id: category, assetCategories_name: "Renamed shared", instances_id: a.instanceId }) } as any);
      expect(renamed.json?.result, renamed.body.slice(0, 300)).toBe(true);
      expect(dbQuery<any>("SELECT assetCategories_name n, instances_id i FROM assetCategories WHERE assetCategories_id = ?", [category])[0]).toEqual({ n: "Renamed shared", i: null });
      // In use: can't be deleted
      dbQuery("UPDATE assetTypes SET manufacturers_id = ? WHERE assetTypes_id = ?", [manufacturer, a.assetTypeId]);
      expect((await admin.api("/api/manufacturer/delete.php", { manufacturers_id: manufacturer, everyBusiness: 1 })).json.result).toBe(false);
      dbQuery("UPDATE assetTypes SET manufacturers_id = ? WHERE assetTypes_id = ?", [a.manufacturerId, a.assetTypeId]);
      expect((await admin.api("/api/manufacturer/delete.php", { manufacturers_id: manufacturer, everyBusiness: 1 })).json.result).toBe(true);
      expect(dbQuery<any>("SELECT COUNT(*) n FROM manufacturers WHERE manufacturers_id = ?", [manufacturer])[0].n).toBe(0);
      expect((await admin.api("/api/categories/edit.php", { everyBusiness: 1, formData: form({ assetCategories_id: category, assetCategories_deleted: 1 }) } as any)).json.result).toBe(true);
    } finally {
      dbQuery("UPDATE assetTypes SET manufacturers_id = ? WHERE assetTypes_id = ?", [a.manufacturerId, a.assetTypeId]);
      dbQuery("DELETE FROM manufacturers WHERE manufacturers_id = ?", [manufacturer]);
      dbQuery("DELETE FROM assetCategories WHERE assetCategories_id = ?", [category]);
    }
  });

  test("a business manages its own manufacturers, not another's", async ({ asA, tenants: { a, b } }) => {
    expect((await asA.api("/api/manufacturer/delete.php", { instances_id: a.instanceId, manufacturers_id: b.manufacturerId })).json.result).toBe(false);
    dbQuery("INSERT INTO manufacturers (manufacturers_name, instances_id) VALUES ('Own maker', ?)", [a.instanceId]);
    const own = dbQuery<{ id: number }>("SELECT MAX(manufacturers_id) id FROM manufacturers")[0].id;
    expect((await asA.api("/api/manufacturer/delete.php", { instances_id: a.instanceId, manufacturers_id: own })).json.result).toBe(true);
  });
});

test("server permissions can't be changed so that nobody can change them any more", async ({ request }) => {
  const admin = await newSession(request, TEST_USER.email, TEST_USER.password);
  await admin.page("/");
  const before = dbQuery<any>("SELECT positionsGroups_actions a FROM positionsGroups WHERE positionsGroups_id = 1")[0].a;
  const stripped = await admin.api("/api/permissions/permissionsEditor.php", { position: 1, removepermission: "PERMISSIONS:EDIT" });
  expect(stripped.body).toContain("Nobody would be able");
  expect((await admin.api("/api/server/positions.php", { action: "save", id: 1, name: "Super-admin", rank: 1, groups: [] } as any)).json).toMatchObject({ result: false, error: { code: "LAST-ADMIN" } });
  expect((await admin.api("/api/server/permissionGroups.php", { action: "delete", id: 1 })).json.result).toBe(false);
  expect(dbQuery<any>("SELECT positionsGroups_actions a FROM positionsGroups WHERE positionsGroups_id = 1")[0].a).toBe(before);
  expect(dbQuery<any>("SELECT positions_positionsGroups g FROM positions WHERE positions_id = 1")[0].g).toBe("1");
  // The new server groups come with a fresh install, after the Administrator group
  expect(dbQuery<any>("SELECT positionsGroups_id id, positionsGroups_name n FROM positionsGroups WHERE positionsGroups_id <= 3 ORDER BY 1").map((r) => r.n)).toEqual(["Administrator", "Support", "Read only"]);
  // A tenant admin without server rights can't touch them
});

test("a business admin without server rights can't edit server groups or the roles for new businesses", async ({ asA }) => {
  expect((await asA.api("/api/server/permissionGroups.php", { action: "create", name: "Sneaky" })).json?.result).not.toBe(true);
  expect((await asA.api("/api/server/defaultRoles.php", { action: "add", name: "Sneaky" })).json?.result).not.toBe(true);
  expect(dbQuery<any>("SELECT COUNT(*) n FROM defaultInstancePositions WHERE defaultInstancePositions_name = 'Sneaky'")[0].n).toBe(0);
});
