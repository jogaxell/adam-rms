import { blockOtherSites } from "../offline";
import { TEST_USER } from "../env";
import { login } from "../fixtures";
import { dbQuery, expect, formData, newSession, seedTenants, succeeded, test, type Result, type Session, type Tenants } from "../tenants";

/**
 * Manufacturers, categories and category groups shared by every business are copied for a business that changes
 * one, and hidden from a business that deletes one. Each test makes its own shared rows, and removes them after.
 */
const made: { manufacturers: number[]; assetCategories: number[]; assetCategoriesGroups: number[] } = { manufacturers: [], assetCategories: [], assetCategoriesGroups: [] };
let stamp = 0;

function insert(table: keyof typeof made, row: Record<string, string | number | null>) {
  const columns = Object.keys(row);
  dbQuery(`INSERT INTO ${table} (${columns.join(",")}) VALUES (${columns.map(() => "?").join(",")})`, Object.values(row));
  const id = Number(dbQuery<{ id: number }>(`SELECT MAX(${table}_id) id FROM ${table}`)[0].id);
  made[table].push(id);
  return id;
}
const maker = (name: string) => insert("manufacturers", { manufacturers_name: name, instances_id: null });
const group = (name: string) => insert("assetCategoriesGroups", { assetCategoriesGroups_name: name, assetCategoriesGroups_fontAwesome: "fas fa-box", assetCategoriesGroups_order: 50, instances_id: null });
const category = (name: string, groupId: number, instance: number | null = null) =>
  insert("assetCategories", { assetCategories_name: name, assetCategories_fontAwesome: "fas fa-box", assetCategories_rank: 50, assetCategoriesGroups_id: groupId, instances_id: instance });

const one = <T = any>(sql: string, params: unknown[] = []) => dbQuery<T>(sql, params)[0];
const type = (id: number) => one<{ m: number; c: number }>("SELECT manufacturers_id m, assetCategories_id c FROM assetTypes WHERE assetTypes_id = ?", [id]);
const override = (instance: number, table: string, shared: number) =>
  dbQuery<{ own: number | null }>("SELECT sharedOverrides_ownId own FROM sharedOverrides WHERE instances_id = ? AND sharedOverrides_table = ? AND sharedOverrides_sharedId = ?", [instance, table, shared])[0];
const ok = (response: Result) => expect(succeeded(response), response.body.slice(0, 300)).toBe(true);
const refused = (response: Result) => expect(succeeded(response), response.body.slice(0, 300)).toBe(false);

const editMaker = (who: Session, id: number, name: string, extra = {}) => who.api("/api/manufacturer/edit.php", { formData: formData({ manufacturers_id: id, manufacturers_name: name }), ...extra });
const editCategory = (who: Session, fields: Record<string, string | number>, extra = {}) => who.api("/api/categories/edit.php", { formData: formData(fields), ...extra });
const editGroup = (who: Session, fields: Record<string, string | number>) => who.api("/api/categories/groups/edit.php", { formData: formData(fields) });
const makers = async (who: Session) => (await who.page("/manufacturers.php?all=1")).body;
const categoriesPage = async (who: Session) => (await who.page("/instances/customCategories.php")).body;

test.describe("shared manufacturers and categories", () => {
  let asB: Session;
  test.beforeAll(async ({ playwright, seeded }) => {
    const request = await playwright.request.newContext({ baseURL: test.info().project.use.baseURL });
    asB = await newSession(request, seeded.b.users.full.email, seeded.password);
  });
  test.beforeEach(() => {
    stamp = Date.now();
  });
  test.afterEach(() => {
    seedTenants(); // Puts the asset types back and removes the businesses' copies and hides
    for (const table of ["assetCategories", "assetCategoriesGroups", "manufacturers"] as const) {
      for (const id of made[table].splice(0)) {
        // A business's own rows in a shared group made here
        if (table === "assetCategoriesGroups") dbQuery("DELETE FROM assetCategories WHERE assetCategoriesGroups_id = ?", [id]);
        dbQuery(`DELETE FROM ${table} WHERE ${table}_id = ?`, [id]);
      }
    }
  });

  const use = (tenants: Tenants, column: "manufacturers_id" | "assetCategories_id", id: number) => {
    for (const t of [tenants.a, tenants.b]) dbQuery(`UPDATE assetTypes SET ${column} = ? WHERE assetTypes_id = ?`, [id, t.assetTypeId]);
  };

  test("editing a shared manufacturer gives the business its own copy", async ({ asA, tenants }) => {
    const { a, b } = tenants;
    const shared = maker(`Maker ${stamp}`);
    const untouched = maker(`Untouched ${stamp}`);
    use(tenants, "manufacturers_id", shared);

    // Saved without a change: no copy
    ok(await editMaker(asA, untouched, `Untouched ${stamp}`));
    expect(override(a.instanceId, "manufacturers", untouched)).toBeUndefined();

    ok(await editMaker(asA, shared, `Renamed ${stamp}`));
    const copy = override(a.instanceId, "manufacturers", shared).own!;
    made.manufacturers.push(copy);
    expect(one("SELECT manufacturers_name n, instances_id i FROM manufacturers WHERE manufacturers_id = ?", [copy])).toEqual({ n: `Renamed ${stamp}`, i: a.instanceId });
    expect(one("SELECT manufacturers_name n, instances_id i FROM manufacturers WHERE manufacturers_id = ?", [shared])).toEqual({ n: `Maker ${stamp}`, i: null });
    expect(type(a.assetTypeId).m).toBe(copy);
    expect(type(b.assetTypeId).m).toBe(shared);

    const inA = await makers(asA);
    expect(inA).toContain(`Renamed ${stamp}`);
    expect(inA).not.toContain(`Maker ${stamp}`);
    expect(inA).not.toContain(">System<");
    const inB = await makers(asB);
    expect(inB).toContain(`Maker ${stamp}`);
    expect(inB).not.toContain(`Renamed ${stamp}`);
    expect((await asA.api("/api/manufacturer/search.php", { term: String(stamp) })).json.response.map((m: any) => m.manufacturers_name).sort()).toEqual([`Renamed ${stamp}`]);
    expect((await asA.page(`/asset.php?id=${a.assetTypeId}`)).body).toContain(`Renamed ${stamp}`);
    // Pages that build a query with several joins (the job's material, the export) still work and show the copy
    expect((await asA.page(`/project/?id=${a.projectId}`)).body).toContain(`Renamed ${stamp}`);
    expect((await asA.api("/api/assets/export.php", { csv: 1 })).body).toContain(`Renamed ${stamp}`);
    // A link with the shared id still finds the business's assets
    expect((await asA.page(`/assets.php?manufacturer%5B%5D=${shared}`)).body).toContain(a.assetTag);

    // A page opened before the change sends the shared id: that means the copy, not a second one
    ok(await editMaker(asA, shared, `Again ${stamp}`));
    expect(one("SELECT COUNT(*) n FROM manufacturers WHERE instances_id = ? AND manufacturers_name LIKE ?", [a.instanceId, `%${stamp}`]).n).toBe(1);
    ok(await asA.api("/api/assets/editAssetType.php", { formData: formData({ assetTypes_id: a.assetTypeId, assetTypes_name: `${a.marker} asset type`, manufacturers_id: shared }) }));
    expect(type(a.assetTypeId).m).toBe(copy);

    // In use, so the business can't delete it (the copy, or by the shared id)
    refused(await asA.api("/api/manufacturer/delete.php", { manufacturers_id: copy }));
    refused(await asB.api("/api/manufacturer/delete.php", { manufacturers_id: shared }));
    // Unused again: deleting the copy doesn't bring the shared one back
    dbQuery("UPDATE assetTypes SET manufacturers_id = ? WHERE assetTypes_id = ?", [a.manufacturerId, a.assetTypeId]);
    ok(await asA.api("/api/manufacturer/delete.php", { manufacturers_id: copy }));
    expect(override(a.instanceId, "manufacturers", shared)).toEqual({ own: null });
    expect(await makers(asA)).not.toContain(`Maker ${stamp}`);
    expect(await makers(asB)).toContain(`Maker ${stamp}`);
  });

  test("deleting shared rows hides them from that business only, unless it uses them", async ({ asA, tenants }) => {
    const { a, b } = tenants;
    const groupId = group(`Group ${stamp}`);
    const used = category(`Used ${stamp}`, groupId);
    const unused = category(`Unused ${stamp}`, groupId);
    const unusedMaker = maker(`Gone ${stamp}`);
    use(tenants, "assetCategories_id", used);

    ok(await editCategory(asA, { assetCategories_id: unused, assetCategories_deleted: 1 }));
    ok(await asA.api("/api/manufacturer/delete.php", { manufacturers_id: unusedMaker }));
    for (const [table, id] of [["assetCategories", unused], ["manufacturers", unusedMaker]] as const) {
      expect(override(a.instanceId, table, id)).toEqual({ own: null });
      expect(one(`SELECT COUNT(*) n FROM ${table} WHERE ${table}_id = ?`, [id]).n).toBe(1);
    }
    expect(await categoriesPage(asA)).not.toContain(`Unused ${stamp}`);
    expect(await categoriesPage(asB)).toContain(`Unused ${stamp}`);
    expect(await makers(asA)).not.toContain(`Gone ${stamp}`);
    expect(await makers(asB)).toContain(`Gone ${stamp}`);
    expect((await asA.page("/newAsset.php")).body).not.toContain(`Gone ${stamp}`);
    // What's hidden can't be picked or changed any more
    refused(await asA.api("/api/assets/newAssetType.php", { formData: formData({ assetTypes_name: "Type by e2e", manufacturers_id: unusedMaker, assetCategories_id: a.categoryId }) }));
    refused(await asA.api("/api/assets/newAssetType.php", { formData: formData({ assetTypes_name: "Type by e2e", manufacturers_id: a.manufacturerId, assetCategories_id: unused }) }));
    refused(await editMaker(asA, unusedMaker, "Back"));

    const inUse = await editCategory(asA, { assetCategories_id: used, assetCategories_deleted: 1 });
    expect(inUse.json.error.message).toContain("Asset types still use this category");
    expect((await editGroup(asA, { assetCategoriesGroups_id: groupId, assetCategoriesGroups_deleted: 1 })).json.error.code).toBe("IN-USE");
    expect(override(a.instanceId, "assetCategories", used)).toBeUndefined();

    dbQuery("UPDATE assetTypes SET assetCategories_id = ? WHERE assetTypes_id = ?", [a.categoryId, a.assetTypeId]);
    ok(await editGroup(asA, { assetCategoriesGroups_id: groupId, assetCategoriesGroups_deleted: 1 }));
    expect(await categoriesPage(asA)).not.toContain(`Used ${stamp}`);
    expect(await categoriesPage(asB)).toContain(`Used ${stamp}`);
    expect(type(b.assetTypeId).c).toBe(used);
  });

  test("a copied group keeps its shared categories, and a copied category stays in it", async ({ asA, tenants }) => {
    const { a, b } = tenants;
    const groupId = group(`Group ${stamp}`);
    const shared = category(`Shared ${stamp}`, groupId);
    const ownCategory = category(`Own ${stamp}`, groupId, a.instanceId);
    use(tenants, "assetCategories_id", shared);

    ok(await editGroup(asA, { assetCategoriesGroups_id: groupId, assetCategoriesGroups_name: `Mine ${stamp}` }));
    const groupCopy = override(a.instanceId, "assetCategoriesGroups", groupId).own!;
    made.assetCategoriesGroups.push(groupCopy);
    const groupOf = (id: number) => one("SELECT assetCategoriesGroups_id g FROM assetCategories WHERE assetCategories_id = ?", [id]).g;
    expect(groupOf(ownCategory)).toBe(groupCopy);
    expect(groupOf(shared)).toBe(groupId);

    const listed = async (who: Session) =>
      (await who.api("/api/categories/search.php", { term: `Shared ${stamp}` })).json.response.map((c: any) => [c.assetCategoriesGroups_name, c.assetCategories_name]);
    expect(await listed(asA)).toEqual([[`Mine ${stamp}`, `Shared ${stamp}`]]);
    expect(await listed(asB)).toEqual([[`Group ${stamp}`, `Shared ${stamp}`]]);
    const inA = await categoriesPage(asA);
    expect(inA).toContain(`Mine ${stamp}`);
    expect(inA).not.toContain(`Group ${stamp}`);
    expect(inA).toContain(`Shared ${stamp}`);
    // The shared category's asset types show the business's group name
    for (const url of [`/asset.php?id=${a.assetTypeId}`, "/newAsset.php", "/instances/importAssets.php"]) {
      const page = (await asA.page(url)).body;
      expect(page, url).toContain(`Mine ${stamp}`);
      expect(page, url).not.toContain(`Group ${stamp}`);
    }

    // Saving it unchanged, in the group it is shown in, makes no copy
    ok(await editCategory(asA, { assetCategories_id: shared, assetCategories_name: `Shared ${stamp}`, assetCategoriesGroups_id: groupCopy }));
    expect(override(a.instanceId, "assetCategories", shared)).toBeUndefined();

    ok(await editCategory(asA, { assetCategories_id: shared, assetCategories_name: `Renamed ${stamp}`, assetCategoriesGroups_id: groupCopy }));
    const copy = override(a.instanceId, "assetCategories", shared).own!;
    made.assetCategories.push(copy);
    expect(groupOf(copy)).toBe(groupCopy);
    expect(type(a.assetTypeId).c).toBe(copy);
    expect(type(b.assetTypeId).c).toBe(shared);
    expect(await listed(asB)).toEqual([[`Group ${stamp}`, `Shared ${stamp}`]]);
    // In use, so the copies can't be deleted any more than the shared rows could
    expect((await editCategory(asA, { assetCategories_id: copy, assetCategories_deleted: 1 })).json.error.code).toBe("IN-USE");
    expect((await editGroup(asA, { assetCategoriesGroups_id: groupCopy, assetCategoriesGroups_deleted: 1 })).json.error.code).toBe("IN-USE");
    // Nothing of A's shows in B
    for (const page of [await categoriesPage(asB), (await asB.page("/newAsset.php")).body]) {
      expect(page).not.toContain(`Mine ${stamp}`);
      expect(page).not.toContain(`Renamed ${stamp}`);
      expect(page).not.toContain(`Own ${stamp}`);
    }
  });

  test("a server admin's change to a shared row shows everywhere it hasn't been replaced", async ({ asA, request, tenants: { a } }) => {
    const shared = maker(`Maker ${stamp}`);
    const groupId = group(`Group ${stamp}`);
    const sharedCategory = category(`Shared ${stamp}`, groupId);
    ok(await editMaker(asA, shared, `Mine ${stamp}`));
    ok(await editCategory(asA, { assetCategories_id: sharedCategory, assetCategories_name: `My category ${stamp}` }));
    made.manufacturers.push(override(a.instanceId, "manufacturers", shared).own!);
    made.assetCategories.push(override(a.instanceId, "assetCategories", sharedCategory).own!);

    refused(await editMaker(asA, shared, "Hijacked", { everyBusiness: 1 }));
    refused(await asA.api("/api/manufacturer/delete.php", { manufacturers_id: shared, everyBusiness: 1 }));
    refused(await editCategory(asA, { assetCategories_id: sharedCategory, assetCategories_name: "Hijacked" }, { everyBusiness: 1 }));

    const admin = await newSession(request, TEST_USER.email, TEST_USER.password);
    await admin.page("/");
    ok(await editMaker(admin, shared, `Server ${stamp}`, { everyBusiness: 1 }));
    ok(await editCategory(admin, { assetCategories_id: sharedCategory, assetCategories_name: `Server category ${stamp}` }, { everyBusiness: 1 }));

    expect(await makers(asB)).toContain(`Server ${stamp}`);
    expect(await categoriesPage(asB)).toContain(`Server category ${stamp}`);
    const inA = [await makers(asA), await categoriesPage(asA)];
    expect(inA[0]).toContain(`Mine ${stamp}`);
    expect(inA[0]).not.toContain(`Server ${stamp}`);
    expect(inA[1]).toContain(`My category ${stamp}`);
    expect(inA[1]).not.toContain(`Server category ${stamp}`);
  });

  test("the pages edit and delete shared rows for this business", async ({ page, tenants }) => {
    const { a } = tenants;
    const shared = maker(`Maker ${stamp}`);
    const groupId = group(`Group ${stamp}`);
    const unused = category(`Unused ${stamp}`, groupId);
    await blockOtherSites(page.context());
    await login(page, a.users.full.email, tenants.password);

    await page.goto(`/manufacturers.php?q=${stamp}`);
    await expect(page.getByText("System", { exact: true })).toHaveCount(0);
    await page.locator(`.editManufacturer[data-id="${shared}"]`).click();
    await expect(page.locator("#manufacturerEveryBusiness")).toHaveCount(0); // Server admins only
    await page.locator("#manufacturerName").fill(`Mine ${stamp}`);
    await page.locator("#manufacturerModal button[type=submit]").click();
    await expect(page.getByRole("cell", { name: `Mine ${stamp}` })).toBeVisible();
    made.manufacturers.push(override(a.instanceId, "manufacturers", shared).own!);

    await page.goto("/instances/customCategories.php");
    await page.locator(`.deleteCategory[data-kind="category"][data-id="${unused}"]`).click();
    await page.locator(".bootbox-accept").click();
    await expect(page.getByRole("cell", { name: `Unused ${stamp}` })).toHaveCount(0);
    expect(override(a.instanceId, "assetCategories", unused)).toEqual({ own: null });
  });
});
