import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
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
  const t = await template(asA, a, [type.id], { dueEffect: "block", intervalMonths: "12" });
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
  expect(job).toEqual({ assets: String(type.assets[1]), block: 0 }); // The failed record blocks, not the job
  // A job within the interval: a blocking template also refuses a unit that is due again before the job ends
  const day = (ahead: number) => new Date(Date.now() + ahead * 86400000).toISOString().slice(0, 10);
  const project = await newProject(asA, a, a.users.full.id, { start: `${day(20)} 09:00:00`, end: `${day(22)} 18:00:00` });
  expect((await assign(asA, a, project, type.assets[1])).json.result).toBe(false);

  // A correction is a new record that refers to the old one; the old one stays as it was
  const corrected = (await record(asA, a, type.assets[1], t.id, answers(t.checks), { corrects: failed.inspectionRecords_id })).json.response;
  expect(dbQuery<any>("SELECT inspectionRecords_corrects c FROM inspectionRecords WHERE inspectionRecords_id = ?", [corrected.inspectionRecords_id])[0].c).toBe(failed.inspectionRecords_id);
  expect(dbQuery<any>("SELECT inspectionRecords_passed p FROM inspectionRecords WHERE inspectionRecords_id = ?", [failed.inspectionRecords_id])[0].p).toBe(0);
  // The newest record counts: the passed correction lifts the block
  expect((await assign(asA, a, project, type.assets[1])).json.result).toBe(true);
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

const openJob = (a: Tenant, asset: number, title: string) => {
  dbQuery("INSERT INTO maintenanceJobs (maintenanceJobs_assets, maintenanceJobs_title, maintenanceJobs_timestamp_added, maintenanceJobs_user_creator, maintenanceJobs_priority, instances_id, maintenanceJobs_blockAssets, maintenanceJobs_flagAssets) VALUES (?, ?, NOW(), ?, 5, ?, 0, 0)", [String(asset), title, a.users.full.id, a.instanceId]);
  return dbQuery<{ id: number }>("SELECT MAX(maintenanceJobs_id) id FROM maintenanceJobs WHERE maintenanceJobs_title = ?", [title])[0].id;
};
const jobRow = (id: number) => dbQuery<any>("SELECT maintenanceJobs_assets assets, maintenanceJobs_assetsResolved resolved, maintenanceJobsStatuses_id status FROM maintenanceJobs WHERE maintenanceJobs_id = ?", [id])[0];

test("only the newest record blocks: one warning on the asset however often it failed, none once it passes", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Newest", 1);
  const t = await template(asA, a, [type.id], { dueEffect: "block" });
  const asset = type.assets[0];
  const page = async () => (await asA.page(`/asset.php?id=${type.id}&asset=${asset}`)).body;
  const warnings = (body: string) => (body.match(/class="alert [^"]*assetMark/g) ?? []).length;
  await record(asA, a, asset, t.id, answers(t.checks, "5", "no"));
  await record(asA, a, asset, t.id, answers(t.checks, "5", "no"));
  const failed = await page();
  expect(warnings(failed)).toBe(1);
  expect(failed).toContain("Failed checks: Housing intact");
  const project = await newProject(asA, a, a.users.full.id, DATES);
  expect((await assign(asA, a, project, asset)).json.error.message).toContain("failed its inspection");
  await record(asA, a, asset, t.id, answers(t.checks));
  expect(warnings(await page())).toBe(0);
  expect((await assign(asA, a, project, asset)).json.result).toBe(true);
});

test("a failed unit goes on a new maintenance job or on an open one", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Choose job", 3);
  const t = await template(asA, a, [type.id]);
  const bad = answers(t.checks, "5", "no");
  const open = openJob(a, type.assets[2], `Repair ${Date.now()}`);
  // Asked first: nothing is saved, and the job with a unit of this type is offered
  const asked = (await record(asA, a, type.assets[0], t.id, bad, { ask: 1 })).json.response;
  expect(asked.needsJob).toBe(true);
  expect(asked.jobs.find((job: any) => job.id === open)).toMatchObject({ match: "type" });
  expect(dbQuery<any>("SELECT COUNT(*) n FROM inspectionRecords WHERE assets_id = ?", [type.assets[0]])[0].n).toBe(0);
  const added = (await record(asA, a, type.assets[0], t.id, bad, { job: open })).json.response;
  expect(added.maintenanceJobs_id).toBe(open);
  expect(jobRow(open).assets).toBe(`${type.assets[2]},${type.assets[0]}`);
  const fresh = (await record(asA, a, type.assets[1], t.id, bad, { job: "new", ask: 1 })).json.response;
  expect(fresh.maintenanceJobs_id).not.toBe(open);
  expect(jobRow(fresh.maintenanceJobs_id).assets).toBe(String(type.assets[1]));
  // A closed job, or one of another business, takes nothing
  dbQuery("UPDATE maintenanceJobs SET maintenanceJobsStatuses_id = 2 WHERE maintenanceJobs_id = ?", [open]);
  expect((await record(asA, a, type.assets[1], t.id, bad, { job: open })).json.result).toBe(false);
});

test("a job from a failed inspection is only completed by passing the inspection again", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Reinspect", 1);
  const t = await template(asA, a, [type.id]);
  const asset = type.assets[0];
  const job = (await record(asA, a, asset, t.id, answers(t.checks, "5", "no"))).json.response.maintenanceJobs_id;
  const call = (path: string, values: Record<string, unknown>) => asA.api(`/api/maintenance/job/${path}`, { instances_id: a.instanceId, maintenanceJobs_id: job, ...values } as any);
  const fix = await call("resolveAsset.php", { assets_id: asset, resolved: 1 });
  expect(fix.json.error.code).toBe("REINSPECT");
  expect((await call("changeJobStatus.php", { maintenanceJobsStatuses_id: 2 })).json.error.code).toBe("REINSPECT");
  expect(jobRow(job)).toMatchObject({ resolved: null, status: null });
  expect((await asA.page(`/maintenance/job.php?id=${job}`)).body).toContain("Re-inspection needed: Check ");
  // Failing again from the job stays on it
  const again = (await record(asA, a, asset, t.id, answers(t.checks, "5", "no"), { job, ask: 1 })).json.response;
  expect(again).toMatchObject({ passed: false, maintenanceJobs_id: job });
  const passed = (await record(asA, a, asset, t.id, answers(t.checks), { job })).json.response;
  expect(passed).toMatchObject({ passed: true, completedJob: true });
  expect(jobRow(job).resolved).toBe(String(asset));
  expect((await call("changeJobStatus.php", { maintenanceJobsStatuses_id: 2 })).json.result).toBe(true);
});

test("single choice options pass or fail, and N/A counts neither way", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Kinds", 1);
  const checks = JSON.stringify([
    { label: "Cable", kind: "yesno", allowNa: true },
    { label: "Guard", kind: "yesno" },
    { label: "Colour", kind: "choice", choices: [{ label: "Green", pass: true }, { label: "Red", pass: false }] },
  ]);
  const t = await template(asA, a, [type.id], { checks });
  const run = (cable: string, guard: string, colour: string) => record(asA, a, type.assets[0], t.id, JSON.stringify({ [t.checks[0]]: cable, [t.checks[1]]: guard, [t.checks[2]]: colour }), { job: "new" });
  expect((await run("na", "na", "0")).json.result).toBe(false); // Not offered for the guard
  expect((await run("yes", "yes", "1")).json.response.passed).toBe(false);
  const ok = (await run("na", "yes", "0")).json.response;
  expect(ok.passed).toBe(true);
  const data = JSON.parse((await asA.page(`/inspections/record.php?id=${ok.inspectionRecords_id}&json=1`)).body);
  expect(data.answers[0]).toMatchObject({ answer: "N/A", na: true });
  // At least one option has to pass
  const none = (await asA.api("/api/inspections/saveTemplate.php", { instances_id: a.instanceId, name: "None", types: "[]", checks: JSON.stringify([{ label: "x", kind: "choice", choices: [{ label: "a", pass: false }, { label: "b", pass: false }] }]) } as any)).json;
  expect(none.result).toBe(false);
});

test("the other units of the type are listed after an inspection: due ones first, the recently inspected left out", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Same type", 4);
  const [first, never, recent, old] = type.assets;
  const t = await template(asA, a, [type.id], { intervalMonths: "12" });
  await record(asA, a, recent, t.id, answers(t.checks));
  const r = (await record(asA, a, old, t.id, answers(t.checks))).json.response.inspectionRecords_id;
  dbQuery("UPDATE inspectionRecords SET inspectionRecords_timestamp = DATE_SUB(NOW(), INTERVAL 90 DAY) WHERE inspectionRecords_id = ?", [r]);
  const response = (await record(asA, a, first, t.id, answers(t.checks))).json.response;
  expect(response.sameType.map((unit: any) => [unit.assets_id, unit.due])).toEqual([[never, true], [old, false]]);
});

test("the form says while typing whether it will pass, and after saving the next due date is in the green check", async ({ browser, asA, seeded }) => {
  const a = seeded.a;
  const type = newType(a, "Screen", 2);
  const t = await template(asA, a, [type.id], { intervalMonths: "12", checks: JSON.stringify([
    { label: "Housing", kind: "yesno", allowNa: true },
    { label: "Resistance", kind: "reading", unit: "Ω", max: "0.3" },
  ]) });
  const context = await browser.newContext();
  await blockOtherSites(context);
  const page = await context.newPage();
  await login(page, a.users.full.email, seeded.password);
  const uploads: string[] = [];
  page.on("request", (request) => { if (/uploadPdf|\/api\/file\//.test(request.url()) && request.method() === "POST") uploads.push(request.url()); });
  await page.goto(`/inspections/inspect.php?asset=${type.assets[0]}&template=${t.id}`);
  await expect(page.locator("#stateLine")).toContainText("Never inspected. Next due now.");
  await expect(page.locator("#summary")).toContainText("Incomplete – 2 checks open");
  await page.getByRole("button", { name: "N/A" }).click();
  await page.getByRole("textbox", { name: "Resistance" }).fill("0,5");
  await expect(page.locator(".reading-verdict")).toContainText("Fails (≤ 0.3 Ω)");
  await expect(page.locator("#summary")).toContainText("Will not pass – 1 check failed");
  await expect(page.locator("#summary li")).toHaveText("Resistance");
  await page.getByRole("textbox", { name: "Resistance" }).fill("0.2");
  await expect(page.locator(".reading-verdict")).toContainText("Passes (≤ 0.3 Ω)");
  await expect(page.locator("#summary")).toContainText("Will pass");
  await page.getByRole("button", { name: "Complete inspection" }).click();
  const year = new Date().getFullYear() + 1;
  await expect(page.locator("#resultAlert.alert-success")).toContainText(new RegExp(`Passed\\s*Next due .*${year}`));
  await expect(page.locator("#stateLine")).toBeHidden();
  await expect(page.locator("#sameType a")).toHaveCount(1);
  // The PDF is made when asked for, and none is stored
  const download = page.waitForEvent("download");
  await page.getByRole("button", { name: "Download PDF" }).click();
  expect((await download).suggestedFilename()).toContain(".pdf");
  expect(uploads).toEqual([]);
  expect(dbQuery<any>("SELECT COUNT(*) n FROM s3files WHERE s3files_meta_type = 26 AND instances_id = ?", [a.instanceId])[0].n).toBe(0);

  // Failing the next unit asks which maintenance job
  const open = openJob(a, type.assets[0], `Screen repair ${Date.now()}`);
  await page.locator("#sameType a").click();
  await expect(page.locator("#summary")).toContainText("2 checks open"); // The page's script is ready
  await page.getByRole("button", { name: "No", exact: true }).click();
  await page.getByRole("textbox", { name: "Resistance" }).fill("0.1");
  await page.getByRole("button", { name: "Complete inspection" }).click();
  const dialog = page.locator(".bootbox");
  await expect(dialog.getByRole("radio", { name: "Open a new maintenance job" })).toBeChecked();
  await dialog.getByRole("radio", { name: new RegExp(`Add to #${open} `) }).check();
  await dialog.getByRole("button", { name: "Save inspection" }).click();
  await expect(page.locator("#resultAlert.alert-danger")).toContainText(`#${open}`);
  await context.close();
});

test("a record keeps the names it was made with", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Kept", 1);
  const t = await template(asA, a, [type.id], { name: "Before" });
  const id = (await record(asA, a, type.assets[0], t.id, answers(t.checks))).json.response.inspectionRecords_id;
  dbQuery("UPDATE inspectionTemplates SET inspectionTemplates_name = 'After' WHERE inspectionTemplates_id = ?", [t.id]);
  expect(JSON.parse((await asA.page(`/inspections/record.php?id=${id}&json=1`)).body).template).toBe("Before");
});

test("a reading above its maximum fails, as one below its minimum does", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Limits", 1);
  const t = await template(asA, a, [type.id], { checks: JSON.stringify([{ label: "Resistance", kind: "reading", max: "0.3" }, { label: "Current", kind: "reading", min: "1", max: "5" }]) });
  const passes = async (resistance: string, current: string) => (await record(asA, a, type.assets[0], t.id, JSON.stringify({ [t.checks[0]]: resistance, [t.checks[1]]: current }), { job: "new" })).json.response.passed;
  expect(await passes("0.7", "3")).toBe(false);
  expect(await passes("0.2", "6")).toBe(false);
  expect(await passes("0.2", "0.5")).toBe(false);
  expect(await passes("0,3", "5")).toBe(true);
});

test("a warn only template never blocks: the unit can be booked and scanned with a warning, and the job's texts say so", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Warn only", 2);
  const t = await template(asA, a, [type.id], { dueEffect: "warn" });
  const [asset, scanned] = type.assets;
  const project = await newProject(asA, a, a.users.full.id, DATES);
  // Booked before it failed: going out warns
  expect((await assign(asA, a, project, scanned)).json.result).toBe(true);
  await record(asA, a, scanned, t.id, answers(t.checks, "5", "no"), { job: "new" });
  dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, 'Out warn', 'out', 71)", [a.instanceId]);
  const out = dbQuery<{ id: number }>("SELECT MAX(assetsAssignmentsStatus_id) id FROM assetsAssignmentsStatus WHERE instances_id = ?", [a.instanceId])[0].id;
  const tag = dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [scanned])[0].tag;
  const scan = (await asA.api("/api/projects/assets/setStatusByTag.php", { instances_id: a.instanceId, projects_id: project, text: tag, assetsAssignments_status: out })).json;
  expect(scan.result).toBe(true);
  expect(scan.response.inspection).toContain("failed its");

  const job = (await record(asA, a, asset, t.id, answers(t.checks, "5", "no"), { job: "new" })).json.response.maintenanceJobs_id;
  expect((await assign(asA, a, project, asset)).json.result).toBe(true);
  const assetPage = (await asA.page(`/asset.php?id=${type.id}&asset=${asset}`)).body;
  expect(assetPage).toContain("Inspection failed (warning):");
  expect(assetPage).not.toContain("<b>Blocked:</b>");
  const jobPage = (await asA.page(`/maintenance/job.php?id=${job}`)).body;
  expect(jobPage).toContain("Re-inspection needed: Check ");
  expect(jobPage).not.toContain('id="reinspectionNeeded"');
  expect(jobPage).not.toContain("Blocked until");
  expect(jobPage).not.toContain("Blocked · re-inspection");
  expect(jobPage).not.toContain("lifts its block");
  expect(jobPage).toContain('id="closeNeedsNote"');
  // It still takes a passed re-inspection to close the job
  expect((await asA.api("/api/maintenance/job/changeJobStatus.php", { instances_id: a.instanceId, maintenanceJobs_id: job, maintenanceJobsStatuses_id: 2 } as any)).json.error.code).toBe("REINSPECT");

  // The setting counts as it is now: switched to block, the same record blocks
  dbQuery("UPDATE inspectionTemplates SET inspectionTemplates_dueEffect = 'block' WHERE inspectionTemplates_id = ?", [t.id]);
  const other = await newProject(asA, a, a.users.full.id, { start: "2037-09-04 09:00:00", end: "2037-09-06 18:00:00" });
  expect((await assign(asA, a, other, asset)).json.error.message).toContain("failed its inspection");
  expect((await asA.page(`/maintenance/job.php?id=${job}`)).body).toContain("Blocked · re-inspection needed: Check ");
});

test("dropdown checks: options that pass or fail, or a value that is only recorded", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Dropdown", 1);
  const checks = JSON.stringify([
    { label: "Tester", kind: "dropdown", choices: [{ label: "Fluke 123", pass: true }] },
    { label: "Lamp", kind: "dropdown", choices: [{ label: "Bright", pass: true }, { label: "Dim", pass: false }] },
  ]);
  const t = await template(asA, a, [type.id], { checks });
  const run = (tester: string, lamp: string) => record(asA, a, type.assets[0], t.id, JSON.stringify({ [t.checks[0]]: tester, [t.checks[1]]: lamp }), { job: "new" });
  expect((await run("", "0")).json.result).toBe(false); // Has to be chosen
  expect((await run("7", "0")).json.result).toBe(false);
  expect((await run("0", "1")).json.response.passed).toBe(false);
  const ok = (await run("0", "0")).json.response;
  expect(ok.passed).toBe(true);
  const data = JSON.parse((await asA.page(`/inspections/record.php?id=${ok.inspectionRecords_id}&json=1`)).body);
  expect(data.answers[0]).toMatchObject({ answer: "Fluke 123", passed: true, record: true });
  expect(data.answers[1]).toMatchObject({ answer: "Bright", record: false });
  expect((await asA.page(`/inspections/record.php?id=${ok.inspectionRecords_id}`)).body).toContain("Recorded");
  const empty = (await asA.api("/api/inspections/saveTemplate.php", { instances_id: a.instanceId, name: "Empty", types: "[]", checks: JSON.stringify([{ label: "x", kind: "dropdown", choices: [] }]) } as any)).json;
  expect(empty.result).toBe(false);
});

test("in the browser: a dropdown is set up with one option per line, and judged while inspecting", async ({ browser, asA, seeded }) => {
  const a = seeded.a;
  const type = newType(a, "Dropdown screen", 1);
  const t = await template(asA, a, [type.id], { name: `Dropdown screen ${Date.now()}`, checks: JSON.stringify([{ label: "Lamp", kind: "dropdown", choices: [{ label: "Bright", pass: true }, { label: "Dim", pass: false }] }]) });
  const context = await browser.newContext();
  await blockOtherSites(context);
  const page = await context.newPage();
  await login(page, a.users.full.email, seeded.password);

  await page.goto("/inspections/templates.php");
  await page.locator(`.editTemplate[data-id="${t.id}"]`).click();
  await page.locator('.addCheck[data-kind="dropdown"]').click();
  const added = page.locator("#tChecks .check").nth(1);
  await added.locator(".label").fill("Tester");
  await added.locator(".optionLines").fill("SN 111\nSN 222\n");
  await Promise.all([page.waitForEvent("load"), page.locator("#saveTemplate").click()]); // The page reloads with the saved template
  await expect.poll(() => dbQuery<any>("SELECT COUNT(*) n FROM inspectionChecks WHERE inspectionTemplates_id = ? AND inspectionChecks_deleted = 0", [t.id])[0].n).toBe(2);

  await page.goto(`/inspections/inspect.php?asset=${type.assets[0]}&template=${t.id}`);
  const selects = page.locator("#inspectForm select");
  await selects.nth(0).selectOption({ label: "Dim" });
  await selects.nth(1).selectOption({ label: "SN 222" });
  await expect(page.locator("#summary")).toContainText("Will not pass");
  await expect(page.locator(".dropdown-verdict")).toContainText("Fails");
  await selects.nth(0).selectOption({ label: "Bright" });
  await expect(page.locator("#summary")).toContainText("Will pass");
  await page.locator("#save").click();
  await expect(page.locator("#resultAlert")).toContainText("Passed");
  await context.close();
});
