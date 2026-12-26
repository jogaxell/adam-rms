import { newProject } from "../projects";
import { dbQuery, expect, formData, test, type Session, type Tenant } from "../tenants";

/**
 * A crew vacancy counts the places it has filled. Places are filled by applying to a first-come-first-served
 * vacancy or by having an application accepted, and are given back when that crew member is removed (issue #523).
 */

const DATES = { start: "2036-08-01 09:00:00", end: "2036-08-02 18:00:00" };

async function newVacancy(session: Session, t: Tenant, firstComeFirstServed: boolean) {
  const project = await newProject(session, t, t.users.full.id, DATES);
  const name = `Vacancy ${project}`;
  dbQuery(
    `INSERT INTO projectsVacantRoles (projects_id, projectsVacantRoles_name, projectsVacantRoles_description, projectsVacantRoles_deleted,
       projectsVacantRoles_open, projectsVacantRoles_showPublic, projectsVacantRoles_added, projectsVacantRoles_slots, projectsVacantRoles_slotsFilled,
       projectsVacantRoles_firstComeFirstServed, projectsVacantRoles_fileUploads, projectsVacantRoles_collectPhone, projectsVacantRoles_privateToPM)
     VALUES (?, ?, 'Made by e2e', 0, 1, 0, '2024-01-01 00:00:00', 5, 0, ?, 0, 0, 0)`,
    [project, name, firstComeFirstServed ? 1 : 0],
  );
  const [{ id }] = dbQuery<{ id: number }>("SELECT projectsVacantRoles_id id FROM projectsVacantRoles WHERE projects_id = ?", [project]);
  return { project, id, name };
}

function slotsFilled(vacancyId: number) {
  return dbQuery<{ filled: number }>("SELECT projectsVacantRoles_slotsFilled filled FROM projectsVacantRoles WHERE projectsVacantRoles_id = ?", [vacancyId])[0].filled;
}

function crewOn(projectId: number) {
  return dbQuery<{ id: number; user: number; role: string }>(
    "SELECT crewAssignments_id id, users_userid user, crewAssignments_role role FROM crewAssignments WHERE projects_id = ? AND crewAssignments_deleted = 0",
    [projectId],
  );
}

function application(vacancyId: number) {
  return dbQuery<{ id: number; status: number }>(
    "SELECT projectsVacantRolesApplications_id id, projectsVacantRolesApplications_status status FROM projectsVacantRolesApplications WHERE projectsVacantRoles_id = ?",
    [vacancyId],
  )[0];
}

const apply = (session: Session, t: Tenant, vacancyId: number) =>
  session.api("/api/projects/crew/crewRoles/apply.php", { instances_id: t.instanceId, formData: formData({ projectsVacantRoles_id: vacancyId }) });
const unassign = (session: Session, t: Tenant, crewAssignmentId: number) =>
  session.api("/api/projects/crew/unassign.php", { instances_id: t.instanceId, crewAssignments_id: crewAssignmentId });

test("removing a crew member who took a first-come-first-served place gives the place back", async ({ asA, tenants: { a } }) => {
  const vacancy = await newVacancy(asA, a, true);
  expect((await apply(asA, a, vacancy.id)).json).toMatchObject({ result: true });
  expect(slotsFilled(vacancy.id)).toBe(1);
  const [crew] = crewOn(vacancy.project);
  expect(crew).toMatchObject({ user: a.users.full.id, role: vacancy.name });

  expect((await unassign(asA, a, crew.id)).json).toMatchObject({ result: true });
  expect(crewOn(vacancy.project)).toEqual([]);
  expect(slotsFilled(vacancy.id)).toBe(0);
  // Their application no longer counts as successful, so it can't give the place back twice
  expect(application(vacancy.id).status).toBe(2);
});

test("accepting an application fills a place, and removing that crew member gives it back", async ({ asA, tenants: { a } }) => {
  const vacancy = await newVacancy(asA, a, false);
  expect((await apply(asA, a, vacancy.id)).json).toMatchObject({ result: true });
  expect(slotsFilled(vacancy.id)).toBe(0);
  expect(crewOn(vacancy.project)).toEqual([]);

  const accepted = await asA.api("/api/projects/crew/crewRoles/accept.php", { instances_id: a.instanceId, projectsVacantRolesApplications_id: application(vacancy.id).id });
  expect(accepted.json).toMatchObject({ result: true });
  expect(application(vacancy.id).status).toBe(1);
  expect(slotsFilled(vacancy.id)).toBe(1);
  const [crew] = crewOn(vacancy.project);
  expect(crew).toMatchObject({ user: a.users.full.id, role: vacancy.name });

  expect((await unassign(asA, a, crew.id)).json).toMatchObject({ result: true });
  expect(slotsFilled(vacancy.id)).toBe(0);
});

test("removing crew who weren't recruited through a vacancy leaves its places alone", async ({ asA, tenants: { a } }) => {
  const vacancy = await newVacancy(asA, a, true);
  expect((await apply(asA, a, vacancy.id)).json).toMatchObject({ result: true });
  // Someone else, added by hand to a role with the vacancy's name
  dbQuery("INSERT INTO crewAssignments (projects_id, users_userid, crewAssignments_role, crewAssignments_deleted, crewAssignments_rank) VALUES (?, ?, ?, 0, 99)",
    [vacancy.project, a.users.limited.id, vacancy.name]);
  const byHand = crewOn(vacancy.project).find((crew) => crew.user === a.users.limited.id)!;

  expect((await unassign(asA, a, byHand.id)).json).toMatchObject({ result: true });
  expect(slotsFilled(vacancy.id)).toBe(1);
  expect(application(vacancy.id).status).toBe(1);
});

test("removing a recruited crew member gives the place back even after their role and the vacancy are renamed", async ({ asA, tenants: { a } }) => {
  const vacancy = await newVacancy(asA, a, true);
  expect((await apply(asA, a, vacancy.id)).json).toMatchObject({ result: true });
  const [crew] = crewOn(vacancy.project);
  expect((await asA.api("/api/projects/crew/edit.php", { instances_id: a.instanceId, crewAssignments_id: crew.id, crewAssignments_role: "Renamed role" })).json).toMatchObject({ result: true });
  dbQuery("UPDATE projectsVacantRoles SET projectsVacantRoles_name = 'Renamed vacancy' WHERE projectsVacantRoles_id = ?", [vacancy.id]);

  expect((await unassign(asA, a, crew.id)).json).toMatchObject({ result: true });
  expect(slotsFilled(vacancy.id)).toBe(0);
  expect(application(vacancy.id).status).toBe(2);
});

test("an application can only be decided once, so accepting it again doesn't fill a second place", async ({ asA, tenants: { a } }) => {
  const vacancy = await newVacancy(asA, a, false);
  expect((await apply(asA, a, vacancy.id)).json).toMatchObject({ result: true });
  const accept = () => asA.api("/api/projects/crew/crewRoles/accept.php", { instances_id: a.instanceId, projectsVacantRolesApplications_id: application(vacancy.id).id });
  expect((await accept()).json).toMatchObject({ result: true });
  expect((await accept()).json).toMatchObject({ result: false });
  expect(slotsFilled(vacancy.id)).toBe(1);
  expect(crewOn(vacancy.project)).toHaveLength(1);

  // Nor can it be rejected now, which would leave the crew member in place with no way to give the place back
  const rejected = await asA.api("/api/projects/crew/crewRoles/reject.php", { instances_id: a.instanceId, projectsVacantRolesApplications_id: application(vacancy.id).id, message: "e2e" });
  expect(rejected.json).toMatchObject({ result: false });
  expect(application(vacancy.id).status).toBe(1);
});

const vacancyRow = (id: number) =>
  dbQuery<{ resource: number | null; filled: number }>("SELECT projectsResources_id resource, projectsVacantRoles_slotsFilled filled FROM projectsVacantRoles WHERE projectsVacantRoles_id = ?", [id])[0];
const peopleOn = (resource: number) => dbQuery<{ u: number }>("SELECT users_userid u FROM projectsResourcesPeople WHERE projectsResources_id = ? ORDER BY users_userid", [resource]).map((r) => r.u);
const periodOn = async (session: Session, t: Tenant, project: number) =>
  (await session.api("/api/projects/crewmail/periods.php", { instances_id: t.instanceId, projects_id: project, periods: [{ id: "", name: "Load-in", start: "2036-08-01 09:00", end: "2036-08-01 13:00" }] })).json.response.periods[0].projectsPeriods_id as number;
const crewBooking = async (session: Session, t: Tenant, project: number, period: number, quantity: number) => {
  const type = dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank, resourceTypes_id LIMIT 1", [t.instanceId])[0].id;
  const saved = (await session.api("/api/projects/resources/save.php", { instances_id: t.instanceId, projects_id: project, resourceTypes_id: type, projectsPeriods_id: period, projectsResources_quantity: quantity })).json;
  expect(saved.result).toBe(true);
  return saved.response.projectsResources_id as number;
};
const saveVacancy = (session: Session, t: Tenant, values: Record<string, string | number>) =>
  session.api("/api/projects/crew/crewRoles/edit.php", { instances_id: t.instanceId, formData: formData(values) });

test("a vacancy for a crew booking books the accepted people onto it, closes when full and reopens when they are removed", async ({ asA, tenants: { a, b } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const booking = await crewBooking(asA, a, project, await periodOn(asA, a, project), 2);
  const tab = (await asA.page(`/project/?id=${project}`)).body;
  expect(tab).toContain(`vacantCrew.php?id=${project}&booking=${booking}`);
  const name = `Find crew ${project}`;
  // Only this job's own bookings can be chosen
  const other = await newProject(asA, a, a.users.full.id, DATES);
  expect((await saveVacancy(asA, a, { projects_id: other, projectsVacantRoles_id: "NEW", projectsVacantRoles_name: name, projectsVacantRoles_slots: 2, projectsVacantRoles_open: "on", projectsVacantRoles_deadline: "", bookInto: `r${booking}` })).json.result).toBe(false);
  expect((await saveVacancy(asA, a, { projects_id: project, projectsVacantRoles_id: "NEW", projectsVacantRoles_name: name, projectsVacantRoles_slots: 2, projectsVacantRoles_open: "on", projectsVacantRoles_deadline: "", bookInto: `r${booking}` })).json.result).toBe(true);
  const id = dbQuery<{ id: number }>("SELECT projectsVacantRoles_id id FROM projectsVacantRoles WHERE projects_id = ?", [project])[0].id;
  const list = (await asA.page("/project/crew/vacancies.php")).body;
  expect(list).toContain(name);
  expect(list).toContain("0 of 2 filled");
  expect(list).toContain("Load-in");

  // An applicant can't decide their own application
  expect((await asA.api("/api/projects/crew/crewRoles/apply.php", { instances_id: a.instanceId, formData: formData({ projectsVacantRoles_id: id, projectsVacantRolesApplications_status: 1 }) })).json.result).toBe(true);
  expect(application(id).status).toBe(0);
  dbQuery("INSERT INTO projectsVacantRolesApplications (projectsVacantRoles_id, users_userid, projectsVacantRolesApplications_submitted) VALUES (?, ?, NOW())", [id, a.users.limited.id]);
  const applications = dbQuery<{ id: number }>("SELECT projectsVacantRolesApplications_id id FROM projectsVacantRolesApplications WHERE projectsVacantRoles_id = ? ORDER BY projectsVacantRolesApplications_id", [id]);
  expect((await asA.page(`/project/crew/vacancies.php?show=mine`)).body).toContain("Waiting for a decision");
  for (const app of applications) {
    expect((await asA.api("/api/projects/crew/crewRoles/accept.php", { instances_id: a.instanceId, projectsVacantRolesApplications_id: app.id })).json.result).toBe(true);
  }
  expect(vacancyRow(id)).toEqual({ resource: booking, filled: 2 });
  expect(peopleOn(booking)).toEqual([a.users.full.id, a.users.limited.id].sort((x, y) => x - y));
  expect(crewOn(project)).toEqual([]);
  expect((await asA.page("/project/crew/vacancies.php")).body).not.toContain(name);
  expect((await asA.page(`/project/crew/vacancy.php?id=${id}`)).body).toContain("All places filled");
  expect((await asA.page(`/project/crew/vacancies.php?show=mine&from=2036-08-01`)).body).toContain(name);
  expect((await asA.page(`/project/crew/vacancies.php?show=mine&from=2036-08-03`)).body).not.toContain(`<b>${name}</b>`); // Still among the filter's roles

  expect((await asA.api("/api/projects/resources/people.php", { instances_id: a.instanceId, projectsResources_id: booking, people: [String(a.users.full.id)] })).json.result).toBe(true);
  expect(vacancyRow(id).filled).toBe(1);
  expect(dbQuery<{ status: number }>("SELECT projectsVacantRolesApplications_status status FROM projectsVacantRolesApplications WHERE projectsVacantRolesApplications_id = ?", [applications[1].id])[0].status).toBe(2);
  // Another business sees none of it
  expect((await asA.page(`/project/crew/vacancy.php?id=${b.vacantRoleId}`)).body).toContain("Oops! Page not found.");
});

test("a first-come-first-served vacancy for a period makes its crew booking with the first person", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const period = await periodOn(asA, a, project);
  const name = `Period crew ${project}`;
  expect((await saveVacancy(asA, a, { projects_id: project, projectsVacantRoles_id: "NEW", projectsVacantRoles_name: name, projectsVacantRoles_slots: 3, projectsVacantRoles_open: "on", projectsVacantRoles_firstComeFirstServed: "on", projectsVacantRoles_deadline: "", bookInto: `p${period}` })).json.result).toBe(true);
  const id = dbQuery<{ id: number }>("SELECT projectsVacantRoles_id id FROM projectsVacantRoles WHERE projects_id = ?", [project])[0].id;
  expect((await apply(asA, a, id)).json.result).toBe(true);
  const { resource, filled } = vacancyRow(id);
  expect(filled).toBe(1);
  expect(peopleOn(resource!)).toEqual([a.users.full.id]);
  expect(dbQuery("SELECT projectsResources_title title, projectsResources_quantity quantity, (SELECT projectsPeriods_id FROM projectsResourcesPeriods WHERE projectsResourcesPeriods.projectsResources_id = projectsResources.projectsResources_id) period, projectsResources_start s FROM projectsResources WHERE projectsResources_id = ?", [resource])[0])
    .toEqual({ title: name, quantity: 3, period, s: "2036-08-01 09:00:00" });
});

test("with crew applications switched off, vacancies still show but nobody can apply", async ({ asA, tenants: { a } }) => {
  const vacancy = await newVacancy(asA, a, false);
  expect((await apply(asA, a, vacancy.id)).json.result).toBe(true);
  const modules = (on: number) => asA.api("/api/instances/modules.php", { instances_id: a.instanceId, modules: { crewApplications: on } } as any);
  try {
    expect((await modules(0)).json.response.modules).toMatchObject({ crewApplications: false, crew: true });
    const list = (await asA.page("/project/crew/vacancies.php")).body;
    expect(list).toContain(vacancy.name);
    expect(list).toContain("0 of 5 filled");
    expect(list).not.toContain("My applications");
    expect(list).not.toContain(">Apply</a>");
    const detail = (await asA.page(`/project/crew/vacancy.php?id=${vacancy.id}`)).body;
    expect(detail).toContain(vacancy.name);
    expect(detail).not.toContain('class="applyForm"');
    expect((await asA.page(`/project/?id=${vacancy.project}`)).body).toContain(vacancy.name);
    const manage = (await asA.page(`/project/crew/vacantCrew.php?id=${vacancy.project}`)).body;
    expect(manage).toContain(vacancy.name);
    expect(manage).not.toContain("Collect Phone Numbers");
    expect(manage).not.toContain("acceptButton mr-1");
    expect((await asA.page(`/project/crew/applications.php?id=${vacancy.id}`)).body).toContain("Oops! Page not found.");
    expect((await apply(asA, a, vacancy.id)).json.result).toBe(false);
    expect((await asA.api("/api/projects/crew/crewRoles/accept.php", { instances_id: a.instanceId, projectsVacantRolesApplications_id: application(vacancy.id).id })).json.result).toBe(false);
    // Editing a vacancy meanwhile keeps its application settings
    dbQuery("UPDATE projectsVacantRoles SET projectsVacantRoles_fileUploads = 1, projectsVacantRoles_questions = '[]' WHERE projectsVacantRoles_id = ?", [vacancy.id]);
    expect((await saveVacancy(asA, a, { projects_id: vacancy.project, projectsVacantRoles_id: vacancy.id, projectsVacantRoles_name: vacancy.name, projectsVacantRoles_slots: 4, projectsVacantRoles_open: "on", projectsVacantRoles_deadline: "" })).json.result).toBe(true);
    expect(dbQuery("SELECT projectsVacantRoles_slots slots, projectsVacantRoles_fileUploads files FROM projectsVacantRoles WHERE projectsVacantRoles_id = ?", [vacancy.id])[0]).toEqual({ slots: 4, files: 1 });
  } finally {
    dbQuery("UPDATE instances SET instances_modules = NULL WHERE instances_id = ?", [a.instanceId]);
  }
  expect((await asA.page(`/project/crew/vacancy.php?id=${vacancy.id}`)).body).toContain("already applied");
});

test("only the project manager decides the applications of a vacancy that is for the manager", async ({ asA, tenants: { a } }) => {
  const vacancy = await newVacancy(asA, a, false);
  expect((await apply(asA, a, vacancy.id)).json.result).toBe(true);
  const decide = (action: "accept" | "reject") =>
    asA.api(`/api/projects/crew/crewRoles/${action}.php`, { instances_id: a.instanceId, projectsVacantRolesApplications_id: application(vacancy.id).id });
  const manager = (user: number) => dbQuery("UPDATE projects SET projects_manager = ? WHERE projects_id = ?", [user, vacancy.project]);
  dbQuery("UPDATE projectsVacantRoles SET projectsVacantRoles_privateToPM = 1 WHERE projectsVacantRoles_id = ?", [vacancy.id]);

  // Has the recruitment permission, but someone else manages the job
  manager(a.users.limited.id);
  for (const action of ["accept", "reject"] as const) {
    expect((await decide(action)).json, action).toMatchObject({ result: false, error: { code: "AUTH-ERROR" } });
  }
  expect(application(vacancy.id).status).toBe(0);
  expect(crewOn(vacancy.project)).toEqual([]);
  expect(slotsFilled(vacancy.id)).toBe(0);

  manager(a.users.full.id);
  expect((await decide("accept")).json.result).toBe(true);
  expect(application(vacancy.id).status).toBe(1);
  expect(slotsFilled(vacancy.id)).toBe(1);
  // And rejecting, for another application
  const other = await newVacancy(asA, a, false);
  dbQuery("UPDATE projectsVacantRoles SET projectsVacantRoles_privateToPM = 1 WHERE projectsVacantRoles_id = ?", [other.id]);
  expect((await apply(asA, a, other.id)).json.result).toBe(true);
  expect((await asA.api("/api/projects/crew/crewRoles/reject.php", { instances_id: a.instanceId, projectsVacantRolesApplications_id: application(other.id).id })).json.result).toBe(true);
  expect(application(other.id).status).toBe(2);
});
