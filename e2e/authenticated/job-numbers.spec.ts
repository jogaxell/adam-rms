import { BASE_URL } from "../env";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/**
 * Custom job numbers (fork): a project can have its own number, shown instead of its ID (documents, lists,
 * sidebar) and sorting the sidebar. Unique within a business; empty goes back to the ID.
 */

const api = (session: Session, t: Tenant) => (endpoint: string, params: Parameters<Session["api"]>[1]) => session.api(endpoint, { instances_id: t.instanceId, ...params });
async function newProject(session: Session, t: Tenant, name: string, extra: Record<string, string> = {}) {
  const created = await api(session, t)("/api/projects/new.php", { projects_name: name, projects_manager: t.users.full.id, projectsType_id: t.projectTypeId, ...extra });
  return created.json;
}
// Projects outlive a run, so every number gets this run's suffix
const run = Date.now().toString(36).toUpperCase();
const numberOf = (id: number) => dbQuery<{ n: string | null }>("SELECT projects_number n FROM projects WHERE projects_id = ?", [id])[0].n;

test("a job number can be set, changed and cleared, and must be valid and unique in the business", async ({ asA, tenants: { a } }) => {
  const call = api(asA, a);
  const first = (await newProject(asA, a, "Job number one")).response.projects_id as number;
  const second = (await newProject(asA, a, "Job number two")).response.projects_id as number;
  const set = (id: number, number: string) => call("/api/projects/changeJobNumber.php", { projects_id: id, projects_number: number });

  expect((await set(first, `  2026-014-${run} `)).json).toMatchObject({ result: true, response: { projects_number: `2026-014-${run}` } });
  expect(numberOf(first)).toBe(`2026-014-${run}`);

  const taken = await set(second, `2026-014-${run}`);
  expect(taken.json).toMatchObject({ result: false });
  expect(taken.json.error.message).toContain("already used");
  expect(numberOf(second)).toBeNull();

  for (const bad of ["has space", "x".repeat(51), "-leading-dash", "bad<script>", "Ünïcode"]) {
    expect((await set(second, bad)).json?.result, bad).toBe(false);
  }
  expect(numberOf(second)).toBeNull();

  expect((await set(second, `A/7.2_b-1-${run}`)).json).toMatchObject({ result: true });
  expect((await set(first, "")).json).toMatchObject({ result: true, response: { projects_number: null } });
  expect(numberOf(first)).toBeNull();
  // Now free again
  expect((await set(second, `2026-014-${run}`)).json).toMatchObject({ result: true });
});

test("the same job number can be used in another business", async ({ asA, playwright, seeded, tenants: { a, b } }) => {
  const asB = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), b.users.full.email, seeded.password);
  const inA = (await newProject(asA, a, "Numbered in A", { projects_number: `SHARED-1-${run}` })).response.projects_id as number;
  const inB = await newProject(asB, b, "Numbered in B", { projects_number: `SHARED-1-${run}` });
  expect(inB).toMatchObject({ result: true });
  expect(numberOf(inA)).toBe(`SHARED-1-${run}`);
  expect(numberOf(inB.response.projects_id)).toBe(`SHARED-1-${run}`);
});

test("a new project can be given a job number, and an invalid or taken one creates nothing", async ({ asA, tenants: { a } }) => {
  const created = await newProject(asA, a, "Created with a number", { projects_number: `NEW-77-${run}` });
  expect(created).toMatchObject({ result: true });
  expect(numberOf(created.response.projects_id)).toBe(`NEW-77-${run}`);
  const count = () => dbQuery<{ n: number }>("SELECT COUNT(*) n FROM projects WHERE projects_name = 'Not created'", [])[0].n;
  expect(await newProject(asA, a, "Not created", { projects_number: `NEW-77-${run}` })).toMatchObject({ result: false });
  expect(await newProject(asA, a, "Not created", { projects_number: "with space" })).toMatchObject({ result: false });
  expect(count()).toBe(0);
});

test("the invoice shows the job number as its reference, and the ID until one is set", async ({ asA, tenants: { a } }) => {
  const id = (await newProject(asA, a, "Invoice reference")).response.projects_id as number;
  const reference = async () => {
    const page = await asA.page(`/project/projectInvoice.php?id=${id}&type=invoice`);
    const raw = /text: ["']Our Reference:["'][^}]*\}, \{ text: "([^"]*)"/.exec(page.body)?.[1];
    return raw === undefined ? undefined : JSON.parse(`"${raw}"`); // escape("js") writes - as \u002D
  };
  expect(await reference()).toBe(String(id));
  await api(asA, a)("/api/projects/changeJobNumber.php", { projects_id: id, projects_number: `INV-2026-3-${run}` });
  expect(await reference()).toBe(`INV-2026-3-${run}`);
});

test("duplicating a project doesn't copy its job number, and a deleted project gives its number up", async ({ asA, tenants: { a } }) => {
  const call = api(asA, a);
  const id = (await newProject(asA, a, "Copied", { projects_number: `COPY-ME-${run}` })).response.projects_id as number;
  const clone = await call("/api/projects/clone.php", { projects_id: id, projects_name: "The copy" });
  expect(clone.json).toMatchObject({ result: true });
  const copyId = dbQuery<{ id: number }>("SELECT projects_id id FROM projects WHERE projects_name = 'The copy' AND instances_id = ? ORDER BY projects_id DESC LIMIT 1", [a.instanceId])[0].id;
  expect(numberOf(copyId)).toBeNull();

  expect((await call("/api/projects/delete.php", { projects_id: id })).json).toMatchObject({ result: true });
  expect((await call("/api/projects/changeJobNumber.php", { projects_id: copyId, projects_number: `COPY-ME-${run}` })).json).toMatchObject({ result: true });
  expect(numberOf(copyId)).toBe(`COPY-ME-${run}`);
  expect(numberOf(id)).toBeNull();
});

test("projects are sorted by job number by default, shorter numbers first, and can be found by it", async ({ asA, tenants: { a } }) => {
  const call = api(asA, a);
  // The seeded business never chose an order, so it has the default: the job number
  expect(dbQuery<{ s: string }>("SELECT instances_projectsSidebarSort s FROM instances WHERE instances_id = ?", [a.instanceId])[0].s).toBe("jobNumber");
  const ids: Record<string, number> = {};
  for (const number of [`Z${run}-100`, `Z${run}-99`, `Z${run}-1000`]) {
    ids[number] = (await newProject(asA, a, `Sort ${number}`, { projects_number: number })).response.projects_id;
  }
  const page = await asA.page(`/project/list.php?q=Z${run}-`);
  const order = [...page.body.matchAll(new RegExp(`project/\\?id=(\\d+)" class="text-nowrap">#Z${run}-`, "g"))].map((m) => Number(m[1]));
  expect(order).toEqual([ids[`Z${run}-99`], ids[`Z${run}-100`], ids[`Z${run}-1000`]]);
  // The sidebar on any page lists them in the same order
  const dashboard = (await asA.page("/")).body;
  const positions = [`Z${run}-99`, `Z${run}-100`, `Z${run}-1000`].map((n) => dashboard.indexOf(`title="#${n} Sort ${n}"`));
  expect(positions.every((p) => p > 0)).toBe(true);
  expect([...positions].sort((x, y) => x - y)).toEqual(positions);
  
});
