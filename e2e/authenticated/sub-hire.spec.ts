import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { book, newProject, newType, type Dates } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/** v2 step 5: sub-hire covers a shortage, records your cost, goes through the warehouse by quantity, and stays internal */

const DATES: Dates = { start: "2036-08-04 09:00:00", end: "2036-08-06 18:00:00" };

const lineOf = (project: number, type: number) =>
  dbQuery<{ id: number }>("SELECT projectsLines_id id FROM projectsLines WHERE projects_id = ? AND assetTypes_id = ? AND projectsLines_deleted = 0", [project, type])[0].id;
const subHire = (session: Session, t: Tenant, project: number, line: number, values: Record<string, unknown>) =>
  session.api("/api/projects/material/subHire.php", { instances_id: t.instanceId, projects_id: project, projectsLines_id: line, ...values } as any);
function supplier(t: Tenant) {
  dbQuery("INSERT INTO clients (clients_name, instances_id, clients_supplier) VALUES (?, ?, 1)", [`Supplier ${Date.now()}`, t.instanceId]);
  return dbQuery<{ id: number }>("SELECT MAX(clients_id) id FROM clients WHERE instances_id = ?", [t.instanceId])[0].id;
}

test("sub-hire covers a shortage, and other jobs see the stock it leaves", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Sub hired", 2);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  expect((await book(asA, a, project, type.id, 5)).json.response.short).toEqual([{ id: lineOf(project, type.id), short: 3 }]);
  const line = lineOf(project, type.id);
  const saved = (await subHire(asA, a, project, line, { quantity: 3, clients_id: supplier(a), reference: "ABC-1", pickup: "2036-08-03 16:00", return: "2036-08-07 10:00", cost: "45.50" })).json;
  expect(saved.response.short).toEqual([]);
  expect(dbQuery<any>("SELECT projectsSubHires_cost cost FROM projectsSubHires WHERE projectsSubHires_id = ?", [saved.response.projectsSubHires_id])[0].cost).toBe(4550);
  // The client still pays the line: nothing about its price changed
  expect(dbQuery<any>("SELECT projectsLines_customPrice p FROM projectsLines WHERE projectsLines_id = ?", [line])[0].p).toBeNull();
  // Too many, or returned before it is picked up
  expect((await subHire(asA, a, project, line, { quantity: 6 })).json.result).toBe(false);
  expect((await subHire(asA, a, project, line, { quantity: 1, pickup: "2036-08-07 10:00", return: "2036-08-03 10:00" })).json.result).toBe(false);

  // The page shows it and the margin; the job's data doesn't give the cost to someone who may not see costs
  const page = (await asA.page(`/project/?id=${project}`)).body;
  expect(page).toContain("Sub-hire costs (1)");
  dbQuery("UPDATE instancePositions SET instancePositions_actions = REPLACE(instancePositions_actions, 'PROJECTS:PROJECT_COSTS:VIEW', 'X') WHERE instances_id = ? AND instancePositions_actions LIKE '%PROJECTS:PROJECT_COSTS:VIEW%'", [a.instanceId]);
  try {
    const data = (await asA.api(`/api/projects/data.php?id=${project}`, { instances_id: a.instanceId })).body;
    expect(data).not.toContain("projectsSubHires_cost");
    expect(data).not.toContain("subHireCost");
    expect((await asA.page(`/project/?id=${project}`)).body).not.toContain("Sub-hire costs");
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = REPLACE(instancePositions_actions, ',X', ',PROJECTS:PROJECT_COSTS:VIEW') WHERE instances_id = ?", [a.instanceId]);
  }
});

test("sub-hired units go through the warehouse by quantity and can't be removed while out", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "Sub steps", 1);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 3);
  const id = (await subHire(asA, a, project, lineOf(project, type.id), { quantity: 2 })).json.response.projectsSubHires_id;
  const steps = async (values: Record<string, unknown>) => (await asA.api("/api/projects/material/subHireSteps.php", { instances_id: a.instanceId, projects_id: project, projectsSubHires_id: id, ...values } as any)).json;
  expect((await steps({ out: 2 })).response.subHire).toMatchObject({ projectsSubHires_out: 2 });
  expect((await steps({ out: 3 })).result).toBe(false);
  const remove = async () => (await asA.api("/api/projects/material/removeSubHire.php", { instances_id: a.instanceId, projects_id: project, projectsSubHires_id: id })).json;
  expect((await remove()).result).toBe(false);
  await steps({ back: 2 });
  expect((await remove()).result).toBe(false);
  await steps({ returned: 1 });
  expect((await remove()).result).toBe(true);
  // Removing a line takes its sub-hires with it
  const again = (await subHire(asA, a, project, lineOf(project, type.id), { quantity: 2 })).json.response.projectsSubHires_id;
  await asA.api("/api/projects/material/remove.php", { instances_id: a.instanceId, projects_id: project, "projectsLines_id[]": lineOf(project, type.id) } as any);
  expect(dbQuery<any>("SELECT projectsSubHires_deleted d FROM projectsSubHires WHERE projectsSubHires_id = ?", [again])[0].d).toBe(1);
});

test("sub-hires stay inside the business", async ({ asA, request, tenants }) => {
  const a = tenants.a;
  const type = newType(a, "Sub other", 1);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 2);
  const line = lineOf(project, type.id);
  const id = (await subHire(asA, a, project, line, { quantity: 1, cost: "10" })).json.response.projectsSubHires_id;
  const asB = await newSession(request, tenants.b.users.full.email, tenants.password);
  expect((await asB.api("/api/projects/material/subHire.php", { projects_id: project, projectsLines_id: line, quantity: 1 })).json.result).toBe(false);
  expect((await asB.api("/api/projects/material/subHireSteps.php", { projects_id: project, projectsSubHires_id: id, out: 1 })).json.result).toBe(false);
  expect((await asB.api("/api/projects/material/removeSubHire.php", { projects_id: project, projectsSubHires_id: id })).json.result).toBe(false);
  // Someone else's supplier can't be used
  const theirs = supplier(tenants.b);
  expect((await subHire(asA, a, project, line, { quantity: 1, clients_id: theirs })).json.result).toBe(false);
  expect(dbQuery<any>("SELECT COUNT(*) n FROM projectsSubHires WHERE projects_id = ? AND projectsSubHires_deleted = 0", [project])[0].n).toBe(1);
  expect(dbQuery<any>("SELECT projectsSubHires_out o FROM projectsSubHires WHERE projectsSubHires_id = ?", [id])[0].o).toBe(0);
});

test("the list asks for quantity, supplier and cost only, shows icons, and counts sub-hire in its totals", async ({ asA, page, tenants: { a, password } }) => {
  const type = newType(a, "Sub totals", 1);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 4);
  const line = lineOf(project, type.id);
  const id = (await subHire(asA, a, project, line, { quantity: 3, cost: "12", reference: "OLD-7", pickup: "2036-08-03 16:00", return: "2036-08-07 10:00" })).json.response.projectsSubHires_id;
  // Saving from the new dialog leaves what was entered before
  expect((await subHire(asA, a, project, line, { projectsSubHires_id: id, quantity: 2, cost: "15" })).json.result).toBe(true);
  expect(dbQuery<any>("SELECT projectsSubHires_reference r, DATE_FORMAT(projectsSubHires_return, '%Y-%m-%d %H:%i') back FROM projectsSubHires WHERE projectsSubHires_id = ?", [id])[0]).toMatchObject({ r: "OLD-7", back: "2036-08-07 10:00" });

  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}#assets-view`);
  const row = page.locator(".materialSubHireRow");
  await expect(row.getByRole("button", { name: "Edit sub-hire" })).toHaveText("");
  await expect(row.getByRole("button", { name: "Remove sub-hire" })).toHaveText("");
  await expect(row.getByRole("button")).toHaveCount(2);
  await expect(row).not.toContainText("OLD-7");
  await expect(page.locator(".materialTable tfoot")).toContainText("4 assets (incl. 2 sub-hired)");
  await expect(page.locator(".materialSubHireTotal")).toContainText(/Sub-hire costs\s*\S*15\.00/);
  await expect(page.locator(".materialSubHireTotal")).toContainText("Material margin");
  await page.locator("#materialTabTotal").click();
  await expect(page.locator("#materialTotal")).toContainText("incl. 2 sub-hired");
  await expect(page.locator("#materialTotal .materialTileInternal")).toHaveCount(2);
  await page.locator("#materialTabList").click();
  await row.getByRole("button", { name: "Edit sub-hire" }).click();
  const dialog = page.locator(".bootbox");
  for (const name of ["quantity", "clients_id", "cost", "comment"]) await expect(dialog.locator(`[name=${name}]`)).toBeAttached();
  await expect(dialog.locator("[name=return]")).toHaveValue("2036-08-07T10:00"); // Due back, optional: what was entered is shown
  for (const name of ["reference", "pickup"]) await expect(dialog.locator(`[name=${name}]`)).toHaveCount(0);

  // Without the cost permission: the count stays, the money doesn't. The client's documents have neither
  dbQuery("UPDATE instancePositions SET instancePositions_actions = REPLACE(instancePositions_actions, 'PROJECTS:PROJECT_COSTS:VIEW', 'X') WHERE instances_id = ? AND instancePositions_actions LIKE '%PROJECTS:PROJECT_COSTS:VIEW%'", [a.instanceId]);
  try {
    const list = (await asA.page(`/project/?id=${project}`)).body;
    expect(list).toContain("incl. 2 sub-hired");
    expect(list).not.toContain("materialSubHireTotal");
    expect(list).not.toContain("materialTileInternal");
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = REPLACE(instancePositions_actions, ',X', ',PROJECTS:PROJECT_COSTS:VIEW') WHERE instances_id = ?", [a.instanceId]);
  }
});
