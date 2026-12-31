import fs from "fs";
import { execFileSync } from "child_process";
import path from "path";
import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { auditOpen, auditPage, auditStates, summarise, type Finding } from "../contrast";
import { APP_ENV, PHP_BINARY, TEST_USER } from "../env";
import { login } from "../fixtures";
import { businessPages, serverPages, labelTemplate } from "../pages";
import { dbQuery, expect, test, type Tenant } from "../tenants";

/**
 * Text must be readable in dark and light mode: 4.5:1 against its background (3:1 when large), see ../contrast.ts.
 * By default a set of representative pages is checked. CONTRAST_FULL=1 checks every page in ../pages.ts and the demo
 * business's records (bin/demo-data.php) as well; CONTRAST_REPORT=<file> writes what it finds there as JSON.
 */
const FULL = !!process.env.CONTRAST_FULL;
const MODES = [
  { name: "dark", dark: 1, calendar: "timeline" },
  { name: "light", dark: 0, calendar: "classic" },
] as const;
const DEFAULTS = { dark: 0, calendar: "timeline" };

/** Between them these have every kind of component the app uses */
const KEY_PAGES: ((t: Tenant) => string)[] = [
  () => "/",
  (t) => `/asset.php?id=${t.assetTypeId}`,
  (t) => `/asset.php?id=${t.assetTypeId}&asset=${t.assetId}`,
  () => "/assets.php",
  () => "/clients.php",
  () => "/search.php?term=E2E_TENANT",
  () => "/user.php",
  () => "/instances/calendar.php",
  () => "/instances/permissions.php",
  () => "/instances/projectStatuses.php",
  () => "/instances/settings.php",
  () => "/instances/jobSettings.php",
  () => "/instances/stats.php",
  () => "/instances/users.php",
  () => "/location/",
  () => "/maintenance/",
  (t) => `/maintenance/job.php?id=${t.maintenanceJobId}`,
  () => "/maintenance/barcode.php",
  () => "/maintenance/barcodeGenerator.php?all",
  (t) => `/maintenance/labelDesigner.php?id=${labelTemplate(t)}`,
  () => "/inspections/",
  () => "/project/list.php",
  () => "/project/new.php",
  (t) => `/project/?id=${t.projectId}`,
  (t) => `/project/?id=${t.projectId}&list`,
  (t) => `/training/module.php?id=${t.moduleId}`,
  (t) => `/cms/?p=${t.cmsPageId}`,
];

function setMode(userId: number, mode: { dark: number; calendar: string }) {
  dbQuery("UPDATE users SET users_dark_mode = ?, users_calendarStyle = ? WHERE users_userid = ?", [mode.dark, mode.calendar, userId]);
}

function report(mode: string, findings: Finding[]) {
  if (process.env.CONTRAST_REPORT) {
    const file = process.env.CONTRAST_REPORT.replace(/(\.json)?$/, `-${mode}.json`);
    fs.writeFileSync(file, JSON.stringify(findings, null, 1));
    fs.writeFileSync(file.replace(/\.json$/, ".txt"), summarise(findings).join("\n") + "\n");
  }
  expect.soft(summarise(findings), `unreadable text in ${mode} mode`).toEqual([]);
}

/** The dashboard while it is being arranged, and the dialogs scripts build on the fly */
async function auditSpecials(page: Page) {
  const findings: Finding[] = [];
  findings.push(...(await auditPage(page, "/")));
  const customise = page.locator("#dashEdit");
  if (await customise.count()) {
    await customise.click();
    findings.push(...(await auditOpen(page, "/", "editing", "body")));
  }
  await page.evaluate(() => {
    const w = window as any;
    w.bootbox.prompt({ title: "Prompt", message: "A message <span class='text-muted'>with a hint</span>", callback: () => {} });
  });
  findings.push(...(await auditOpen(page, "/", "bootbox", ".bootbox")));
  await page.evaluate(() => { (window as any).jQuery(".bootbox").modal("hide").remove(); (window as any).jQuery(".modal-backdrop").remove(); });
  await page.evaluate(() => { (window as any).Swal.fire({ title: "Title", text: "Some text", type: "warning", showCancelButton: true }); });
  findings.push(...(await auditOpen(page, "/", "sweetalert", ".swal2-container")));
  await page.evaluate(() => { (window as any).Swal.close(); (window as any).Swal.fire({ toast: true, position: "top-end", title: "Saved", type: "success" }); });
  findings.push(...(await auditOpen(page, "/", "toast", ".swal2-container")));
  return findings;
}

/** Both calendar styles (the user's choice), in the month, week and list views */
async function auditCalendars(page: Page, userId: number, mode: (typeof MODES)[number]) {
  const findings: Finding[] = [];
  for (const calendar of ["timeline", "classic"]) {
    setMode(userId, { ...mode, calendar });
    findings.push(...(await auditPage(page, "/instances/calendar.php", `calendar (${calendar})`)));
    for (const view of ["timeGridWeek", "listYear"]) {
      await page.locator(`.fc-${view}-button`).first().click();
      findings.push(...(await auditOpen(page, `calendar (${calendar})`, view, ".fc")));
    }
  }
  return findings;
}

for (const mode of MODES) {
  test.describe(`${mode.name} mode`, () => {
    test(`text is readable on the key pages`, async ({ page, tenants: { a, password } }) => {
      test.setTimeout(900_000);
      setMode(a.users.full.id, mode);
      try {
        await blockOtherSites(page.context());
        await login(page, a.users.full.email, password);
        const findings: Finding[] = [];
        for (const url of KEY_PAGES) {
          findings.push(...(await auditPage(page, url(a))));
          findings.push(...(await auditStates(page, url(a))));
        }
        findings.push(...(await auditSpecials(page)));
        findings.push(...(await auditCalendars(page, a.users.full.id, mode)));
        report(mode.name, findings);
      } finally {
        setMode(a.users.full.id, DEFAULTS);
      }
    });

    test(`the login page is readable`, async ({ page }) => {
      await blockOtherSites(page.context());
      await page.emulateMedia({ colorScheme: mode.name });
      const findings = await auditPage(page, "/login/");
      findings.push(...(await auditPage(page, "/login/?signup")));
      report(`${mode.name}-login`, findings);
    });

    test(`text is readable on every page`, async ({ page, tenants: { a, password }, browser }) => {
      test.skip(!FULL, "set CONTRAST_FULL=1 for the full crawl");
      test.setTimeout(3_600_000);
      execFileSync(PHP_BINARY, ["bin/demo-data.php"], { cwd: path.resolve(__dirname, "../.."), env: { ...process.env, ...APP_ENV } });
      const [admin] = dbQuery<{ id: number }>("SELECT users_userid id FROM users WHERE users_email = ?", [TEST_USER.email]);
      setMode(a.users.full.id, mode);
      setMode(admin.id, mode);
      try {
        await blockOtherSites(page.context());
        await login(page, a.users.full.email, password);
        const findings: Finding[] = [];
        const visit = async (url: string, name = url) => {
          try {
            findings.push(...(await auditPage(page, url, name)));
            findings.push(...(await auditStates(page, name)));
          } catch (error) {
            console.log(`could not audit ${name}: ${(error as Error).message.split("\n")[0]}`);
          }
        };
        page.on("dialog", (dialog) => dialog.accept());
        for (const c of businessPages) await visit(c.url(a));
        await visit("/user.php");

        const context = await browser.newContext();
        await blockOtherSites(context);
        const own = await context.newPage();
        await login(own, TEST_USER.email, TEST_USER.password);
        await adminCrawl(own, findings);
        await context.close();
        report(`${mode.name}-full`, findings);
      } finally {
        setMode(a.users.full.id, DEFAULTS);
        setMode(admin.id, DEFAULTS);
      }
    });
  });
}

/** The server pages, and the demo business's records, as the super admin */
async function adminCrawl(page: Page, findings: Finding[]) {
  const visit = async (url: string) => {
    try {
      findings.push(...(await auditPage(page, url, `demo ${url}`)));
      findings.push(...(await auditStates(page, `demo ${url}`)));
    } catch (error) {
      console.log(`could not audit ${url}: ${(error as Error).message.split("\n")[0]}`);
    }
  };
  const [demo] = dbQuery<{ id: number }>("SELECT instances_id id FROM instances WHERE instances_name = 'Demo Veranstaltungstechnik' AND instances_deleted = 0");
  await page.request.post("/api/instances/switch.php", { form: { instances_id: String(demo.id) } });
  const ids = (sql: string) => dbQuery<Record<string, number>>(sql, [demo.id]);
  const urls = [...serverPages, "/", "/assets.php", "/clients.php", "/vehicles.php", "/packages.php", "/ledger.php", "/location/", "/maintenance/",
    "/maintenance/barcode.php", "/inspections/", "/inspections/templates.php", "/project/list.php", "/training/", "/instances/calendar.php",
    "/instances/users.php", "/instances/stats.php", "/instances/projectStatuses.php", "/instances/projectTypes.php", "/instances/resourceTypes.php",
    "/instances/crewRoles.php", "/instances/externalCrew.php", "/instances/configuration/pricing.php", "/project/crew/vacancies.php"];
  for (const { id } of ids("SELECT projects_id id FROM projects WHERE instances_id = ? AND projects_deleted = 0")) urls.push(`/project/?id=${id}`, `/project/?id=${id}&list`);
  for (const { type, asset } of ids("SELECT assetTypes_id type, MIN(assets_id) asset FROM assets WHERE instances_id = ? AND assets_deleted = 0 GROUP BY assetTypes_id ORDER BY assetTypes_id LIMIT 4")) {
    urls.push(`/asset.php?id=${type}`, `/asset.php?id=${type}&asset=${asset}`);
  }
  for (const { id } of ids("SELECT locations_id id FROM locations WHERE instances_id = ? AND locations_deleted = 0 LIMIT 2")) urls.push(`/location/warehouse.php?id=${id}`);
  for (const { id } of ids("SELECT maintenanceJobs_id id FROM maintenanceJobs WHERE instances_id = ? AND maintenanceJobs_deleted = 0")) urls.push(`/maintenance/job.php?id=${id}`);
  for (const { id } of ids("SELECT inspectionRecords_id id FROM inspectionRecords WHERE instances_id = ? ORDER BY inspectionRecords_id LIMIT 2")) urls.push(`/inspections/record.php?id=${id}`);
  for (const { asset, template } of ids("SELECT assets_id asset, inspectionTemplates_id template FROM inspectionRecords WHERE instances_id = ? LIMIT 1")) urls.push(`/inspections/inspect.php?asset=${asset}&template=${template}`);
  for (const { id } of ids("SELECT cmsPages_id id FROM cmsPages WHERE instances_id = ? AND cmsPages_deleted = 0")) urls.push(`/cms/?p=${id}`, `/cms/edit.php?p=${id}`);
  for (const url of urls) await visit(url);
}
