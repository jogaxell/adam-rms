import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { documentSummary, type Dates, expectFinances, type Finances, newProject } from "../projects";
import { dbQuery, expect, test, type Session, type Tenant } from "../tenants";

/**
 * Crew roles and external crew (fork): the business's roles with a day rate each, set up in the business settings. Crew is booked as a
 * resource - a role and a number of people - priced at day rate x people x the calendar days the booking spans, in
 * the project's staff total; people are then assigned to it, up to the number.
 */

const DATES: Dates = { start: "2037-09-07 08:00:00", end: "2037-09-10 20:00:00" };
const run = Date.now().toString(36).toUpperCase();
const call = (session: Session, t: Tenant) => (endpoint: string, params: Parameters<Session["api"]>[1]) => session.api(endpoint, { instances_id: t.instanceId, ...params });
async function ok(response: Promise<{ json: any }>, what: string) {
  const json = (await response).json;
  expect(json, what).toMatchObject({ result: true });
  return json;
}
async function worked(session: Session, t: Tenant, projectId: number): Promise<Finances> {
  const f = (await call(session, t)("/api/projects/data.php", { id: projectId })).json.response.FINANCIALS;
  const amount = (money: { amount: string }) => Number(money.amount);
  return {
    subTotal: amount(f.prices.subTotal), discounts: amount(f.prices.discounts), total: amount(f.prices.total),
    received: amount(f.payments.received.total), sales: amount(f.payments.sales.total), subHire: amount(f.payments.subHire.total),
    staff: amount(f.payments.staff.total), grandTotal: amount(f.payments.total), value: amount(f.value), mass: Number(f.mass),
  };
}
const staffPlus = (base: Finances, amount: number): Finances => ({ ...base, staff: base.staff + amount, grandTotal: base.grandTotal + amount });
const crewType = (t: Tenant) => dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank, resourceTypes_id LIMIT 1", [t.instanceId])[0].id;
const people = (id: number) => dbQuery<{ u: number }>("SELECT users_userid u FROM projectsResourcesPeople WHERE projectsResources_id = ? AND users_userid IS NOT NULL ORDER BY projectsResourcesPeople_id", [id]).map((r) => r.u);
const externals = (id: number) => dbQuery<{ e: number }>("SELECT crewExternal_id e FROM projectsResourcesPeople WHERE projectsResources_id = ? AND crewExternal_id IS NOT NULL ORDER BY projectsResourcesPeople_id", [id]).map((r) => r.e);

// So other tests see only their own roles
test.afterEach(({ tenants: { a, b } }) => {
  dbQuery("UPDATE crewRoles SET crewRoles_deleted = 1 WHERE instances_id IN (?, ?)", [a.instanceId, b.instanceId]);
});

test("crew roles with day rates are set up in the business settings", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const api = call(asA, a);
  const id = (await ok(api("/api/crewRoles/save.php", { crewRoles_name: `Sound engineer ${run}`, crewRoles_dayRate: "250,50" }), "adding")).response.crewRoles_id;
  const row = () => dbQuery<Record<string, any>>("SELECT * FROM crewRoles WHERE crewRoles_id = ?", [id])[0];
  expect(row()).toMatchObject({ instances_id: a.instanceId, crewRoles_name: `Sound engineer ${run}`, crewRoles_dayRate: 25050, crewRoles_deleted: 0 });
  const second = (await ok(api("/api/crewRoles/save.php", { crewRoles_name: `Stagehand ${run}`, crewRoles_dayRate: "180" }), "adding another")).response.crewRoles_id;

  for (const bad of [{ crewRoles_name: "" }, { crewRoles_name: "x".repeat(101) }, { crewRoles_dayRate: "abc" }, { crewRoles_dayRate: "-5" }, { crewRoles_dayRate: "1.999" }, { crewRoles_name: `Stagehand ${run}` }]) {
    const response = await api("/api/crewRoles/save.php", { crewRoles_name: "Valid", crewRoles_dayRate: "10", ...bad });
    expect(response.json?.result, JSON.stringify(bad).slice(0, 60)).toBe(false);
  }
  await ok(api("/api/crewRoles/save.php", { crewRoles_id: id, crewRoles_name: `FOH engineer ${run}`, crewRoles_dayRate: "300" }), "editing");
  expect(row()).toMatchObject({ crewRoles_name: `FOH engineer ${run}`, crewRoles_dayRate: 30000 });
  await ok(api("/api/crewRoles/sort.php", { order: [second, id] }), "ordering");
  expect(dbQuery<{ r: number }>("SELECT crewRoles_rank r FROM crewRoles WHERE crewRoles_id = ?", [second])[0].r).toBe(0);

  const page = (await asA.page("/instances/crewRoles.php")).body;
  expect(page).toContain(`FOH engineer ${run}`);
  expect(page).toContain("£300.00");
  expect((await asA.page("/instances/resourceTypes.php")).body).toContain("/instances/crewRoles.php");

  // Another business's roles and the permission
  dbQuery("INSERT INTO crewRoles (instances_id, crewRoles_name, crewRoles_dayRate) VALUES (?, ?, 100)", [b.instanceId, `${b.marker} role`]);
  const bRole = dbQuery<{ id: number }>("SELECT MAX(crewRoles_id) id FROM crewRoles WHERE instances_id = ?", [b.instanceId])[0].id;
  expect((await api("/api/crewRoles/save.php", { crewRoles_id: bRole, crewRoles_name: "Taken", crewRoles_dayRate: "1" })).json?.result).toBe(false);
  expect((await api("/api/crewRoles/delete.php", { crewRoles_id: bRole })).json?.result).toBe(false);
  await api("/api/crewRoles/sort.php", { order: [bRole] });
  expect(dbQuery<Record<string, any>>("SELECT crewRoles_name n, crewRoles_deleted d FROM crewRoles WHERE crewRoles_id = ?", [bRole])[0]).toEqual({ n: `${b.marker} role`, d: 0 });
  expect(page).not.toContain(b.marker);
  const limited = call(asLimitedA, a);
  expect((await limited("/api/crewRoles/save.php", { crewRoles_name: "Nope" })).json?.result).toBe(false);
  expect((await limited("/api/crewRoles/delete.php", { crewRoles_id: id })).json?.result).toBe(false);
  expect((await asLimitedA.page("/instances/crewRoles.php")).body).toContain("Oops! Page not found.");

  await ok(api("/api/crewRoles/delete.php", { crewRoles_id: id }), "deleting");
  expect(row().crewRoles_deleted).toBe(1);
  expect((await asA.page("/instances/crewRoles.php")).body).not.toContain(`FOH engineer ${run}`);
});

test("crew booked in a role is priced at day rate x people x days in the staff total, and people are assigned to it", async ({ asA, tenants: { a, b } }) => {
  const api = call(asA, a);
  const crew = crewType(a);
  const role = (await ok(api("/api/crewRoles/save.php", { crewRoles_name: `Lighting tech ${run}`, crewRoles_dayRate: "200" }), "role")).response.crewRoles_id;
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const base = await worked(asA, a, project);
  await expectFinances(asA, a, project, base);
  const booking = { projects_id: project, resourceTypes_id: crew, projectsResources_start: "2037-09-07 09:00", projectsResources_end: "2037-09-09 18:00" };

  // Without a role: its own day rate prices it, without one it costs nothing. 1 person x 3 days x 90.00
  const free = (await ok(api("/api/projects/resources/save.php", { ...booking, projectsResources_title: `Helper <b>${run}</b>`, projectsResources_dayRate: "90" }), "no role")).response.projectsResources_id;
  await expectFinances(asA, a, project, staffPlus(base, 27000));
  expect((await documentSummary(asA, project, "invoice"))["Staffing"]).toBe(`£${((base.staff + 27000) / 100).toFixed(2)}`);
  const listed = (await api("/api/projects/data.php", { id: project })).json.response.FINANCIALS.crew;
  expect(listed.map((entry: any) => [entry.crewRoles_id, entry.crewRoles_name])).toEqual([[null, `Helper <b>${run}</b>`]]);
  const crewTab = (await asA.page(`/project/?id=${project}`)).body;
  expect(crewTab).toContain(`Helper &lt;b&gt;${run}&lt;/b&gt;`);
  await ok(api("/api/projects/resources/save.php", { ...booking, projectsResources_id: free, projectsResources_title: "Helper" }), "keeping it");
  await expectFinances(asA, a, project, staffPlus(base, 27000));
  await ok(api("/api/projects/resources/save.php", { ...booking, projectsResources_id: free, projectsResources_dayRate: "" }), "without a rate");
  await expectFinances(asA, a, project, base);
  await ok(api("/api/projects/resources/delete.php", { projectsResources_id: free }), "removing");

  // 2 people x 3 days (Mon-Wed) x 200.00 = 1200.00
  const id = (await ok(api("/api/projects/resources/save.php", { ...booking, crewRoles_id: role, projectsResources_quantity: "2" }), "booking")).response.projectsResources_id;
  expect(dbQuery<Record<string, any>>("SELECT crewRoles_id r, projectsResources_quantity q, projectsResources_dayRate d FROM projectsResources WHERE projectsResources_id = ?", [id])[0]).toEqual({ r: role, q: 2, d: 20000 });
  await expectFinances(asA, a, project, staffPlus(base, 120000));

  // A later change of the role's rate leaves the booking's price; its own day rate changes it
  await ok(api("/api/crewRoles/save.php", { crewRoles_id: role, crewRoles_name: `Lighting tech ${run}`, crewRoles_dayRate: "999" }), "new rate");
  await ok(api("/api/projects/resources/save.php", { ...booking, projectsResources_id: id, crewRoles_id: role, projectsResources_quantity: "2" }), "re-saving");
  await expectFinances(asA, a, project, staffPlus(base, 120000));
  await ok(api("/api/projects/resources/save.php", { ...booking, projectsResources_id: id, crewRoles_id: role, projectsResources_quantity: "2", projectsResources_dayRate: "150" }), "own rate");
  await expectFinances(asA, a, project, staffPlus(base, 90000));
  // Ending at midnight doesn't count the next day: Mon 09:00 - Wed 00:00 is 2 days
  await ok(api("/api/projects/resources/save.php", { ...booking, projectsResources_end: "2037-09-09 00:00", projectsResources_id: id, crewRoles_id: role, projectsResources_quantity: "2" }), "two days");
  await expectFinances(asA, a, project, staffPlus(base, 60000));
  await ok(api("/api/projects/resources/save.php", { ...booking, projectsResources_id: id, crewRoles_id: role, projectsResources_quantity: "2", projectsResources_status: "cancelled" }), "cancelling");
  await expectFinances(asA, a, project, base);
  await ok(api("/api/projects/resources/save.php", { ...booking, projectsResources_id: id, crewRoles_id: role, projectsResources_quantity: "2", projectsResources_status: "confirmed" }), "confirming");
  await expectFinances(asA, a, project, staffPlus(base, 90000));
  expect((await documentSummary(asA, project, "invoice"))["Staffing"]).toBe(`£${((base.staff + 90000) / 100).toFixed(2)}`);

  for (const bad of [{ projectsResources_quantity: "0" }, { projectsResources_quantity: "1000" }, { projectsResources_quantity: "two" }, { projectsResources_dayRate: "-1" }, { projectsResources_dayRate: "x" }, { crewRoles_id: 999999999 }]) {
    const response = await api("/api/projects/resources/save.php", { ...booking, projectsResources_id: id, crewRoles_id: role, projectsResources_quantity: "2", ...bad });
    expect(response.json?.result, JSON.stringify(bad)).toBe(false);
  }
  await expectFinances(asA, a, project, staffPlus(base, 90000));

  // People: up to the number, from this business, and the price stays
  await ok(api("/api/projects/resources/people.php", { projectsResources_id: id, people: [a.users.full.id, a.users.limited.id] }), "assigning");
  expect(people(id)).toEqual([a.users.full.id, a.users.limited.id]);
  for (const bad of [[a.users.full.id, a.users.limited.id, a.users.deleted.id], [b.users.full.id], [999999999]]) {
    expect((await api("/api/projects/resources/people.php", { projectsResources_id: id, people: bad })).json?.result, JSON.stringify(bad)).toBe(false);
  }
  expect(people(id)).toEqual([a.users.full.id, a.users.limited.id]);
  // Saving the booking without people keeps them; fewer places than people is refused
  await ok(api("/api/projects/resources/save.php", { ...booking, projectsResources_id: id, crewRoles_id: role, projectsResources_quantity: "2", projectsResources_status: "confirmed" }), "keeping people");
  expect(people(id)).toEqual([a.users.full.id, a.users.limited.id]);
  expect((await api("/api/projects/resources/save.php", { ...booking, projectsResources_id: id, crewRoles_id: role, projectsResources_quantity: "1" })).json?.result).toBe(false);
  await expectFinances(asA, a, project, staffPlus(base, 90000));

  const page = (await asA.page(`/project/?id=${project}`)).body;
  expect(page).toContain('id="crewBookingsCard"');
  expect(page).toContain(`2&times; Lighting tech ${run}`);
  expect(page).toContain('class="crewFinanceRow');
  expect(page).toContain("2 &times; 3 &times; £150.00");

  // A clash through a person on another booking
  const other = await newProject(asA, a, a.users.full.id, DATES);
  const clash = await ok(api("/api/projects/resources/save.php", { ...booking, projects_id: other, crewRoles_id: role, projectsResources_quantity: "1", people: String(a.users.limited.id) }), "clashing");
  expect(clash.response.conflicts.filter((c: any) => c.projects_id === project)).toMatchObject([{ with: "person", projectsResources_id: id }]);
  await ok(api("/api/projects/resources/delete.php", { projectsResources_id: clash.response.projectsResources_id }), "removing the clash");

  // Duplicating keeps the role, number and rate, so the price comes along; the people only when asked
  const copy = (await ok(api("/api/projects/clone.php", { projects_id: project, projects_name: `Crew copy ${run}`, newStart: "2037-10-05 08:00", copyCrewPeople: 1, copyResources: 1 }), "duplicating")).response;
  const copied = dbQuery<{ id: number }>("SELECT projectsResources_id id FROM projectsResources WHERE projects_id = ? AND projectsResources_deleted = 0", [copy.projects_id]);
  expect(copied).toHaveLength(1);
  expect(people(copied[0].id)).toEqual([a.users.full.id, a.users.limited.id]);
  const copyFinances = await worked(asA, a, copy.projects_id);
  expect(copyFinances.staff).toBe(90000);
  await expectFinances(asA, a, copy.projects_id, copyFinances);

  // Removing it takes its price off
  await ok(api("/api/projects/resources/delete.php", { projectsResources_id: id }), "removing");
  await expectFinances(asA, a, project, base);

  // Another business's bookings are out of reach
  dbQuery("INSERT INTO projectsResources (projects_id, instances_id, resourceTypes_id, projectsResources_start, projectsResources_end) VALUES (?, ?, ?, '2037-01-01 09:00', '2037-01-01 10:00')", [b.projectId, b.instanceId, crewType(b)]);
  const bResource = dbQuery<{ id: number }>("SELECT MAX(projectsResources_id) id FROM projectsResources WHERE instances_id = ?", [b.instanceId])[0].id;
  expect((await api("/api/projects/resources/people.php", { projectsResources_id: bResource, people: [a.users.full.id] })).json?.result).toBe(false);
  expect(people(bResource)).toEqual([]);
  dbQuery("INSERT INTO crewRoles (instances_id, crewRoles_name, crewRoles_dayRate) VALUES (?, ?, 100)", [b.instanceId, `${b.marker} role`]);
  const bRole = dbQuery<{ id: number }>("SELECT MAX(crewRoles_id) id FROM crewRoles WHERE instances_id = ?", [b.instanceId])[0].id;
  expect((await api("/api/projects/resources/save.php", { ...booking, crewRoles_id: bRole })).json?.result).toBe(false);
  dbQuery("DELETE FROM projectsResources WHERE projectsResources_id = ?", [bResource]);
});

test("open places on crew bookings show on the dashboard", async ({ asA, tenants: { a } }) => {
  const api = call(asA, a);
  const role = (await ok(api("/api/crewRoles/save.php", { crewRoles_name: `Rigger ${run}`, crewRoles_dayRate: "220" }), "role")).response.crewRoles_id;
  const soon = new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
  const project = await newProject(asA, a, a.users.full.id, { start: `${soon} 08:00:00`, end: `${soon} 22:00:00` });
  dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [`Needs riggers ${run}`, project]);
  await ok(api("/api/projects/resources/save.php", { projects_id: project, resourceTypes_id: crewType(a), crewRoles_id: role, projectsResources_quantity: "3", people: String(a.users.full.id), projectsResources_start: `${soon} 09:00`, projectsResources_end: `${soon} 17:00` }), "booking");
  const html = (await asA.page("/")).body;
  const start = html.indexOf('id="riderList-crew"');
  expect(start).toBeGreaterThan(0);
  const end = html.indexOf('class="card riderList"', start + 10);
  const rider = html.slice(start, end < 0 ? html.indexOf('id="timelineCard"') : end);
  expect(rider).toContain(`Needs riggers ${run}`);
  expect(rider).toContain(`2× Rigger ${run}`);
  dbQuery("UPDATE projects SET projects_deleted = 1 WHERE projects_id = ?", [project]); // Keeps the dashboard's lists short for later runs
});

test("in the browser, crew is booked on the Crew tab and people are assigned to it", async ({ page, asA, tenants: { a, password } }) => {
  const api = call(asA, a);
  await ok(api("/api/crewRoles/save.php", { crewRoles_name: `Camera op ${run}`, crewRoles_dayRate: "320" }), "role");
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}`);
  await page.locator('a.nav-link[href="#crew-view"]').click();
  await page.locator("#bookCrewButton").click();
  await expect(page.locator("#resourceModal")).toBeVisible();
  // No role to start with. The rate follows the role until one is typed, which then wins
  await expect(page.locator("#resourceRole")).toHaveValue("");
  await expect(page.locator("#resourceDayRate")).toHaveValue("");
  await page.locator("#resourceRole").selectOption({ label: `Camera op ${run}` });
  await expect(page.locator("#resourceDayRate")).toHaveValue("320.00");
  await page.locator("#resourceDayRate").fill("400");
  await page.locator("#resourceRole").selectOption("");
  await page.locator("#resourceRole").selectOption({ label: `Camera op ${run}` });
  await expect(page.locator("#resourceDayRate")).toHaveValue("400");
  await page.locator("#resourceDayRate").fill("");
  await page.locator("#resourceRole").selectOption("");
  await page.locator("#resourceRole").selectOption({ label: `Camera op ${run}` });
  await expect(page.locator("#resourceDayRate")).toHaveValue("320.00");
  await page.locator("#resourceQuantity").fill("2");
  // A day of its own, so bookings left by earlier runs don't clash (a clash shows a message before the page reloads)
  const first = new Date(Date.UTC(2038, 0, 1) + (Math.floor(Date.now() / 1000) % 600) * 86400000).toISOString().slice(0, 10);
  const second = new Date(Date.parse(first) + 86400000).toISOString().slice(0, 10);
  await page.locator("#resourceStart").fill(`${first}T09:00`);
  await page.locator("#resourceEnd").fill(`${second}T18:00`);
  await expect(page.locator("#resourceCrewPrice")).toContainText("£1,280.00");
  await page.locator(`#resourcePersonu${a.users.full.id}`).check({ force: true });
  await page.locator("#resourceSave").click();
  await expect.poll(() => dbQuery<{ n: number }>("SELECT COUNT(*) n FROM projectsResources WHERE projects_id = ? AND projectsResources_deleted = 0", [project])[0].n).toBe(1);
  // A booking an earlier run left at the same time shows a clash first; the page reloads after it
  const clashOk = page.locator(".bootbox .btn-primary");
  if (await clashOk.waitFor({ state: "visible", timeout: 3000 }).then(() => true).catch(() => false)) await clashOk.click();
  const id = dbQuery<{ id: number }>("SELECT projectsResources_id id FROM projectsResources WHERE projects_id = ?", [project])[0].id;
  expect(people(id)).toEqual([a.users.full.id]);
  // 2 people x 2 days x 320.00
  const finances = await worked(asA, a, project);
  expect(finances.staff).toBe(128000);
  await expectFinances(asA, a, project, finances);

  // The reloaded page opens on the Crew tab again
  await expect(page.locator(".crewOpen")).toHaveText("1 still to assign", { timeout: 20000 });
  await page.locator(".crewAssignButton").click();
  await expect(page.locator("#crewPeopleModal")).toBeVisible();
  await page.locator(`#crewPeoplePersonu${a.users.limited.id}`).check({ force: true });
  await Promise.all([page.waitForEvent("domcontentloaded"), page.locator("#crewPeopleSave").click()]);
  await expect.poll(() => people(id)).toEqual([a.users.full.id, a.users.limited.id]);
  expect(errors).toEqual([]);
});

test("a dearer role leaves a booking's price, until its day rate is emptied", async ({ page, asA, tenants: { a, password } }) => {
  const api = call(asA, a);
  const role = (await ok(api("/api/crewRoles/save.php", { crewRoles_name: `Dearer ${run}`, crewRoles_dayRate: "320" }), "role")).response.crewRoles_id;
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const id = (await ok(api("/api/projects/resources/save.php", { projects_id: project, resourceTypes_id: crewType(a), crewRoles_id: role, projectsResources_start: "2037-09-07 09:00", projectsResources_end: "2037-09-07 18:00" }), "booking")).response.projectsResources_id;
  await ok(api("/api/crewRoles/save.php", { crewRoles_id: role, crewRoles_name: `Dearer ${run}`, crewRoles_dayRate: "999" }), "new rate");
  const booking = () => dbQuery<any>("SELECT projectsResources_title t, projectsResources_dayRate d FROM projectsResources WHERE projectsResources_id = ?", [id])[0];

  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}#crew-view`);
  const rate = page.locator("#resourceDayRate");
  // Saving reloads the page
  const save = () => Promise.all([page.waitForEvent("load"), page.locator("#resourceSave").click()]);
  await page.locator(".crewEditButton").click();
  await expect(rate).toHaveValue("320.00");
  await page.locator("#resourceTitle").fill("Camera 1");
  await save();
  expect(booking()).toEqual({ t: "Camera 1", d: 32000 });

  await page.locator(".crewEditButton").click();
  await rate.fill("");
  await expect(rate).toHaveAttribute("placeholder", "999.00");
  await save();
  expect(booking()).toEqual({ t: "Camera 1", d: 99900 });
});

test("people without an account are kept as external crew with their company, and fill crew bookings like users", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  const api = call(asA, a);
  const role = (await ok(api("/api/crewRoles/save.php", { crewRoles_name: `Follow spot ${run}`, crewRoles_dayRate: "150" }), "role")).response.crewRoles_id;
  const ext = (await ok(api("/api/crewExternal/save.php", { crewExternal_name1: "Kim", crewExternal_name2: `Freelance ${run}`, crewExternal_company: `Rent-a-Crew ${run}`, crewExternal_phone: "+49 170 1234567", crewExternal_email: "kim@example.com" }), "adding")).response.crewExternal_id;
  expect(dbQuery<Record<string, any>>("SELECT * FROM crewExternal WHERE crewExternal_id = ?", [ext])[0]).toMatchObject({ instances_id: a.instanceId, crewExternal_company: `Rent-a-Crew ${run}`, crewExternal_deleted: 0 });
  for (const bad of [{ crewExternal_name1: "" }, { crewExternal_email: "not an email" }, { crewExternal_phone: "call me<script>" }, { crewExternal_company: "x".repeat(101) }]) {
    expect((await api("/api/crewExternal/save.php", { crewExternal_name1: "Valid", ...bad })).json?.result, JSON.stringify(bad).slice(0, 50)).toBe(false);
  }
  // A user's company, set on their own account page
  await ok(asA.api("/api/account/basicDetails.php", { formData: [
    { name: "users_userid", value: String(a.users.full.id) }, { name: "users_username", value: dbQuery<{ u: string }>("SELECT users_username u FROM users WHERE users_userid = ?", [a.users.full.id])[0].u },
    { name: "users_name1", value: "Full" }, { name: "users_name2", value: dbQuery<{ n: string }>("SELECT users_name2 n FROM users WHERE users_userid = ?", [a.users.full.id])[0].n },
    { name: "users_email", value: a.users.full.email }, { name: "users_company", value: `H&B ${run}` },
  ] }), "company");
  expect(dbQuery<{ c: string }>("SELECT users_company c FROM users WHERE users_userid = ?", [a.users.full.id])[0].c).toBe(`H&B ${run}`);

  const project = await newProject(asA, a, a.users.full.id, DATES);
  const booking = (await ok(api("/api/projects/resources/save.php", { projects_id: project, resourceTypes_id: crewType(a), crewRoles_id: role, projectsResources_quantity: "2", people: `u${a.users.full.id},e${ext}`, projectsResources_start: "2037-09-08 10:00", projectsResources_end: "2037-09-08 23:00" }), "booking")).response.projectsResources_id;
  expect(people(booking)).toEqual([a.users.full.id]);
  expect(externals(booking)).toEqual([ext]);
  const page = (await asA.page(`/project/?id=${project}`)).body;
  expect(page).toContain(`Freelance ${run}`);
  expect(page).toContain(`&middot; Rent-a-Crew ${run}`);
  expect(page).toContain(`&middot; H&amp;B ${run}`);
  expect(page).toContain(`value="e${ext}"`);

  // A clash through the external person
  const other = await newProject(asA, a, a.users.full.id, DATES);
  const clash = await ok(api("/api/projects/resources/save.php", { projects_id: other, resourceTypes_id: crewType(a), crewRoles_id: role, people: [`e${ext}`], projectsResources_start: "2037-09-08 20:00", projectsResources_end: "2037-09-09 02:00" }), "clash");
  expect(clash.response.conflicts.filter((c: any) => c.projects_id === project)).toMatchObject([{ with: "person", who: `Kim Freelance ${run}` }]);

  // Duplicating keeps them; removing them from the external crew keeps them on bookings but out of new ones
  const copy = (await ok(api("/api/projects/clone.php", { projects_id: project, projects_name: `Ext copy ${run}`, newStart: "2037-11-02 08:00", copyCrewPeople: 1, copyResources: 1 }), "duplicating")).response;
  const copied = dbQuery<{ id: number }>("SELECT projectsResources_id id FROM projectsResources WHERE projects_id = ? AND projectsResources_deleted = 0", [copy.projects_id])[0].id;
  expect(externals(copied)).toEqual([ext]);
  await ok(api("/api/crewExternal/delete.php", { crewExternal_id: ext }), "removing");
  expect(externals(booking)).toEqual([ext]);
  expect((await api("/api/projects/resources/people.php", { projectsResources_id: clash.response.projectsResources_id, people: [`e${ext}`] })).json?.result).toBe(false);
  await ok(api("/api/projects/resources/save.php", { projects_id: project, projectsResources_id: booking, resourceTypes_id: crewType(a), crewRoles_id: role, projectsResources_quantity: "2", projectsResources_start: "2037-09-08 10:00", projectsResources_end: "2037-09-08 23:00" }), "re-saving drops the removed person");
  expect(externals(booking)).toEqual([]);
  expect(people(booking)).toEqual([a.users.full.id]);

  // Another business's external crew, and the permission
  dbQuery("INSERT INTO crewExternal (instances_id, crewExternal_name1, crewExternal_company) VALUES (?, ?, 'B Co')", [b.instanceId, `${b.marker} freelancer`]);
  const bExt = dbQuery<{ id: number }>("SELECT MAX(crewExternal_id) id FROM crewExternal WHERE instances_id = ?", [b.instanceId])[0].id;
  expect((await api("/api/projects/resources/people.php", { projectsResources_id: booking, people: [`e${bExt}`] })).json?.result).toBe(false);
  expect((await api("/api/crewExternal/save.php", { crewExternal_id: bExt, crewExternal_name1: "Taken" })).json?.result).toBe(false);
  expect((await api("/api/crewExternal/delete.php", { crewExternal_id: bExt })).json?.result).toBe(false);
  expect(dbQuery<Record<string, any>>("SELECT crewExternal_name1 n, crewExternal_deleted d FROM crewExternal WHERE crewExternal_id = ?", [bExt])[0]).toEqual({ n: `${b.marker} freelancer`, d: 0 });
  expect((await asA.page("/instances/externalCrew.php")).body).not.toContain(b.marker);
  expect((await call(asLimitedA, a)("/api/crewExternal/save.php", { crewExternal_name1: "Nope" })).json?.result).toBe(false);
  expect((await asLimitedA.page("/instances/externalCrew.php")).body).toContain("Oops! Page not found.");
  dbQuery("UPDATE users SET users_company = NULL WHERE users_userid = ?", [a.users.full.id]);
});

test("in the browser, someone without an account is added from the Crew tab and assigned", async ({ page, asA, tenants: { a, password } }) => {
  const api = call(asA, a);
  const role = (await ok(api("/api/crewRoles/save.php", { crewRoles_name: `Rigger ${run}`, crewRoles_dayRate: "200" }), "role")).response.crewRoles_id;
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const first = new Date(Date.UTC(2039, 0, 1) + (Math.floor(Date.now() / 1000) % 600) * 86400000).toISOString().slice(0, 10);
  const booking = (await ok(api("/api/projects/resources/save.php", { projects_id: project, resourceTypes_id: crewType(a), crewRoles_id: role, projectsResources_quantity: "2", projectsResources_start: `${first} 09:00`, projectsResources_end: `${first} 18:00` }), "booking")).response.projectsResources_id;
  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}`);
  await page.locator('a.nav-link[href="#crew-view"]').click();
  await page.locator(".crewAssignButton").click();
  await page.locator("#crewExternalToggle").click();
  await page.locator("#crewExternalName1").fill("Sam");
  await page.locator("#crewExternalName2").fill(`Hire ${run}`);
  await page.locator("#crewExternalCompany").fill(`Stage Hands Ltd ${run}`);
  await page.locator("#crewExternalAdd").click();
  await expect(page.locator("#crewPeopleModal")).toContainText(`Stage Hands Ltd ${run}`);
  const findExt = () => dbQuery<{ id: number }>("SELECT crewExternal_id id FROM crewExternal WHERE crewExternal_name2 = ?", [`Hire ${run}`])[0]?.id ?? 0;
  await expect.poll(findExt).toBeGreaterThan(0);
  const ext = findExt();
  await expect(page.locator(`#crewPeoplePersone${ext}`)).toBeChecked();
  await Promise.all([page.waitForEvent("domcontentloaded"), page.locator("#crewPeopleSave").click()]);
  await expect.poll(() => externals(booking)).toEqual([ext]);
  await page.locator('a.nav-link[href="#crew-view"]').click();
  await expect(page.locator(".crewPerson")).toContainText(`Sam Hire ${run}`);
  expect(errors).toEqual([]);
});

test("booking a vehicle can book a vacant driver in the vehicle's driver role at the same times", async ({ asA, tenants: { a, b } }) => {
  const api = call(asA, a);
  const role = (await ok(api("/api/crewRoles/save.php", { crewRoles_name: `Driver C1 ${run}`, crewRoles_dayRate: "180" }), "role")).response.crewRoles_id;
  const vehicle = (await ok(api("/api/vehicles/save.php", { vehicles_name: `Truck ${run}`, crewRoles_id: role }), "vehicle")).response.vehicles_id;
  expect(dbQuery<{ r: number }>("SELECT crewRoles_id r FROM vehicles WHERE vehicles_id = ?", [vehicle])[0].r).toBe(role);
  // Saving the vehicle without the field keeps its driver role; an empty one clears it; another business's is refused
  await ok(api("/api/vehicles/save.php", { vehicles_id: vehicle, vehicles_name: `Truck ${run}` }), "keeping");
  expect(dbQuery<{ r: number }>("SELECT crewRoles_id r FROM vehicles WHERE vehicles_id = ?", [vehicle])[0].r).toBe(role);
  dbQuery("INSERT INTO crewRoles (instances_id, crewRoles_name, crewRoles_dayRate) VALUES (?, ?, 100)", [b.instanceId, `${b.marker} driver`]);
  const bRole = dbQuery<{ id: number }>("SELECT MAX(crewRoles_id) id FROM crewRoles WHERE instances_id = ?", [b.instanceId])[0].id;
  expect((await api("/api/vehicles/save.php", { vehicles_id: vehicle, vehicles_name: `Truck ${run}`, crewRoles_id: bRole })).json?.result).toBe(false);
  expect((await asA.page("/vehicles.php")).body).toContain(`Driver: Driver C1 ${run}`);

  const vehicleType = dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'vehicle' AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank LIMIT 1", [a.instanceId])[0].id;
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const base = await worked(asA, a, project);
  const booking = { projects_id: project, resourceTypes_id: vehicleType, vehicles_id: vehicle, locations_id: a.locationId, projectsResources_start: "2037-09-07 07:00", projectsResources_end: "2037-09-08 19:00" };
  const saved = (await ok(api("/api/projects/resources/save.php", { ...booking, bookDriver: 1 }), "booking with a driver")).response;
  expect(saved.driverResourceId).toBeGreaterThan(0);
  const driver = dbQuery<Record<string, any>>("SELECT * FROM projectsResources WHERE projectsResources_id = ?", [saved.driverResourceId])[0];
  expect(driver).toMatchObject({ projects_id: project, crewRoles_id: role, projectsResources_quantity: 1, projectsResources_dayRate: 18000, vehicles_id: null, locations_id: a.locationId, projectsResources_title: `Driver: Truck ${run}`, projectsResources_status: "planned" });
  expect(String(driver.projectsResources_start).slice(0, 16)).toBe("2037-09-07 07:00");
  expect(String(driver.projectsResources_end).slice(0, 16)).toBe("2037-09-08 19:00");
  expect(people(saved.driverResourceId)).toEqual([]);
  expect(externals(saved.driverResourceId)).toEqual([]);
  // 1 x 2 days x 180.00 in the staff costs
  await expectFinances(asA, a, project, staffPlus(base, 36000));

  // Without the tick, when editing, or for a vehicle without a driver role: no driver
  const before = dbQuery<{ n: number }>("SELECT COUNT(*) n FROM projectsResources WHERE projects_id = ?", [project])[0].n;
  expect((await ok(api("/api/projects/resources/save.php", booking), "without")).response.driverResourceId).toBeNull();
  expect((await ok(api("/api/projects/resources/save.php", { ...booking, projectsResources_id: saved.projectsResources_id, bookDriver: 1 }), "editing")).response.driverResourceId).toBeNull();
  await ok(api("/api/vehicles/save.php", { vehicles_id: vehicle, vehicles_name: `Truck ${run}`, crewRoles_id: "" }), "clearing");
  const skipped = (await ok(api("/api/projects/resources/save.php", { ...booking, bookDriver: 1 }), "no driver role")).response;
  expect(skipped.driverResourceId).toBeNull();
  expect(skipped.driverSkipped).toContain("no driver role");
  expect(dbQuery<{ n: number }>("SELECT COUNT(*) n FROM projectsResources WHERE projects_id = ?", [project])[0].n).toBe(before + 2);
  await expectFinances(asA, a, project, staffPlus(base, 36000));
});
