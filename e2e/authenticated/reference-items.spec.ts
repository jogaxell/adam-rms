import { execFileSync } from "child_process";
import path from "path";
import { blockOtherSites } from "../offline";
import { APP_ENV, PHP_BINARY } from "../env";
import { login } from "../fixtures";
import { book, newProject, newType, type Dates } from "../projects";
import { dbQuery, expect, test, type Session, type Tenant } from "../tenants";

/** Reference items of a type, the dialog for adding material, and alternative types */

const DATES: Dates = { start: "2036-09-10 09:00:00", end: "2036-09-12 18:00:00" };
const run = Date.now().toString(36).toUpperCase();

const lines = (project: number) =>
  dbQuery<any>("SELECT projectsLines_id id, projectsLines_parent parent, assetTypes_id type, projectsLines_quantity + 0 quantity, projectsLines_comment comment FROM projectsLines WHERE projects_id = ? AND projectsLines_deleted = 0 ORDER BY projectsLines_id", [project])
    .map((line) => ({ ...line, quantity: Number(line.quantity) }));
const link = async (session: Session, t: Tenant, type: number, item: number, quantity: number, more: Record<string, unknown> = {}) =>
  (await session.api("/api/assets/linkTypeToType.php", { instances_id: t.instanceId, assetTypes_id: type, linkedAssetTypes_id: item, quantity, ...more } as any)).json;
const nameOf = (type: number) => dbQuery<{ name: string }>("SELECT assetTypes_name name FROM assetTypes WHERE assetTypes_id = ?", [type])[0].name;
const pick = async (session: Session, t: Tenant, project: number, what: Record<string, unknown>) =>
  (await session.api("/api/projects/material/pick.php", { instances_id: t.instanceId, projects_id: project, ...what } as any)).json;
const add = async (session: Session, t: Tenant, project: number, type: number, quantity: number, references: unknown[], more: Record<string, unknown> = {}) =>
  (await book(session, t, project, type, quantity, { references: JSON.stringify(references), ...more })).json;

test("the old kinds of accessories become pre-ticked or not, and nothing else changes", async ({ tenants: { a } }) => {
  const type = newType(a, "Ref old", 1);
  const items = ["always", "default", "optional"].map((kind) => ({ kind, id: newType(a, `Ref ${kind}`, 1).id }));
  // The database as it was before the migration
  dbQuery("DROP TABLE assetTypesAlternatives");
  dbQuery("ALTER TABLE assetTypesLinkedTypes DROP COLUMN assetTypesLinkedTypes_preTicked");
  dbQuery("DELETE FROM phinxlog WHERE version = 20261225110000");
  for (const item of items) dbQuery("INSERT INTO assetTypesLinkedTypes (instances_id, assetTypes_id, linkedAssetTypes_id, assetTypesLinkedTypes_quantity, assetTypesLinkedTypes_kind) VALUES (?, ?, ?, 2, ?)", [a.instanceId, type.id, item.id, item.kind]);
  execFileSync(PHP_BINARY, ["vendor/bin/phinx", "migrate", "-q"], { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV } });
  expect(dbQuery<any>("SELECT assetTypesLinkedTypes_kind kind, assetTypesLinkedTypes_preTicked ticked, assetTypesLinkedTypes_quantity quantity FROM assetTypesLinkedTypes WHERE assetTypes_id = ? ORDER BY assetTypesLinkedTypes_id", [type.id])
    .map((row) => [row.kind, Number(row.ticked), Number(row.quantity)])).toEqual([["always", 1, 2], ["default", 1, 2], ["optional", 0, 2]]);
});

test("the dialog lists what comes with a type: older links, and what particular assets bring", async ({ page, asA, tenants: { a, password } }) => {
  const rack = newType(a, "Came rack", 2), cable = newType(a, "Came cable", 9), inside = newType(a, "Came inside", 2), clamp = newType(a, "Came clamp", 9), deep = newType(a, "Came deep", 9);
  // A link as the older versions stored it (a kind, no pre-ticked setting of its own)
  dbQuery("INSERT INTO assetTypesLinkedTypes (instances_id, assetTypes_id, linkedAssetTypes_id, assetTypesLinkedTypes_quantity, assetTypesLinkedTypes_kind) VALUES (?, ?, ?, 2, 'always')", [a.instanceId, rack.id, cable.id]);
  await link(asA, a, cable.id, deep.id, 3);
  // One asset of the type has another inside, and an item of its own: what the asset page calls case contents
  const tag = (asset: number) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag;
  dbQuery("UPDATE assets SET assets_linkedTo = ? WHERE assets_id = ?", [rack.assets[0], inside.assets[0]]);
  dbQuery("INSERT INTO assetsLinkedTypes (instances_id, assets_id, assetTypes_id, assetsLinkedTypes_quantity) VALUES (?, ?, ?, 4)", [a.instanceId, rack.assets[0], clamp.id]);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const shown = (await pick(asA, a, project, { assetTypes_id: rack.id })).response;
  expect(shown.references).toMatchObject([{ id: cable.id, preTicked: true, quantity: 2 }]);
  expect(shown.withUnits).toEqual([{ tags: [tag(rack.assets[0])], items: [`${tag(inside.assets[0])} ${nameOf(inside.id)}`, `4× ${nameOf(clamp.id)}`], more: 0 }]);

  // In a package too, with the reference items of the reference items
  const made = dbQuery<{ id: number }>("SELECT packages_id id FROM packages WHERE instances_id = ? AND packages_deleted = 0 LIMIT 1", [a.instanceId])[0].id;
  dbQuery("INSERT INTO packagesItems (packages_id, assetTypes_id, packagesItems_quantity) VALUES (?, ?, 1)", [made, rack.id]);
  try {
    const content = (await pick(asA, a, project, { packages_id: made })).response.contents.find((item: any) => item.id === rack.id);
    expect(content.references).toEqual([{ name: nameOf(cable.id), quantity: 2 }, { name: nameOf(deep.id), quantity: 6 }]);
    expect(content.withUnits).toHaveLength(1);
  } finally {
    dbQuery("DELETE FROM packagesItems WHERE packages_id = ? AND assetTypes_id = ?", [made, rack.id]);
  }

  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}#assets-view`);
  await page.locator('#nav-bar a[href="#assets-view"]').click();
  await page.locator("#materialAddSearch").fill(nameOf(rack.id));
  await page.locator("#materialAddResults .dropdown-item").first().click();
  await expect(page.locator("#materialPickReferences")).toContainText(nameOf(cable.id));
  await expect(page.locator("#materialPickWithUnits")).toContainText(tag(rack.assets[0]));
  await expect(page.locator("#materialPickWithUnits")).toContainText(`4× ${nameOf(clamp.id)}`);
});

test("exactly the ticked reference items are booked, with their own below them", async ({ asA, tenants: { a } }) => {
  const head = newType(a, "Ref head", 6), rope = newType(a, "Ref rope", 10), bag = newType(a, "Ref bag", 3), hook = newType(a, "Ref hook", 20);
  expect((await link(asA, a, head.id, rope.id, 1)).result).toBe(true);
  expect((await link(asA, a, head.id, bag.id, 1, { preTicked: 0 })).result).toBe(true);
  expect((await link(asA, a, rope.id, hook.id, 2)).result).toBe(true);
  expect((await link(asA, a, head.id, bag.id, 1, { preTicked: "yes" })).result).toBe(false);
  const project = await newProject(asA, a, a.users.full.id, DATES);

  const shown = (await pick(asA, a, project, { assetTypes_id: head.id })).response;
  expect(shown.references).toMatchObject([
    { id: bag.id, preTicked: false, quantity: 1, free: 3, items: [] },
    { id: rope.id, preTicked: true, free: 10, items: [{ id: hook.id, quantity: 2, free: 20 }] },
  ]);

  // Everything unticked: only the type itself
  expect((await add(asA, a, project, head.id, 2, [])).result).toBe(true);
  expect(lines(project)).toMatchObject([{ type: head.id, quantity: 2, parent: null }]);
  // Ticked, with a changed number: both, the nested one under its parent
  expect((await add(asA, a, project, head.id, 1, [{ id: rope.id, quantity: 3, items: [{ id: hook.id, quantity: 4 }] }, { id: bag.id, quantity: 1 }])).result).toBe(true);
  const all = lines(project);
  const [main, ropes] = [all.find((line) => line.type === head.id), all.find((line) => line.type === rope.id)];
  expect(main.quantity).toBe(3);
  expect(all.filter((line) => line.parent === main.id).map((line) => [line.type, line.quantity])).toEqual([[rope.id, 3], [bag.id, 1]]);
  expect(all.find((line) => line.type === hook.id)).toMatchObject({ parent: ropes.id, quantity: 4 });
  // Only reference items of the type, with sensible numbers, and nothing of a refused request is kept
  for (const bad of [[{ id: hook.id, quantity: 1 }], [{ id: rope.id, quantity: 0 }], [{ id: rope.id, quantity: "x" }]]) expect((await add(asA, a, project, head.id, 1, bad)).result, JSON.stringify(bad)).toBe(false);
  expect(lines(project)).toEqual(all);
});

test("a reference item whose type was deleted is neither shown nor booked", async ({ asA, tenants: { a } }) => {
  const head = newType(a, "Ref keeper", 2), gone = newType(a, "Ref gone", 0);
  await link(asA, a, head.id, gone.id, 1);
  dbQuery("UPDATE assetTypes SET assetTypes_deleted = 1 WHERE assetTypes_id = ?", [gone.id]);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  expect((await pick(asA, a, project, { assetTypes_id: head.id })).response.references).toEqual([]);
  expect((await book(asA, a, project, head.id, 1)).json.result).toBe(true);
  expect(lines(project).map((line) => line.type)).toEqual([head.id]);
});

test("the dialog's numbers are those of the booking, and alternatives take what is short", async ({ asA, tenants: { a, b } }) => {
  const wanted = newType(a, "Alt wanted", 4), other = newType(a, "Alt other", 5), clip = newType(a, "Alt clip", 10);
  await link(asA, a, other.id, clip.id, 1);
  const name = async (params: Record<string, unknown>) => (await asA.api("/api/assets/linkAlternative.php", { instances_id: a.instanceId, assetTypes_id: wanted.id, ...params } as any)).json;
  expect((await name({ alternativeAssetTypes_id: other.id })).result).toBe(true);
  expect((await name({ alternativeAssetTypes_id: wanted.id })).result).toBe(false);
  expect((await name({ alternativeAssetTypes_id: b.assetTypeId })).result, "another business's type").toBe(false);
  // Another job books one of the four for one day of this one
  const status = dbQuery<{ id: number }>("SELECT projectsStatuses_id id FROM projectsStatuses WHERE instances_id = ? AND projectsStatuses_stockEffect = 'book' AND projectsStatuses_deleted = 0 LIMIT 1", [a.instanceId])[0].id;
  const rival = await newProject(asA, a, a.users.full.id, { start: "2036-09-11 10:00:00", end: "2036-09-11 20:00:00" });
  await asA.api("/api/projects/changeStatus.php", { instances_id: a.instanceId, projects_id: rival, projectsStatuses_id: status });
  await book(asA, a, rival, wanted.id, 1);
  const project = await newProject(asA, a, a.users.full.id, DATES);

  const shown = (await pick(asA, a, project, { assetTypes_id: wanted.id })).response;
  const search = (await asA.api("/api/projects/material/search.php", { instances_id: a.instanceId, projects_id: project, term: nameOf(wanted.id) })).json.response.types[0];
  expect([shown.owned, shown.free, shown.held]).toEqual([search.owned, search.free, search.held]);
  expect([shown.owned, shown.free]).toEqual([4, 3]);
  expect(shown.days.map((day: any) => [day.date.slice(8), day.free, day.job])).toEqual(
    [["07", 4, false], ["08", 4, false], ["09", 4, false], ["10", 4, true], ["11", 3, true], ["12", 4, true], ["13", 4, false], ["14", 4, false], ["15", 4, false]]);
  expect(shown.alternatives[0]).toMatchObject({ id: other.id, marked: true, free: 5 });

  // 6 wanted, 3 free: 3 of the type and 3 of the alternative, in one go, with its own reference items
  expect((await add(asA, a, project, wanted.id, 3, [], { alternatives: JSON.stringify([{ id: other.id, quantity: 3 }]), alternativeNote: 1 })).result).toBe(true);
  const all = lines(project);
  expect(all.map((line) => [line.type, line.quantity])).toEqual([[wanted.id, 3], [other.id, 3], [clip.id, 3]]);
  expect(all[1].comment).toContain("Alternative for ");
  expect(all[1].comment).toContain(nameOf(wanted.id));
  expect(all[0].comment).toBeNull();
  // All of it as the alternative
  expect((await add(asA, a, project, wanted.id, 0, [], { alternatives: JSON.stringify([{ id: other.id, quantity: 1 }]) })).result).toBe(true);
  expect(lines(project).find((line) => line.type === wanted.id).quantity).toBe(3);
  expect((await add(asA, a, project, wanted.id, 0, [])).result).toBe(false);
  // Where overbooking is refused, the whole request is
  dbQuery("UPDATE instances SET instances_blockOverbooking = 1 WHERE instances_id = ?", [a.instanceId]);
  try {
    const before = lines(project);
    expect((await add(asA, a, project, wanted.id, 0, [], { alternatives: JSON.stringify([{ id: other.id, quantity: 9 }]) })).result).toBe(false);
    expect(lines(project)).toEqual(before);
  } finally {
    dbQuery("UPDATE instances SET instances_blockOverbooking = 0 WHERE instances_id = ?", [a.instanceId]);
  }
  expect((await name({ alternativeAssetTypes_id: other.id, remove: 1 })).result).toBe(true);
  expect((await pick(asA, a, project, { assetTypes_id: wanted.id })).response.alternatives.find((type: any) => type.id === other.id)?.marked ?? false).toBe(false);
});

test("in the browser: pick, type a quantity, choose the reference items, split with an alternative; a scan adds at once", async ({ page, asA, tenants: { a, password } }) => {
  const head = newType(a, "Ui head", 4), rope = newType(a, "Ui rope", 10), spare = newType(a, "Ui spare", 5), far = newType(a, "Ui far", 7);
  // Not among the suggestions: another category
  dbQuery("UPDATE assetTypes SET assetCategories_id = (SELECT assetCategories_id FROM assetCategories WHERE instances_id IS NULL AND assetCategories_id != assetTypes.assetCategories_id LIMIT 1) WHERE assetTypes_id = ?", [far.id]);
  await link(asA, a, head.id, rope.id, 2);
  await asA.api("/api/assets/linkAlternative.php", { instances_id: a.instanceId, assetTypes_id: head.id, alternativeAssetTypes_id: spare.id });
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await page.goto(`/project/?id=${project}#assets-view`);
  await page.locator('#nav-bar a[href="#assets-view"]').click();
  const open = async () => {
    await page.locator("#materialAddSearch").fill(nameOf(head.id));
    await page.locator("#materialAddResults .dropdown-item").first().click();
    await expect(page.locator("#materialPickQuantity")).toBeFocused();
  };
  const reference = page.locator("#materialPickReferences .materialPickRow");

  await open();
  expect(lines(project), "picking alone adds nothing").toEqual([]);
  await page.locator("#materialPickQuantity").fill("2");
  await expect(reference.locator("input.form-control")).toHaveValue("4");
  await reference.getByRole("checkbox").uncheck({ force: true });
  await page.locator(".bootbox .btn-primary").click();
  await expect(page.locator(".bootbox")).toHaveCount(0);
  expect(lines(project)).toMatchObject([{ type: head.id, quantity: 2 }]);
  expect(lines(project)).toHaveLength(1);
  await expect(page.locator("#materialAddSearch")).toBeFocused();

  // 2 are on the job already, so 2 are free of the 5 wanted
  await open();
  await page.locator("#materialPickQuantity").fill("5");
  await expect(page.locator("#materialPickStock")).toContainText("3 short");
  await expect(page.locator(".materialChartShort").first()).toBeVisible();
  // The button only puts it in the selection, with what is short; "Add" books everything at once
  await page.getByRole("button", { name: new RegExp(`^Add alternative: .*${nameOf(spare.id)}$`) }).click();
  const chosen = page.locator(".materialPickChosenRow");
  await expect(chosen.locator("input")).toHaveValue("3");
  expect(lines(project), "choosing an alternative adds nothing yet").toHaveLength(1);
  // Any other type can be found, also of another category, and taken out again
  await page.locator("#materialPickFind").fill(nameOf(far.id));
  await page.locator("#materialPickFind").press("Enter");
  await expect(page.locator("#materialPickFound .materialPickRow")).toContainText("7 free");
  await page.locator("#materialPickFound .materialPickAlternative").click();
  await expect(chosen).toHaveCount(2);
  await expect(chosen.nth(1).locator("input")).toHaveValue("1");
  await chosen.nth(1).locator("input").fill("2");
  // The type itself is listed with what it keeps: 5 wanted, 3 replaced, and 2 more beyond that
  await expect(page.locator(".materialPickMain")).toContainText(nameOf(head.id));
  await expect(page.locator(".materialPickMain > b")).toHaveText("2×");
  await page.locator(".bootbox .btn-primary", { hasText: /^Add$/ }).click();
  await expect(page.locator(".bootbox")).toHaveCount(0);
  const all = lines(project);
  expect(all.map((line) => [line.type, line.quantity])).toEqual([[head.id, 4], [rope.id, 4], [spare.id, 3], [far.id, 2]]);

  // A scanner types the tag and presses Enter: no dialog
  await page.locator("#materialAddSearch").fill(dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [spare.assets[0]])[0].tag);
  await page.locator("#materialAddSearch").press("Enter");
  await expect.poll(() => lines(project).filter((line) => line.type === spare.id).reduce((sum, line) => sum + line.quantity, 0)).toBe(4);
  await expect(page.locator(".bootbox")).toHaveCount(0);
  expect(errors).toEqual([]);
});
