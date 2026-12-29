import { mkdirSync } from "fs";
import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { auditPage, summarise } from "../contrast";
import { login } from "../fixtures";
import { newProject, type Dates } from "../projects";
import { dbQuery, expect, formData, newSession, test, type Session, type Tenant } from "../tenants";

/**
 * The main job's crew in a sub-job's periods, weekday names, the quick status switch, Assign before Find crew and the
 * open crew places page.
 */

const SHOTS = "/tmp/w20c_shots";
const DATES: Dates = { start: "2035-09-03 08:00:00", end: "2035-09-05 20:00:00" };
const crewType = (t: Tenant) => dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank, resourceTypes_id LIMIT 1", [t.instanceId])[0].id;
const statusOf = (id: number) => dbQuery<{ s: string }>("SELECT projectsResources_status s FROM projectsResources WHERE projectsResources_id = ?", [id])[0].s;
const rename = (project: number, name: string) => dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [name, project]);

async function job(session: Session, t: Tenant, dates = DATES) {
  await session.page(`/instances/resourceTypes.php`);
  return newProject(session, t, t.users.full.id, dates);
}
async function book(session: Session, t: Tenant, project: number, values: Record<string, unknown>) {
  const made = (await session.api("/api/projects/resources/save.php", { instances_id: t.instanceId, projects_id: project, resourceTypes_id: crewType(t), ...values } as any)).json;
  expect(made.result).toBe(true);
  return made.response.projectsResources_id as number;
}
const period = async (session: Session, t: Tenant, project: number, name: string, start: string, end: string) =>
  (await session.api("/api/projects/crewmail/periods.php", { instances_id: t.instanceId, projects_id: project, periods: [{ id: "", name, start, end }] })).json.response.periods[0].projectsPeriods_id as number;

async function open(page: Page, email: string, password: string, url: string) {
  await blockOtherSites(page.context());
  await login(page, email, password);
  await page.goto(url);
}
/** Readable in dark and light; screenshots of both, and of a phone */
async function look(page: Page, t: Tenant, url: string, name: string, target?: string) {
  test.setTimeout(150_000); // Two audits and four screenshots each
  mkdirSync(SHOTS, { recursive: true });
  for (const dark of [1, 0]) {
    dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, t.users.full.id]);
    expect.soft(summarise(await auditPage(page, url, `${name}, ${dark ? "dark" : "light"}`))).toEqual([]);
    for (const [device, size] of [["desktop", { width: 1366, height: 900 }], ["phone", { width: 390, height: 844 }]] as const) {
      await page.setViewportSize(size);
      await page.goto("about:blank");
      await page.goto(url);
      await page.waitForTimeout(600);
      const file = `${SHOTS}/${name}-${device}-${dark ? "dark" : "light"}.png`;
      if (target) await page.locator(target).screenshot({ path: file });
      else await page.screenshot({ path: file, fullPage: true });
    }
    await page.setViewportSize({ width: 1280, height: 720 });
  }
}

test("the main job's crew in a sub-job's period shows on the sub-job, marked, and under it on the main job", async ({ page, asA, tenants: { a, password } }) => {
  const parent = await job(asA, a);
  const child = await job(asA, a);
  const number = `DV-${parent}`;
  dbQuery("UPDATE projects SET projects_number = ? WHERE projects_id = ?", [number, parent]);
  rename(parent, `Festival ${parent}`);
  rename(child, `Foyer ${child}`);
  expect((await asA.api("/api/projects/changeSubProject.php", { instances_id: a.instanceId, projects_id: child, projects_parent_project_id: parent })).json.result).toBe(true);
  const main = await period(asA, a, parent, "Main show", "2035-09-03 10:00", "2035-09-03 22:00");
  const party = await period(asA, a, child, "Party", "2035-09-04 18:00", "2035-09-04 23:00");
  const booking = await book(asA, a, parent, { periods: `${main},${party}`, people: [String(a.users.full.id)] });
  const data = async (id: number) => (await asA.api("/api/projects/crewmail/data.php", { instances_id: a.instanceId, projects_id: id })).json.response;
  const starts = (rows: any[]) => rows.flatMap((r) => r.bars.map((b: any) => b.start)).sort();

  const sub = await data(child);
  expect(starts(sub.timeline.rows)).toEqual(["2035-09-04 18:00:00"]); // Only the slot in its own period
  expect(sub.timeline.rows[0].bars[0].label).toContain(`from main job ${number}`);
  expect(sub.recipients.map((r: any) => r.key)).toEqual([`u${a.users.full.id}`]);
  const top = await data(parent);
  expect(starts(top.timeline.rows)).toEqual(["2035-09-03 10:00:00", "2035-09-04 18:00:00"]);
  expect(top.timeline.groups).toHaveLength(1);
  expect(starts(top.timeline.groups[0].rows)).toEqual(["2035-09-04 18:00:00"]);
  expect(top.timeline.groups[0].rows[0].bars[0].label).toContain(`from main job ${number}`);

  // Cancelled on the main job: gone from the sub-job
  dbQuery("UPDATE projectsResources SET projectsResources_status = 'cancelled' WHERE projectsResources_id = ?", [booking]);
  expect((await data(child)).timeline.rows).toEqual([]);
  dbQuery("UPDATE projectsResources SET projectsResources_status = 'confirmed' WHERE projectsResources_id = ?", [booking]);

  await open(page, a.users.full.email, password, `/project/?id=${child}#crew-view`);
  const row = page.locator("#crewBookingsTable .crewMainRow");
  await expect(row).toContainText(`from main job ${number}`);
  await expect(row).toContainText("Party");
  await expect(row).not.toContainText("Main show");
  await expect(row.locator("button")).toHaveCount(0);
  await expect(page.locator("#cmTimeline .tl-person .tl-bar")).toHaveAttribute("title", new RegExp(`from main job ${number}`));
  await look(page, a, `/project/?id=${child}#crew-view`, "sub-job-crew");
  await page.goto(`/project/?id=${parent}#crew-view`);
  await expect(page.locator("#cmTimeline .tl-group")).toHaveCount(1);
  await expect(page.locator("#cmTimeline .tl-person")).toHaveCount(2); // Own row, and again under the sub-job
  await look(page, a, `/project/?id=${parent}#crew-view`, "main-job-schedule", "#cmTimelineCard");
});

test("weekday names are English or German, as the user chooses", async ({ page, asA, tenants: { a, password } }) => {
  const project = await job(asA, a);
  await book(asA, a, project, { projectsResources_start: "2035-09-04 10:00", projectsResources_end: "2035-09-04 12:00" });
  const tab = async () => (await asA.page(`/project/?id=${project}`)).body;
  expect(await tab()).toContain("Tue 04.09. 10:00");
  try {
    await open(page, a.users.full.email, password, "/user.php");
    await page.locator('.nav-link[href="#account"]').click();
    await expect(page.locator("#users_weekdayNames")).toHaveValue("");
    await page.locator("#users_weekdayNames").selectOption("de");
    await Promise.all([page.waitForEvent("load"), page.locator("#account-form [type=submit]").click()]);
    await expect(page.locator("#account")).toBeVisible(); // Still the same tab
    await page.screenshot({ path: `${SHOTS}/account-weekdays.png`, fullPage: true });
    await expect(page.locator("#users_weekdayNames")).toHaveValue("de");
    expect(await tab()).toContain("Di 04.09. 10:00");
    await page.goto(`/project/?id=${project}#crew-view`);
    await expect(page.locator("#cmSpan")).toContainText("Mo 03.09.");
    await expect(page.locator("#cmTimeline .tl-ticks")).toContainText("Di 04.09.");
    expect(await page.evaluate(() => {
      const w = window as any;
      return [w.Dates.weekday("2035-09-06 10:00:00"), w.moment("2035-09-06").format("ddd"), w.Dates.dayMonth("2035-09-06", true)];
    })).toEqual(["Do", "Do", "Do 06.09."]);
    await page.goto("/instances/calendar.php#timeline");
    await expect(page.locator("#timeline .tl-day").first()).toContainText(/^(Mo|Di|Mi|Do|Fr|Sa|So)/);
    // A choice that doesn't exist is refused; leaving it out keeps the stored one
    const set = (values: Record<string, string>) => asA.api("/api/account/dateFormat.php", { date: "DD.MM.YYYY", time: "24", ...values } as any);
    expect((await set({ weekdays: "fr" })).json.result).toBe(false);
    expect((await set({})).json.result).toBe(true);
    expect(await tab()).toContain("Di 04.09. 10:00");
  } finally {
    dbQuery("UPDATE users SET users_weekdayNames = 'en' WHERE users_userid = ?", [a.users.full.id]);
  }
});

test("statuses are switched from the badge or for several at once; Assign comes before Find crew", async ({ page, asA, request, tenants: { a, b, password } }) => {
  const project = await job(asA, a);
  const times = { projectsResources_start: "2035-09-04 10:00", projectsResources_end: "2035-09-04 12:00" };
  const one = await book(asA, a, project, times);
  const two = await book(asA, a, project, { ...times, people: [String(a.users.full.id)] });
  const set = (session: Session, t: Tenant, ids: string, status: string) => session.api("/api/projects/resources/status.php", { instances_id: t.instanceId, projectsResources_id: ids, status } as any);
  const asB = await newSession(request, b.users.full.email, password);
  const asLimited = await newSession(request, a.users.limited.email, password);
  expect((await set(asB, b, String(one), "confirmed")).json.result).toBe(false); // Another business
  expect((await set(asLimited, a, String(one), "confirmed")).json.result).toBe(false); // No permission
  expect((await set(asA, a, String(one), "nonsense")).json.result).toBe(false);
  expect((await set(asA, a, `${one},999999999`, "confirmed")).json.result).toBe(false); // All or nothing
  expect(statusOf(one)).toBe("planned");

  await open(page, a.users.full.email, password, `/project/?id=${project}#crew-view`);
  const row = (id: number) => page.locator(`#crewBookingsTable tr[data-resourceid="${id}"]`);
  // The open place: Assign is the main button, Find crew the small one
  await expect(row(one).locator(".crewAssignButton")).toHaveClass(/btn-primary/);
  await expect(row(one).locator(".crewAssignButton")).toContainText("Assign people");
  await expect(row(one).locator(".findCrewButton")).toHaveClass(/btn-outline-secondary/);
  await expect(row(two).locator(".crewAssignButton")).not.toHaveClass(/btn-primary/);
  await look(page, a, `/project/?id=${project}#crew-view`, "crew-tab", "#crewBookingsCard");

  await row(one).locator(".crewStatus").click();
  await Promise.all([page.waitForEvent("load"), row(one).locator(".crewStatusSet[data-status=confirmed]").click()]);
  await expect(row(one).locator(".crewStatus")).toHaveText("Confirmed");
  expect(statusOf(one)).toBe("confirmed");
  await expect(page.locator("#crewBulk")).toBeHidden();
  await page.locator("#crewSelectAll").check();
  await expect(page.locator("#crewBulkCount")).toHaveText("2");
  await page.locator("#crewBulk .dropdown-toggle").click();
  await Promise.all([page.waitForEvent("load"), page.locator(".crewBulkStatus[data-status=cancelled]").click()]);
  expect([statusOf(one), statusOf(two)]).toEqual(["cancelled", "cancelled"]);
  await expect(row(two).locator(".crewStatus")).toHaveText("Cancelled");

  // Crew applications off: nothing to advertise with
  try {
    dbQuery("UPDATE instances SET instances_modules = '{\"crewApplications\": false}' WHERE instances_id = ?", [a.instanceId]);
    await set(asA, a, String(one), "planned");
    await page.reload();
    await expect(row(one).locator(".crewAssignButton")).toContainText("Assign people");
    await expect(page.locator(".findCrewButton")).toHaveCount(0);
    await expect(page.locator("text=Crew Role Vacancies")).toHaveCount(0);
  } finally {
    dbQuery("UPDATE instances SET instances_modules = NULL WHERE instances_id = ?", [a.instanceId]);
  }
});

test("open crew places lists every unfilled place, with filters; applying only with the module on", async ({ page, asA, request, tenants: { a, b, password } }) => {
  const project = await job(asA, a, { start: "2036-03-01 08:00:00", end: "2036-03-02 20:00:00" });
  const later = await job(asA, a, { start: "2036-05-01 08:00:00", end: "2036-05-02 20:00:00" });
  rename(project, `Open places ${project}`);
  rename(later, `Later places ${later}`);
  const show = await period(asA, a, project, "Show", "2036-03-01 16:00", "2036-03-01 23:00");
  const booking = await book(asA, a, project, { periods: String(show), projectsResources_quantity: 3, projectsResources_title: "Riggers", people: [String(a.users.full.id)] });
  await book(asA, a, later, { projectsResources_start: "2036-05-01 09:00", projectsResources_end: "2036-05-01 18:00", projectsResources_title: "Runners" });
  const full = await book(asA, a, later, { projectsResources_start: "2036-05-01 09:00", projectsResources_end: "2036-05-01 18:00", projectsResources_title: "Filled already", people: [String(a.users.full.id)] });
  dbQuery("INSERT INTO crewAssignments (projects_id, crewAssignments_role, crewAssignments_deleted, crewAssignments_rank) VALUES (?, 'Old list role', 0, 1)", [later]);
  expect((await asA.api("/api/projects/crew/crewRoles/edit.php", { instances_id: a.instanceId, formData: formData({ projects_id: project, projectsVacantRoles_id: "NEW", projectsVacantRoles_name: `Riggers wanted ${project}`, projectsVacantRoles_slots: 2, projectsVacantRoles_open: "on", projectsVacantRoles_deadline: "", bookInto: `r${booking}` }) })).json.result).toBe(true);
  expect(full).toBeGreaterThan(0);

  const list = async (query = "") => (await asA.page(`/project/crew/vacancies.php${query}`)).body;
  const all = await list();
  for (const text of ["Riggers", `Riggers wanted ${project}`, "Runners", "Old list role", "1 of 3 assigned", "Open places " + project]) expect(all).toContain(text);
  expect(all).not.toContain("<b>Filled already</b>");
  expect(await list("?from=2036-04-01")).not.toContain("<b>Riggers</b>");
  expect(await list("?to=2036-04-01")).not.toContain("<b>Runners</b>");
  expect(await list("?role=Runners")).not.toContain("<b>Riggers</b>");
  expect(await list(`?job=${project}`)).not.toContain("<b>Runners</b>");
  // Another business sees none of it
  const asB = await newSession(request, b.users.full.email, password);
  expect((await asB.page(`/project/crew/vacancies.php?job=${project}`)).body).not.toContain("Riggers");

  await open(page, a.users.full.email, password, `/project/crew/vacancies.php?job=${project}`);
  await expect(page.locator("#vacancyTable tbody tr")).toHaveCount(1);
  await expect(page.locator(".vacancyOpen")).toHaveText("2 open");
  await expect(page.locator(".vacancyApply")).toHaveCount(1);
  await expect(page.locator(".vacancyAdvert")).toContainText("Advertised");
  await expect(page.locator(".nav-sidebar")).toContainText("Open crew places");
  await look(page, a, "/project/crew/vacancies.php", "open-places");
  await page.goto(`/project/crew/vacancies.php?job=${project}`);
  await page.locator(".vacancyAssign").click();
  await expect(page.locator("#crewPeopleModal")).toBeVisible();
  await expect(page.locator("#crewPeopleTitle")).toContainText("3×");
  // Once: every change on the page reloads it
  expect(page.url()).not.toContain("assign=");
  await page.reload();
  await expect(page.locator("#crewBookingsTable")).toBeVisible();
  await page.waitForTimeout(600);
  await expect(page.locator("#crewPeopleModal")).toBeHidden();

  try {
    dbQuery("UPDATE instances SET instances_modules = '{\"crewApplications\": false}' WHERE instances_id = ?", [a.instanceId]);
    const off = await list();
    for (const text of ["<b>Riggers</b>", "<b>Runners</b>", "vacancyAssign"]) expect(off).toContain(text);
    for (const text of ["vacancyApply", "My applications", ">Advertised<", "findCrew"]) expect(off).not.toContain(text);
    await page.goto(`/project/crew/vacancies.php?job=${project}`);
    await look(page, a, `/project/crew/vacancies.php?job=${project}`, "open-places-module-off");
  } finally {
    dbQuery("UPDATE instances SET instances_modules = NULL WHERE instances_id = ?", [a.instanceId]);
  }
  // Without seeing resources or applying for roles there is no page
  const asLimited = await newSession(request, a.users.limited.email, password);
  expect((await asLimited.page("/project/crew/vacancies.php")).body).toContain("Oops! Page not found.");
});
