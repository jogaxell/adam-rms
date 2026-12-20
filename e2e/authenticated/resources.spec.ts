import { dbQuery, expect, test, type Session, type Tenant } from "../tenants";

/**
 * Resource management (fork), like easyjob: a project's resources each have their own start and end, booked
 * from the business's resource types (presets it can add to). A person or vehicle booked twice at overlapping
 * times is saved but flagged; duplicating a project moves its resources with its dates.
 */

const run = Date.now().toString(36).toUpperCase();
const call = (session: Session, t: Tenant) => (endpoint: string, params: Parameters<Session["api"]>[1]) => session.api(endpoint, { instances_id: t.instanceId, ...params });
async function ok(response: Promise<{ json: any }>, what: string) {
  const json = (await response).json;
  expect(json, what).toMatchObject({ result: true });
  return json;
}
// A business made after the migration gets the default types when first used (bCMS::resourceTypes); a seeded
// one may not have been used yet, so this does the same
function typeOf(t: Tenant, kind: string) {
  if (dbQuery<{ n: number }>("SELECT COUNT(*) n FROM resourceTypes WHERE instances_id = ?", [t.instanceId])[0].n == 0) {
    [["Crew", "crew"], ["Vehicle", "vehicle"], ["Appointment", "appointment"], ["Material delivery", "delivery"], ["Pick-up", "delivery"]].forEach(([name, k], rank) =>
      dbQuery("INSERT INTO resourceTypes (instances_id, resourceTypes_name, resourceTypes_kind, resourceTypes_rank) VALUES (?, ?, ?, ?)", [t.instanceId, name, k, rank]));
  }
  return firstType(t, kind);
}
const firstType = (t: Tenant, kind: string) => dbQuery<{ id: number }>(
  "SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = ? AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank, resourceTypes_id LIMIT 1", [t.instanceId, kind],
)[0]?.id;
const resource = (id: number) => dbQuery<Record<string, any>>("SELECT * FROM projectsResources WHERE projectsResources_id = ?", [id])[0];
// Who fills a booking (crew roles, fork): people are in projectsResourcesPeople
const people = (id: number) => dbQuery<{ u: number }>("SELECT users_userid u FROM projectsResourcesPeople WHERE projectsResources_id = ? ORDER BY projectsResourcesPeople_id", [id]).map((r) => r.u);

test("every business has the default resource types, and can add, change, order and delete its own", async ({ asA, tenants: { a } }) => {
  const api = call(asA, a);
  for (const kind of ["crew", "vehicle", "appointment", "delivery"]) expect(typeOf(a, kind), kind).toBeTruthy();
  const page = (await asA.page("/instances/resourceTypes.php")).body;
  expect(page).toContain("Material delivery");

  const id: number = (await ok(api("/api/resourceTypes/save.php", { resourceTypes_name: `Rigging ${run}`, resourceTypes_kind: "crew", resourceTypes_icon: "fas fa-hard-hat", resourceTypes_colour: "#FF8800", resourceTypes_defaultMinutes: "240" }), "adding")).response.resourceTypes_id;
  const row = () => dbQuery<Record<string, any>>("SELECT * FROM resourceTypes WHERE resourceTypes_id = ?", [id])[0];
  expect(row()).toMatchObject({ instances_id: a.instanceId, resourceTypes_kind: "crew", resourceTypes_colour: "#ff8800", resourceTypes_defaultMinutes: 240 });

  for (const bad of [{ resourceTypes_name: "" }, { resourceTypes_kind: "spaceship" }, { resourceTypes_icon: "x onerror=alert(1)" }, { resourceTypes_colour: "red" }, { resourceTypes_defaultMinutes: "1" }, { resourceTypes_defaultMinutes: "-60" }]) {
    const response = await api("/api/resourceTypes/save.php", { resourceTypes_name: "Bad", resourceTypes_kind: "other", ...bad });
    expect(response.json?.result, JSON.stringify(bad)).toBe(false);
  }

  await ok(api("/api/resourceTypes/save.php", { resourceTypes_id: id, resourceTypes_name: `Rigging crew ${run}`, resourceTypes_kind: "crew", resourceTypes_defaultMinutes: "300" }), "editing");
  expect(row()).toMatchObject({ resourceTypes_name: `Rigging crew ${run}`, resourceTypes_defaultMinutes: 300 });

  const order = dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank, resourceTypes_id", [a.instanceId]).map((r) => r.id);
  const moved = [id, ...order.filter((x) => x !== id)];
  await ok(api("/api/resourceTypes/sort.php", { order: moved }), "ordering");
  expect(dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank, resourceTypes_id", [a.instanceId]).map((r) => r.id)).toEqual(moved);
  await ok(api("/api/resourceTypes/sort.php", { order }), "ordering back");

  await ok(api("/api/resourceTypes/delete.php", { resourceTypes_id: id }), "deleting");
  expect(row().resourceTypes_deleted).toBe(1);
  expect((await asA.page("/instances/resourceTypes.php")).body).not.toContain(`Rigging crew ${run}`);
});

test("resources are booked on a project with their own times, clashes are flagged, and they move with a duplicate", async ({ asA, tenants: { a } }) => {
  const api = call(asA, a);
  const crew = typeOf(a, "crew");
  const vehicleType = typeOf(a, "vehicle");
  const appointment = typeOf(a, "appointment");
  const newProject = async (name: string, start: string) => {
    const id: number = (await ok(api("/api/projects/new.php", { projects_name: `${name} ${run}`, projects_manager: a.users.full.id, projectsType_id: a.projectTypeId }), name)).response.projects_id;
    dbQuery("UPDATE projects SET projects_dates_deliver_start = ?, projects_dates_deliver_end = DATE_ADD(?, INTERVAL 2 DAY), projects_dates_use_start = ?, projects_dates_use_end = DATE_ADD(?, INTERVAL 2 DAY) WHERE projects_id = ?", [start, start, start, start, id]);
    return id;
  };
  const first = await newProject("Resources one", "2036-05-04 08:00:00");
  const second = await newProject("Resources two", "2036-05-04 08:00:00");
  // Clashes with this run's projects (earlier runs leave bookings at the same times)
  const ours = (conflicts: any[]) => conflicts.filter((c) => c.projects_id === first || c.projects_id === second);
  const vehicle: number = (await ok(api("/api/vehicles/save.php", { vehicles_name: `Resource van ${run}` }), "vehicle")).response.vehicles_id;

  let crewBooking = 0;
  let vanBooking = 0;
  await test.step("booking crew, a vehicle and an appointment, each at its own time", async () => {
    const saved = await ok(api("/api/projects/resources/save.php", {
      projects_id: first, resourceTypes_id: crew, projectsResources_title: "Get-in", users_userid: a.users.full.id, locations_id: a.locationId,
      projectsResources_start: "2036-05-04T08:00", projectsResources_end: "2036-05-04T14:00", projectsResources_notes: "Bring gloves",
    }), "crew");
    crewBooking = saved.response.projectsResources_id;
    expect(ours(saved.response.conflicts)).toEqual([]);
    expect(resource(crewBooking)).toMatchObject({ projects_id: first, instances_id: a.instanceId, vehicles_id: null, locations_id: a.locationId, projectsResources_status: "planned" });
    expect(people(crewBooking)).toEqual([a.users.full.id]);
    vanBooking = (await ok(api("/api/projects/resources/save.php", { projects_id: first, resourceTypes_id: vehicleType, vehicles_id: vehicle, users_userid: a.users.full.id, projectsResources_start: "2036-05-04 07:00", projectsResources_end: "2036-05-04 18:00" }), "vehicle")).response.projectsResources_id;
    // A vehicle type isn't linked to a person, whatever is sent
    expect(resource(vanBooking)).toMatchObject({ vehicles_id: vehicle });
    expect(people(vanBooking)).toEqual([]);
    await ok(api("/api/projects/resources/save.php", { projects_id: first, resourceTypes_id: appointment, projectsResources_title: `Site visit ${run}`, projectsResources_start: "2036-05-01 10:00", projectsResources_end: "2036-05-01 11:00" }), "appointment");
    const page = (await asA.page(`/project/?id=${first}`)).body;
    expect(page).toContain(`Site visit ${run}`);
    expect(page).toContain("Get-in");
    expect(page).toContain("Bring gloves");
  });

  await test.step("the same person and vehicle at an overlapping time elsewhere are saved but flagged", async () => {
    const clash = await ok(api("/api/projects/resources/save.php", { projects_id: second, resourceTypes_id: crew, users_userid: a.users.full.id, projectsResources_start: "2036-05-04 13:00", projectsResources_end: "2036-05-04 20:00" }), "clashing crew");
    expect(ours(clash.response.conflicts)).toHaveLength(1);
    expect(ours(clash.response.conflicts)[0]).toMatchObject({ projectsResources_id: crewBooking, projects_id: first, with: "person" });
    const van = await ok(api("/api/projects/resources/save.php", { projects_id: second, resourceTypes_id: vehicleType, vehicles_id: vehicle, projectsResources_start: "2036-05-04 17:00", projectsResources_end: "2036-05-04 19:00" }), "clashing vehicle");
    expect(ours(van.response.conflicts).map((c: any) => c.with)).toEqual(["vehicle"]);
    // Back to back isn't a clash
    const touching = await ok(api("/api/projects/resources/save.php", { projects_id: second, resourceTypes_id: crew, users_userid: a.users.full.id, projectsResources_start: "2036-05-04 20:00", projectsResources_end: "2036-05-04 22:00" }), "touching");
    expect(ours(touching.response.conflicts).filter((c: any) => c.projects_id === first)).toEqual([]);
    expect((await asA.page(`/project/?id=${first}`)).body).toContain("also booked on");
    // Cancelling one clears its clash
    await ok(api("/api/projects/resources/save.php", { projects_id: second, projectsResources_id: van.response.projectsResources_id, resourceTypes_id: vehicleType, vehicles_id: vehicle, projectsResources_start: "2036-05-04 17:00", projectsResources_end: "2036-05-04 19:00", projectsResources_status: "cancelled" }), "cancelling");
    const again = await ok(api("/api/projects/resources/save.php", { projects_id: first, projectsResources_id: vanBooking, resourceTypes_id: vehicleType, vehicles_id: vehicle, projectsResources_start: "2036-05-04 07:00", projectsResources_end: "2036-05-04 18:00" }), "re-saving");
    expect(ours(again.response.conflicts)).toEqual([]);
  });

  await test.step("invalid bookings are refused and change nothing", async () => {
    const before = dbQuery<{ n: number }>("SELECT COUNT(*) n FROM projectsResources WHERE projects_id = ?", [first])[0].n;
    for (const bad of [
      { projectsResources_start: "2036-05-04 10:00", projectsResources_end: "2036-05-04 10:00" },
      { projectsResources_start: "2036-05-04 10:00", projectsResources_end: "2036-05-04 09:00" },
      { projectsResources_start: "tomorrow", projectsResources_end: "2036-05-04 09:00" },
      { projectsResources_start: "2036-02-30 10:00", projectsResources_end: "2036-03-04 09:00" },
      { projectsResources_start: "2036-01-01 10:00", projectsResources_end: "2037-06-01 10:00" },
      { resourceTypes_id: 999999999 },
      { users_userid: 999999999 },
      { users_userid: a.users.deleted.id },
      { locations_id: 999999999 },
      { projectsResources_status: "done" },
      { projectsResources_title: "x".repeat(201) },
    ]) {
      const response = await api("/api/projects/resources/save.php", { projects_id: first, resourceTypes_id: crew, projectsResources_start: "2036-05-04 10:00", projectsResources_end: "2036-05-04 12:00", ...bad });
      expect(response.json?.result, JSON.stringify(bad).slice(0, 80)).toBe(false);
    }
    expect(dbQuery<{ n: number }>("SELECT COUNT(*) n FROM projectsResources WHERE projects_id = ?", [first])[0].n).toBe(before);
  });

  await test.step("a person's calendar feed has their bookings", async () => {
    dbQuery("UPDATE users SET users_calendarHash = 'e2e-resource-calendar' WHERE users_userid = ?", [a.users.full.id]);
    const ics = await (await asA.request.post("/api/account/calendar-export.php", { form: { uid: a.users.full.id, key: "e2e-resource-calendar" } })).text();
    expect(ics).toContain(`adamrms-resource-${crewBooking}`);
    expect(ics).toContain(`Get-in - Resources one ${run}`);
  });

  await test.step("duplicating the project moves its resources with the dates", async () => {
    const clone = await ok(api("/api/projects/clone.php", { projects_id: first, projects_name: `Resources copy ${run}`, newStart: "2036-06-01 08:00", copyCrewPeople: 0 }), "duplicating");
    expect(clone.response.resourcesCopied).toBe(3);
    const copied = dbQuery<Record<string, any>>("SELECT * FROM projectsResources WHERE projects_id = ? ORDER BY projectsResources_start", [clone.response.projects_id]);
    expect(copied.map((r) => [String(r.projectsResources_start).slice(0, 16), people(r.projectsResources_id)[0] ?? null, r.vehicles_id])).toEqual([
      ["2036-05-29 10:00", null, null], // 3 days before, like the site visit
      ["2036-06-01 07:00", null, vehicle],
      ["2036-06-01 08:00", null, null], // the person stays only with copyCrewPeople
    ]);
    const withPeople = await ok(api("/api/projects/clone.php", { projects_id: first, projects_name: `Resources copy 2 ${run}`, newStart: "2036-07-01 08:00", copyCrewPeople: 1, copyResources: 1 }), "duplicating with people");
    expect(dbQuery<{ n: number }>("SELECT COUNT(*) n FROM projectsResources JOIN projectsResourcesPeople USING (projectsResources_id) WHERE projects_id = ? AND projectsResourcesPeople.users_userid = ?", [withPeople.response.projects_id, a.users.full.id])[0].n).toBe(1);
    const without = await ok(api("/api/projects/clone.php", { projects_id: first, projects_name: `Resources copy 3 ${run}`, copyResources: 0 }), "duplicating without");
    expect(without.response.resourcesCopied).toBe(0);
  });

  await test.step("removing a resource", async () => {
    await ok(api("/api/projects/resources/delete.php", { projectsResources_id: crewBooking }), "removing");
    expect(resource(crewBooking).projectsResources_deleted).toBe(1);
    expect((await asA.page(`/project/?id=${first}`)).body).not.toContain("Bring gloves");
    expect((await api("/api/projects/resources/delete.php", { projectsResources_id: crewBooking })).json?.result).toBe(false);
  });
});

test("another business's resources, types, people and vehicles are out of reach", async ({ asA, tenants: { a, b } }) => {
  const api = call(asA, a);
  const crew = typeOf(a, "crew");
  const bType = typeOf(b, "crew");
  dbQuery("INSERT INTO vehicles (instances_id, vehicles_name, vehicles_pricePerKm) VALUES (?, 'B resource van', 500)", [b.instanceId]);
  const bVehicle = dbQuery<{ id: number }>("SELECT MAX(vehicles_id) id FROM vehicles WHERE instances_id = ?", [b.instanceId])[0].id;
  dbQuery("INSERT INTO projectsResources (projects_id, instances_id, resourceTypes_id, projectsResources_title, projectsResources_start, projectsResources_end) VALUES (?, ?, ?, ?, '2036-01-01 09:00', '2036-01-01 10:00')", [b.projectId, b.instanceId, bType, `${b.marker} resource`]);
  const bResource = dbQuery<{ id: number }>("SELECT MAX(projectsResources_id) id FROM projectsResources WHERE instances_id = ?", [b.instanceId])[0].id;
  const base = { projects_id: a.projectId, resourceTypes_id: crew, projectsResources_start: "2036-01-01 09:00", projectsResources_end: "2036-01-01 10:00" };

  for (const [what, params] of [
    ["B's project", { ...base, projects_id: b.projectId }],
    ["B's type", { ...base, resourceTypes_id: bType }],
    ["B's person", { ...base, users_userid: b.users.full.id }],
    ["B's vehicle", { ...base, resourceTypes_id: typeOf(a, "vehicle"), vehicles_id: bVehicle }],
    ["B's location", { ...base, locations_id: b.locationId }],
    ["B's resource", { ...base, projectsResources_id: bResource }],
  ] as const) {
    expect((await api("/api/projects/resources/save.php", params)).json?.result, what).toBe(false);
  }
  expect((await api("/api/projects/resources/delete.php", { projectsResources_id: bResource })).json?.result).toBe(false);
  expect((await api("/api/resourceTypes/save.php", { resourceTypes_id: bType, resourceTypes_name: "Taken over", resourceTypes_kind: "other" })).json?.result).toBe(false);
  expect((await api("/api/resourceTypes/delete.php", { resourceTypes_id: bType })).json?.result).toBe(false);
  await api("/api/resourceTypes/sort.php", { order: [bType] });
  expect(dbQuery<Record<string, any>>("SELECT resourceTypes_name n, resourceTypes_deleted d, resourceTypes_rank r FROM resourceTypes WHERE resourceTypes_id = ?", [bType])[0]).toEqual({ n: "Crew", d: 0, r: 0 });
  expect(dbQuery<{ d: number }>("SELECT projectsResources_deleted d FROM projectsResources WHERE projectsResources_id = ?", [bResource])[0].d).toBe(0);
  expect((await asA.page(`/project/?id=${a.projectId}`)).body).not.toContain(`${b.marker} resource`);
});

test("a user without the permissions can't see or change resources or resource types", async ({ asA, asLimitedA, tenants: { a } }) => {
  const limited = call(asLimitedA, a);
  expect((await asLimitedA.page("/instances/resourceTypes.php")).body).toContain("Oops! Page not found.");
  expect((await asLimitedA.page(`/project/?id=${a.projectId}`)).body).not.toContain('href="#resources-view"');
  const crew = typeOf(a, "crew");
  const id: number = (await ok(call(asA, a)("/api/projects/resources/save.php", { projects_id: a.projectId, resourceTypes_id: crew, projectsResources_title: `Perm ${run}`, projectsResources_start: "2036-01-01 09:00", projectsResources_end: "2036-01-01 10:00" }), "control")).response.projectsResources_id;
  expect((await limited("/api/projects/resources/save.php", { projects_id: a.projectId, resourceTypes_id: crew, projectsResources_start: "2036-01-01 09:00", projectsResources_end: "2036-01-01 10:00" })).json?.result).toBe(false);
  expect((await limited("/api/projects/resources/delete.php", { projectsResources_id: id })).json?.result).toBe(false);
  expect((await limited("/api/resourceTypes/save.php", { resourceTypes_name: "Nope", resourceTypes_kind: "other" })).json?.result).toBe(false);
  expect((await limited("/api/resourceTypes/delete.php", { resourceTypes_id: crew })).json?.result).toBe(false);
  expect(resource(id).projectsResources_deleted).toBe(0);
  await ok(call(asA, a)("/api/projects/resources/delete.php", { projectsResources_id: id }), "tidy up");
});
