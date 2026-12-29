import { execFileSync } from "child_process";
import path from "path";
import { blockOtherSites } from "../offline";
import { APP_ENV, PHP_BINARY } from "../env";
import { login } from "../fixtures";
import { newProject, type Dates } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/** Crew and vehicle bookings over several of a job's periods, which needn't be adjacent; charged per day covered */

const DATES: Dates = { start: "2035-03-01 08:00:00", end: "2035-03-04 20:00:00" };
const RATE = 20000;
const crewType = (t: Tenant) => dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank, resourceTypes_id LIMIT 1", [t.instanceId])[0].id;
const slots = (booking: number) => dbQuery<{ p: number; s: string; e: string }>("SELECT projectsPeriods_id p, projectsResourcesPeriods_start s, projectsResourcesPeriods_end e FROM projectsResourcesPeriods WHERE projectsResources_id = ? ORDER BY projectsResourcesPeriods_start", [booking]);
const booking = (id: number) => dbQuery<{ s: string; e: string }>("SELECT projectsResources_start s, projectsResources_end e FROM projectsResources WHERE projectsResources_id = ?", [id])[0];

async function job(session: Session, t: Tenant) {
  await session.page(`/instances/resourceTypes.php`); // A business gets its resource types when first looked at
  const project = await newProject(session, t, t.users.full.id, DATES);
  const saved = (await session.api("/api/projects/crewmail/periods.php", {
    instances_id: t.instanceId, projects_id: project, periods: [
      { id: "", name: "Load-in", start: "2035-03-01 08:00", end: "2035-03-01 12:00" },
      { id: "", name: "Setup", start: "2035-03-01 13:00", end: "2035-03-01 18:00" },
      { id: "", name: "Show", start: "2035-03-02 16:00", end: "2035-03-02 23:00" },
      { id: "", name: "Load-out", start: "2035-03-04 08:00", end: "2035-03-04 12:00" },
    ],
  })).json;
  expect(saved.result).toBe(true);
  const [loadIn, setup, show, loadOut] = saved.response.periods.map((p: any) => p.projectsPeriods_id as number);
  return { project, loadIn, setup, show, loadOut };
}
const save = (session: Session, t: Tenant, project: number, values: Record<string, unknown>) =>
  session.api("/api/projects/resources/save.php", { instances_id: t.instanceId, projects_id: project, resourceTypes_id: crewType(t), ...values } as any);

function role(t: Tenant) {
  const name = `Stagehand ${Date.now()}`;
  dbQuery("INSERT INTO crewRoles (instances_id, crewRoles_name, crewRoles_dayRate, crewRoles_rank, crewRoles_deleted) VALUES (?, ?, ?, 0, 0)", [t.instanceId, name, RATE]);
  return dbQuery<{ id: number }>("SELECT MAX(crewRoles_id) id FROM crewRoles WHERE instances_id = ?", [t.instanceId])[0].id;
}
const dropRole = (id: number) => dbQuery("UPDATE crewRoles SET crewRoles_deleted = 1 WHERE crewRoles_id = ?", [id]);

test("a booking covers several periods: its times, its price by days covered, clashes only within them", async ({ asA, tenants: { a } }) => {
  const { project, loadIn, setup, show, loadOut } = await job(asA, a);
  const crewRole = role(a);
  try {
    const base = { crewRoles_id: crewRole, projectsResources_quantity: 1, people: [String(a.users.full.id)] };
    const made = (await save(asA, a, project, { ...base, periods: `${loadIn},${loadOut}` })).json;
    expect(made.result).toBe(true);
    const id = made.response.projectsResources_id;
    expect(Number(made.response.price)).toBe(2 * RATE); // Not the four days from first to last
    expect(booking(id)).toEqual({ s: "2035-03-01 08:00:00", e: "2035-03-04 12:00:00" });
    expect(slots(id).map((x) => [x.p, x.s, x.e])).toEqual([[loadIn, "2035-03-01 08:00:00", "2035-03-01 12:00:00"], [loadOut, "2035-03-04 08:00:00", "2035-03-04 12:00:00"]]);

    // The gap is free; a period is not
    const other = await newProject(asA, a, a.users.full.id, DATES);
    const clashes = async (from: string, to: string) => {
      const response = (await save(asA, a, other, { ...base, projectsResources_start: from, projectsResources_end: to })).json;
      expect(response.result).toBe(true);
      dbQuery("UPDATE projectsResources SET projectsResources_deleted = 1 WHERE projectsResources_id = ?", [response.response.projectsResources_id]);
      return response.response.conflicts.filter((c: any) => c.projectsResources_id === id);
    };
    expect(await clashes("2035-03-02 09:00", "2035-03-03 18:00")).toEqual([]);
    expect(await clashes("2035-03-04 11:00", "2035-03-04 14:00")).toEqual([expect.objectContaining({ start: "2035-03-04 08:00:00", end: "2035-03-04 12:00:00" })]);
    expect(await clashes("2035-03-01 09:00", "2035-03-04 09:00")).toHaveLength(1); // Once, though both periods overlap

    // Two periods on one day are one day; one more day is one more rate
    const sameDay = (await save(asA, a, project, { ...base, projectsResources_id: id, periods: [String(loadIn), String(setup)] })).json;
    expect(Number(sameDay.response.price)).toBe(RATE);
    const three = (await save(asA, a, project, { ...base, projectsResources_id: id, periods: [String(loadIn), String(setup), String(show), String(loadOut)] })).json;
    expect(Number(three.response.price)).toBe(3 * RATE);
    expect((await asA.page(`/project/?id=${project}`)).body).toContain("3 days (01.03., 02.03., 04.03.)");

    // One period: its own times can be given
    const one = (await save(asA, a, project, { ...base, projectsResources_id: id, periods: String(show), projectsResources_start: "2035-03-02 18:00", projectsResources_end: "2035-03-02 22:00" })).json;
    expect(Number(one.response.price)).toBe(RATE);
    expect(slots(id).map((x) => [x.p, x.s, x.e])).toEqual([[show, "2035-03-02 18:00:00", "2035-03-02 22:00:00"]]);
    // ...and they are kept when a second is added
    await save(asA, a, project, { ...base, projectsResources_id: id, periods: `${show},${loadOut}` });
    expect(slots(id).map((x) => x.s)).toEqual(["2035-03-02 18:00:00", "2035-03-04 08:00:00"]);

    // A copy of the job has its own periods, moved
    const clone = (await asA.api("/api/projects/clone.php", { instances_id: a.instanceId, projects_id: project, newStart: "2035-04-01 08:00:00" })).json;
    expect(clone.result).toBe(true);
    const copy = dbQuery<{ id: number }>("SELECT projectsResources_id id FROM projectsResources WHERE projects_id = ?", [clone.response.projects_id])[0].id;
    expect(slots(copy).map((x) => x.s)).toEqual(["2035-04-02 18:00:00", "2035-04-04 08:00:00"]);
    expect(slots(copy).map((x) => x.p)).not.toContain(show);

    // Removing a period keeps the times of a booking over several, so its gaps and price stay
    const periods = dbQuery<any>("SELECT projectsPeriods_id id, projectsPeriods_name name FROM projectsPeriods WHERE projects_id = ? AND projectsPeriods_deleted = 0 AND projectsPeriods_id != ?", [project, show]);
    expect((await asA.api("/api/projects/crewmail/periods.php", { instances_id: a.instanceId, projects_id: project, periods: periods.map((p: any) => ({ id: p.id, name: p.name, start: "", end: "" })) })).json.result).toBe(true);
    expect(slots(id)).toHaveLength(2);
    expect((await asA.page(`/project/?id=${project}`)).body).toContain("Removed period");
    // It can be saved again as it is
    const slot = dbQuery<{ id: number }>("SELECT projectsResourcesPeriods_id id FROM projectsResourcesPeriods WHERE projectsResources_id = ? AND projectsPeriods_id = ?", [id, show])[0].id;
    expect((await save(asA, a, project, { ...base, projectsResources_id: id, periods: `s${slot},${loadOut}` })).json.result).toBe(true);
    expect(slots(id).map((x) => x.s)).toEqual(["2035-03-02 18:00:00", "2035-03-04 08:00:00"]); // Its own times, though Load-out has none now
  } finally {
    dropRole(crewRole);
  }
});

test("only the job's own periods, with times when there are several", async ({ asA, request, tenants: { a, b, password } }) => {
  const asB = await newSession(request, b.users.full.email, password);
  const mine = await job(asA, a);
  const theirs = await job(asB, b);
  expect((await save(asA, a, mine.project, { periods: `${mine.loadIn},${theirs.loadIn}` })).json.result).toBe(false);
  expect((await save(asA, a, mine.project, { periods: "s999999" })).json.result).toBe(false);
  dbQuery("UPDATE projectsPeriods SET projectsPeriods_start = NULL, projectsPeriods_end = NULL WHERE projectsPeriods_id = ?", [mine.show]);
  const refused = (await save(asA, a, mine.project, { periods: `${mine.loadIn},${mine.show}` })).json;
  expect(refused.result).toBe(false);
  expect(refused.error.message).toContain("Show");
});

test("periods are ticked in the booking dialog, which shows the days charged", async ({ page, asA, tenants: { a, password } }) => {
  const { project, loadIn, loadOut } = await job(asA, a);
  const crewRole = role(a);
  try {
    const errors: string[] = [];
    page.on("pageerror", (e) => errors.push(e.message));
    await blockOtherSites(page.context());
    await login(page, a.users.full.email, password);
    await page.goto(`/project/?id=${project}#crew-view`);
    await page.locator("#bookCrewButton").click();
    const modal = page.locator("#resourceModal");
    await page.evaluate((value) => (window as any).jQuery("#resourceRole").val(String(value)).trigger("change"), crewRole);
    await modal.getByText("Load-in", { exact: true }).click();
    await expect(page.locator("#resourceStart")).toHaveValue("2035-03-01T08:00");
    await modal.getByText("Load-out", { exact: true }).click();
    await expect(page.locator("#resourceTimes")).toBeHidden();
    await expect(page.locator("#resourceCrewPrice")).toContainText("1 × 2 days (01.03., 04.03.) × ");
    await page.locator("#resourceSave").click();
    const row = page.locator("#crewBookingsTable tbody tr");
    await expect(row.locator(".crewSlot")).toHaveCount(2);
    await expect(row.locator(".crewDays")).toHaveText("2 days (01.03., 04.03.)");
    await row.locator(".crewEditButton").click();
    await expect(page.locator(`#resourcePeriod${loadIn}`)).toBeChecked();
    await expect(page.locator(`#resourcePeriod${loadOut}`)).toBeChecked();
    await modal.getByText("Load-out", { exact: true }).click();
    await expect(page.locator("#resourceStart")).toHaveValue("2035-03-01T08:00");
    await page.locator("#resourceSave").click();
    await expect(page.locator("#crewBookingsTable .crewDays")).toHaveText("1 day");
    expect(errors).toEqual([]);
  } finally {
    dropRole(crewRole);
  }
});

test("upgrading moves each booking's period into the new table and keeps the old column", async () => {
  const name = `${APP_ENV.DB_DATABASE}_periods`;
  const phinx = (args: string[]) => execFileSync(PHP_BINARY, ["vendor/bin/phinx", ...args, "-q"], { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV, DB_DATABASE: name } });
  dbQuery(`DROP DATABASE IF EXISTS ${name}`);
  dbQuery(`CREATE DATABASE ${name} CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci`);
  try {
    phinx(["migrate", "-t", "20261226100000"]);
    // Rows without their parents: the check is only of the upgrade's own statements
    const insert = `$db = new PDO("mysql:host=" . getenv("DB_HOSTNAME") . ";port=" . getenv("DB_PORT") . ";dbname=" . getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
      $db->exec("SET FOREIGN_KEY_CHECKS = 0");
      $db->exec("INSERT INTO projectsPeriods (projectsPeriods_id, projects_id, projectsPeriods_name, projectsPeriods_rank, projectsPeriods_deleted) VALUES (1, 1, 'Show', 0, 0), (2, 1, 'Gone', 1, 1)");
      foreach ([[1, 1], [2, null], [3, 2]] as [$id, $period]) $db->prepare("INSERT INTO projectsResources (projectsResources_id, projects_id, instances_id, resourceTypes_id, projectsResources_start, projectsResources_end, projectsPeriods_id) VALUES (?, 1, 1, 1, '2035-01-01 09:00:00', '2035-01-01 17:00:00', ?)")->execute([$id, $period]);`;
    execFileSync(PHP_BINARY, ["-r", insert], { env: { ...process.env, ...APP_ENV, DB_DATABASE: name } });
    phinx(["migrate"]);
    expect(dbQuery(`SELECT projectsResources_id r, projectsPeriods_id p, projectsResourcesPeriods_start s, projectsResourcesPeriods_end e FROM ${name}.projectsResourcesPeriods`))
      .toEqual([{ r: 1, p: 1, s: "2035-01-01 09:00:00", e: "2035-01-01 17:00:00" }]);
    expect(dbQuery(`SELECT projectsPeriods_id p FROM ${name}.projectsResources ORDER BY projectsResources_id`).map((row: any) => row.p)).toEqual([1, null, 2]);
  } finally {
    dbQuery(`DROP DATABASE IF EXISTS ${name}`);
  }
});
