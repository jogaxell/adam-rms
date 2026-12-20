import { execFileSync } from "child_process";
import fs from "fs";
import path from "path";
import { APP_ENV, PHP_BINARY } from "../env";
import { assign, newProject, type Dates } from "../projects";
import { dbQuery, expect, test, type Session, type Tenant } from "../tenants";

/**
 * v2 booking (tasks/v2.md, step 1): who is short of stock, how a job's lines are converted from assignments, and what a
 * status change does to projects_booked. The classes in src/common/libs/Booking are run through setup/booking.php.
 * Every test makes its own asset type, so they don't see each other's jobs or units.
 */

const repoRoot = path.resolve(__dirname, "../..");
function booking(...args: (string | number)[]) {
  const out = execFileSync(PHP_BINARY, [path.join(__dirname, "../setup/booking.php"), ...args.map(String)], {
    cwd: repoRoot, env: { ...process.env, ...APP_ENV }, encoding: "utf8",
  });
  return JSON.parse(out);
}

// Pure logic: units and lines as plain arrays, times in seconds
type Line = { id: number; project: number; quantity: number; start: number; end: number; effect: "hold" | "book"; booked: number | null; sort: number };
const units = (n: number, until: (number | null)[] = []) => JSON.stringify(Array.from({ length: n }, (_, i) => ({ until: until[i] ?? null })));
const line = (id: number, project: number, quantity: number, start: number, end: number, effect: Line["effect"] = "book", booked: number | null = project, sort = 0): Line =>
  ({ id, project, quantity, start, end, effect, booked: effect === "book" ? booked : null, sort });
const shortages = (unitsJson: string, lines: Line[]) => booking("shortages", unitsJson, JSON.stringify(lines)) as Record<string, number>;
const HOUR = 3600;

test.describe("shortages", () => {
  test("two jobs that don't overlap share the same units", () => {
    expect(shortages(units(3), [line(1, 1, 3, 0, 10), line(2, 2, 3, 11, 20)])).toEqual({ 1: 0, 2: 0 });
  });

  test("the middle of three jobs overlaps both, the outer two reuse the same units", () => {
    expect(shortages(units(3), [line(1, 1, 2, 0, 10), line(2, 2, 1, 5, 15), line(3, 3, 2, 12, 20)])).toEqual({ 1: 0, 2: 0, 3: 0 });
    // The middle job needing one more leaves the later two short
    expect(shortages(units(3), [line(1, 1, 2, 0, 10), line(2, 2, 2, 5, 15), line(3, 3, 2, 12, 20)])).toEqual({ 1: 0, 2: 1, 3: 1 });
  });

  test("the job booked later is the short one, whatever its id", () => {
    expect(shortages(units(5), [line(1, 1, 3, 0, 10, "book", 100), line(2, 2, 4, 0, 10, "book", 200)])).toEqual({ 1: 0, 2: 2 });
    expect(shortages(units(5), [line(1, 1, 3, 0, 10, "book", 300), line(2, 2, 4, 0, 10, "book", 200)])).toEqual({ 1: 2, 2: 0 });
  });

  test("a job that only holds never makes a booked one short, but is short itself", () => {
    expect(shortages(units(2), [line(1, 1, 2, 0, 10, "hold"), line(2, 2, 2, 0, 10, "book", 500)])).toEqual({ 1: 2, 2: 0 });
  });

  test("two jobs that only hold don't take stock from each other", () => {
    expect(shortages(units(2), [line(1, 1, 2, 0, 10, "hold"), line(2, 2, 2, 0, 10, "hold")])).toEqual({ 1: 0, 2: 0 });
    // But one job's own lines still share the stock
    expect(shortages(units(2), [line(1, 1, 2, 0, 10, "hold", null, 0), line(2, 1, 1, 0, 10, "hold", null, 1)])).toEqual({ 1: 0, 2: 1 });
  });

  test("a job ending at the second another starts overlaps it", () => {
    expect(shortages(units(1), [line(1, 1, 1, 0, 10), line(2, 2, 1, 10, 20, "book", 2)])).toEqual({ 1: 0, 2: 1 });
    expect(shortages(units(1), [line(1, 1, 1, 0, 10), line(2, 2, 1, 11, 20, "book", 2)])).toEqual({ 1: 0, 2: 0 });
  });

  test("a unit whose use ends mid-job is only counted until then", () => {
    const stock = units(2, [null, 5]);
    expect(shortages(stock, [line(1, 1, 2, 0, 10)])).toEqual({ 1: 1 });
    expect(shortages(stock, [line(1, 1, 2, 0, 5)])).toEqual({ 1: 0 }); // Still usable at its last second
    expect(shortages(stock, [line(1, 1, 2, 6, 10)])).toEqual({ 1: 1 });
  });

  test("two lines of one job compete by their position", () => {
    expect(shortages(units(3), [line(1, 1, 2, 0, 10, "book", 1, 1), line(2, 1, 2, 0, 10, "book", 1, 0)])).toEqual({ 1: 1, 2: 0 });
  });

  test("a job's own id is only asked for when given", () => {
    const lines = [line(1, 1, 2, 0, 10), line(2, 2, 2, 0, 10)];
    expect(JSON.parse(execFileSync(PHP_BINARY, ["-r", `
      require "${repoRoot}/src/common/libs/Booking/BookingAvailability.php";
      echo json_encode(BookingAvailability::shortages(json_decode('${units(3)}', true), json_decode('${JSON.stringify(lines)}', true), 2), JSON_FORCE_OBJECT);`], { encoding: "utf8" }))).toEqual({ 2: 1 });
  });
});

test.describe("buffer hint after a return", () => {
  const tight = (stock: string, lines: Line[], id: number, hours: number) => booking("tight", stock, JSON.stringify(lines), id, hours);
  // The unit comes back at 10h, the next job starts at 12h
  const lines = [line(1, 1, 1, 0, 10 * HOUR), line(2, 2, 1, 12 * HOUR, 20 * HOUR, "book", 2)];

  test("is given when the rest falls inside the buffer", () => {
    expect(tight(units(1), lines, 2, 4)).toEqual({ units: 1, hours: 2 });
  });
  test("is null when the buffer is shorter than the gap or off", () => {
    expect(tight(units(1), lines, 2, 1)).toBeNull();
    expect(tight(units(1), lines, 2, 0)).toBeNull();
  });
  test("is null when a spare unit exists", () => {
    expect(tight(units(2), lines, 2, 4)).toBeNull();
  });
});

test.describe("warehouse steps of the default statuses", () => {
  const names = ["Pending pick", "Picked", "Prepping", "Tested", "Packed", "Dispatched", "Awaiting Check-in", "Case opened", "Unpacked", "Tested", "Stored"];

  test("are what src/api/instances/new.php creates, and the second Tested is back", () => {
    const source = fs.readFileSync(path.join(repoRoot, "src/api/instances/new.php"), "utf8");
    const listed = [...source.match(/\$assetStatuses = \[(.*?)\];/)![1].matchAll(/"([^"]+)"/g)].map((m) => m[1]);
    expect(listed).toEqual(names);
    expect(booking("steps", JSON.stringify(names))).toEqual(["pick", "prepared", "prepared", "prepared", "prepared", "out", "out", "back", "back", "back", "back"]);
  });
  test("an unknown name has no step", () => {
    expect(booking("steps", JSON.stringify(["Picked", "Quarantined", "dispatched "]))).toEqual(["prepared", null, "out"]);
  });
  test("Tested without a dispatched status has no step", () => {
    expect(booking("steps", JSON.stringify(["Picked", "Tested", "Stored"]))).toEqual(["prepared", null, "back"]);
  });
});

// Database
const W: Dates = { start: "2035-06-10 09:00:00", end: "2035-06-15 18:00:00" };
let sequence = 0;
const unique = (what: string) => `booking-${what}-${process.pid}-${Date.now()}-${++sequence}`;

/** A new asset type with `count` assets, all owned by `t` */
function newStock(t: Tenant, count: number) {
  const name = unique("type");
  dbQuery(
    `INSERT INTO assetTypes (instances_id, assetTypes_name, assetCategories_id, manufacturers_id, assetTypes_definableFields, assetTypes_mass, assetTypes_value, assetTypes_dayRate, assetTypes_weekRate, assetTypes_inserted)
     VALUES (?, ?, ?, ?, ',,,,,,,,,', 2, 5000, 1000, 3000, '2024-01-01 00:00:00')`,
    [t.instanceId, name, t.categoryId, t.manufacturerId],
  );
  const typeId = dbQuery<{ id: number }>("SELECT assetTypes_id id FROM assetTypes WHERE assetTypes_name = ?", [name])[0].id;
  for (let i = 0; i < count; i++) {
    dbQuery("INSERT INTO assets (instances_id, assetTypes_id, assets_tag, assets_inserted) VALUES (?, ?, ?, '2024-01-01 00:00:00')", [t.instanceId, typeId, `${name}-${i}`]);
  }
  const assets = dbQuery<{ id: number }>("SELECT assets_id id FROM assets WHERE assetTypes_id = ? ORDER BY assets_id", [typeId]).map((row) => row.id);
  return { typeId, assets };
}

/** A project status with the given stock effect, ranked after the seeded ones so new projects don't start in it */
function newStatus(t: Tenant, effect: "hold" | "book" | "release") {
  const name = unique(effect);
  dbQuery(
    `INSERT INTO projectsStatuses (instances_id, projectsStatuses_name, projectsStatuses_description, projectsStatuses_foregroundColour, projectsStatuses_backgroundColour,
      projectsStatuses_rank, projectsStatuses_assetsReleased, projectsStatuses_stockEffect, projectsStatuses_deleted) VALUES (?, ?, '', '#000000', '#ffffff', 98, ?, ?, 0)`,
    [t.instanceId, name, effect === "release" ? 1 : 0, effect],
  );
  return dbQuery<{ id: number }>("SELECT projectsStatuses_id id FROM projectsStatuses WHERE projectsStatuses_name = ?", [name])[0].id;
}

/** A job in `statusId`, booking since `booked` (null if it doesn't book) */
async function newJob(session: Session, t: Tenant, name: string, statusId: number, booked: string | null, dates: Dates = W) {
  const id = await newProject(session, t, t.users.full.id, dates);
  dbQuery("UPDATE projects SET projects_name = ?, projectsStatuses_id = ?, projects_booked = ? WHERE projects_id = ?", [name, statusId, booked, id]);
  return id;
}

function newLine(t: Tenant, projectId: number, typeId: number, quantity: number, rank = 0) {
  dbQuery(
    `INSERT INTO projectsLines (projects_id, projectsLines_kind, assetTypes_id, projectsLines_stockInstance, projectsLines_quantity, projectsLines_dayRate, projectsLines_rank)
     VALUES (?, 'type', ?, ?, ?, 1000, ?)`,
    [projectId, typeId, t.instanceId, quantity, rank],
  );
  return dbQuery<{ id: number }>("SELECT MAX(projectsLines_id) id FROM projectsLines WHERE projects_id = ? AND assetTypes_id = ?", [projectId, typeId])[0].id;
}

type Checked = { lines: Record<string, { short: number; tight: unknown; taken: { assets_id: number; projects_id: number; projects_name: string }[] }>; totals: Record<string, number> };
const project = (id: number) => booking("project", id) as Checked;
const period = (t: Tenant, typeId: number, dates: Dates, projectId?: number) => {
  const result = booking("period", typeId, t.instanceId, dates.start, dates.end, ...(projectId ? [projectId] : []))[typeId] as {
    owned: number; free: number; held: number; heldBy: Record<string, string>; bookedBy: Record<string, string>;
  };
  // PHP encodes an empty list of jobs as []
  return { ...result, heldBy: { ...result.heldBy }, bookedBy: { ...result.bookedBy } };
};

test.describe("stock from the database", () => {
  test("the job booked later is short, and the period shows what is free, held and who has booked", async ({ asA, tenants: { a } }) => {
    const { typeId } = newStock(a, 5);
    const status = newStatus(a, "book");
    const jobA = await newJob(asA, a, "Job A", status, "2035-01-01 10:00:00");
    const jobB = await newJob(asA, a, "Job B", status, "2035-01-02 10:00:00", { start: "2035-06-12 09:00:00", end: "2035-06-20 18:00:00" });
    const lineA = newLine(a, jobA, typeId, 3);
    const lineB = newLine(a, jobB, typeId, 4);

    expect(project(jobA).lines[lineA]).toEqual({ short: 0, tight: null, taken: [] });
    expect(project(jobB).lines[lineB]).toEqual({ short: 2, tight: null, taken: [] });
    expect(period(a, typeId, W)).toEqual({ owned: 5, free: 0, held: 0, heldBy: {}, bookedBy: { [jobA]: "Job A", [jobB]: "Job B" } });
  });

  test("a period shows what is free, what others hold and who has booked, leaving the job asked for out", async ({ asA, tenants: { a } }) => {
    const { typeId } = newStock(a, 5);
    const jobA = await newJob(asA, a, "Job A", newStatus(a, "book"), "2035-01-01 10:00:00");
    const jobH = await newJob(asA, a, "Job H", newStatus(a, "hold"), null);
    newLine(a, jobA, typeId, 3);
    newLine(a, jobH, typeId, 1);

    expect(period(a, typeId, W)).toEqual({ owned: 5, free: 2, held: 1, heldBy: { [jobH]: "Job H" }, bookedBy: { [jobA]: "Job A" } });
    // Asked from job A: its own lines still count as taken, but it isn't listed as another job
    expect(period(a, typeId, W, jobA)).toEqual({ owned: 5, free: 2, held: 1, heldBy: { [jobH]: "Job H" }, bookedBy: {} });
    // After the dates of both
    expect(period(a, typeId, { start: "2035-07-01 09:00:00", end: "2035-07-02 09:00:00" })).toEqual({ owned: 5, free: 5, held: 0, heldBy: {}, bookedBy: {} });
  });

  test("a unit blocked by maintenance, and one marked missing, are no longer stock", async ({ asA, tenants: { a } }) => {
    const { typeId, assets } = newStock(a, 4);
    const job = await newJob(asA, a, "Job A", newStatus(a, "book"), "2035-01-01 10:00:00");
    const lineId = newLine(a, job, typeId, 3);
    const state = () => ({ short: project(job).lines[lineId].short, ...(({ owned, free }) => ({ owned, free }))(period(a, typeId, W)) });

    expect(state()).toEqual({ short: 0, owned: 4, free: 1 });

    dbQuery(
      `INSERT INTO maintenanceJobs (instances_id, maintenanceJobs_title, maintenanceJobs_faultDescription, maintenanceJobs_assets, maintenanceJobs_user_creator, maintenanceJobs_timestamp_added,
        maintenanceJobs_priority, maintenanceJobs_deleted, maintenanceJobsStatuses_id, maintenanceJobs_flagAssets, maintenanceJobs_blockAssets) VALUES (?, ?, 'e2e', ?, ?, NOW(), 5, 0, 1, 0, 1)`,
      [a.instanceId, unique("maintenance"), String(assets[0]), a.users.full.id],
    );
    expect(state()).toEqual({ short: 0, owned: 4, free: 0 });

    dbQuery("INSERT INTO assetsAssignments (projects_id, assets_id, assetsAssignments_deleted, assetsAssignments_missing, assetsAssignments_timestamp) VALUES (?, ?, 0, NOW(), NOW())", [job, assets[1]]);
    expect(state()).toEqual({ short: 1, owned: 4, free: 0 });
  });

  test("changing what a status does to stock frees it or stops it from being kept", async ({ asA, tenants: { a } }) => {
    const { typeId } = newStock(a, 5);
    const status = newStatus(a, "book");
    const jobA = await newJob(asA, a, "Job A", status, "2035-01-01 10:00:00");
    const jobB = await newJob(asA, a, "Job B", newStatus(a, "book"), "2035-01-02 10:00:00");
    newLine(a, jobA, typeId, 3);
    const lineB = newLine(a, jobB, typeId, 4);
    const shortB = () => project(jobB).lines[lineB].short;
    const setEffect = (effect: string) => dbQuery("UPDATE projectsStatuses SET projectsStatuses_stockEffect = ? WHERE projectsStatuses_id = ?", [effect, status]);

    expect(shortB()).toBe(2);
    setEffect("hold"); // Holding never takes stock from a job that books
    expect(shortB()).toBe(0);
    expect(period(a, typeId, W).heldBy).toEqual({ [jobA]: "Job A" });
    setEffect("release");
    expect(shortB()).toBe(0);
    expect(period(a, typeId, W)).toMatchObject({ free: 1, heldBy: {}, bookedBy: { [jobB]: "Job B" } });
    expect(project(jobA).lines).toEqual([]); // Nothing to ask about a job that gave its stock back
    setEffect("book");
    expect(shortB()).toBe(2);
  });

  test("a unit chosen on a job is reported on the other job that has booked it", async ({ asA, tenants: { a } }) => {
    const { typeId, assets } = newStock(a, 2);
    const jobA = await newJob(asA, a, "Job A", newStatus(a, "book"), "2035-01-01 10:00:00");
    const holdStatus = newStatus(a, "hold");
    const jobB = await newJob(asA, a, "Job B", newStatus(a, "book"), "2035-01-02 10:00:00");
    const lineA = newLine(a, jobA, typeId, 1);
    const lineB = newLine(a, jobB, typeId, 1);
    for (const [job, lineId] of [[jobA, lineA], [jobB, lineB]]) {
      dbQuery("INSERT INTO assetsAssignments (projects_id, projectsLines_id, assets_id, assetsAssignments_deleted, assetsAssignments_bound, assetsAssignments_timestamp) VALUES (?, ?, ?, 0, 1, NOW())", [job, lineId, assets[0]]);
    }

    expect(project(jobA).lines[lineA].taken).toEqual([{ assets_id: assets[0], projects_id: jobB, projects_name: "Job B" }]);
    expect(project(jobB).lines[lineB].taken).toEqual([{ assets_id: assets[0], projects_id: jobA, projects_name: "Job A" }]);

    // A job that only holds doesn't take the unit from the other
    dbQuery("UPDATE projects SET projectsStatuses_id = ?, projects_booked = NULL WHERE projects_id = ?", [holdStatus, jobB]);
    expect(project(jobA).lines[lineA].taken).toEqual([]);
    expect(project(jobB).lines[lineB].taken).toHaveLength(1);

    // Nor does a unit that isn't chosen any more
    dbQuery("UPDATE assetsAssignments SET assetsAssignments_deleted = 1 WHERE projects_id = ?", [jobA]);
    expect(project(jobB).lines[lineB].taken).toEqual([]);
  });
});

test.describe("converting assignments to lines", () => {
  test("keeps every total, groups equal units and links accessories, and a second run has nothing to do", async ({ asA, tenants: { a } }) => {
    // Whatever other specs booked before is converted first, so the run below only has this job
    expect(booking("convert"), "converting what was there before").not.toHaveProperty("error");

    const { typeId, assets: [t1, t2, t3, t4, t5, t6] } = newStock(a, 6);
    const accessory = newStock(a, 1);
    dbQuery("UPDATE assets SET assets_dayRate = 2500 WHERE assets_id = ?", [t1]); // Its own rate
    dbQuery("UPDATE assets SET assets_mass = 3.5, assets_value = 7000 WHERE assets_id = ?", [t3]);
    dbQuery("UPDATE assets SET assets_linkedTo = ? WHERE assets_id = ?", [t2, accessory.assets[0]]); // Comes with t2

    const dates = { start: "2036-05-01 09:00:00", end: "2036-05-03 18:00:00" };
    const job = await newJob(asA, a, "Conversion", newStatus(a, "book"), "2036-01-01 10:00:00", dates);
    for (const asset of [t1, t2, t3, t4, t5, t6]) {
      expect(await assign(asA, a, job, asset), `assigning ${asset}`).toMatchObject({ json: { result: true } });
    }
    const assignmentOf = (asset: number) => dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ?", [job, asset])[0].id;
    const accessoryAssignment = assignmentOf(accessory.assets[0]);
    expect(dbQuery<{ linked: number }>("SELECT assetsAssignments_linkedTo linked FROM assetsAssignments WHERE assetsAssignments_id = ?", [accessoryAssignment])[0].linked).toBe(assignmentOf(t2));

    const custom = await asA.api("/api/projects/assets/setPrice.php", { instances_id: a.instanceId, assetsAssignments: [assignmentOf(t4)], assetsAssignments_customPrice: "12.50" });
    expect(custom.json).toMatchObject({ result: true });
    const discount = await asA.api("/api/projects/assets/setDiscount.php", { instances_id: a.instanceId, assetsAssignments: [assignmentOf(t5)], assetsAssignments_discount: 33.3333 });
    expect(discount.json).toMatchObject({ result: true });
    const comment = await asA.api("/api/projects/assets/setComment.php", { instances_id: a.instanceId, assetsAssignments: [assignmentOf(t6)], assetsAssignments_comment: "Needs a case" });
    expect(comment.json).toMatchObject({ result: true });

    const converted = booking("convert");
    expect(converted).toEqual({ projects: 1, assignments: 7, lines: 6 });

    const lines = dbQuery<Record<string, any>>(
      `SELECT projectsLines_id id, projectsLines_parent parent, assetTypes_id type, projectsLines_quantity quantity, projectsLines_dayRate dayRate,
         projectsLines_customPrice customPrice, projectsLines_discount discount, projectsLines_comment comment
       FROM projectsLines WHERE projects_id = ?`, [job]);
    expect(lines).toHaveLength(6);
    const byAsset = (asset: number) => lines.find((l) => l.id === dbQuery<{ line: string }>("SELECT projectsLines_id line FROM assetsAssignments WHERE assetsAssignments_id = ?", [assignmentOf(asset)])[0].line)!;

    expect(byAsset(t1)).toMatchObject({ quantity: "1.00", dayRate: 2500 });
    expect(byAsset(t2)).toMatchObject({ quantity: "2.00", dayRate: 1000, customPrice: null, comment: null, parent: null });
    expect(byAsset(t3).id).toBe(byAsset(t2).id);
    expect(byAsset(t4)).toMatchObject({ quantity: "1.00", customPrice: 1250 });
    expect(Number(byAsset(t5)!.discount)).toBeCloseTo(33.3333, 4);
    expect(byAsset(t6)).toMatchObject({ quantity: "1.00", comment: "Needs a case" });
    expect(byAsset(accessory.assets[0])).toMatchObject({ type: accessory.typeId, quantity: "1.00", parent: byAsset(t2).id });
    expect(lines.reduce((sum, l) => sum + Number(l.quantity), 0)).toBe(7);

    // The lines add up to what projects/data.php works out from the assignments
    const response = await asA.api("/api/projects/data.php", { instances_id: a.instanceId, id: job });
    expect(response.json?.result).toBe(true);
    const f = response.json.response.FINANCIALS;
    const totals = project(job).totals;
    expect(totals).toEqual({
      subTotal: Number(f.prices.subTotal.amount), discounts: Number(f.prices.discounts.amount), total: Number(f.prices.total.amount),
      value: Number(f.value.amount), mass: expect.closeTo(Number(f.mass), 5), units: 7,
    });
    expect(totals.subTotal).toBeGreaterThan(0);
    expect(totals.discounts).toBeGreaterThan(0);

    expect(booking("convert")).toEqual({ projects: 0, assignments: 0, lines: 0 });
    expect(dbQuery("SELECT 1 FROM projectsLines WHERE projects_id = ?", [job])).toHaveLength(6);
  });
});

test.describe("when a job books stock", () => {
  const booked = (id: number) => dbQuery<{ booked: string | null }>("SELECT projects_booked booked FROM projects WHERE projects_id = ?", [id])[0].booked;
  const SINCE = "2030-01-01 00:00:00";
  const changeStatus = (session: Session, t: Tenant, id: number, status: number) =>
    session.api("/api/projects/changeStatus.php", { instances_id: t.instanceId, projects_id: id, projectsStatuses_id: status });

  test("is set when its status starts booking, kept between two booking statuses and cleared when it holds or releases", async ({ asA, tenants: { a } }) => {
    const hold = newStatus(a, "hold");
    const [book1, book2] = [newStatus(a, "book"), newStatus(a, "book")];
    const release = newStatus(a, "release");
    const id = await newProject(asA, a, a.users.full.id, W);
    expect(booked(id), "new job in the first status, which books").not.toBeNull();

    expect((await changeStatus(asA, a, id, hold)).json).toMatchObject({ result: true });
    expect(booked(id)).toBeNull();

    expect((await changeStatus(asA, a, id, book1)).json).toMatchObject({ result: true });
    expect(booked(id)).not.toBeNull();
    dbQuery("UPDATE projects SET projects_booked = ? WHERE projects_id = ?", [SINCE, id]);
    expect((await changeStatus(asA, a, id, book2)).json).toMatchObject({ result: true });
    expect(booked(id)).toBe(SINCE);

    expect((await changeStatus(asA, a, id, release)).json).toMatchObject({ result: true });
    expect(booked(id)).toBeNull();
    expect((await changeStatus(asA, a, id, book1)).json).toMatchObject({ result: true });
    expect(booked(id), "booking again goes to the back of the queue").not.toBe(SINCE);
    expect(booked(id)).not.toBeNull();
  });

  test("follows the parent's status for a sub-job", async ({ asA, tenants: { a } }) => {
    const hold = newStatus(a, "hold");
    const [book1, book2] = [newStatus(a, "book"), newStatus(a, "book")];
    const parent = await newProject(asA, a, a.users.full.id, W);
    const created = await asA.api("/api/projects/new.php", {
      instances_id: a.instanceId, projects_name: "Booking sub-job", projects_manager: a.users.full.id, projectsType_id: a.projectTypeId, projects_parent_project_id: parent,
    });
    expect(created.json).toMatchObject({ result: true });
    const sub: number = created.json.response.projects_id;
    const follow = (value: boolean) => asA.api("/api/projects/followParentStatus.php", { instances_id: a.instanceId, projects_id: sub, follow: value });

    // From holding to a status that books
    await changeStatus(asA, a, sub, hold);
    await changeStatus(asA, a, parent, book1);
    expect(booked(sub)).toBeNull();
    expect((await follow(true)).json).toMatchObject({ result: true });
    expect(booked(sub)).not.toBeNull();

    // The parent changing takes the sub-job along
    expect((await changeStatus(asA, a, parent, hold)).json).toMatchObject({ result: true });
    expect(booked(sub)).toBeNull();
    expect((await changeStatus(asA, a, parent, book1)).json).toMatchObject({ result: true });
    expect(booked(sub)).not.toBeNull();

    // Between two booking statuses it keeps its place
    dbQuery("UPDATE projects SET projects_booked = ? WHERE projects_id = ?", [SINCE, sub]);
    expect((await changeStatus(asA, a, parent, book2)).json).toMatchObject({ result: true });
    expect(booked(sub)).toBe(SINCE);

    // Following again while both book keeps it too
    expect((await follow(false)).json).toMatchObject({ result: true });
    await changeStatus(asA, a, sub, book1);
    dbQuery("UPDATE projects SET projects_booked = ? WHERE projects_id = ?", [SINCE, sub]);
    expect((await follow(true)).json).toMatchObject({ result: true });
    expect(booked(sub)).toBe(SINCE);
  });

  test("editing a job doesn't change when it was created", async ({ asA, tenants: { a } }) => {
    const id = await newProject(asA, a, a.users.full.id, W);
    dbQuery("UPDATE projects SET projects_created = '2030-06-01 12:00:00' WHERE projects_id = ?", [id]);
    const created = () => dbQuery<{ created: string }>("SELECT projects_created created FROM projects WHERE projects_id = ?", [id])[0].created;

    expect((await asA.api("/api/projects/changeName.php", { instances_id: a.instanceId, projects_id: id, projects_name: "Renamed" })).json).toMatchObject({ result: true });
    expect(created()).toBe("2030-06-01 12:00:00");
    expect((await changeStatus(asA, a, id, newStatus(a, "hold"))).json).toMatchObject({ result: true });
    expect(created()).toBe("2030-06-01 12:00:00");
  });
});
