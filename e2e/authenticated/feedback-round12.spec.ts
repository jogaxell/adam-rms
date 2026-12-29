import fs from "fs";
import os from "os";
import path from "path";
import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { newProject, type Dates } from "../projects";
import { dbQuery, expect, test, type Session, type Tenant } from "../tenants";

/** Documents that were left blank, what bookings cost the business, and calendars that open at the job's dates */

const DATES: Dates = { start: "2035-06-11 08:00:00", end: "2035-06-13 20:00:00" };
async function open(page: Page, email: string, password: string, url: string) {
  await blockOtherSites(page.context());
  await login(page, email, password);
  await page.goto(url);
}
const preview = (id: number) => `/project/projectInvoice.php?pdf=true&type=invoice&preview=true&instancelogo=on&finance=on&prices=on&assets=on&id=${id}`;

test("an invoice is made whatever kind of image the logo is", async ({ page, asA, tenants: { a, password } }) => {
  const folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-logo-"));
  const keys = { FILES_ENABLED: "Enabled", FILES_STORAGE_DRIVER: "Local", FILES_LOCAL_PATH: folder };
  for (const [key, value] of Object.entries(keys)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
  try {
    const logos: [string, string][] = [
      ["logo.gif", "R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7"],
      ["webp.png", "UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoBAAEAAwA0JaQAA3AA/vuUAAA="],
      ["broken.png", Buffer.from("not an image at all").toString("base64")],
    ];
    await open(page, a.users.full.email, password, "/");
    const errors: string[] = [];
    page.on("pageerror", (error) => errors.push(error.message));
    for (const [name, data] of logos) {
      const answer = await asA.request.post("/api/s3files/appUploader.php", { multipart: { typeid: "5", subtype: String(a.instanceId), filename: name, typename: "INSTANCE-LOGO", public: "0", file: { name, mimeType: "image/png", buffer: Buffer.from(data, "base64") } } });
      const body = await answer.json();
      expect(body, name).toMatchObject({ result: true });
      dbQuery("UPDATE instances SET instances_logo = ? WHERE instances_id = ?", [body.response.id, a.instanceId]);
      await page.goto(preview(a.projectId));
      await expect(page.locator("#previewFrame"), name).toHaveAttribute("src", /^blob:/, { timeout: 15000 });
    }
    expect(errors).toEqual([]);
  } finally {
    dbQuery("UPDATE instances SET instances_logo = NULL WHERE instances_id = ?", [a.instanceId]);
    dbQuery("DELETE FROM s3files WHERE s3files_storage = 'Local'");
    dbQuery(`DELETE FROM config WHERE config_key IN ('${Object.keys(keys).join("','")}')`);
    fs.rmSync(folder, { recursive: true, force: true });
  }
});

test("the previews show with the Content Security Policy on, and a failure is said on the page", async ({ page, tenants: { a, password } }) => {
  await open(page, a.users.full.email, password, "/");
  const blocked: string[] = [];
  page.on("console", (message) => { if (/frame-src|Framing/.test(message.text())) blocked.push(message.text()); });
  dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('CSP_ENABLED', 'Enabled')");
  try {
    await page.goto(preview(a.projectId));
    await expect(page.locator("#previewFrame")).toHaveAttribute("src", /^blob:/, { timeout: 15000 });
    await page.goto("/instances/configuration/invoices.php");
    await expect(page.locator("#documentPreviewFrame")).toHaveAttribute("src", /^data:/, { timeout: 15000 });
    expect(blocked).toEqual([]);
  } finally { dbQuery("DELETE FROM config WHERE config_key = 'CSP_ENABLED'"); }
  await page.route("**/pdfImages.js*", (route) => route.fulfill({ contentType: "text/javascript", body: "window.PdfImages = {ready: function () { return Promise.reject(new Error('no luck')); }};" }));
  await page.goto(preview(a.projectId));
  await expect(page.locator("#pdfStatus")).toHaveText("The document could not be made: no luck");
});

test("what crew and vehicles cost is in the margin, for those who may see costs", async ({ page, asA, tenants: { a, password } }) => {
  await asA.page("/instances/resourceTypes.php"); // A business gets its types when first looked at
  const typeId = (kind: string) => dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = ? AND resourceTypes_deleted = 0 LIMIT 1", [a.instanceId, kind])[0].id;
  const main = await newProject(asA, a, a.users.full.id, DATES), sub = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("UPDATE projects SET projects_parent_project_id = ? WHERE projects_id = ?", [main, sub]);
  const save = async (session: Session, t: Tenant, values: Record<string, unknown>) => (await session.api("/api/projects/resources/save.php", { instances_id: t.instanceId, projects_id: main, resourceTypes_id: typeId("vehicle"),
    projectsResources_start: "2035-06-11T08:00", projectsResources_end: "2035-06-11T18:00", projectsResources_priceMethod: "flat", projectsResources_rate: "200", ...values } as any)).json;
  const van = await save(asA, a, { projectsResources_cost: "120,50" });
  expect(van).toMatchObject({ result: true });
  expect(await save(asA, a, { projectsResources_cost: "30", projectsResources_status: "cancelled" })).toMatchObject({ result: true });
  expect(await save(asA, a, { projects_id: sub, projectsResources_cost: "10" })).toMatchObject({ result: true });
  expect((await save(asA, a, { projectsResources_cost: "cheap" })).result).toBe(false);
  const cost = () => dbQuery<{ c: number | null }>("SELECT projectsResources_cost c FROM projectsResources WHERE projectsResources_id = ?", [van.response.projectsResources_id])[0].c;
  expect(cost()).toBe(12050);

  await open(page, a.users.full.email, password, `/project/?id=${main}#payments-view`);
  await expect(page.locator(".costRow", { hasText: "Vehicle costs (1)" })).toContainText("120.50");
  await expect(page.locator(".costRow", { hasText: "Costs of sub-jobs" })).toContainText("10.00");
  await expect(page.locator("#financeMargin")).toContainText("269.50"); // 200 here and 200 on the sub-job, less 130.50
  await page.locator(`tr[data-resourceid="${van.response.projectsResources_id}"] .editResourceButton`).evaluate((button: HTMLElement) => button.click());
  await expect(page.locator("#resourceCost")).toHaveValue("120.50");

  // Never in the job's data or on documents; without the permission it isn't shown, and saving leaves it as it is
  expect((await asA.api(`/api/projects/data.php?id=${main}`, { instances_id: a.instanceId })).body).not.toContain("projectsResources_cost");
  expect((await asA.page(preview(main))).body).not.toContain("120.50");
  dbQuery("UPDATE instancePositions SET instancePositions_actions = REPLACE(instancePositions_actions, 'PROJECTS:PROJECT_COSTS:VIEW', 'X') WHERE instances_id = ?", [a.instanceId]);
  try {
    const body = (await asA.page(`/project/?id=${main}`)).body;
    for (const text of ["Vehicle costs", "resourceCost", "120.50"]) expect(body, text).not.toContain(text);
    expect(await save(asA, a, { projectsResources_id: van.response.projectsResources_id, projectsResources_cost: "1" })).toMatchObject({ result: true });
    expect(cost()).toBe(12050);
  } finally {
    dbQuery("UPDATE instancePositions SET instancePositions_actions = REPLACE(instancePositions_actions, ',X', ',PROJECTS:PROJECT_COSTS:VIEW') WHERE instances_id = ?", [a.instanceId]);
  }
});

test("calendars of empty date boxes on a job open at its dates", async ({ page, asA, tenants: { a, password } }) => {
  const job = await newProject(asA, a, a.users.full.id, DATES);
  await open(page, a.users.full.email, password, `/project/?id=${job}#resources-view`);
  await page.locator("#newResourceButton").click();
  await expect(page.locator("#resourceModal")).toBeVisible();
  await page.evaluate(() => { for (const id of ["resourceStart", "resourceEnd"]) (document.getElementById(id) as HTMLInputElement).value = ""; });
  const calendar = page.locator(".daterangepicker:visible"), shown = () => calendar.locator(".drp-calendar.left").evaluate((left) => `${(left.querySelector(".yearselect") as HTMLSelectElement).value}-${Number((left.querySelector(".monthselect") as HTMLSelectElement).value) + 1}`);
  await page.locator("#resourceStartShown").click();
  expect(await shown()).toBe("2035-6");
  await calendar.locator(".cancelBtn").click();
  // An end opens next to its start
  await page.evaluate(() => { (document.getElementById("resourceStart") as HTMLInputElement).value = "2035-09-02T10:00"; });
  await page.locator("#resourceEndShown").click();
  expect(await shown()).toBe("2035-9");
});
