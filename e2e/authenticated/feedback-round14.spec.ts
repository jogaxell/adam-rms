import { blockOtherSites } from "../offline";
import { auditPage, summarise } from "../contrast";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { dbQuery, expect, test } from "../tenants";

/** Feedback round 14: a business's own way to write dates, the logo on the Crewmail, one Save on the account page */

test("documents write dates as the business chose, and users who haven't chosen see them that way", async ({ page, asA, tenants: { a, b, password } }) => {
  const settings = () => JSON.parse(dbQuery<{ s: string | null }>("SELECT instances_documentSettings s FROM instances WHERE instances_id = ?", [a.instanceId])[0].s ?? "{}");
  const user = (values: string[]) => dbQuery("UPDATE users SET users_dateFormat = ?, users_timeFormat = ?, users_weekdayNames = ? WHERE users_userid = ?", [...values, a.users.full.id]);
  const project = await newProject(asA, a, a.users.full.id, { start: "2037-03-02 15:00:00", end: "2037-03-04 18:30:00" });
  const readable = (body: string) => body.replace(/\\u([0-9A-Fa-f]{4})/g, (_, code) => String.fromCharCode(parseInt(code, 16))).replace(/\\\//g, "/");
  const invoice = async () => readable((await asA.page(`/project/projectInvoice.php?id=${project}&type=invoice&finance=1`)).body);
  const row = dbQuery<{ s: string | null; c: string | null }>("SELECT instances_documentSettings s, instances_crewmailSettings c FROM instances WHERE instances_id = ?", [a.instanceId])[0];
  try {
    user(["YYYY-MM-DD", "24", "en"]);
    expect(await invoice()).toContain("02.03.2037 15:00");

    await blockOtherSites(page.context());
    await login(page, a.users.full.email, password);
    await page.goto("/instances/configuration/invoices.php#look");
    await page.locator("#details-dateFormat").selectOption("MM/DD/YYYY");
    await page.locator("#details-timeFormat").selectOption("12");
    await page.locator("#details-weekdays").selectOption("de");
    await page.locator("#logoOn-crewmail").uncheck();
    await page.locator("#previewType").selectOption("crewmail");
    // The preview has them before they are saved
    await expect.poll(() => page.evaluate(() => JSON.stringify((window as any).documentPreviewDefinition ?? "")), { timeout: 20000 }).toContain("09/20/2026 12:00 pm");
    await Promise.all([page.waitForEvent("load"), page.locator("#documentSave").click()]);
    expect(settings()).toMatchObject({ dateFormat: "MM/DD/YYYY", timeFormat: "12", weekdays: "de" });
    await expect(page.locator("#details-weekdays")).toHaveValue("de");
    await expect(page.locator("#logoOn-crewmail")).not.toBeChecked();

    // The document follows the business, the screen the user, or without a choice of theirs the business
    expect(await invoice()).toContain("03/02/2037 3:00 pm");
    const screen = () => page.evaluate(() => [(window as any).Dates.dateTime("2037-03-02 15:00:00", true)]);
    await page.goto(`/project/?id=${project}`);
    expect(await screen()).toEqual(["Mon 2037-03-02 15:00"]);
    user(["", "", ""]);
    await page.reload();
    expect(await screen()).toEqual(["Mo 03/02/2037 3:00 pm"]);
    expect((await asA.api("/api/projects/crewmail/data.php", { projects_id: project })).json.response).toMatchObject({ logo: null, settings: { showLogo: false, dates: { dateFormat: "MM/DD/YYYY", timeFormat: "12", weekdays: "de" } } });

    // Not from the list, or another business's: refused, nothing changes
    expect((await asA.api("/api/instances/documentSettings.php", { "details[dateFormat]": "d/m/y" } as any)).json.result).toBe(false);
    expect(settings().dateFormat).toBe("MM/DD/YYYY");
    expect(dbQuery<{ s: string | null }>("SELECT instances_documentSettings s FROM instances WHERE instances_id = ?", [b.instanceId])[0].s ?? "").not.toContain("MM/DD");
  } finally {
    user(["", "", ""]);
    dbQuery("UPDATE instances SET instances_documentSettings = ?, instances_crewmailSettings = ? WHERE instances_id = ?", [row.s, row.c, a.instanceId]);
  }
});

test("the account page saves everything with its one button", async ({ page, asA, tenants: { a, password } }) => {
  const stored = () => dbQuery<{ c: string | null; w: string; s: string }>("SELECT users_company c, users_weekdayNames w, users_calendarStyle s FROM users WHERE users_userid = ?", [a.users.full.id])[0];
  const before = stored();
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  try {
    await page.goto("/user.php#account");
    const form = page.locator("#account-form");
    await expect(form.locator("[type=submit]")).toHaveCount(1);
    await form.locator("#users_company").fill("Round 14");
    await form.locator("[type=submit]").click();
    await expect(page.locator("#accountState")).toHaveText(/^Saved /);
    expect(stored()).toMatchObject({ c: "Round 14", s: before.s });
    await form.locator("#users_calendarStyle").selectOption("classic");
    await form.locator("#users_weekdayNames").selectOption("de");
    await expect(page.locator("#accountState")).toHaveText("");
    await Promise.all([page.waitForEvent("load"), form.locator("[type=submit]").click()]);
    expect(stored()).toEqual({ c: "Round 14", w: "de", s: "classic" });
    for (const dark of [1, 0]) {
      dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, a.users.full.id]);
      expect(summarise(await auditPage(page, "/user.php#account", `account, dark=${dark}`))).toEqual([]);
    }
  } finally {
    dbQuery("UPDATE users SET users_company = ?, users_weekdayNames = ?, users_calendarStyle = ? WHERE users_userid = ?", [before.c, before.w, before.s, a.users.full.id]);
  }
});
