import { blockOtherSites } from "../offline";
import { dbQuery, expect, jobNumbersOn, seedTenants, test, type Session, type Tenant } from "../tenants";
import { login } from "../fixtures";

/**
 * Automatic job numbers (fork): a business's format, its counter, sub-jobs, duplicating and the New Project form.
 */

const now = new Date();
const year = String(now.getFullYear());
const month = String(now.getMonth() + 1).padStart(2, "0");
// Projects outlive a run, so every format gets this run's prefix
const run = Date.now().toString(36).toUpperCase();
let prefix = 0;
const nextPrefix = () => `N${run}${++prefix}-`;

async function setFormat(session: Session, format: string, extra: Record<string, string | number> = {}) {
  return (await session.api("/api/instances/editJobNumberFormat.php", { format, ...extra })).json;
}
async function newProject(session: Session, t: Tenant, extra: Record<string, string | number> = {}) {
  const created = await session.api("/api/projects/new.php", { projects_name: "Numbered", projects_manager: t.users.full.id, projectsType_id: t.projectTypeId, ...extra });
  return created.json.response as { projects_id: number; projects_number: string | null; numberChanged: boolean };
}
const numberOf = (id: number) => dbQuery<{ n: string | null }>("SELECT projects_number n FROM projects WHERE projects_id = ?", [id])[0].n;

// The format is a setting of the whole business: put it back for the other specs
test.afterAll(() => {
  seedTenants();
});
test.beforeEach(() => {
  seedTenants();
});

test("tokens are filled in, the preview matches what is created, and bad formats are refused", async ({ asA, tenants: { a } }) => {
  const p = nextPrefix();
  const preview = (format: string, extra: Record<string, string> = {}) => asA.api("/api/instances/previewJobNumberFormat.php", { format, ...extra }).then((r) => r.json);
  expect((await preview(`${p}{YYYY}/{YY}.{MM}_{NNN}`)).response.number).toBe(`${p}${year}/${year.slice(2)}.${month}_001`);
  expect((await preview("")).response.number).toBeNull();
  for (const [format, reset] of [
    ["no-counter", "never"], ["{NN}-{N}", "never"], ["A {N}", "never"], ["{XX}{N}", "never"], ["-{N}", "never"], ["{N}<", "never"],
    ["{NNN}", "year"], ["{YYYY}-{NNN}", "month"], ["{MM}-{NNN}", "month"], ["x".repeat(38) + "{N}", "never"],
  ]) {
    expect((await preview(format, { reset })).result, `${format} ${reset}`).toBe(false);
    expect((await setFormat(asA, format, { reset })).result, `${format} ${reset}`).toBe(false);
  }
  expect(dbQuery("SELECT instances_jobNumberFormat f FROM instances WHERE instances_id = ?", [a.instanceId])[0].f).toBeNull();

  // Without a format: no number, as before
  expect((await newProject(asA, a)).projects_number).toBeNull();
  expect((await setFormat(asA, `${p}{YY}{NNN}`)).result).toBe(true);
  expect((await preview(`${p}{YY}{NNN}`)).response.number).toBe(`${p}${year.slice(2)}001`);
  const first = await newProject(asA, a);
  expect(first).toMatchObject({ projects_number: `${p}${year.slice(2)}001`, numberChanged: false });
  expect(numberOf(first.projects_id)).toBe(first.projects_number);
  expect((await newProject(asA, a)).projects_number).toBe(`${p}${year.slice(2)}002`);
});

test("the counter can start anywhere, and numbers already used are skipped", async ({ asA, tenants: { a } }) => {
  const p = nextPrefix();
  expect((await setFormat(asA, `${p}{N}`, { next: 250 })).result).toBe(true);
  expect((await newProject(asA, a)).projects_number).toBe(`${p}250`);
  expect((await newProject(asA, a, { projects_number: `${p}251` })).projects_number).toBe(`${p}251`);
  const deleted = await newProject(asA, a, { projects_number: `${p}252` });
  await asA.api("/api/projects/delete.php", { projects_id: deleted.projects_id });
  expect((await newProject(asA, a)).projects_number).toBe(`${p}253`);
  // Saving the settings again without a counter value leaves it where it is
  await setFormat(asA, `${p}{N}`);
  expect((await newProject(asA, a)).projects_number).toBe(`${p}254`);
  // The form showed a number that has been taken since
  expect(await newProject(asA, a, { projects_number_shown: `${p}254` })).toMatchObject({ projects_number: `${p}255`, numberChanged: true });
});

test("a counter restarting every year or month starts again at 1", async ({ asA, tenants: { a } }) => {
  const yearly = nextPrefix();
  expect((await setFormat(asA, `${yearly}{YY}{NNNN}`, { reset: "year", next: 40 })).result).toBe(true);
  expect(jobNumbersOn(a.instanceId, "2031-12-30", "2031-12-31", "2032-01-01", "2032-06-01", "2031-07-01")).toEqual(
    [`${yearly}310001`, `${yearly}310002`, `${yearly}320001`, `${yearly}320002`, `${yearly}310003`],
  );
  // This year's counter is the one set above
  expect((await newProject(asA, a)).projects_number).toBe(`${yearly}${year.slice(2)}0040`);

  const monthly = nextPrefix();
  expect((await setFormat(asA, `${monthly}{YYYY}-{MM}-{NNN}`, { reset: "month" })).result).toBe(true);
  expect(jobNumbersOn(a.instanceId, "2026-12-01", "2026-12-31 23:59:59", "2027-01-01 00:00:00", "2027-01-15", "2027-02-01")).toEqual(
    [`${monthly}2026-12-001`, `${monthly}2026-12-002`, `${monthly}2027-01-001`, `${monthly}2027-01-002`, `${monthly}2027-02-001`],
  );
});

test("two projects created at the same moment get two numbers", async ({ asA, tenants: { a } }) => {
  const p = nextPrefix();
  await setFormat(asA, `${p}{N}`);
  const created = await Promise.all(Array.from({ length: 6 }, () => newProject(asA, a)));
  expect(created.map((c) => c.projects_number).sort()).toEqual([1, 2, 3, 4, 5, 6].map((n) => `${p}${n}`));
});

test("sub-jobs and duplicates are numbered the way the business chose", async ({ asA, tenants: { a } }) => {
  const p = nextPrefix();
  await setFormat(asA, `${p}{N}`, { subJobs: "letters" });
  const parent = await newProject(asA, a);
  const sub = () => newProject(asA, a, { projects_parent_project_id: parent.projects_id });
  expect((await sub()).projects_number).toBe(`${p}1-A`);
  const second = await sub();
  expect(second.projects_number).toBe(`${p}1-B`);
  const copy = (id: number) => asA.api("/api/projects/clone.php", { projects_id: id }).then((r) => r.json.response.projects_number as string);
  expect(await copy(second.projects_id)).toBe(`${p}1-C`);
  expect(await copy(parent.projects_id)).toBe(`${p}2`);

  await setFormat(asA, `${p}{N}`, { subJobs: "numbers" });
  expect((await sub()).projects_number).toBe(`${p}1-1`);
  // A parent from before numbering: after its ID
  expect((await newProject(asA, a, { projects_parent_project_id: a.projectId })).projects_number).toBe(`${a.projectId}-1`);
  expect(numberOf(a.projectId)).toBeNull();
  await setFormat(asA, `${p}{N}`);
  expect((await sub()).projects_number).toBe(`${p}3`);
});

test("the New Project form shows the next number, and the settings offer examples", async ({ browser, asA, seeded, tenants: { a } }) => {
  const p = nextPrefix();
  await setFormat(asA, `${p}{N}`, { subJobs: "letters" });
  const context = await browser.newContext();
  await blockOtherSites(context);
  const page = await context.newPage();
  await login(page, a.users.full.email, seeded.password);

  await page.goto("/project/new.php");
  const number = page.locator("#projects_number");
  await expect(number).toHaveValue(`${p}1`);
  await expect(number).toBeEditable();
  // Someone else takes it while the form is open
  await newProject(asA, a);
  await page.locator("#projects_name").fill("From the form");
  await page.locator("#saveButton").click();
  await expect(page.locator(".swal2-container")).toContainText(`The number ${p}1 had been taken: this is job ${p}2`);
  await expect(page.locator("#projectJobNumberValue")).toHaveText(`#${p}2`);

  await page.goto("/instances/jobSettings.php");
  await page.locator('.jobNumberPreset[data-format="{YYYY}-{MM}-{NNN}"]').click();
  await expect(page.locator("#jobNumberFormatInput")).toHaveValue("{YYYY}-{MM}-{NNN}");
  await expect(page.locator("#jobNumberReset")).toHaveValue("month");
  await expect(page.locator("#jobNumberPreview")).toContainText(`${year}-${month}-`);
  await context.close();
});

test("without the job number permission the form shows the number read-only", async ({ browser, asA, seeded, tenants: { a } }) => {
  const p = nextPrefix();
  await setFormat(asA, `${p}{N}`);
  dbQuery("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, ',PROJECTS:CREATE') WHERE instancePositions_id = ?", [a.positions.limited]);
  const context = await browser.newContext();
  await blockOtherSites(context);
  const page = await context.newPage();
  await login(page, a.users.limited.email, seeded.password);
  await page.goto("/project/new.php");
  await expect(page.locator("#projects_number")).toHaveValue(`${p}1`);
  await expect(page.locator("#projects_number")).not.toBeEditable();
  await page.locator("#projects_name").fill("Without the permission");
  await page.locator("#saveButton").click();
  await expect(page.locator("#projectJobNumberValue")).toHaveText(`#${p}1`);
  await context.close();
});
