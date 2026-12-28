import { newProject, type Dates } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/** v2 step 7: the Crewmail - periods, bookings per period, text fields, versions; never prices */

const DATES: Dates = { start: "2036-09-20 12:00:00", end: "2036-09-20 23:59:00" };

const crewType = (t: Tenant) => dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 LIMIT 1", [t.instanceId])[0].id;
const vehicleType = (t: Tenant) => dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'vehicle' AND resourceTypes_deleted = 0 LIMIT 1", [t.instanceId])[0].id;
function role(t: Tenant, name: string, dayRate = 12345) {
  // Stored as deleted: a business with live crew roles must pick one for every crew booking, which other spec files
  // running at the same time don't do. book() puts it on the booking afterwards
  dbQuery("INSERT INTO crewRoles (instances_id, crewRoles_name, crewRoles_dayRate, crewRoles_rank, crewRoles_deleted) VALUES (?, ?, ?, 0, 1)", [t.instanceId, name, dayRate]);
  return dbQuery<{ id: number }>("SELECT MAX(crewRoles_id) id FROM crewRoles WHERE instances_id = ?", [t.instanceId])[0].id;
}
function external(t: Tenant, name: string) {
  dbQuery("INSERT INTO crewExternal (instances_id, crewExternal_name1, crewExternal_name2, crewExternal_email, crewExternal_created) VALUES (?, ?, 'Extern', 'extern@example.com', NOW())", [t.instanceId, name]);
  return dbQuery<{ id: number }>("SELECT MAX(crewExternal_id) id FROM crewExternal WHERE instances_id = ?", [t.instanceId])[0].id;
}
function vehicle(t: Tenant, name: string) {
  dbQuery("INSERT INTO vehicles (instances_id, vehicles_name, vehicles_licensePlate, vehicles_created) VALUES (?, ?, 'BS-T 1', NOW())", [t.instanceId, name]);
  return dbQuery<{ id: number }>("SELECT MAX(vehicles_id) id FROM vehicles WHERE instances_id = ?", [t.instanceId])[0].id;
}
const call = (session: Session, t: Tenant, endpoint: string, project: number, values: Record<string, unknown> = {}) =>
  session.api(`/api/projects/crewmail/${endpoint}.php`, { instances_id: t.instanceId, projects_id: project, ...values } as any);
async function book(session: Session, t: Tenant, project: number, values: Record<string, unknown>) {
  const { crewRoles_id, ...rest } = values;
  const saved = await session.api("/api/projects/resources/save.php", { instances_id: t.instanceId, projects_id: project, ...rest } as any);
  if (crewRoles_id && saved.json?.result) dbQuery("UPDATE projectsResources SET crewRoles_id = ?, projectsResources_dayRate = 12345 WHERE projectsResources_id = ?", [crewRoles_id, saved.json.response.projectsResources_id]);
  return saved;
}
const setPeriods = (session: Session, t: Tenant, project: number, periods: { id?: number; name: string; start: string; end: string }[]) =>
  call(session, t, "periods", project, { periods: periods.map((p) => ({ id: p.id ?? "", ...p })) });

test("the schedule is a timeline with a row per person and vehicle, a bar per booking and the periods behind them", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const saved = (await setPeriods(asA, a, project, [
    { name: "Aufbau", start: "2036-09-20 12:00", end: "2036-09-20 15:00" },
    { name: "Show", start: "2036-09-20 15:00", end: "2036-09-20 18:15" },
    { name: "Abbau", start: "2036-09-20 18:15", end: "2036-09-20 23:59" },
  ])).json;
  expect(saved.result).toBe(true);
  const [aufbau, show, abbau] = saved.response.periods.map((p: any) => p.projectsPeriods_id);
  const lead = role(a, `Lead ${Date.now()}`), helper = role(a, `Helper ${Date.now()}`), sound = role(a, `Sound ${Date.now()}`);
  const ext = external(a, `Aaron${Date.now()}`);
  // The whole job; two places with one filled; one period from later on; a period's own times; a vehicle; a cancelled one
  expect((await book(asA, a, project, { resourceTypes_id: crewType(a), crewRoles_id: lead, projectsResources_start: DATES.start.slice(0, 16), projectsResources_end: DATES.end.slice(0, 16), people: [String(a.users.full.id)] })).json.result).toBe(true);
  expect((await book(asA, a, project, { resourceTypes_id: crewType(a), crewRoles_id: helper, projectsResources_quantity: 2, projectsResources_start: DATES.start.slice(0, 16), projectsResources_end: DATES.end.slice(0, 16), people: [`e${ext}`] })).json.result).toBe(true);
  expect((await book(asA, a, project, { resourceTypes_id: crewType(a), crewRoles_id: sound, projectsPeriods_id: show, projectsResources_start: "2036-09-20 16:00", projectsResources_end: "2036-09-20 18:15", people: [String(a.users.limited.id)] })).json.result).toBe(true);
  const byPeriod = (await book(asA, a, project, { resourceTypes_id: crewType(a), crewRoles_id: sound, projectsPeriods_id: abbau, people: [String(a.users.limited.id)] })).json;
  expect(byPeriod.result).toBe(true);
  expect(dbQuery<any>("SELECT projectsResources_start s, projectsResources_end e FROM projectsResources WHERE projectsResources_id = ?", [byPeriod.response.projectsResources_id])[0]).toMatchObject({ s: expect.stringContaining("18:15"), e: expect.stringContaining("23:59") });
  const van = vehicle(a, `Van${Date.now()}`);
  expect((await book(asA, a, project, { resourceTypes_id: vehicleType(a), vehicles_id: van, projectsPeriods_id: aufbau, projectsResources_title: "Material" })).json.result).toBe(true);
  expect((await book(asA, a, project, { resourceTypes_id: crewType(a), crewRoles_id: lead, projectsResources_status: "cancelled", projectsResources_start: DATES.start.slice(0, 16), projectsResources_end: DATES.end.slice(0, 16), people: [`e${ext}`] })).json.result).toBe(true);

  const data = (await call(asA, a, "data", project)).json;
  expect(data.result).toBe(true);
  const timeline = data.response.timeline;
  expect(timeline.periods.map((p: any) => p.name)).toEqual(["Aufbau", "Show", "Abbau"]);
  // Zoomed to what is on it
  expect([timeline.from, timeline.to]).toEqual(["2036-09-20 12:00:00", "2036-09-20 23:59:00"]);
  const row = (name: string) => timeline.rows.find((r: any) => r.name.startsWith(name));
  const leadName = dbQuery<any>("SELECT crewRoles_name n FROM crewRoles WHERE crewRoles_id = ?", [lead])[0].n;
  const soundName = dbQuery<any>("SELECT crewRoles_name n FROM crewRoles WHERE crewRoles_id = ?", [sound])[0].n;
  const bars = (name: string) => row(name).bars.map((b: any) => [b.label, b.start.slice(11, 16), b.end.slice(11, 16)]);
  expect(bars("Full")).toEqual([[leadName, "12:00", "23:59"]]);
  expect(bars("Limited")).toEqual([[soundName, "16:00", "18:15"], [soundName, "18:15", "23:59"]]);
  expect(timeline.rows.filter((r: any) => r.open)).toHaveLength(1);
  expect(bars("Van")).toEqual([["Material", "12:00", "15:00"]]);
  // The cancelled booking is left out: the external person is listed once, for the helper role only
  expect(row("Aaron").bars.map((b: any) => b.label)).not.toContain(leadName);
  // People can be emailed; no prices or day rates anywhere
  expect(data.response.recipients.map((r: any) => r.key)).toEqual(expect.arrayContaining([`u${a.users.full.id}`, `e${ext}`]));
  expect(JSON.stringify(data)).not.toMatch(/dayRate|12345|price/i);
  // Without open places
  expect((await call(asA, a, "data", project, { showOpen: 0 })).json.response.timeline.rows.filter((r: any) => r.open)).toHaveLength(0);
});

test("periods keep the order given and span the timeline; a removed period frees its bookings", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-10-01 08:00:00", end: "2036-10-08 20:00:00" });
  const periods = Array.from({ length: 8 }, (_, i) => ({ name: `Tag ${i + 1}`, start: `2036-10-${String(i + 1).padStart(2, "0")} 08:00`, end: `2036-10-${String(i + 1).padStart(2, "0")} 20:00` }));
  const saved = (await setPeriods(asA, a, project, periods)).json;
  expect(saved.result).toBe(true);
  const ids = saved.response.periods.map((p: any) => p.projectsPeriods_id);
  const r = role(a, `Day ${Date.now()}`);
  const booked = (await book(asA, a, project, { resourceTypes_id: crewType(a), crewRoles_id: r, projectsPeriods_id: ids[7], people: [String(a.users.full.id)] })).json.response.projectsResources_id;
  const timeline = (await call(asA, a, "data", project)).json.response.timeline;
  expect(timeline.periods.map((p: any) => p.name)).toEqual(periods.map((p) => p.name));
  expect([timeline.from, timeline.to]).toEqual(["2036-10-01 08:00:00", "2036-10-08 20:00:00"]);
  // A period may not have its times yet: it isn't on the timeline
  const untimed = (await setPeriods(asA, a, project, [...saved.response.periods.map((p: any) => ({ id: p.projectsPeriods_id, name: p.projectsPeriods_name, start: p.projectsPeriods_start.slice(0, 16), end: p.projectsPeriods_end.slice(0, 16) })), { name: "Later", start: "", end: "" }])).json;
  expect(untimed.result).toBe(true);
  expect((await call(asA, a, "data", project)).json.response.timeline.periods).toHaveLength(8);
  expect((await setPeriods(asA, a, project, [{ name: "Half", start: "2036-10-01 10:00", end: "" }])).json.result).toBe(false);

  // Bad input is refused; dropping the last period leaves the booking without one
  expect((await setPeriods(asA, a, project, [{ name: "Back to front", start: "2036-10-02 10:00", end: "2036-10-01 10:00" }])).json.result).toBe(false);
  expect((await setPeriods(asA, a, project, [{ name: "", start: "2036-10-01 10:00", end: "2036-10-02 10:00" }])).json.result).toBe(false);
  const kept = saved.response.periods.slice(0, 7).map((p: any) => ({ id: p.projectsPeriods_id, name: p.projectsPeriods_name, start: p.projectsPeriods_start.slice(0, 16), end: p.projectsPeriods_end.slice(0, 16) }));
  expect((await setPeriods(asA, a, project, kept)).json.response.periods).toHaveLength(7);
  expect(dbQuery("SELECT * FROM projectsResourcesPeriods WHERE projectsResources_id = ?", [booked])).toEqual([]);
});

test("text fields start with the production description, can be changed and ordered, and come with a copied job", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const first = (await call(asA, a, "data", project)).json.response.fields;
  expect(first.map((f: any) => f.projectsCrewmailFields_title)).toEqual(["Production description"]);
  const saved = (await call(asA, a, "fields", project, { fields: [
    { id: "", title: "Ablauf", body: "# Zeiten\n- 12:00 Aufbau\n- 17:00 Show" },
    { id: first[0].projectsCrewmailFields_id, title: "Production description", body: "Moin,\n\n**PA** von uns." },
  ] })).json;
  expect(saved.result).toBe(true);
  expect(saved.response.fields.map((f: any) => f.projectsCrewmailFields_title)).toEqual(["Ablauf", "Production description"]);
  expect((await call(asA, a, "fields", project, { fields: [{ id: "", title: "" }] })).json.result).toBe(false);
  await setPeriods(asA, a, project, [{ name: "Show", start: "2036-09-20 15:00", end: "2036-09-20 18:00" }]);

  const copy = (await asA.api("/api/projects/clone.php", { instances_id: a.instanceId, projects_id: project, projects_name: "Crewmail copy", newStart: "2036-09-27 12:00" } as any)).json;
  expect(copy.result).toBe(true);
  const copied = (await call(asA, a, "data", copy.response.projects_id)).json.response;
  expect(copied.fields.map((f: any) => [f.projectsCrewmailFields_title, f.projectsCrewmailFields_body])).toEqual([["Ablauf", "# Zeiten\n- 12:00 Aufbau\n- 17:00 Show"], ["Production description", "Moin,\n\n**PA** von uns."]]);
  expect(copied.periods.map((p: any) => [p.projectsPeriods_name, p.projectsPeriods_start])).toEqual([["Show", "2036-09-27 15:00:00"]]);
});

test("the Crew tab knows when bookings changed after the last Crewmail; only booked people can get it", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const r = role(a, `Changed ${Date.now()}`);
  const booking = (await book(asA, a, project, { resourceTypes_id: crewType(a), crewRoles_id: r, projectsResources_start: "2036-09-20 12:00", projectsResources_end: "2036-09-20 18:00", people: [String(a.users.full.id)] })).json.response.projectsResources_id;
  expect((await call(asA, a, "data", project)).json.response).toMatchObject({ versions: 0, changedSinceLast: false });
  // A version made now (what save.php stores, with file storage on)
  dbQuery("INSERT INTO s3files (instances_id, s3files_path, s3files_name, s3files_filename, s3files_extension, s3files_original_name, s3files_meta_size, s3files_meta_type, s3files_meta_subType, s3files_meta_uploaded, users_userid, s3files_storage) VALUES (?, 'uploads/CREWMAIL', 'Crewmail v1', 'x', 'pdf', 'Crewmail.pdf', 10, 27, ?, DATE_ADD(NOW(), INTERVAL 1 SECOND), ?, 'S3')", [a.instanceId, project, a.users.full.id]);
  const file = dbQuery<{ id: number }>("SELECT MAX(s3files_id) id FROM s3files WHERE s3files_meta_type = 27 AND s3files_meta_subType = ?", [project])[0].id;
  expect((await call(asA, a, "data", project)).json.response).toMatchObject({ versions: 1, changedSinceLast: false });
  await new Promise((resolve) => setTimeout(resolve, 2100));
  expect((await asA.api("/api/projects/resources/people.php", { instances_id: a.instanceId, projectsResources_id: booking, people: [] } as any)).json.result).toBe(true);
  expect((await call(asA, a, "data", project)).json.response.changedSinceLast).toBe(true);
  // Nobody is booked any more, so nobody can be sent it
  expect((await call(asA, a, "send", project, { file, recipients: [`u${a.users.full.id}`], text: "Hi" })).json).toMatchObject({ result: false });
});

test("another business's job, period or Crewmail can't be used", async ({ asA, request, tenants: { a, b, password } }) => {
  const asB = await newSession(request, b.users.full.email, password);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const period = (await setPeriods(asA, a, project, [{ name: "Show", start: "2036-09-20 15:00", end: "2036-09-20 18:00" }])).json.response.periods[0].projectsPeriods_id;
  expect((await call(asB, b, "data", project)).json.result).toBe(false);
  expect((await setPeriods(asB, b, project, [{ name: "Hijack", start: "2036-09-20 15:00", end: "2036-09-20 18:00" }])).json.result).toBe(false);
  expect((await call(asB, b, "fields", project, { fields: [{ id: "", title: "Hijack" }] })).json.result).toBe(false);
  // B's own job can't book onto A's period
  const own = await newProject(asB, b, b.users.full.id, DATES);
  expect((await book(asB, b, own, { resourceTypes_id: crewType(b), projectsPeriods_id: period, people: [] })).json.result).toBe(false);
  expect(dbQuery<any>("SELECT COUNT(*) n FROM projectsPeriods WHERE projects_id = ? AND projectsPeriods_name = 'Hijack'", [project])[0].n).toBe(0);
});

test("the Crewmail's look is the business's own and only settings editors can change it", async ({ asA, asLimitedA, tenants: { a } }) => {
  const save = (session: Session, values: Record<string, unknown>) => session.api("/api/instances/crewmailSettings.php", { instances_id: a.instanceId, ...values } as any);
  try {
    const saved = (await save(asA, { texts: { title: "Crew Info", confidential: "" }, accent: "#112233", logo: "" })).json;
    expect(saved.result).toBe(true);
    expect(saved.response.settings).toMatchObject({ accent: "#112233", logo: null, texts: { title: "Crew Info", confidential: "The contents of this document are only for the people it was sent to." } });
    expect((await save(asA, { accent: "red" })).json.result).toBe(false);
    // A logo must be an image uploaded as this business's Crewmail logo
    expect((await save(asA, { logo: 999999 })).json.result).toBe(false);
    expect((await save(asLimitedA, { texts: { title: "Nope" }, accent: "#000000" })).json.result).toBe(false);
  } finally {
    dbQuery("UPDATE instances SET instances_crewmailSettings = NULL, instances_documentSettings = NULL WHERE instances_id = ?", [a.instanceId]);
  }
});
