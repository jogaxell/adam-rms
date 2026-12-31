import { blockOtherSites } from "../offline";
import { auditPage, summarise } from "../contrast";
import { login } from "../fixtures";
import { dbQuery, expect, test, type Session, type Tenant } from "../tenants";

/**
 * The dashboard's resource view (fork): riders (ongoing jobs, starting soon, overdue, maintenance jobs, unfilled
 * crew roles, resource clashes) and a timeline of the next 10 days. A job is ongoing while now is within its
 * main timeslot: its delivery dates when it has both, otherwise its dates in use.
 */

const run = Date.now().toString(36).toUpperCase();
const call = (session: Session, t: Tenant) => (endpoint: string, params: Parameters<Session["api"]>[1]) => session.api(endpoint, { instances_id: t.instanceId, ...params });
const sql = (offsetHours: number) => `DATE_ADD(NOW(), INTERVAL ${offsetHours} HOUR)`;

async function job(asA: Session, a: Tenant, name: string, dates: { deliver?: [number, number]; use?: [number, number] }) {
  const id: number = (await call(asA, a)("/api/projects/new.php", { projects_name: `${name} ${run}`, projects_manager: a.users.full.id, projectsType_id: a.projectTypeId })).json.response.projects_id;
  dbQuery(`UPDATE projects SET
    projects_dates_deliver_start = ${dates.deliver ? sql(dates.deliver[0]) : "NULL"}, projects_dates_deliver_end = ${dates.deliver ? sql(dates.deliver[1]) : "NULL"},
    projects_dates_use_start = ${dates.use ? sql(dates.use[0]) : "NULL"}, projects_dates_use_end = ${dates.use ? sql(dates.use[1]) : "NULL"}
    WHERE projects_id = ?`, [id]);
  return id;
}
/** The names listed under a rider on the dashboard */
function riderNames(html: string, rider: string) {
  const start = html.indexOf(`id="riderList-${rider}"`);
  if (start < 0) return null;
  const end = html.indexOf('class="card riderList"', start + 10);
  return html.slice(start, end < 0 ? html.indexOf('id="timelineCard"') : end);
}

test("riders: ongoing by the delivery slot (or use dates without one), starting soon, overdue, unfilled crew", async ({ asA, tenants: { a } }) => {
  await job(asA, a, "Ongoing by delivery", { deliver: [-2, 5], use: [10, 20] });
  await job(asA, a, "Ongoing by use", { use: [-1, 3] });
  await job(asA, a, "Delivery later", { deliver: [30, 60], use: [-1, 3] }); // Delivery dates win over use dates
  await job(asA, a, "Half delivery", { deliver: [-5, -5], use: [-1, 3] });
  dbQuery("UPDATE projects SET projects_dates_deliver_end = NULL WHERE projects_name = ?", [`Half delivery ${run}`]); // Only a start: use dates count
  const released = await job(asA, a, "Released", { use: [-1, 3] });
  const releasedStatus = dbQuery<{ id: number }>("SELECT projectsStatuses_id id FROM projectsStatuses WHERE instances_id = ? AND projectsStatuses_assetsReleased = 1 AND projectsStatuses_deleted = 0 LIMIT 1", [a.instanceId])[0]?.id;
  if (releasedStatus) dbQuery("UPDATE projects SET projectsStatuses_id = ? WHERE projects_id = ?", [releasedStatus, released]);
  else dbQuery("UPDATE projects SET projects_archived = 1 WHERE projects_id = ?", [released]);
  await job(asA, a, "Soon", { deliver: [48, 60] });
  await job(asA, a, "Far", { deliver: [24 * 20, 24 * 21] });
  await job(asA, a, "Ended", { use: [-48, -24] });
  const crewJob = await job(asA, a, "Needs crew", { use: [24, 30] });
  dbQuery("INSERT INTO crewAssignments (projects_id, crewAssignments_role, crewAssignments_deleted, crewAssignments_rank) VALUES (?, 'Rigger', 0, 1), (?, 'Driver', 0, 2)", [crewJob, crewJob]);
  dbQuery("INSERT INTO crewAssignments (projects_id, users_userid, crewAssignments_role, crewAssignments_deleted, crewAssignments_rank) VALUES (?, ?, 'Lead', 0, 0)", [crewJob, a.users.full.id]);

  const html = (await asA.page("/")).body;
  const ongoing = riderNames(html, "ongoing")!;
  expect(ongoing).toContain(`Ongoing by delivery ${run}`);
  expect(ongoing).toContain(`Ongoing by use ${run}`);
  expect(ongoing).toContain(`Half delivery ${run}`);
  expect(ongoing).not.toContain(`Delivery later ${run}`);
  expect(ongoing).not.toContain(`Released ${run}`);
  expect(ongoing).not.toContain(`Soon ${run}`);
  const upcoming = riderNames(html, "upcoming")!;
  expect(upcoming).toContain(`Soon ${run}`);
  expect(upcoming).not.toContain(`Far ${run}`);
  expect(upcoming).not.toContain(`Ongoing by use ${run}`);
  expect(riderNames(html, "overdue")).toContain(`Ended ${run}`);
  const crew = riderNames(html, "crew")!;
  expect(crew).toContain(`Needs crew ${run}`);
  expect(crew).toContain("Rigger, Driver");
  expect(html).toContain('data-rider="maintenance"');
});

test("an ended job whose status releases the stock isn't overdue", async ({ asA, tenants: { a } }) => {
  const id = await job(asA, a, "Given back", { use: [-48, -24] });
  dbQuery(`INSERT INTO projectsStatuses (instances_id, projectsStatuses_name, projectsStatuses_description, projectsStatuses_foregroundColour, projectsStatuses_backgroundColour, projectsStatuses_rank, projectsStatuses_assetsReleased, projectsStatuses_stockEffect)
    VALUES (?, ?, '', '#000000', '#f5f5f5', 99, 0, 'release')`, [a.instanceId, `Released not closed ${run}`]);
  const status = dbQuery<{ id: number }>("SELECT projectsStatuses_id id FROM projectsStatuses WHERE projectsStatuses_name = ?", [`Released not closed ${run}`])[0].id;
  try {
    expect(riderNames((await asA.page("/")).body, "overdue")).toContain(`Given back ${run}`);
    dbQuery("UPDATE projects SET projectsStatuses_id = ? WHERE projects_id = ?", [status, id]);
    expect(riderNames((await asA.page("/")).body, "overdue")).not.toContain(`Given back ${run}`);
  } finally {
    dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [id]);
    dbQuery("UPDATE projectsStatuses SET projectsStatuses_deleted = 1 WHERE projectsStatuses_id = ?", [status]);
  }
});

test("the timeline lists the jobs and bookings in its days, flags clashes and stays in the business", async ({ asA, tenants: { a, b } }) => {
  const api = call(asA, a);
  const inWindow = await job(asA, a, "Timeline job", { deliver: [24, 72] });
  await job(asA, a, "Outside window", { deliver: [24 * 40, 24 * 41] });
  const crew = dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank LIMIT 1", [a.instanceId])[0]?.id
    ?? (await asA.page("/instances/resourceTypes.php"), dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' LIMIT 1", [a.instanceId])[0].id);
  const day = new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
  for (const [start, end] of [["09:00", "13:00"], ["12:00", "15:00"]]) {
    await api("/api/projects/resources/save.php", { projects_id: inWindow, resourceTypes_id: crew, projectsResources_title: `Shift ${start} ${run}`, users_userid: a.users.limited.id, projectsResources_start: `${day} ${start}`, projectsResources_end: `${day} ${end}` });
  }
  dbQuery("UPDATE projects SET projects_dates_deliver_start = DATE_ADD(NOW(), INTERVAL 1 DAY), projects_dates_deliver_end = DATE_ADD(NOW(), INTERVAL 2 DAY) WHERE projects_id = ?", [b.projectId]);

  const today = new Date().toISOString().slice(0, 10);
  const timeline = (await api("/api/dashboard/timeline.php", { start: today })).json;
  expect(timeline.result).toBe(true);
  const names = timeline.response.projects.map((p: any) => p.projects_name);
  expect(names).toContain(`Timeline job ${run}`);
  expect(names).not.toContain(`Outside window ${run}`);
  expect(JSON.stringify(timeline.response)).not.toContain(b.marker);
  // A job carries its periods, not the bookings: those are the people and vehicles lanes
  const project = timeline.response.projects.find((p: any) => p.projects_id === inWindow);
  expect(project.periods).toEqual([]);
  expect(project.resources).toBeUndefined();
  const lane = timeline.response.lanes.find((l: any) => l.key === `person-${a.users.limited.id}`);
  expect(lane.bookings.filter((x: any) => x.projectsResources_title?.endsWith(run)).map((x: any) => x.clash)).toEqual([true, true]);
  expect(riderNames((await asA.page("/")).body, "clashes")).toContain(`Timeline job ${run}`);

  const later = (await api("/api/dashboard/timeline.php", { start: new Date(Date.now() + 39 * 86400000).toISOString().slice(0, 10) })).json;
  expect(later.response.projects.map((p: any) => p.projects_name)).toContain(`Outside window ${run}`);
  for (const bad of [{ start: "soon" }, { start: "2036-02-30" }, { start: today, days: 0 }, { start: today, days: 60 }]) {
    expect((await api("/api/dashboard/timeline.php", bad)).json?.result, JSON.stringify(bad)).toBe(false);
  }
});

test("without the resources permission the timeline has jobs but no bookings", async ({ asLimitedA, tenants: { a } }) => {
  const today = new Date().toISOString().slice(0, 10);
  const timeline = (await call(asLimitedA, a)("/api/dashboard/timeline.php", { start: today })).json;
  expect(timeline.result).toBe(true);
  expect(timeline.response.lanes).toEqual([]);
  for (const project of timeline.response.projects) expect(project.periods).toEqual([]);
  const html = (await asLimitedA.page("/")).body;
  expect(html).toContain('data-rider="ongoing"');
  expect(html).not.toContain('data-rider="clashes"');
  expect(html).not.toContain('data-mode="lanes"');
});

test("in Jobs mode a job's row has its bar and periods; people and vehicles are in the other mode", async ({ page, asA, tenants: { a, password } }) => {
  const api = call(asA, a);
  const id = await job(asA, a, "Banded job", { deliver: [-24, 72] });
  // Its slot is next year: it is listed for the period it has now
  const early = await job(asA, a, "Early rigging", { use: [24 * 400, 24 * 401] });
  const day = (offset: number) => new Date(Date.now() + offset * 86400000).toISOString().slice(0, 10);
  const period = async (project: number, periods: { name: string; start: string; end: string }[]) =>
    (await api("/api/projects/crewmail/periods.php", { projects_id: project, periods } as any)).json.response.periods;
  const mine = await period(id, [{ name: "Load-in", start: `${day(0)} 08:00`, end: `${day(0)} 12:00` }, { name: "Show", start: `${day(1)} 10:00`, end: `${day(1)} 23:00` }]);
  // (stored before periods had to be within the job's dates)
  dbQuery("INSERT INTO projectsPeriods (projects_id, projectsPeriods_name, projectsPeriods_start, projectsPeriods_end, projectsPeriods_rank) VALUES (?, 'Pre-rig', ?, ?, 0)", [early, `${day(0)} 09:00:00`, `${day(0)} 17:00:00`]);
  await asA.page("/instances/resourceTypes.php");
  const crew = dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 LIMIT 1", [a.instanceId])[0].id;
  await api("/api/projects/resources/save.php", { projects_id: id, resourceTypes_id: crew, projectsResources_title: `Rigger ${run}`, users_userid: a.users.limited.id, periods: String(mine[0].projectsPeriods_id) } as any);

  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  for (const url of ["/", "/instances/calendar.php#timeline"]) {
    await page.goto(url);
    const card = page.locator("#timelineCard"), tl = page.locator("#timeline");
    await card.locator('.timelineMode[data-mode="jobs"]').click();
    const row = tl.locator(".tl-row", { hasText: `Banded job ${run}` });
    await expect(row.locator(".tl-bar.is-slot")).toHaveCount(1);
    await expect(row.locator(".tl-bar.is-period")).toHaveCount(2);
    await expect(row.locator(".tl-bar.is-period").first()).toHaveAttribute("title", /^Load-in\n/);
    await expect(row.locator(".tl-bar")).toHaveCount(3);
    await expect(row).not.toContainText("Rigger");
    await expect(tl.locator(".tl-row", { hasText: `Early rigging ${run}` }).locator(".tl-bar.is-period")).toHaveCount(1);
    await card.locator('.timelineMode[data-mode="lanes"]').click();
    await expect(tl.locator(".tl-bar.is-period, .tl-bar.is-slot")).toHaveCount(0);
    await expect(tl.locator(`.tl-bar[title*="Rigger ${run}"]`)).toHaveCount(1);
  }
  try {
    for (const dark of [1, 0]) {
      dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, a.users.full.id]);
      const findings = await auditPage(page, "/instances/calendar.php#timeline", `timeline periods, ${dark ? "dark" : "light"}`);
      expect(summarise(findings.filter((f) => f.element.includes("tl-")))).toEqual([]);
    }
  } finally {
    dbQuery("UPDATE users SET users_dark_mode = 0 WHERE users_userid = ?", [a.users.full.id]);
    dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id IN (?, ?)", [id, early]);
  }
});
