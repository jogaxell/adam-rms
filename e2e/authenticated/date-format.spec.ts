import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { dbQuery, expect, test, type Tenant } from "../tenants";

/**
 * Date and time format per user (fork): chosen on the account page, DD.MM.YYYY and 24 hours to begin with. It changes
 * what is shown and typed; what reaches the database is the same whatever the format.
 */

const prefs = (t: Tenant) => dbQuery<{ d: string; t: string }>("SELECT users_dateFormat d, users_timeFormat t FROM users WHERE users_userid = ?", [t.users.full.id])[0];
const dates = (projectId: number) => dbQuery<{ s: string; e: string }>(
  "SELECT DATE_FORMAT(projects_dates_use_start, '%Y-%m-%d %H:%i') s, DATE_FORMAT(projects_dates_use_end, '%Y-%m-%d %H:%i') e FROM projects WHERE projects_id = ?", [projectId])[0];

const standard = ({ tenants: { a } }: { tenants: { a: Tenant } }) =>
  void dbQuery("UPDATE users SET users_dateFormat = 'DD.MM.YYYY', users_timeFormat = '24' WHERE users_userid = ?", [a.users.full.id]);
test.beforeEach(standard);
test.afterEach(standard);

test("the format is chosen on the account page and followed by pages and pickers", async ({ page, asA, tenants: { a, password } }) => {
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  const projectId = await newProject(asA, a, a.users.full.id, { start: "2037-03-04 08:00:00", end: "2037-03-05 20:00:00" });
  expect(prefs(a)).toEqual({ d: "DD.MM.YYYY", t: "24" });

  // DD.MM.YYYY and 24 hours: typed into the job's date box, the 4th of March stays the 4th of March
  await page.goto(`/project/?id=${projectId}`);
  const useDates = page.locator("#datePickerInput");
  await useDates.click();
  const picker = page.locator(".daterangepicker:visible");
  await expect(picker.locator(".hourselect").first().locator("option")).toHaveCount(24);
  await expect(picker.locator(".ampmselect")).toHaveCount(0);
  await useDates.fill("02.03.2037 15:00 - 04.03.2037 18:30");
  await useDates.press("End"); // The picker reads what was typed on each key
  await Promise.all([page.waitForEvent("load"), page.locator(".daterangepicker:visible .applyBtn").click()]);
  expect(dates(projectId)).toEqual({ s: "2037-03-02 15:00", e: "2037-03-04 18:30" });
  await expect(page.locator("#datePickerInput")).toHaveValue("02.03.2037 15:00 - 04.03.2037 18:30");

  // A native date-time input gets the same box; its own value stays in the machine format
  await page.locator('a.nav-link[href="#crew-view"]').click();
  await page.locator("#bookCrewButton").click();
  await expect(page.locator("#resourceModal")).toBeVisible();
  const start = page.locator("#resourceStartShown");
  await expect(start).toBeVisible();
  await expect(start).toHaveValue("04.03.2037 08:00");
  await start.fill("06.03.2037 14:15");
  await start.press("Tab");
  await expect(page.locator("#resourceStart")).toHaveValue("2037-03-06T14:15");
  // ...and a script or a test that sets the input shows in the box
  await page.locator("#resourceEnd").fill("2037-03-07T09:45");
  await expect(page.locator("#resourceEndShown")).toHaveValue("07.03.2037 09:45");

  // Another format, saved as chosen
  await page.goto("/user.php");
  await page.locator('.nav-link[href="#account"]').click();
  await expect(page.locator("#users_dateFormat")).toHaveValue("DD.MM.YYYY");
  await page.locator("#users_dateFormat").selectOption("MM/DD/YYYY");
  await page.locator("#users_timeFormat").selectOption("12");
  expect(prefs(a)).toEqual({ d: "DD.MM.YYYY", t: "24" }); // Not before Save
  await Promise.all([page.waitForEvent("load"), page.locator("#account-form [type=submit]").click()]);
  expect(prefs(a)).toEqual({ d: "MM/DD/YYYY", t: "12" });

  await page.goto(`/project/?id=${projectId}`);
  await expect(useDates).toHaveValue("03/02/2037 3:00 pm - 03/04/2037 6:30 pm");
  await useDates.fill("03/08/2037 9:00 am - 03/09/2037 1:45 pm");
  await useDates.press("End"); // The picker reads what was typed on each key
  await expect(page.locator(".daterangepicker:visible .ampmselect").first()).toBeVisible();
  await Promise.all([page.waitForEvent("load"), page.locator(".daterangepicker:visible .applyBtn").click()]);
  expect(dates(projectId)).toEqual({ s: "2037-03-08 09:00", e: "2037-03-09 13:45" });
  expect(errors).toEqual([]);
});

test("day-first formats reach the server as the same dates", async ({ page, asA, tenants: { a, password } }) => {
  dbQuery("UPDATE users SET users_dateFormat = 'DD/MM/YYYY' WHERE users_userid = ?", [a.users.full.id]);
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);

  await page.goto("/project/new.php");
  const box = page.locator("#datePickerInput");
  await box.click();
  await box.fill("02/03/2037 10:00 - 05/03/2037 11:00");
  await box.press("End");
  await page.locator(".daterangepicker:visible .applyBtn").click();
  await page.locator("#projects_name").fill("Day first job");
  const request = page.waitForRequest((r) => r.url().endsWith("/api/projects/new.php"));
  await page.locator("#saveButton").click();
  const sent = new URLSearchParams((await request).postData() ?? "");
  expect(sent.get("projects_dates_use_start")).toBe("02 Mar 2037 10:00 AM");
  expect(sent.get("projects_dates_use_end")).toBe("05 Mar 2037 11:00 AM");

  await page.waitForURL(/\/project\/\?id=/);

  // The availability box of the asset search (for people who can't book) converts its range the same way
  expect(await page.evaluate("Dates.rangeToServer('02/03/2037 10:00 - 05/03/2037 11:00')")).toBe("02 Mar 2037 10:00 AM - 05 Mar 2037 11:00 AM");
});

test("server-written dates and the calendars follow the user; documents don't", async ({ page, asA, tenants: { a, password } }) => {
  const projectId = await newProject(asA, a, a.users.full.id, { start: "2037-03-04 15:00:00", end: "2037-03-05 20:00:00" });
  dbQuery("UPDATE projects SET projects_dates_use_start = '2037-03-04 15:00:00', projects_dates_use_end = '2037-03-05 20:00:00' WHERE projects_id = ?", [projectId]);
  const name = `Date format ${projectId}-${Date.now()}`; // Searched for, so the list's paging can't hide it
  dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [name, projectId]);
  const list = async () => (await asA.page(`/project/list.php?q=${encodeURIComponent(name)}`)).body;
  expect(await list()).toContain("Wed 04.03.2037 15:00");

  expect((await asA.api("/api/account/dateFormat.php", { date: "YYYY-MM-DD", time: "12" })).json).toMatchObject({ result: true });
  expect(await list()).toContain("Wed 2037-03-04 3:00 pm");
  for (const bad of [{ date: "d.m.Y", time: "24" }, { date: "DD.MM.YYYY", time: "13" }]) {
    expect((await asA.api("/api/account/dateFormat.php", bad)).json?.result).toBe(false);
  }
  expect(prefs(a)).toEqual({ d: "YYYY-MM-DD", t: "12" });

  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto("/");
  expect(await page.evaluate("Dates.dateTime('2037-03-04 15:00:00')")).toBe("2037-03-04 3:00 pm");
  // Quotes and invoices keep the standard, whoever makes them
  const quote = (await asA.page(`/project/projectInvoice.php?id=${projectId}&type=quote&finance=1`)).body;
  const text = quote.slice(quote.indexOf("var docDefinition")).replace(/\\u([0-9A-Fa-f]{4})/g, (_, hex) => String.fromCharCode(parseInt(hex, 16)));
  expect(text).toContain("04.03.2037 15:00");
  await asA.api("/api/account/dateFormat.php", { date: "DD.MM.YYYY", time: "24" });
  await page.goto("/instances/calendar.php");
  await expect(page.locator(".tl-day").first()).toContainText(/\d{2}\.\d{2}\./);
  const week = page.locator(".fc-timeGridWeek-button").first();
  await week.click();
  await expect(page.locator(".fc-col-header-cell").first()).toContainText(/\d{2}\.\d{2}\./);
  await expect(page.locator(".fc-timegrid-slot-label", { hasText: "15:00" }).first()).toBeAttached();
});

test("the job's periods and the vacancy filter follow the format too", async ({ page, asA, tenants: { a, password } }) => {
  dbQuery("UPDATE users SET users_dateFormat = 'DD/MM/YYYY' WHERE users_userid = ?", [a.users.full.id]);
  const projectId = await newProject(asA, a, a.users.full.id, { start: "2037-04-02 08:00:00", end: "2037-04-05 20:00:00" });
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);

  await page.goto(`/project/?id=${projectId}`);
  await page.locator("#periodAdd").click();
  const row = page.locator("#periodsTable tbody tr").last();
  await row.locator(".periodName-input").fill("Load in");
  const boxes = row.locator("input.datesShown");
  await boxes.nth(0).fill("05/04/2037 07:00");
  await boxes.nth(0).press("Tab");
  await boxes.nth(1).fill("05/04/2037 09:30");
  await boxes.nth(1).press("Tab");
  await expect.poll(() => dbQuery<{ s: string; e: string }>(
    "SELECT DATE_FORMAT(projectsPeriods_start, '%Y-%m-%d %H:%i') s, DATE_FORMAT(projectsPeriods_end, '%Y-%m-%d %H:%i') e FROM projectsPeriods WHERE projects_id = ? AND projectsPeriods_name = 'Load in' AND projectsPeriods_deleted = 0", [projectId])[0])
    .toEqual({ s: "2037-04-05 07:00", e: "2037-04-05 09:30" });
  await page.reload();
  await expect(page.locator("#periodsTable input.datesShown").first()).toHaveValue("05/04/2037 07:00");

  await page.goto("/project/crew/vacancies.php?from=2037-04-05");
  await expect(page.locator("#vacancyFromShown")).toHaveValue("05/04/2037");
});
