import { assign, newProject, newType, type Dates } from "../projects";
import { dbQuery, expect, formData, newSession, test, type Session, type Tenant } from "../tenants";

/** v2 step 6: inspections with templates, intervals, records that can't change, and what due or failed inspections do */

const DATES: Dates = { start: "2036-09-04 09:00:00", end: "2036-09-06 18:00:00" };

const CHECKS = JSON.stringify([
  { label: "Housing intact", kind: "yesno" },
  { label: "Protection class", kind: "choice", choices: [{ label: "I", pass: true }, { label: "Broken", pass: false }] },
  { label: "Insulation", kind: "reading", unit: "MΩ", min: "1" },
  { label: "Meter", kind: "text" },
]);

async function template(session: Session, t: Tenant, types: number[], values: Record<string, unknown> = {}) {
  const saved = (await session.api("/api/inspections/saveTemplate.php", { instances_id: t.instanceId, name: `Check ${Date.now()}`, checks: CHECKS, types: JSON.stringify(types), ...values } as any)).json;
  expect(saved.result).toBe(true);
  const id = saved.response.inspectionTemplates_id;
  const checks = dbQuery<{ id: number }>("SELECT inspectionChecks_id id FROM inspectionChecks WHERE inspectionTemplates_id = ? AND inspectionChecks_deleted = 0 ORDER BY inspectionChecks_rank", [id]).map((row) => row.id);
  return { id, checks };
}
const answers = (checks: number[], insulation = "5", housing = "yes") => JSON.stringify({ [checks[0]]: housing, [checks[1]]: "0", [checks[2]]: insulation, [checks[3]]: "Fluke 6500" });
const record = (session: Session, t: Tenant, asset: number, templateId: number, values: string, extra: Record<string, unknown> = {}) =>
  session.api("/api/inspections/record.php", { instances_id: t.instanceId, assets_id: asset, inspectionTemplates_id: templateId, answers: values, ...extra } as any);

test("a passed inspection sets the next due date; a failed one blocks the unit with a maintenance job", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Inspected", 2);
  const t = await template(asA, a, [type.id], { intervalMonths: "12" });
  // Every check needs an answer
  expect((await record(asA, a, type.assets[0], t.id, JSON.stringify({ [t.checks[0]]: "yes" }))).json.result).toBe(false);

  const passed = (await record(asA, a, type.assets[0], t.id, answers(t.checks))).json.response;
  expect(passed).toMatchObject({ passed: true, maintenanceJobs_id: null });
  expect(new Date(passed.nextDue).getFullYear()).toBe(new Date().getFullYear() + 1);
  const stored = dbQuery<any>("SELECT users_userid u, inspectionRecords_answers a FROM inspectionRecords WHERE inspectionRecords_id = ?", [passed.inspectionRecords_id])[0];
  expect(stored.u).toBe(a.users.full.id);
  expect(JSON.parse(stored.a).map((check: any) => check.passed)).toEqual([true, true, true, true]);

  // A reading outside its limit fails, blocks the unit and opens a maintenance job
  const failed = (await record(asA, a, type.assets[1], t.id, answers(t.checks, "0.2"))).json.response;
  expect(failed.passed).toBe(false);
  const job = dbQuery<any>("SELECT maintenanceJobs_assets assets, maintenanceJobs_blockAssets block FROM maintenanceJobs WHERE maintenanceJobs_id = ?", [failed.maintenanceJobs_id])[0];
  expect(job).toEqual({ assets: String(type.assets[1]), block: 1 });
  const project = await newProject(asA, a, a.users.full.id, DATES);
  expect((await assign(asA, a, project, type.assets[1])).json.result).toBe(false);

  // A correction is a new record that refers to the old one; the old one stays as it was
  const corrected = (await record(asA, a, type.assets[1], t.id, answers(t.checks), { corrects: failed.inspectionRecords_id })).json.response;
  expect(dbQuery<any>("SELECT inspectionRecords_corrects c FROM inspectionRecords WHERE inspectionRecords_id = ?", [corrected.inspectionRecords_id])[0].c).toBe(failed.inspectionRecords_id);
  expect(dbQuery<any>("SELECT inspectionRecords_passed p FROM inspectionRecords WHERE inspectionRecords_id = ?", [failed.inspectionRecords_id])[0].p).toBe(0);
  // A template that isn't for its type can't be used
  const other = newType(a, "Not inspected", 1);
  expect((await record(asA, a, other.assets[0], t.id, answers(t.checks))).json.result).toBe(false);
});

test("due before the job ends: a blocking template stops the unit, a warning one lets it go with a warning", async ({ asA, tenants: { a } }) => {
  const blocking = newType(a, "Due block", 1);
  const warning = newType(a, "Due warn", 1);
  await template(asA, a, [blocking.id], { intervalMonths: "12", dueEffect: "block" });
  await template(asA, a, [warning.id], { intervalMonths: "12", dueEffect: "warn" });
  const project = await newProject(asA, a, a.users.full.id, DATES);
  // Never inspected, with an interval: due now
  const refused = (await assign(asA, a, project, blocking.assets[0])).json;
  expect(refused.result).toBe(false);
  expect(refused.error.message).toContain("inspection is due");
  expect((await assign(asA, a, project, warning.assets[0])).json.result).toBe(true);
  dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, 'Out insp', 'out', 70)", [a.instanceId]);
  const out = dbQuery<{ id: number }>("SELECT MAX(assetsAssignmentsStatus_id) id FROM assetsAssignmentsStatus WHERE instances_id = ?", [a.instanceId])[0].id;
  const tag = dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [warning.assets[0]])[0].tag;
  const scan = (await asA.api("/api/projects/assets/setStatusByTag.php", { instances_id: a.instanceId, projects_id: project, text: tag, assetsAssignments_status: out })).json;
  expect(scan.result).toBe(true);
  expect(scan.response.inspection).toContain("due");
  // Its own interval moves the next inspection
  const t = dbQuery<{ id: number }>("SELECT inspectionTemplates_id id FROM inspectionTemplatesTypes WHERE assetTypes_id = ?", [warning.id])[0].id;
  expect((await asA.api("/api/inspections/interval.php", { instances_id: a.instanceId, assets_id: warning.assets[0], inspectionTemplates_id: t, months: "3" })).json.result).toBe(true);
  const checks = dbQuery<{ id: number }>("SELECT inspectionChecks_id id FROM inspectionChecks WHERE inspectionTemplates_id = ? AND inspectionChecks_deleted = 0 ORDER BY inspectionChecks_rank", [t]).map((row) => row.id);
  const next = (await record(asA, a, warning.assets[0], t, answers(checks))).json.response.nextDue;
  const months = (new Date(next).getFullYear() - new Date().getFullYear()) * 12 + new Date(next).getMonth() - new Date().getMonth();
  expect(months).toBe(3);
});

test("templates are checked, and inspections stay inside the business", async ({ asA, asLimitedA, request, tenants }) => {
  const a = tenants.a;
  const bad = async (values: Record<string, unknown>) => (await asA.api("/api/inspections/saveTemplate.php", { instances_id: a.instanceId, name: "Bad", checks: CHECKS, types: "[]", ...values } as any)).json.result;
  expect(await bad({ checks: JSON.stringify([{ label: "x", kind: "dance" }]) })).toBe(false);
  expect(await bad({ checks: JSON.stringify([{ label: "x", kind: "choice", choices: [{ label: "only" }] }]) })).toBe(false);
  expect(await bad({ checks: JSON.stringify([{ label: "x", kind: "reading", min: "5", max: "1" }]) })).toBe(false);
  expect(await bad({ intervalMonths: "0" })).toBe(false);

  const type = newType(a, "Isolated", 1);
  const t = await template(asA, a, [type.id]);
  expect((await record(asLimitedA, a, type.assets[0], t.id, answers(t.checks))).body).toBe("404");
  const asB = await newSession(request, tenants.b.users.full.email, tenants.password);
  expect((await asB.api("/api/inspections/record.php", { assets_id: type.assets[0], inspectionTemplates_id: t.id, answers: answers(t.checks) })).json.result).toBe(false);
  expect((await asB.api("/api/inspections/saveTemplate.php", { inspectionTemplates_id: t.id, name: "Taken", checks: CHECKS, types: "[]" })).json.result).toBe(false);
  expect((await asB.api("/api/inspections/deleteTemplate.php", { inspectionTemplates_id: t.id })).json.result).toBe(false);
  expect((await asB.api("/api/inspections/lookup.php", { text: dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [type.assets[0]])[0].tag })).json.result).toBe(false);
  // B's own type can't be put on A's template through A either
  expect(dbQuery<any>("SELECT COUNT(*) n FROM inspectionRecords WHERE assets_id = ?", [type.assets[0]])[0].n).toBe(0);
  expect(dbQuery<any>("SELECT inspectionTemplates_name n FROM inspectionTemplates WHERE inspectionTemplates_id = ?", [t.id])[0].n).not.toBe("Taken");
});

test("an asset type says which inspections it needs, also when it is created", async ({ asA, request, tenants }) => {
  const a = tenants.a;
  const t = await template(asA, a, []);
  const created = (await asA.api("/api/assets/newAssetType.php", { instances_id: a.instanceId, formData: formData({
    manufacturers_id: a.manufacturerId, assetCategories_id: a.categoryId, assetTypes_name: `Needs check ${Date.now()}`, [`inspectionTemplate_${t.id}`]: "1",
  }) })).json;
  expect(created.result).toBe(true);
  const typeId = created.response.assetTypes_id;
  const needs = () => dbQuery<{ id: number }>("SELECT inspectionTemplates_id id FROM inspectionTemplatesTypes WHERE assetTypes_id = ?", [typeId]).map((row) => row.id);
  expect(needs()).toEqual([t.id]);
  expect((await asA.api("/api/inspections/typeTemplates.php", { instances_id: a.instanceId, assetTypes_id: typeId })).json.result).toBe(true);
  expect(needs()).toEqual([]);
  // Another business's template can't be given to a type
  const asB = await newSession(request, tenants.b.users.full.email, tenants.password);
  const theirs = (await asB.api("/api/inspections/saveTemplate.php", { name: "B check", checks: CHECKS, types: "[]" })).json.response.inspectionTemplates_id;
  expect((await asA.api("/api/inspections/typeTemplates.php", { instances_id: a.instanceId, assetTypes_id: typeId, "templates[]": theirs } as any)).json.result).toBe(false);
  expect((await asB.api("/api/inspections/typeTemplates.php", { assetTypes_id: typeId, "templates[]": theirs } as any)).json.result).toBe(false);
  expect(needs()).toEqual([]);
});
