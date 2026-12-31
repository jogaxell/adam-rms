import { execFileSync } from "child_process";
import path from "path";
import { blockOtherSites } from "../offline";
import { APP_ENV, PHP_BINARY } from "../env";
import { login } from "../fixtures";
import { dbQuery, expect, succeeded, test, type Session, type Tenant } from "../tenants";

/**
 * Project status history (v2): every change of a job's status is kept with its time and person, older ones are
 * recovered from the audit log on upgrade, and both the job page and the timelines show them.
 */

const run = Date.now().toString(36).toUpperCase();
const call = (session: Session, t: Tenant) => (endpoint: string, params: Parameters<Session["api"]>[1]) => session.api(endpoint, { instances_id: t.instanceId, ...params });

type Change = { from: number | null; to: number | null; fromName: string | null; toName: string | null; user: number | null; created: number; at: string };
const history = (projectId: number) => dbQuery<Change>(`SELECT projectsStatusChanges_from \`from\`, projectsStatusChanges_to \`to\`, projectsStatusChanges_fromName fromName, projectsStatusChanges_toName toName,
    users_userid user, projectsStatusChanges_created created, projectsStatusChanges_timestamp at FROM projectsStatusChanges WHERE projects_id = ? ORDER BY projectsStatusChanges_timestamp, projectsStatusChanges_id`, [projectId]);
const steps = (projectId: number) => history(projectId).map((c) => [c.created, c.from, c.to, c.user]);
const firstStatus = (instanceId: number) => dbQuery<{ id: number }>("SELECT projectsStatuses_id id FROM projectsStatuses WHERE instances_id = ? AND projectsStatuses_deleted = 0 ORDER BY projectsStatuses_rank LIMIT 1", [instanceId])[0].id;

async function job(asA: Session, a: Tenant, name: string, extra: Record<string, string | number> = {}): Promise<number> {
  const response = await call(asA, a)("/api/projects/new.php", { projects_name: name, projects_manager: a.users.full.id, projectsType_id: a.projectTypeId, ...extra });
  return response.json.response.projects_id;
}

test("creating, changing, following a parent and duplicating are all recorded", async ({ asA, tenants: { a } }) => {
  const api = call(asA, a);
  const first = firstStatus(a.instanceId);
  const { second } = a.projectStatusIds;
  const me = a.users.full.id;
  const parent = await job(asA, a, `History parent ${run}`);
  const child = await job(asA, a, `History child ${run}`, { projects_parent_project_id: parent });
  expect(steps(parent)).toEqual([[1, null, first, me]]);
  expect(steps(child)).toEqual([[1, null, first, me]]);

  expect(succeeded(await api("/api/projects/followParentStatus.php", { projects_id: child, follow: "true" }))).toBe(true);
  expect(steps(child), "following a parent with the same status changes nothing").toHaveLength(1);
  expect(succeeded(await api("/api/projects/changeStatus.php", { projects_id: parent, projectsStatuses_id: second }))).toBe(true);
  expect(steps(parent)).toEqual([[1, null, first, me], [0, first, second, me]]);
  expect(steps(child)).toEqual([[1, null, first, me], [0, first, second, me]]);
  await api("/api/projects/changeStatus.php", { projects_id: parent, projectsStatuses_id: second });
  expect(steps(parent), "choosing the same status again records nothing").toHaveLength(2);

  // A sub-job that stopped following, then follows again, takes the parent's status
  await api("/api/projects/followParentStatus.php", { projects_id: child, follow: "false" });
  await api("/api/projects/changeStatus.php", { projects_id: child, projectsStatuses_id: first });
  expect(succeeded(await api("/api/projects/followParentStatus.php", { projects_id: child, follow: "true" }))).toBe(true);
  expect(steps(child).slice(2)).toEqual([[0, second, first, me], [0, first, second, me]]);

  const copy = (await api("/api/projects/clone.php", { projects_id: parent, projects_name: `History copy ${run}` })).json.response.projects_id;
  expect(steps(copy)).toEqual([[1, null, first, me]]);
});

test("the job page lists the history to whoever may see the job", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const id = await job(asA, a, `History page ${run}`);
  await call(asA, a)("/api/projects/changeStatus.php", { projects_id: id, projectsStatuses_id: a.projectStatusIds.second });
  for (const session of [asA, asLimitedA]) {
    const body = (await session.page(`/project/?id=${id}`)).body;
    expect(body).toContain('id="statusHistoryModal"');
    expect(body.match(/list-group-item statusHistoryEntry/g)).toHaveLength(2);
    expect(body).toContain("Project created");
    expect(body).toContain(`${a.marker} status second`);
    expect(body).toMatch(/Changed \d\d\.\d\d\.\d{4} \d\d:\d\d by /);
  }
  // Another business's job: neither the page nor anything recorded about it
  dbQuery("INSERT INTO projectsStatusChanges (projects_id, instances_id, projectsStatusChanges_toName, projectsStatusChanges_timestamp) VALUES (?, ?, ?, NOW())", [b.projectId, b.instanceId, `${b.marker} secret status`]);
  dbQuery("INSERT INTO projectsStatusChanges (projects_id, instances_id, projectsStatusChanges_to, projectsStatusChanges_timestamp) VALUES (?, ?, ?, NOW())", [id, a.instanceId, b.projectStatusIds.first]);
  expect((await asA.page(`/project/?id=${b.projectId}`)).body).not.toContain(b.marker);
  expect((await asA.page(`/project/?id=${id}`)).body, "a status of another business is never named").not.toContain(b.marker);
});

test("the timeline has each job's changes in its days, and only the business's own", async ({ asA, tenants: { a, b } }) => {
  const api = call(asA, a);
  const id = await job(asA, a, `History timeline ${run}`);
  dbQuery("UPDATE projects SET projects_dates_deliver_start = DATE_ADD(NOW(), INTERVAL 1 DAY), projects_dates_deliver_end = DATE_ADD(NOW(), INTERVAL 2 DAY) WHERE projects_id IN (?, ?)", [id, b.projectId]);
  dbQuery("INSERT INTO projectsStatusChanges (projects_id, instances_id, projectsStatusChanges_toName, projectsStatusChanges_timestamp) VALUES (?, ?, ?, NOW())", [b.projectId, b.instanceId, `${b.marker} status`]);
  dbQuery("UPDATE projectsStatusChanges SET projectsStatusChanges_timestamp = DATE_SUB(NOW(), INTERVAL 40 DAY) WHERE projects_id = ?", [id]);
  await api("/api/projects/changeStatus.php", { projects_id: id, projectsStatuses_id: a.projectStatusIds.second });

  const today = new Date().toISOString().slice(0, 10);
  const timeline = (await api("/api/dashboard/timeline.php", { start: today })).json;
  const project = timeline.response.projects.find((p: any) => p.projects_id === id);
  expect(project.statusChanges.map((c: any) => c.name), "only the change within the days shown").toEqual([`${a.marker} status second`]);
  expect(project.statusChanges[0].who).toBeTruthy();
  expect(JSON.stringify(timeline.response)).not.toContain(b.marker);

  const without = (await api("/api/dashboard/timeline.php", { start: today, changes: 0 })).json;
  expect(without.response.projects.find((p: any) => p.projects_id === id).statusChanges).toBeUndefined();
});

test("markers show on the dashboard and calendar timelines, and can be switched off on the card", async ({ page, asA, tenants: { a, password } }) => {
  const id = await job(asA, a, `History "marker" ${run}`);
  dbQuery("UPDATE projects SET projects_dates_deliver_start = NOW(), projects_dates_deliver_end = DATE_ADD(NOW(), INTERVAL 2 DAY) WHERE projects_id = ?", [id]);
  await call(asA, a)("/api/projects/changeStatus.php", { projects_id: id, projectsStatuses_id: a.projectStatusIds.second });
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  const row = () => page.locator(".tl-row", { hasText: `History "marker" ${run}` });
  for (const url of ["/", "/instances/calendar.php"]) {
    await page.goto(url);
    const mark = row().locator(".tl-mark").last();
    await expect(mark, url).toHaveAttribute("title", new RegExp(`${a.marker} status second · \\d\\d\\.\\d\\d\\. \\d\\d:\\d\\d · `));
    // A quote in a name stays inside the tooltip
    await expect(row().locator(".tl-label a")).toHaveAttribute("title", new RegExp(`History "marker" ${run}$`));
  }
  dbQuery("INSERT INTO usersDashboards (users_userid, instances_id, usersDashboards_data) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE usersDashboards_data = VALUES(usersDashboards_data)",
    [a.users.full.id, a.instanceId, JSON.stringify({ cards: [{ id: "timeline", size: "l", hidden: false, settings: { changes: false } }] })]);
  try {
    await page.goto("/");
    await expect(row()).toBeVisible();
    await expect(page.locator(".tl-mark")).toHaveCount(0);
  } finally {
    dbQuery("DELETE FROM usersDashboards WHERE users_userid = ?", [a.users.full.id]);
  }
});

test("upgrading recovers the history from the audit log, leaving out what can't be read", async ({ asA, tenants: { a } }) => {
  const { first, second } = a.projectStatusIds;
  const me = a.users.full.id;
  const changed = await job(asA, a, `History backfill ${run}`);
  const unchanged = await job(asA, a, `History backfill unchanged ${run}`);
  const noLog = await job(asA, a, `History backfill without log ${run}`);
  dbQuery("DELETE FROM auditLog WHERE projects_id IN (?, ?, ?)", [changed, unchanged, noLog]);
  const log = (projectId: number, type: string, data: string | null, at: string, user: number | null = me, deleted = 0) =>
    dbQuery("INSERT INTO auditLog (auditLog_actionType, auditLog_actionTable, auditLog_actionData, auditLog_timestamp, users_userid, projects_id, auditLog_deleted) VALUES (?, 'projects', ?, ?, ?, ?, ?)", [type, data, at, user, projectId, deleted]);
  log(changed, "INSERT", null, "2023-01-01 08:00:00");
  log(changed, "UPDATE-STATUS", `Set the status to ${a.marker} status second`, "2023-01-03 09:00:00");
  log(changed, "UPDATE-STATUS", `Set the status to ${a.marker.toLowerCase()} STATUS SECOND`, "2023-01-04 09:00:00"); // Saved again
  log(changed, "UPDATE-STATUS", "Set the status to Renamed & gone", "2023-01-05 09:00:00", null);
  log(changed, "UPDATE-STATUS", `Set the status to ${a.marker} status first`, "2023-01-02 09:00:00"); // Out of order
  log(changed, "UPDATE-STATUS", null, "2023-01-06 09:00:00");
  log(changed, "UPDATE-STATUS", "something else entirely", "2023-01-07 09:00:00");
  log(changed, "UPDATE-STATUS", "Set the status to ", "2023-01-08 09:00:00");
  log(changed, "UPDATE-STATUS", `Set the status to ${a.marker} status first`, "2023-01-09 09:00:00", me, 1); // Deleted entry
  log(unchanged, "INSERT", null, "2023-02-01 08:00:00");

  dbQuery("DELETE FROM phinxlog WHERE version = 20261225100000");
  execFileSync(PHP_BINARY, ["vendor/bin/phinx", "migrate", "-q"], { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV } });

  expect(history(changed).map((c) => [c.created, c.from, c.to, c.fromName, c.toName, c.user, c.at])).toEqual([
    [1, null, null, null, null, me, "2023-01-01 08:00:00"],
    [0, null, first, null, null, me, "2023-01-02 09:00:00"],
    [0, first, second, null, null, me, "2023-01-03 09:00:00"],
    [0, second, null, null, "Renamed & gone", null, "2023-01-05 09:00:00"],
  ]);
  const current = dbQuery<{ id: number }>("SELECT projectsStatuses_id id FROM projects WHERE projects_id = ?", [unchanged])[0].id;
  expect(history(unchanged).map((c) => [c.created, c.to, c.at])).toEqual([[1, current, "2023-02-01 08:00:00"]]);
  expect(history(noLog)).toEqual([]);
});
