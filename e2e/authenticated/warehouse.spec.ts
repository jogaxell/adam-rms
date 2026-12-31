import { assign, newProject, newType, type Dates } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/** Units coming back: check-in across jobs with undo, missing units and writing them off, and job scans that meet another job */

const DATES: Dates = { start: "2036-05-04 09:00:00", end: "2036-05-06 18:00:00" };
const LATER: Dates = { start: "2036-06-04 09:00:00", end: "2036-06-06 18:00:00" };
const run = Date.now().toString(36).toUpperCase();

/** Asset statuses with each warehouse step */
function steps(t: Tenant) {
  const ids: Record<string, number> = {};
  for (const step of ["prepared", "out", "back"]) {
    dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, ?, ?, 50)", [t.instanceId, `${step} ${run}`, step]);
    ids[step] = dbQuery<{ id: number }>("SELECT MAX(assetsAssignmentsStatus_id) id FROM assetsAssignmentsStatus WHERE assetsAssignmentsStatus_name = ?", [`${step} ${run}`])[0].id;
  }
  return ids as { prepared: number; out: number; back: number };
}
const unit = (project: number, asset: number) =>
  dbQuery<any>("SELECT assetsAssignments_id id, assetsAssignmentsStatus_id status, assetsAssignments_missing missing FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [project, asset])[0];
const setUnit = (project: number, asset: number, status: number) => dbQuery("UPDATE assetsAssignments SET assetsAssignmentsStatus_id = ? WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [status, project, asset]);
const tagOf = (asset: number) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag;
const warehouse = (session: Session, t: Tenant) => async (endpoint: string, params: Record<string, unknown>) => (await session.api(`/api/warehouse/${endpoint}.php`, { instances_id: t.instanceId, ...params } as any)).json;

async function jobWith(session: Session, t: Tenant, assets: number[], dates = DATES) {
  const project = await newProject(session, t, t.users.full.id, dates);
  for (const asset of assets) expect((await assign(session, t, project, asset)).json.result).toBe(true);
  return project;
}

test("checking in finds the job a unit is out on, sets the back status, and can be undone once", async ({ asA, tenants: { a } }) => {
  const status = steps(a);
  const type = newType(a, "Mic", 2);
  const project = await jobWith(asA, a, type.assets);
  setUnit(project, type.assets[0], status.out);
  const call = warehouse(asA, a);

  const done = await call("checkIn", { text: tagOf(type.assets[0]), status: status.back });
  expect(done.response).toMatchObject({ outcome: "done", project: { projects_id: project } });
  expect(unit(project, type.assets[0]).status).toBe(status.back);
  expect((await call("checkIn", { text: tagOf(type.assets[0]), status: status.back })).response.outcome).toBe("already");
  expect((await call("checkIn", { text: `NOPE-${run}`, status: status.back })).response.outcome).toBe("unknown");
  // Only a status that means back
  expect((await call("checkIn", { text: tagOf(type.assets[1]), status: status.out })).response.outcome).toBe("problem");
  // Never out: nothing changes
  expect((await call("checkIn", { text: tagOf(type.assets[1]), status: status.back })).response.outcome).toBe("problem");
  expect(unit(project, type.assets[1]).status).toBeNull();

  expect((await call("undo", { undo: JSON.stringify(done.response.undo) })).result).toBe(true);
  expect(unit(project, type.assets[0]).status).toBe(status.out);
  expect((await call("undo", { undo: JSON.stringify(done.response.undo) })).result).toBe(false);
});

test("a unit out on two jobs isn't checked in anywhere, and one prepared for a job is named", async ({ asA, tenants: { a } }) => {
  const status = steps(a);
  const type = newType(a, "Stand", 1);
  const first = await jobWith(asA, a, type.assets);
  const second = await jobWith(asA, a, type.assets, LATER);
  setUnit(first, type.assets[0], status.out);
  setUnit(second, type.assets[0], status.out);
  const call = warehouse(asA, a);
  const twice = (await call("checkIn", { text: tagOf(type.assets[0]), status: status.back })).response;
  expect(twice.outcome).toBe("problem");
  expect(twice.message).toContain("2 jobs");
  expect([unit(first, type.assets[0]).status, unit(second, type.assets[0]).status]).toEqual([status.out, status.out]);

  setUnit(first, type.assets[0], status.back);
  setUnit(second, type.assets[0], status.prepared);
  const prepared = (await call("checkIn", { text: tagOf(type.assets[0]), status: status.back })).response;
  expect(prepared.outcome).toBe("already");
  expect(prepared.message).toContain("prepared for");
});

test("a missing unit can't be booked until it is found, and writing it off retires it with an optional charge", async ({ asA, tenants: { a } }) => {
  const status = steps(a);
  const type = newType(a, "Radio", 2);
  const project = await jobWith(asA, a, type.assets);
  const call = warehouse(asA, a);
  const [lost, kept] = type.assets.map((asset) => unit(project, asset).id);
  // Only units that went out
  expect((await call("missing", { "assignments[]": lost, missing: 1 })).result).toBe(false);
  setUnit(project, type.assets[0], status.out);
  expect((await call("missing", { "assignments[]": lost, missing: 1 })).response.changed).toBe(1);
  // Another job can't have it meanwhile
  const later = await newProject(asA, a, a.users.full.id, LATER);
  expect((await assign(asA, a, later, type.assets[0])).json.result).toBe(false);
  // Scanning it back clears the mark
  expect((await call("checkIn", { text: tagOf(type.assets[0]), status: status.back })).response.message).toContain("was missing");
  expect(unit(project, type.assets[0]).missing).toBeNull();

  setUnit(project, type.assets[0], status.out);
  await call("missing", { "assignments[]": lost, missing: 1 });
  expect((await call("writeOff", { "assignments[]": kept, charge: 1 })).result).toBe(false);
  const line = (await call("writeOff", { "assignments[]": lost, charge: 1 })).response.line;
  expect(dbQuery<any>("SELECT projectsLines_kind kind, projectsLines_customPrice price FROM projectsLines WHERE projectsLines_id = ?", [line])[0]).toEqual({ kind: "text", price: 5000 });
  expect(dbQuery<any>("SELECT assets_endDate IS NOT NULL retired FROM assets WHERE assets_id = ?", [type.assets[0]])[0].retired).toBe(1);
  // The record of where it was lost stays
  expect(unit(project, type.assets[0]).missing).not.toBeNull();
  const page = (await asA.page(`/project/?id=${project}`)).body;
  expect(page).toContain("Needs attention");
  expect(page).toContain("Written off");
});

test("a job scan names the other job a unit is out on, and offers to add one the job has no line for", async ({ asA, tenants: { a } }) => {
  const status = steps(a);
  const type = newType(a, "Light", 2);
  const first = await jobWith(asA, a, [type.assets[0]]);
  setUnit(first, type.assets[0], status.out);
  const second = await newProject(asA, a, a.users.full.id, LATER);
  const scan = async (project: number, asset: number, statusId: number) =>
    (await asA.api("/api/projects/assets/setStatusByTag.php", { instances_id: a.instanceId, projects_id: project, text: tagOf(asset), assetsAssignments_status: statusId })).json;
  const other = await scan(second, type.assets[0], status.prepared);
  expect(other.error).toMatchObject({ code: "OTHERJOB", project: { projects_id: first } });
  const notOn = await scan(second, type.assets[1], status.prepared);
  // The scanner page's check-out shows what was scanned
  const third = await jobWith(asA, a, [type.assets[1]], LATER);
  expect((await scan(third, type.assets[1], status.prepared)).response).toMatchObject({ assets_tag: tagOf(type.assets[1]), already: false });
  expect((await scan(third, type.assets[1], status.prepared)).response.already).toBe(true);
  expect(notOn.error).toMatchObject({ code: "NOTASSIGNED", assetTypes_id: type.id, canAdd: true });

  // Setting a back status clears a missing mark
  dbQuery("UPDATE assetsAssignments SET assetsAssignments_missing = NOW() WHERE projects_id = ? AND assets_id = ?", [first, type.assets[0]]);
  expect((await scan(first, type.assets[0], status.back)).result).toBe(true);
  expect(unit(first, type.assets[0]).missing).toBeNull();
});

test("check-in needs its permission and stays inside the business", async ({ asA, asLimitedA, request, tenants }) => {
  const a = tenants.a;
  const asB = await newSession(request, tenants.b.users.full.email, tenants.password);
  const status = steps(a);
  const type = newType(a, "Case", 1);
  const project = await jobWith(asA, a, type.assets);
  setUnit(project, type.assets[0], status.out);
  const id = unit(project, type.assets[0]).id;
  expect((await asLimitedA.api("/api/warehouse/checkIn.php", { instances_id: a.instanceId, text: tagOf(type.assets[0]), status: status.back })).body).toBe("404");
  expect((await asLimitedA.api("/api/warehouse/missing.php", { instances_id: a.instanceId, "assignments[]": id, missing: 1 })).body).toBe("404");
  expect((await asB.api("/api/warehouse/missing.php", { "assignments[]": id, missing: 1 })).json.result).toBe(false);
  dbQuery("UPDATE assetsAssignments SET assetsAssignments_missing = NOW() WHERE assetsAssignments_id = ?", [id]);
  expect((await asB.api("/api/warehouse/writeOff.php", { "assignments[]": id, charge: 1 })).json.result).toBe(false);
  expect((await asB.api("/api/warehouse/missing.php", { "assignments[]": id, missing: 0 })).json.result).toBe(false);
  expect((await asB.api("/api/warehouse/undo.php", { undo: JSON.stringify({ assetsAssignments_id: id, from: null, missing: null, to: status.out }) })).json.result).toBe(false);
  dbQuery("UPDATE assetsAssignments SET assetsAssignments_missing = NULL WHERE assetsAssignments_id = ?", [id]);
  expect(dbQuery<any>("SELECT assets_endDate d FROM assets WHERE assets_id = ?", [type.assets[0]])[0].d).toBeNull();
  const fromB = (await asB.api("/api/warehouse/checkIn.php", { text: tagOf(type.assets[0]), status: status.back })).json;
  expect(fromB.response.outcome).not.toBe("done");
  expect(unit(project, type.assets[0])).toMatchObject({ status: status.out, missing: null });
});

test("an asset can have several codes, one of them main, each unique in the business", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Coded", 2);
  const [first, second] = type.assets;
  const add = async (asset: number, text: string) => (await asA.api("/api/assets/barcodes/assign.php", { instances_id: a.instanceId, id: asset, text, type: "CODE_128" })).json;
  const codes = (asset: number) => dbQuery<any>("SELECT assetsBarcodes_id id, assetsBarcodes_value value, assetsBarcodes_main main FROM assetsBarcodes WHERE assets_id = ? AND assetsBarcodes_deleted = 0 ORDER BY assetsBarcodes_id", [asset]);
  expect((await add(first, `ONE-${run}`)).result).toBe(true);
  expect((await add(first, `TWO-${run}`)).result).toBe(true);
  expect(codes(first).map((code) => code.main)).toEqual([1, 0]);
  // Taken by another asset, a location, or another asset's tag
  expect((await add(second, `ONE-${run}`)).error.code).toBe("BARCODE-NOT-UNIQUE");
  expect((await add(second, a.locationBarcodeValue)).error.code).toBe("BARCODE-NOT-UNIQUE");
  expect((await add(second, tagOf(first))).error.code).toBe("BARCODE-NOT-UNIQUE");
  expect((await add(second, tagOf(second))).result).toBe(true);

  const [one, two] = codes(first);
  expect((await asA.api("/api/assets/barcodes/edit.php", { instances_id: a.instanceId, barcodes_id: two.id, main: 1 })).json.result).toBe(true);
  expect(codes(first).map((code) => code.main)).toEqual([0, 1]);
  expect((await asA.api("/api/assets/barcodes/edit.php", { instances_id: a.instanceId, barcodes_id: one.id, text: tagOf(second), type: "CODE_128" })).json.error.code).toBe("BARCODE-NOT-UNIQUE");
  await asA.api("/api/assets/barcodes/delete.php", { instances_id: a.instanceId, barcodes_id: two.id });
  expect(codes(first)).toMatchObject([{ id: one.id, main: 1 }]);
});
