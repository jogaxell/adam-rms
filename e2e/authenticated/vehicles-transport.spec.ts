import { expectFinances, type Finances } from "../projects";
import { dbQuery, expect, formData, test, type Session, type Tenant } from "../tenants";

/**
 * Vehicles and transport costs (fork): vehicles are kept apart from assets with a price per km; a project's
 * Finance tab charges km driven with one, and the total (price per km x km, rounded to the penny) is part of
 * the project's totals, its running totals in projectsFinanceCache and its invoice.
 */

const run = Date.now().toString(36).toUpperCase();
const call = (session: Session, t: Tenant) => (endpoint: string, params: Parameters<Session["api"]>[1]) => session.api(endpoint, { instances_id: t.instanceId, ...params });
async function ok(response: Promise<{ json: any }>, what: string) {
  const json = (await response).json;
  expect(json, what).toMatchObject({ result: true });
  return json;
}
const transportCache = (project: number) => Number(dbQuery<{ t: string }>(
  "SELECT projectsFinanceCache_transportTotal t FROM projectsFinanceCache WHERE projects_id = ? ORDER BY projectsFinanceCache_timestamp DESC, projectsFinanceCache_id DESC LIMIT 1", [project],
)[0].t);
const zero: Finances = { subTotal: 0, discounts: 0, total: 0, received: 0, sales: 0, subHire: 0, staff: 0, grandTotal: 0, value: 0, mass: 0 };

test("vehicles are added, checked, changed, archived and deleted", async ({ asA, tenants: { a } }) => {
  const api = call(asA, a);
  const plate = `H-HB ${run.slice(-4)}`;
  const created = await ok(api("/api/vehicles/save.php", {
    vehicles_name: "Sprinter 1", vehicles_licensePlate: plate.toLowerCase(), vehicles_brand: "Mercedes-Benz", vehicles_model: "Sprinter 316",
    vehicles_payloadKg: "1200,5", vehicles_pricePerKm: "0,85", vehicles_notes: "Tail lift",
  }), "adding a vehicle");
  const id: number = created.response.vehicles_id;
  const row = () => dbQuery<Record<string, any>>("SELECT * FROM vehicles WHERE vehicles_id = ?", [id])[0];
  expect(row()).toMatchObject({ instances_id: a.instanceId, vehicles_licensePlate: plate, vehicles_payloadKg: "1200.5", vehicles_pricePerKm: 85, vehicles_archived: 0 });

  for (const [field, value] of [["vehicles_name", ""], ["vehicles_payloadKg", "heavy"], ["vehicles_pricePerKm", "-1"], ["vehicles_pricePerKm", "1.2.3"]]) {
    const response = await api("/api/vehicles/save.php", { vehicles_name: "Bad", [field]: value });
    expect(response.json?.result, `${field}=${value}`).toBe(false);
  }
  const duplicate = await api("/api/vehicles/save.php", { vehicles_name: "Twin", vehicles_licensePlate: plate });
  expect(duplicate.json).toMatchObject({ result: false });

  await ok(api("/api/vehicles/save.php", { vehicles_id: id, vehicles_name: "Sprinter One", vehicles_licensePlate: plate, vehicles_pricePerKm: "0.90" }), "editing");
  expect(row()).toMatchObject({ vehicles_name: "Sprinter One", vehicles_pricePerKm: 90, vehicles_brand: null });

  await ok(api("/api/vehicles/archive.php", { vehicles_id: id, archived: 1 }), "archiving");
  expect(row().vehicles_archived).toBe(1);
  const page = (await asA.page("/vehicles.php?archive")).body;
  expect(page).toContain("Sprinter One");
  await ok(api("/api/vehicles/archive.php", { vehicles_id: id, archived: 0 }), "restoring");
  await ok(api("/api/vehicles/archive.php", { vehicles_id: id, delete: 1 }), "deleting");
  expect(row().vehicles_deleted).toBe(1);
  expect((await asA.page("/vehicles.php")).body).not.toContain("Sprinter One");
});

test("transport costs: price per km x km, in the totals, the running totals and the invoice", async ({ asA, tenants: { a } }) => {
  const api = call(asA, a);
  const vehicle: number = (await ok(api("/api/vehicles/save.php", { vehicles_name: `Van ${run}`, vehicles_pricePerKm: "1.17" }), "vehicle")).response.vehicles_id;
  const project: number = (await ok(api("/api/projects/new.php", { projects_name: `Transport ${run}`, projects_manager: a.users.full.id, projectsType_id: a.projectTypeId }), "project")).response.projects_id;
  await expectFinances(asA, a, project, zero);
  const transport = async () => (await api("/api/projects/data.php", { id: project })).json.response.FINANCIALS.payments.transport;

  let line = 0;
  await test.step("123.4 km at the vehicle's £1.17 = £144.38 (rounded from 144.378)", async () => {
    line = (await ok(api("/api/projects/transport/save.php", { projects_id: project, vehicles_id: vehicle, distanceKm: "123,4", payments_comment: "Hannover - Berlin" }), "adding transport")).response.payments_id;
    await expectFinances(asA, a, project, { ...zero, grandTotal: 14438 });
    expect(Number((await transport()).total.amount)).toBe(14438);
    expect(transportCache(project)).toBe(14438);
  });

  await test.step("a later price change on the vehicle doesn't change the line", async () => {
    await ok(api("/api/vehicles/save.php", { vehicles_id: vehicle, vehicles_name: `Van ${run}`, vehicles_pricePerKm: "2.00" }), "repricing");
    expect(Number((await transport()).total.amount)).toBe(14438);
  });

  await test.step("editing the line: 50 km at its own £1.00", async () => {
    await ok(api("/api/projects/transport/save.php", { projects_id: project, payments_id: line, vehicles_id: vehicle, distanceKm: "50", pricePerKm: "1.00", payments_comment: "Hannover - Berlin" }), "editing");
    await expectFinances(asA, a, project, { ...zero, grandTotal: 5000 });
    expect(transportCache(project)).toBe(5000);
  });

  await test.step("a second line takes the vehicle's new price, and the invoice lists both", async () => {
    await ok(api("/api/projects/transport/save.php", { projects_id: project, vehicles_id: vehicle, distanceKm: "10" }), "second line");
    await expectFinances(asA, a, project, { ...zero, grandTotal: 7000 });
    const invoice = (await asA.page(`/project/projectInvoice.php?id=${project}&type=invoice&finance=1&transport=1&prices=1`)).body;
    expect(invoice).toContain('{ text: "Transport" }');
    expect(invoice).toMatch(/text: "50\.0 km"/);
    expect(invoice).toContain("Hannover");
    const withoutOption = (await asA.page(`/project/projectInvoice.php?id=${project}&type=invoice&finance=1`)).body;
    expect(withoutOption).not.toMatch(/text: "50\.0 km"/);
  });

  await test.step("invalid lines are refused and change nothing", async () => {
    for (const bad of [{ distanceKm: "0" }, { distanceKm: "-3" }, { distanceKm: "12.34" }, { distanceKm: "ten" }, { distanceKm: "10", pricePerKm: "-1" }, { distanceKm: "10", vehicles_id: 999999999 }]) {
      const response = await api("/api/projects/transport/save.php", { projects_id: project, vehicles_id: vehicle, ...bad });
      expect(response.json?.result, JSON.stringify(bad)).toBe(false);
    }
    // Only transport lines go through transport/save.php, and transport lines only through it
    const sneak = await api("/api/projects/newPayment.php", { formData: formData({ projects_id: project, payments_amount: "1.00", payments_type: 5, payments_date: "2036-01-01" }) });
    expect(sneak.json?.result).toBe(false);
    await expectFinances(asA, a, project, { ...zero, grandTotal: 7000 });
  });

  await test.step("an archived vehicle can't be chosen for a new line", async () => {
    await ok(api("/api/vehicles/archive.php", { vehicles_id: vehicle, archived: 1 }), "archiving");
    expect((await api("/api/projects/transport/save.php", { projects_id: project, vehicles_id: vehicle, distanceKm: "5" })).json?.result).toBe(false);
    // ...but a line that already has it can still be edited
    await ok(api("/api/projects/transport/save.php", { projects_id: project, payments_id: line, vehicles_id: vehicle, distanceKm: "40", pricePerKm: "1.00" }), "editing with an archived vehicle");
    await expectFinances(asA, a, project, { ...zero, grandTotal: 6000 });
  });

  await test.step("duplicating the project copies its transport", async () => {
    const clone = await ok(api("/api/projects/clone.php", { projects_id: project, projects_name: `Transport copy ${run}` }), "duplicating");
    const copy: number = clone.response.projects_id ?? dbQuery<{ id: number }>("SELECT projects_id id FROM projects WHERE projects_name = ?", [`Transport copy ${run}`])[0].id;
    expect(transportCache(copy)).toBe(6000);
    await expectFinances(asA, a, copy, { ...zero, grandTotal: 6000 });
  });

  await test.step("deleting a line takes it off the totals", async () => {
    await ok(api("/api/projects/deletePayment.php", { payments_id: line }), "deleting");
    await expectFinances(asA, a, project, { ...zero, grandTotal: 2000 });
    expect(transportCache(project)).toBe(2000);
  });
});

test("another business's vehicles and transport lines are out of reach", async ({ asA, tenants: { a, b } }) => {
  const api = call(asA, a);
  dbQuery("INSERT INTO vehicles (instances_id, vehicles_name, vehicles_pricePerKm) VALUES (?, 'B van', 500)", [b.instanceId]);
  const bVehicle = dbQuery<{ id: number }>("SELECT MAX(vehicles_id) id FROM vehicles WHERE instances_id = ?", [b.instanceId])[0].id;
  const project: number = (await ok(api("/api/projects/new.php", { projects_name: `Isolation ${run}`, projects_manager: a.users.full.id, projectsType_id: a.projectTypeId }), "project")).response.projects_id;

  expect((await api("/api/projects/transport/save.php", { projects_id: project, vehicles_id: bVehicle, distanceKm: "10" })).json?.result).toBe(false);
  expect((await api("/api/vehicles/save.php", { vehicles_id: bVehicle, vehicles_name: "Taken over" })).json?.result).toBe(false);
  expect((await api("/api/vehicles/archive.php", { vehicles_id: bVehicle, delete: 1 })).json?.result).toBe(false);
  expect(dbQuery<{ n: string; d: number }>("SELECT vehicles_name n, vehicles_deleted d FROM vehicles WHERE vehicles_id = ?", [bVehicle])[0]).toEqual({ n: "B van", d: 0 });
  // B's project can't get a transport line from A's session
  const aVehicle: number = (await ok(api("/api/vehicles/save.php", { vehicles_name: `A van ${run}` }), "A's vehicle")).response.vehicles_id;
  expect((await api("/api/projects/transport/save.php", { projects_id: b.projectId, vehicles_id: aVehicle, distanceKm: "10" })).json?.result).toBe(false);
});

test("a user without the permissions can't see or change vehicles, or add transport", async ({ asA, asLimitedA, tenants: { a } }) => {
  expect((await asLimitedA.page("/vehicles.php")).body).toContain("Oops! Page not found.");
  const limited = call(asLimitedA, a);
  expect((await limited("/api/vehicles/save.php", { vehicles_name: "Not allowed" })).json?.result).toBe(false);
  const vehicle: number = (await ok(call(asA, a)("/api/vehicles/save.php", { vehicles_name: `Perm van ${run}`, vehicles_pricePerKm: "1" }), "vehicle")).response.vehicles_id;
  expect((await limited("/api/projects/transport/save.php", { projects_id: a.projectId, vehicles_id: vehicle, distanceKm: "10" })).json?.result).toBe(false);
  expect((await limited("/api/vehicles/archive.php", { vehicles_id: vehicle, delete: 1 })).json?.result).toBe(false);
});
