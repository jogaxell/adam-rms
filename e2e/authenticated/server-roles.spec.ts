import { execFileSync } from "child_process";
import path from "path";
import { blockOtherSites } from "../offline";
import { APP_ENV, BASE_URL, PHP_BINARY, TEST_USER } from "../env";
import { login } from "../fixtures";
import { dbQuery, expect, newSession, seedTenants, succeeded, test, type Session } from "../tenants";

/** v2 step 10: server positions and permission groups are one thing, the server role */

const NOT_FOUND = "Oops! Page not found.";

let admin: Session;
test.beforeAll(async ({ playwright }) => {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  admin = await newSession(request, TEST_USER.email, TEST_USER.password);
  await admin.page("/"); // A server admin without a business of their own is given one to look at on the first page
});
test.afterEach(() => {
  dbQuery("DELETE FROM userPositions WHERE positions_id IN (SELECT positions_id FROM positions WHERE positions_displayName LIKE 'E2E role%')");
  dbQuery("DELETE FROM positions WHERE positions_displayName LIKE 'E2E role%'");
  seedTenants();
});

type Role = { positions_id: number; positions_displayName: string; positions_actions: string; positions_rank: number };
const role = (id: number) => dbQuery<Role>("SELECT * FROM positions WHERE positions_id = ?", [id])[0];
const actions = (id: number) => role(id).positions_actions.split(",").filter(Boolean);
const api = (params: Record<string, string | number>) => admin.api("/api/server/positions.php", params);
const grid = (position: number, change: "addpermission" | "removepermission", permission: string) =>
  admin.api("/api/permissions/permissionsEditor.php", { position, [change]: permission });
async function addRole(name: string) {
  const added = await api({ action: "add", name });
  expect(added.json?.result, added.body.slice(0, 300)).toBe(true);
  return Number(added.json.response.id);
}
const give = (userid: number, position: number) =>
  admin.api("/api/account/permissions.php", { action: "EDIT", users_userid: userid, userPositions_id: "new", positions_id: position, userPositions_show: 1 });

test("the upgrade gives each server role everything its permission groups gave it", async ({ asLimitedA, tenants: { a } }) => {
  const saved = dbQuery<Role>("SELECT * FROM positions");
  const group = (name: string, list: string) => {
    dbQuery("INSERT INTO positionsGroups (positionsGroups_name, positionsGroups_actions) VALUES (?, ?)", [name, list]);
    return dbQuery<{ id: number }>("SELECT MAX(positionsGroups_id) id FROM positionsGroups")[0].id;
  };
  const one = group("E2E group one", "USERS:VIEW,VIEW-AUDIT-LOG");
  const two = group("E2E group two", "VIEW-AUDIT-LOG,INSTANCES:VIEW");
  try {
    // The database as it was before the upgrade: a position in two groups (and one that's gone)
    dbQuery("ALTER TABLE positions DROP COLUMN positions_actions");
    dbQuery("DELETE FROM phinxlog WHERE version = 20261224120000");
    dbQuery("INSERT INTO positions (positions_displayName, positions_positionsGroups, positions_rank) VALUES ('E2E role upgraded', ?, 50), ('E2E role without groups', NULL, 51)", [`${one},${two},999999`]);
    execFileSync(PHP_BINARY, ["vendor/bin/phinx", "migrate", "-q"], { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV } });
    // The other roles of this fresh install never had groups, so put their permissions straight back
    for (const each of saved) dbQuery("UPDATE positions SET positions_actions = ? WHERE positions_id = ?", [each.positions_actions, each.positions_id]);

    const [upgraded, empty] = dbQuery<Role>("SELECT * FROM positions WHERE positions_displayName IN ('E2E role upgraded', 'E2E role without groups') ORDER BY positions_rank");
    expect(upgraded.positions_actions).toBe("USERS:VIEW,VIEW-AUDIT-LOG,INSTANCES:VIEW");
    expect(empty.positions_actions).toBe("");
    // The role gives its user exactly that
    expect(succeeded(await give(a.users.limited.id, upgraded.positions_id))).toBe(true);
    for (const page of ["server/auditLog.php", "server/instances.php"]) expect((await asLimitedA.page(`/${page}`)).body, page).not.toContain(NOT_FOUND);
    expect((await asLimitedA.page("/server/permissions.php")).body).toContain(NOT_FOUND);
  } finally {
    for (const each of saved) dbQuery("UPDATE positions SET positions_actions = ? WHERE positions_id = ?", [each.positions_actions, each.positions_id]);
    dbQuery("DELETE FROM positionsGroups WHERE positionsGroups_id IN (?, ?)", [one, two]);
  }
});

test("a fresh install has the three server roles with their permissions, and the test users keep only theirs", async ({ asA }) => {
  const keys = execFileSync(PHP_BINARY, ["-r", 'require "src/common/libs/Auth/serverActions.php"; echo implode(",", array_keys($serverActions));'],
    { cwd: path.resolve(__dirname, "../.."), encoding: "utf8" }).split(",");
  expect(role(1).positions_displayName).toBe("Super-admin");
  expect(actions(1).sort()).toEqual(keys.sort());
  expect([2, 3].map((id) => [role(id).positions_displayName, role(id).positions_actions])).toEqual([
    ["Support", "USERS:VIEW,USERS:VIEW:OWN_POSITIONS,USERS:VIEW:MAILINGS,USERS:VIEW_SITE_AS,INSTANCES:VIEW,PERMISSIONS:VIEW,VIEW-AUDIT-LOG"],
    ["Read only", "USERS:VIEW,INSTANCES:VIEW,PERMISSIONS:VIEW,VIEW-AUDIT-LOG,VIEW-ANALYTICS"],
  ]);
  expect(dbQuery("SELECT positions_actions FROM positions WHERE positions_displayName = 'E2E tenant user'")).toEqual([{ positions_actions: "USE-DEV" }]);
  // USE-DEV lets them in (DEV_MODE), and nothing else is theirs
  expect((await asA.page("/index.php")).status).toBe(200);
  expect((await asA.page("/server/permissions.php")).body).toContain(NOT_FOUND);
});

test("server roles are added, renamed, reordered and deleted, and only unused ones can be deleted", async ({ asA, tenants: { a } }) => {
  const first = await addRole("E2E role first");
  const second = await addRole("E2E role second");
  expect(role(second)).toMatchObject({ positions_actions: "" });
  expect(role(second).positions_rank).toBeGreaterThan(role(first).positions_rank);

  expect((await api({ action: "rename", id: first, name: "E2E role renamed" })).json.result).toBe(true);
  expect(role(first).positions_displayName).toBe("E2E role renamed");
  expect((await api({ action: "rename", id: first, name: " " })).json.result).toBe(false);
  expect((await api({ action: "move", id: second, direction: "up" })).json.result).toBe(true);
  expect(role(second).positions_rank).toBeLessThan(role(first).positions_rank);

  for (const params of [{ action: "add", name: "E2E role sneaky" }, { action: "rename", id: first, name: "E2E role sneaky" }, { action: "delete", id: first }]) {
    expect((await asA.api("/api/server/positions.php", params)).json?.result, params.action).not.toBe(true);
  }
  expect(role(first).positions_displayName).toBe("E2E role renamed");

  expect(succeeded(await give(a.users.limited.id, first))).toBe(true);
  const page = (await admin.page("/server/permissions.php")).body;
  expect(page).toContain(`data-id="${first}" data-name="E2E role renamed" data-users="1"`);
  expect((await admin.page(`/user.php?id=${a.users.limited.id}`)).body).toContain("Add server role");
  expect((await api({ action: "delete", id: first })).json).toMatchObject({ result: false, error: { code: "IN-USE" } });

  // A deleted account doesn't count; its row, with any extra permissions, stays
  dbQuery("UPDATE userPositions SET userPositions_extraPermissions = 'VIEW-AUDIT-LOG' WHERE users_userid = ? AND positions_id = ?", [a.users.limited.id, first]);
  dbQuery("UPDATE userPositions SET users_userid = ? WHERE positions_id = ?", [a.users.deleted.id, first]);
  dbQuery("UPDATE users SET users_deleted = 1 WHERE users_userid = ?", [a.users.deleted.id]);
  try {
    expect((await api({ action: "delete", id: first })).json.result).toBe(true);
    expect(role(first)).toBeUndefined();
    expect(dbQuery("SELECT positions_id FROM userPositions WHERE users_userid = ? AND userPositions_extraPermissions = 'VIEW-AUDIT-LOG'", [a.users.deleted.id])).toEqual([{ positions_id: null }]);
  } finally {
    dbQuery("DELETE FROM userPositions WHERE users_userid = ? AND positions_id IS NULL", [a.users.deleted.id]);
  }
});

test("ticking a permission of a server role gives it to the role's users", async ({ page, asLimitedA, tenants: { a } }) => {
  const id = await addRole("E2E role grid");
  expect(succeeded(await give(a.users.limited.id, id))).toBe(true);
  expect((await asLimitedA.page("/server/auditLog.php")).body).toContain(NOT_FOUND);

  await blockOtherSites(page.context());
  await login(page, TEST_USER.email, TEST_USER.password);
  await page.goto("/server/permissions.php");
  const box = page.locator(`#serverPermissions input[data-positionid="${id}"][data-permissionid="VIEW-AUDIT-LOG"]`);
  await box.click();
  await expect.poll(() => actions(id)).toEqual(["VIEW-AUDIT-LOG"]);
  expect((await asLimitedA.page("/server/auditLog.php")).body).not.toContain(NOT_FOUND);
  await expect(box).toBeEnabled();
  await box.click();
  await expect.poll(() => actions(id)).toEqual([]);
  expect((await asLimitedA.page("/server/auditLog.php")).body).toContain(NOT_FOUND);
});

test("you can't take away your own, or the last, permission to edit server permissions", async ({ asA, tenants: { a } }) => {
  const before = role(1).positions_actions;
  // The super admin is the only one who can
  expect((await grid(1, "removepermission", "PERMISSIONS:EDIT")).body).toContain("Nobody would be able");
  expect((await api({ action: "delete", id: 1 })).json.result).toBe(false);
  expect(role(1).positions_actions).toBe(before);

  // With a second server admin, the super admin still can't lock themselves out, but the other role can be changed
  const id = await addRole("E2E role admin");
  for (const permission of ["PERMISSIONS:VIEW", "PERMISSIONS:EDIT"]) expect((await grid(id, "addpermission", permission)).body).toBe("1");
  expect(succeeded(await give(a.users.full.id, id))).toBe(true);
  expect((await grid(1, "removepermission", "PERMISSIONS:EDIT")).body).toContain("You would no longer");
  expect(role(1).positions_actions).toBe(before);
  const own = await asA.api("/api/permissions/permissionsEditor.php", { position: id, removepermission: "PERMISSIONS:EDIT" });
  expect(own.body).toContain("You would no longer");
  expect(actions(id)).toContain("PERMISSIONS:EDIT");
  expect((await grid(id, "removepermission", "PERMISSIONS:EDIT")).body).toBe("1");
  expect(actions(id)).not.toContain("PERMISSIONS:EDIT");
});

test("taking a server role away from someone can't leave nobody able to change server permissions", async () => {
  const superAdmin = dbQuery<{ id: number }>("SELECT users_userid id FROM users WHERE users_email = ?", [TEST_USER.email])[0].id;
  const holding = () => dbQuery<{ userPositions_id: number }>("SELECT userPositions_id FROM userPositions WHERE users_userid = ? AND positions_id = 1", [superAdmin]);
  const [own] = holding();
  // Removing or swapping the super admin's own role would lock everyone out
  const removed = await admin.api("/api/account/permissions.php", { action: "DELETE", users_userid: superAdmin, userPositions_id: own.userPositions_id });
  expect(removed.json?.result).toBe(false);
  expect(removed.body).toContain("Nobody would be able");
  const id = await addRole("E2E role without permissions");
  const swapped = await admin.api("/api/account/permissions.php", { action: "EDIT", users_userid: superAdmin, userPositions_id: own.userPositions_id, positions_id: id, userPositions_show: 1 });
  expect(swapped.json?.result).toBe(false);
  expect(holding()).toHaveLength(1);
});
