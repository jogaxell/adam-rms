import { documentSummary, type Dates, expectFinances, type Finances, newProject } from "../projects";
import { dbQuery, expect, formData, test, type Session, type Tenant } from "../tenants";

/**
 * Sub-jobs in the parent's finances (fork): each sub-job's total (equipment after discounts, sales, hires, staff and
 * transport - before its payments) counts towards its parent as "Jobs", like transport: in the totals, the running
 * totals, the Finance tab and invoices. Only the total, none of the sub-job's kit.
 */

const DATES: Dates = { start: "2037-06-01 08:00:00", end: "2037-06-03 20:00:00" };
const run = Date.now().toString(36).toUpperCase();
const call = (session: Session, t: Tenant) => (endpoint: string, params: Parameters<Session["api"]>[1]) => session.api(endpoint, { instances_id: t.instanceId, ...params });
async function ok(response: Promise<{ json: any }>, what: string) {
  const json = (await response).json;
  expect(json, what).toMatchObject({ result: true });
  return json;
}
async function finances(session: Session, t: Tenant, projectId: number) {
  const f = (await call(session, t)("/api/projects/data.php", { id: projectId })).json.response.FINANCIALS;
  const amount = (money: { amount: string }) => Number(money.amount);
  const worked: Finances = {
    subTotal: amount(f.prices.subTotal), discounts: amount(f.prices.discounts), total: amount(f.prices.total),
    received: amount(f.payments.received.total), sales: amount(f.payments.sales.total), subHire: amount(f.payments.subHire.total),
    staff: amount(f.payments.staff.total), grandTotal: amount(f.payments.total), value: amount(f.value), mass: Number(f.mass),
  };
  return { worked, jobs: amount(f.payments.subJobs.total), ledger: f.payments.subJobs.ledger as any[] };
}
const withJobs = (base: Finances, jobs: number): Finances => ({ ...base, grandTotal: base.grandTotal + jobs });
const subJobsCache = (projectId: number) => Number(dbQuery<{ s: string }>("SELECT projectsFinanceCache_subJobsTotal s FROM projectsFinanceCache WHERE projects_id = ? ORDER BY projectsFinanceCache_timestamp DESC, projectsFinanceCache_id DESC LIMIT 1", [projectId])[0].s);

test("a sub-job's total counts towards its parent as Jobs, and follows every change", async ({ asA, tenants: { a } }) => {
  const api = call(asA, a);
  const parent = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [`Festival ${run}`, parent]);
  const base = (await finances(asA, a, parent)).worked;
  await expectFinances(asA, a, parent, base);

  const sub = (await ok(api("/api/projects/new.php", { projects_name: `Stage A ${run}`, projects_manager: a.users.full.id, projectsType_id: a.projectTypeId, projects_parent_project_id: parent }), "sub-job")).response.projects_id;
  // A line and a discount on the sub-job: 2 x 60.00 less 25% = 90.00
  const line = (await ok(api("/api/projects/material/addText.php", { projects_id: sub, name: "PA", quantity: "2", customPrice: "60", discount: "25" }), "line")).response.line;
  let parentNow = await finances(asA, a, parent);
  expect(parentNow.jobs).toBe(9000);
  expect(parentNow.ledger).toMatchObject([{ projects_id: sub, projects_name: `Stage A ${run}`, total: { amount: "9000" } }]);
  // Nothing of the sub-job's kit on the parent
  expect(parentNow.worked.subTotal).toBe(base.subTotal);
  await expectFinances(asA, a, parent, withJobs(base, 9000));
  expect(subJobsCache(parent)).toBe(9000);

  // A change on the sub-job reaches the parent's running totals straight away
  await ok(api("/api/projects/material/edit.php", { projects_id: sub, changes: JSON.stringify([{ id: line, quantity: "4" }]) }), "changing");
  await expectFinances(asA, a, parent, withJobs(base, 18000));
  // A payment received on the sub-job counts towards the main job: less is outstanding there too, though it stays
  // recorded on the sub-job
  await ok(api("/api/projects/newPayment.php", { formData: formData({ projects_id: sub, payments_amount: "50.00", payments_type: 1, payments_date: "2037-06-01" }) }), "payment");
  expect((await finances(asA, a, sub)).worked.received).toBe(5000);
  await expectFinances(asA, a, parent, withJobs(base, 13000));
  expect(subJobsCache(parent)).toBe(13000);

  // A second sub-job adds to it; the invoice and the Finance tab show Jobs
  const sub2 = (await ok(api("/api/projects/new.php", { projects_name: `Stage B ${run}`, projects_manager: a.users.full.id, projectsType_id: a.projectTypeId, projects_parent_project_id: parent }), "second sub-job")).response.projects_id;
  await ok(api("/api/projects/material/addText.php", { projects_id: sub2, name: "Lights", customPrice: "100" }), "line 2");
  await expectFinances(asA, a, parent, withJobs(base, 23000));
  const summary = await documentSummary(asA, parent, "invoice");
  expect(summary["Jobs"]).toBe("£280.00");
  expect(summary["Payments Received to Date"]).toBe("-£50.00");
  const page = (await asA.page(`/project/?id=${parent}`)).body;
  expect(page).toContain('id="subJobsCard"');
  expect(page).toContain(`Stage B ${run}`);
  const invoice = (await asA.page(`/project/projectInvoice.php?id=${parent}&type=invoice&finance=1&prices=1&subJobs=1`)).body;
  expect(invoice).toContain(`Stage\\u0020A\\u0020${run}`); // The PDF's texts are JS-escaped
  expect(invoice).not.toContain('"4x PA"');
  // A sub-job has no Jobs of its own
  expect((await finances(asA, a, sub)).jobs).toBe(0);

  // Taking a sub-job out, putting it back, deleting it
  await ok(api("/api/projects/changeSubProject.php", { projects_id: sub2, projects_parent_project_id: -1 }), "unlinking");
  await expectFinances(asA, a, parent, withJobs(base, 13000));
  await ok(api("/api/projects/changeSubProject.php", { projects_id: sub2, projects_parent_project_id: parent }), "linking");
  await expectFinances(asA, a, parent, withJobs(base, 23000));
  await ok(api("/api/projects/delete.php", { projects_id: sub2 }), "deleting");
  await expectFinances(asA, a, parent, withJobs(base, 13000));

  // A sub-job whose type has no finance doesn't count
  dbQuery("INSERT INTO projectsTypes (instances_id, projectsTypes_name, projectsTypes_config_finance) VALUES (?, ?, 0)", [a.instanceId, `No finance ${run}`]);
  const noFinance = dbQuery<{ id: number }>("SELECT MAX(projectsTypes_id) id FROM projectsTypes WHERE instances_id = ?", [a.instanceId])[0].id;
  await ok(api("/api/projects/changeProjectType.php", { projects_id: sub, projectsTypes_id: noFinance }), "type without finance");
  await expectFinances(asA, a, parent, base);
  await ok(api("/api/projects/changeProjectType.php", { projects_id: sub, projectsTypes_id: a.projectTypeId }), "type back");
  await expectFinances(asA, a, parent, withJobs(base, 13000));
  dbQuery("UPDATE projectsTypes SET projectsTypes_deleted = 1 WHERE projectsTypes_id = ?", [noFinance]);

  // A project can't be its own parent
  expect((await api("/api/projects/changeSubProject.php", { projects_id: parent, projects_parent_project_id: parent })).json?.result).toBe(false);
});
