import fs from "fs";
import net from "net";
import os from "os";
import path from "path";
import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { newProject, type Dates } from "../projects";
import { dbQuery, expect, test, type Session, type Tenant } from "../tenants";

/**
 * Periods on the project page (with a business's default ones for new jobs), the Crewmail's page orientations and
 * timeline, sending it as one email, and new versions showing up in the job's files without a reload.
 */

const DATES: Dates = { start: "2036-03-01 08:00:00", end: "2036-03-04 20:00:00" };
const periodsOf = (project: number) =>
  dbQuery<{ name: string; s: string | null; e: string | null }>("SELECT projectsPeriods_name name, projectsPeriods_start s, projectsPeriods_end e FROM projectsPeriods WHERE projects_id = ? AND projectsPeriods_deleted = 0 ORDER BY projectsPeriods_rank, projectsPeriods_id", [project]);
const crewType = (t: Tenant) => dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank, resourceTypes_id LIMIT 1", [t.instanceId])[0].id;

async function openProject(page: Page, email: string, password: string, project: number, hash = "") {
  await blockOtherSites(page.context());
  // The PDF library comes from a CDN: a stand-in that makes a small PDF is enough to store and send one
  await page.route(/static-assets\/npm\/pdfmake\//, (route) => route.fulfill({
    contentType: "application/javascript",
    body: route.request().url().includes("vfs_fonts") ? "" : 'window.pdfMake = {createPdf: function () { return {getBlob: function (done) { done(new Blob(["%PDF-1.4 e2e"], {type: "application/pdf"})); }, download: function () {}}; }};',
  }));
  await login(page, email, password);
  await page.goto(`/project/?id=${project}${hash}`);
}

test("a new job starts with the business's default periods, timed from its dates", async ({ asA, asLimitedA, tenants: { a } }) => {
  const save = (session: Session, periods: string) => session.api("/api/instances/editDefaultPeriods.php", { instances_id: a.instanceId, periods });
  try {
    expect((await save(asLimitedA, "Nope")).json?.result).not.toBe(true);
    expect((await save(asA, "Load-in\n\n Show \nLoad-out")).json.response.periods).toEqual(["Load-in", "Show", "Load-out"]);
    expect((await asA.page("/instances/jobSettings.php")).body).toContain('id="defaultPeriodList"');
    const project = await newProject(asA, a, a.users.full.id, DATES);
    // Without the dates of use, the times can't be told yet
    expect(periodsOf(project)).toEqual(["Load-in", "Show", "Load-out"].map((name) => ({ name, s: null, e: null })));
    expect((await asA.api("/api/projects/changeProjectDates.php", { instances_id: a.instanceId, projects_id: project, projects_dates_use_start: "2036-03-02 10:00:00", projects_dates_use_end: "2036-03-03 22:00:00" })).json.result).toBe(true);
    expect(periodsOf(project)).toEqual([
      { name: "Load-in", s: "2036-03-01 08:00:00", e: "2036-03-02 10:00:00" },
      { name: "Show", s: "2036-03-02 10:00:00", e: "2036-03-03 22:00:00" },
      { name: "Load-out", s: "2036-03-03 22:00:00", e: "2036-03-04 20:00:00" },
    ]);
    expect((await save(asA, "")).json.result).toBe(true);
    expect(periodsOf(await newProject(asA, a, a.users.full.id, DATES))).toEqual([]);
  } finally {
    dbQuery("UPDATE instances SET instances_defaultPeriods = NULL WHERE instances_id = ?", [a.instanceId]);
  }
});

test("periods are added, renamed, ordered and removed on the project page", async ({ page, asA, tenants: { a, password } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await openProject(page, a.users.full.email, password, project);
  const card = page.locator("#periodsCard");
  const rows = card.locator("tbody tr");
  const add = async (name: string, from: string, to: string) => {
    await page.locator("#periodAdd").click();
    const inputs = rows.last().locator("input");
    await inputs.nth(1).fill(from);
    await inputs.nth(2).fill(to);
    await inputs.nth(0).fill(name);
  };
  await add("Load-in", "2036-03-01T08:00", "2036-03-01T12:00");
  await add("Show", "2036-03-01T12:00", "2036-03-01T18:00");
  await expect.poll(() => periodsOf(project).map((p) => p.name)).toEqual(["Load-in", "Show"]);
  await rows.nth(1).locator(".periodUp").click();
  await rows.nth(0).locator("input").nth(0).fill("Concert");
  await expect.poll(() => periodsOf(project).map((p) => p.name)).toEqual(["Concert", "Load-in"]);
  await rows.nth(1).locator(".periodRemove").click();
  await page.locator(".bootbox .btn-danger").click();
  await expect.poll(() => periodsOf(project).map((p) => p.name)).toEqual(["Concert"]);
  // Once on the page, above the comments, and not on the Crew tab any more
  await expect(page.locator("#periodsCard")).toHaveCount(1);
  await expect(page.locator("#crew-view #periodsCard")).toHaveCount(0);
  expect(errors).toEqual([]);
});

test("the booking dialog has role, people and day rate right under the title", async ({ asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  const html = (await asA.page(`/project/?id=${project}`)).body;
  const at = (id: string) => html.indexOf(`id="${id}"`);
  const order = ["resourceTitle", "resourceRole", "resourceQuantity", "resourceDayRate", "resourcePeriodGroup", "resourceStart"].map(at);
  expect(order.every((position) => position > 0)).toBe(true);
  expect(order).toEqual([...order].sort((x, y) => x - y));
});

test("only the schedule pages of the Crewmail are landscape, and the timeline is on them and on the page", async ({ page, asA, tenants: { a, password } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  expect((await asA.api("/api/projects/crewmail/periods.php", { instances_id: a.instanceId, projects_id: project, periods: [{ id: "", name: "Show", start: "2036-03-01 10:00", end: "2036-03-01 18:00" }] })).json.result).toBe(true);
  const booked = (await asA.api("/api/projects/resources/save.php", { instances_id: a.instanceId, projects_id: project, resourceTypes_id: crewType(a), projectsResources_start: "2036-03-01T09:00", projectsResources_end: "2036-03-01T19:00", people: [String(a.users.full.id)] })).json;
  expect(booked.result).toBe(true);
  const data = (await asA.api("/api/projects/crewmail/data.php", { instances_id: a.instanceId, projects_id: project })).json.response;
  await openProject(page, a.users.full.email, password, project, "#crew-view");
  await expect(page.locator("#cmTimeline .tl-row:not(.tl-head)")).toHaveCount(1);
  await expect(page.locator("#cmTimeline .tl-bar:not(.tl-period)")).toHaveCount(1);
  await expect(page.locator("#cmTimeline .tl-bar.tl-period")).toHaveText("Show");

  const pdf = await page.evaluate((d) => {
    const doc = (window as any).CrewmailPdf.docDefinition(d);
    const turned = doc.content.map((node: any, i: number) => [i, node.pageOrientation, node.pageBreak]).filter((n: any[]) => n[1]);
    const svg = doc.content.find((node: any) => node.svg);
    // What the turned page starts with, and whether the schedule is there before it
    const first = turned.length ? turned[0][0] : -1;
    return { orientation: doc.pageOrientation, turned, title: doc.content[first]?.text, expected: d.settings.texts.schedule, svgs: doc.content.map((node: any, i: number) => (node.svg ? i > first : null)).filter((x: any) => x !== null), svg: svg?.svg ?? "" };
  }, data);
  expect(pdf.orientation).toBe("portrait");
  expect(pdf.turned.map((n: any[]) => n.slice(1))).toEqual([["landscape", "before"]]);
  expect(pdf.title).toBe(pdf.expected);
  expect(pdf.svgs).toEqual([true]);
  expect(pdf.svg).toContain("<rect");
  expect(pdf.svg).toContain("Show");
});

test.describe("sending the Crewmail", () => {
  type Email = { to: string[]; data: string };
  const emails: Email[] = [];
  const mailServer = net.createServer((socket) => {
    let buffer = "";
    let inData = false;
    let message: Email = { to: [], data: "" };
    socket.write("220 e2e\r\n");
    socket.on("data", (chunk) => {
      buffer += chunk.toString();
      let end: number;
      while ((end = buffer.indexOf("\r\n")) >= 0) {
        const line = buffer.slice(0, end);
        buffer = buffer.slice(end + 2);
        if (inData) {
          if (line === ".") {
            inData = false;
            emails.push(message);
            message = { to: [], data: "" };
            socket.write("250 ok\r\n");
          } else message.data += line + "\n";
          continue;
        }
        const command = line.slice(0, 4).toUpperCase();
        if (command === "RCPT") message.to.push(line.replace(/^.*<(.*)>.*$/, "$1").toLowerCase());
        if (command === "DATA") {
          inData = true;
          socket.write("354 go on\r\n");
        } else if (command === "QUIT") socket.end("221 bye\r\n");
        else socket.write("250 ok\r\n");
      }
    });
  });
  const KEYS = ["EMAILS_ENABLED", "EMAILS_PROVIDER", "EMAILS_SMTP_SERVER", "EMAILS_SMTP_PORT", "EMAILS_SMTP_ENCRYPTION", "EMAILS_FROMEMAIL", "FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH"];
  let previous: { config_key: string; config_value: string }[] = [];
  let folder = "";
  const set = (key: string, value: string) => dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);

  test.beforeAll(async () => {
    previous = dbQuery(`SELECT config_key, config_value FROM config WHERE config_key IN (${KEYS.map(() => "?")})`, KEYS);
    folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-crewmail-"));
    await new Promise<void>((resolve) => mailServer.listen(0, "127.0.0.1", resolve));
    const values = [ "Enabled", "SMTP", "127.0.0.1", String((mailServer.address() as net.AddressInfo).port), "None", "e2e@example.com", "Enabled", "Local", folder ];
    KEYS.forEach((key, i) => set(key, values[i]));
  });
  test.afterAll(() => {
    for (const key of KEYS) dbQuery("DELETE FROM config WHERE config_key = ?", [key]);
    for (const row of previous) set(row.config_key, row.config_value);
    mailServer.close();
    fs.rmSync(folder, { recursive: true, force: true });
  });

  test("recipients can be removed and added, everyone gets one email, and the file shows without a reload", async ({ page, asA, tenants: { a, password } }) => {
    const project = await newProject(asA, a, a.users.full.id, DATES);
    dbQuery("INSERT INTO crewExternal (instances_id, crewExternal_name1, crewExternal_name2, crewExternal_email, crewExternal_created) VALUES (?, 'Send', 'Extern', 'send-extern@example.com', NOW())", [a.instanceId]);
    const external = dbQuery<{ id: number }>("SELECT MAX(crewExternal_id) id FROM crewExternal WHERE instances_id = ?", [a.instanceId])[0].id;
    const booked = (await asA.api("/api/projects/resources/save.php", { instances_id: a.instanceId, projects_id: project, resourceTypes_id: crewType(a), projectsResources_quantity: 2, projectsResources_start: "2036-03-01T09:00", projectsResources_end: "2036-03-01T19:00", people: [String(a.users.limited.id), `e${external}`] })).json;
    expect(booked.result).toBe(true);
    emails.length = 0;

    await openProject(page, a.users.full.email, password, project, "#crew-view");
    await page.evaluate(() => ((window as any).e2eSamePage = true));
    await page.locator("#cmCreate").click();
    await expect(page.locator("#cmStatus")).toContainText("Version 1 is in the job's files.");
    await expect(page.locator("#projectFilesCard")).toContainText("v1");
    expect(await page.evaluate(() => (window as any).e2eSamePage)).toBe(true);

    await page.locator("#cmSend").click();
    const modal = page.locator("#cmSendModal");
    await expect(modal.locator(".cmRecipient")).toHaveCount(2);
    await expect(modal.locator("#cmSubject")).not.toHaveValue("");
    await expect(modal.locator("#cmText")).toHaveValue(/Hello everyone/);
    await modal.locator(".cmRecipient", { hasText: "send-extern@example.com" }).locator(".cmRecipientRemove").click();
    await modal.locator("#cmExtraEmail").fill("not an address");
    await modal.locator("#cmExtraAdd").click();
    await expect(modal.locator("#cmExtraError")).not.toBeEmpty();
    await modal.locator("#cmExtraEmail").fill("on-the-fly@example.com");
    await modal.locator("#cmExtraAdd").click();
    await expect(modal.locator(".cmRecipient")).toHaveCount(2);
    await modal.locator("#cmSubject").fill("Crewmail e2e");
    await modal.locator("#cmSendGo").click();
    await expect(page.locator("#cmStatus")).toContainText("Sent one email to");

    expect(emails).toHaveLength(1);
    expect([...emails[0].to].sort()).toEqual([a.users.full.email, a.users.limited.email, "on-the-fly@example.com"].map((e) => e.toLowerCase()).sort());
    expect(emails[0].data).toContain("Crewmail e2e");
    expect(emails[0].data).toContain("application/pdf");
    // In blind copy: their addresses aren't in the message
    expect(emails[0].data).not.toContain("on-the-fly@example.com");
    expect(dbQuery<{ n: number }>("SELECT COUNT(*) n FROM auditLog WHERE auditLog_actionType = 'CREWMAIL' AND projects_id = ? AND auditLog_actionData LIKE '%on-the-fly@example.com%'", [project])[0].n).toBe(1);
  });
});
