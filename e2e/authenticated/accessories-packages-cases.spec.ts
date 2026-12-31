import { assign, book, newProject, newType, type Dates } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/** v2 step 4: reference items of a type, packages of types, and cases holding units */

const DATES: Dates = { start: "2036-07-04 09:00:00", end: "2036-07-06 18:00:00" };
const run = Date.now().toString(36).toUpperCase();

const lines = (project: number) =>
  dbQuery<any>("SELECT projectsLines_id id, projectsLines_parent parent, projectsLines_kind kind, assetTypes_id type, CAST(projectsLines_quantity AS SIGNED) quantity, projectsLines_included included, projectsLines_dayRate dayRate FROM projectsLines WHERE projects_id = ? AND projectsLines_deleted = 0 ORDER BY projectsLines_id", [project]);
const link = (session: Session, t: Tenant, type: number, accessory: number, quantity: number, kind: string) =>
  session.api("/api/assets/linkTypeToType.php", { instances_id: t.instanceId, assetTypes_id: type, linkedAssetTypes_id: accessory, quantity, kind });
const remove = (session: Session, t: Tenant, project: number, line: number) =>
  session.api("/api/projects/material/remove.php", { instances_id: t.instanceId, projects_id: project, "projectsLines_id[]": line } as any);
const nameOf = (type: number) => dbQuery<{ name: string }>("SELECT assetTypes_name name FROM assetTypes WHERE assetTypes_id = ?", [type])[0].name;
const tagOf = (asset: number) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag;
function steps(t: Tenant) {
  const ids: Record<string, number> = {};
  for (const step of ["out", "back"]) {
    dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, ?, ?, 60)", [t.instanceId, `${step} C${run}`, step]);
    ids[step] = dbQuery<{ id: number }>("SELECT MAX(assetsAssignmentsStatus_id) id FROM assetsAssignmentsStatus WHERE assetsAssignmentsStatus_name = ?", [`${step} C${run}`])[0].id;
  }
  return ids as { out: number; back: number };
}

test("reference items are booked with their type when pre-ticked, on request otherwise, and each line can be removed", async ({ asA, tenants: { a } }) => {
  const light = newType(a, "Acc mover", 4);
  const clamp = newType(a, "Acc clamp", 10);
  const safety = newType(a, "Acc safety", 10);
  const bag = newType(a, "Acc bag", 4);
  expect((await link(asA, a, light.id, clamp.id, 2, "always")).json.result).toBe(true);
  expect((await link(asA, a, light.id, safety.id, 1, "default")).json.result).toBe(true);
  expect((await link(asA, a, light.id, bag.id, 1, "optional")).json.result).toBe(true);
  expect((await link(asA, a, light.id, bag.id, 1, "sometimes")).json.result).toBe(false);

  const project = await newProject(asA, a, a.users.full.id, DATES);
  const search = (await asA.api("/api/projects/material/search.php", { instances_id: a.instanceId, projects_id: project, term: nameOf(light.id) })).json;
  expect(search.response.types.find((type: any) => type.id === light.id).extras).toEqual([{ id: bag.id, name: nameOf(bag.id), quantity: 1 }]);

  expect((await book(asA, a, project, light.id, 2)).json.result).toBe(true);
  let all = lines(project);
  const main = all.find((line) => line.type === light.id);
  expect(all.filter((line) => line.parent === main.id).map((line) => [line.type, line.quantity, line.included])).toEqual([[clamp.id, 4, 0], [safety.id, 2, 0]]);
  // Each one can be removed on its own, also a line booked as "always included" before
  dbQuery("UPDATE projectsLines SET projectsLines_included = 1 WHERE projectsLines_id = ?", [all.find((line) => line.type === clamp.id).id]);
  expect((await remove(asA, a, project, all.find((line) => line.type === clamp.id).id)).json.result).toBe(true);
  expect((await remove(asA, a, project, all.find((line) => line.type === safety.id).id)).json.result).toBe(true);

  expect((await book(asA, a, project, light.id, 1, { "extras[]": bag.id })).json.result).toBe(true);
  all = lines(project);
  expect(all.find((line) => line.type === bag.id)).toMatchObject({ quantity: 1 });
  // An extra the type doesn't offer is refused
  expect((await book(asA, a, project, light.id, 1, { "extras[]": clamp.id })).json.result).toBe(false);
  expect((await remove(asA, a, project, main.id)).json.result).toBe(true);
  expect(lines(project)).toEqual([]);
});

test("a package books its contents below one line, charged by contents or by its own price", async ({ asA, tenants: { a } }) => {
  const top = newType(a, "Pkg top", 4);
  const stand = newType(a, "Pkg stand", 4);
  const save = async (values: Record<string, unknown>) => (await asA.api("/api/packages/save.php", { instances_id: a.instanceId, ...values } as any)).json;
  const items = JSON.stringify([{ assetTypes_id: top.id, quantity: 2 }, { assetTypes_id: stand.id, quantity: 2 }]);
  const byContents = (await save({ name: `PA ${run}`, items })).response.packages_id;
  const ownPrice = (await save({ name: `PA fixed ${run}`, items, dayRate: "50.00", barcode: `PKG-${run}` })).response.packages_id;
  expect((await save({ name: `Other ${run}`, items, barcode: `PKG-${run}` })).error.message).toContain("already");
  expect((await save({ name: `Bad ${run}`, items: JSON.stringify([{ assetTypes_id: top.id, quantity: 0 }]) })).result).toBe(false);

  const project = await newProject(asA, a, a.users.full.id, DATES);
  expect((await asA.api("/api/projects/material/add.php", { instances_id: a.instanceId, projects_id: project, packages_id: byContents, quantity: 1 })).json.result).toBe(true);
  let all = lines(project);
  const package1 = all.find((line) => line.kind === "package");
  expect(all.filter((line) => line.parent === package1.id).map((line) => [line.type, line.quantity, line.dayRate])).toEqual([[top.id, 2, 1000], [stand.id, 2, 1000]]);

  // Scanning its code on a job adds it; with its own price the contents cost nothing
  const scanned = (await asA.api("/api/projects/assets/setStatusBarcode.php", { instances_id: a.instanceId, projects_id: project, text: `PKG-${run}`, assetsAssignments_status: a.assignmentStatusId })).json;
  expect(scanned.error.code).toBe("PACKAGEADDED");
  all = lines(project);
  const package2 = all.find((line) => line.kind === "package" && line.id !== package1.id);
  expect(package2.dayRate).toBe(5000);
  expect(all.filter((line) => line.parent === package2.id).map((line) => line.dayRate)).toEqual([0, 0]);
  // Its quantity carries its contents along
  expect((await asA.api("/api/projects/material/edit.php", { instances_id: a.instanceId, projects_id: project, changes: JSON.stringify([{ id: package2.id, quantity: "2" }]) })).json.result).toBe(true);
  expect(lines(project).filter((line) => line.parent === package2.id).map((line) => line.quantity)).toEqual([4, 4]);
  expect((await asA.api("/api/packages/delete.php", { instances_id: a.instanceId, packages_id: ownPrice })).json.result).toBe(true);
  expect(lines(project).find((line) => line.id === package2.id)).toBeTruthy();
});

test("a personal package is only there for its owner, and packages stay inside the business", async ({ asA, request, tenants }) => {
  const a = tenants.a;
  const type = newType(a, "Pkg mine", 1);
  const mine = (await asA.api("/api/packages/save.php", { instances_id: a.instanceId, name: `Mine ${run}`, personal: 1, items: JSON.stringify([{ assetTypes_id: type.id, quantity: 1 }]) })).json.response.packages_id;
  const asB = await newSession(request, tenants.b.users.full.email, tenants.password);
  expect((await asB.api("/api/packages/save.php", { packages_id: mine, name: "Taken", items: "[]" })).json.result).toBe(false);
  expect((await asB.api("/api/packages/delete.php", { packages_id: mine })).json.result).toBe(false);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  expect((await asA.api("/api/projects/material/add.php", { instances_id: a.instanceId, projects_id: project, packages_id: mine, quantity: 1 })).json.result).toBe(true);
  dbQuery("UPDATE packages SET users_userid = ? WHERE packages_id = ?", [a.users.limited.id, mine]);
  expect((await asA.api("/api/projects/material/add.php", { instances_id: a.instanceId, projects_id: project, packages_id: mine, quantity: 1 })).json.result).toBe(false);
  expect(dbQuery<any>("SELECT packages_name name FROM packages WHERE packages_id = ?", [mine])[0].name).toBe(`Mine ${run}`);
});

test("a case takes its contents along: what is inside goes with it, scanning it moves everything", async ({ asA, tenants: { a } }) => {
  const status = steps(a);
  const box = newType(a, "Case box", 1);
  const light = newType(a, "Case spot", 4);
  const [caseId] = box.assets;
  const [fixed, loose, other, spare] = light.assets;
  const linkTo = (asset: number, to: number) => asA.api("/api/assets/linkAsset.php", { instances_id: a.instanceId, assets_id: asset, assets_linkedTo: to });
  expect((await linkTo(fixed, caseId)).json.result).toBe(true);
  expect((await linkTo(loose, caseId)).json.result).toBe(true);
  expect(dbQuery<any>("SELECT assets_isCase c FROM assets WHERE assets_id = ?", [caseId])[0].c).toBe(1);
  expect((await asA.api("/api/assets/setCase.php", { instances_id: a.instanceId, assets_id: caseId, isCase: 0 })).json.result).toBe(false);

  const project = await newProject(asA, a, a.users.full.id, DATES);
  // What is inside isn't booked on its own without saying so, and isn't stock of its type
  expect((await assign(asA, a, project, fixed)).json).toMatchObject({ result: false, error: { code: "INCASE", message: `In case ${tagOf(caseId)}` } });
  const search = (await asA.api("/api/projects/material/search.php", { instances_id: a.instanceId, projects_id: project, term: nameOf(light.id) })).json;
  expect(search.response.types.find((type: any) => type.id === light.id)).toMatchObject({ owned: 2, free: 2 });
  expect((await assign(asA, a, project, caseId)).json.result).toBe(true);
  const onJob = dbQuery<{ assets_id: number }>("SELECT assets_id FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0 ORDER BY assets_id", [project]).map((row) => row.assets_id);
  expect(onJob).toEqual([caseId, fixed, loose].sort((x, y) => x - y));
  // Booking the case doesn't leave another job short of the units outside it
  const second = await newProject(asA, a, a.users.full.id, DATES);
  expect((await assign(asA, a, second, other)).json).toMatchObject({ result: true, response: { short: [] } });

  // Packed for this job: another unit scanned into the case
  const scan = async (text: string, statusId: number, extra: Record<string, unknown> = {}) =>
    (await asA.api("/api/projects/assets/setStatusByTag.php", { instances_id: a.instanceId, projects_id: second, text, assetsAssignments_status: statusId, ...extra } as any)).json;
  expect((await scan(tagOf(fixed), status.out)).error.code).toBe("NOTASSIGNED");
  const extraLight = newType(a, "Case pin", 1).assets[0];
  await assign(asA, a, project, extraLight);
  const byTag = async (text: string, statusId: number, extra: Record<string, unknown> = {}) =>
    (await asA.api("/api/projects/assets/setStatusByTag.php", { instances_id: a.instanceId, projects_id: project, text, assetsAssignments_status: statusId, ...extra } as any)).json;
  expect((await byTag(tagOf(extraLight), status.out, { case: caseId })).response.packedInto).toBe(tagOf(caseId));
  const out = (await byTag(tagOf(caseId), status.out)).response;
  expect(out.inside).toBe(3);
  const statusOf = (asset: number) => dbQuery<any>("SELECT assetsAssignmentsStatus_id s FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [project, asset])[0].s;
  expect([fixed, loose, extraLight].map(statusOf)).toEqual([status.out, status.out, status.out]);

  // Checking the case in brings everything inside back, lists it for marking what's missing, and can be undone
  const checkIn = (await asA.api("/api/warehouse/checkIn.php", { instances_id: a.instanceId, text: tagOf(caseId), status: status.back })).json.response;
  expect(checkIn.message).toContain("3 inside");
  expect([fixed, loose, extraLight].map(statusOf)).toEqual([status.back, status.back, status.back]);
  expect(checkIn.contents.map((unit: any) => unit.assets_id).sort()).toEqual([fixed, loose, extraLight].sort());
  const missing = checkIn.contents.find((unit: any) => unit.assets_id === loose).assetsAssignments_id;
  expect((await asA.api("/api/warehouse/missing.php", { instances_id: a.instanceId, "assignments[]": missing, missing: 1 })).json.result).toBe(true);
  expect((await asA.api("/api/warehouse/undo.php", { instances_id: a.instanceId, undo: JSON.stringify(checkIn.undo) })).json.result).toBe(true);
  expect([caseId, fixed, extraLight].map(statusOf)).toEqual([status.out, status.out, status.out]);
});

test("maintenance on a fixed unit shows on its case", async ({ asA, tenants: { a } }) => {
  const box = newType(a, "Case rack", 1);
  const amp = newType(a, "Case amp", 2);
  for (const unit of amp.assets) await asA.api("/api/assets/linkAsset.php", { instances_id: a.instanceId, assets_id: unit, assets_linkedTo: box.assets[0] });
  dbQuery("INSERT INTO maintenanceJobs (maintenanceJobs_assets, maintenanceJobs_timestamp_added, maintenanceJobs_title, instances_id, maintenanceJobs_blockAssets, maintenanceJobs_user_creator) VALUES (?, NOW(), ?, ?, 1, ?)", [String(amp.assets[0]), `Broken ${run}`, a.instanceId, a.users.full.id]);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  expect((await assign(asA, a, project, box.assets[0])).json.result).toBe(true);
  const page = (await asA.page(`/project/?id=${project}`)).body;
  expect(page).toContain("1 of 2 inside blocked");
});
