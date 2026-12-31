import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { newProject, newType } from "../projects";
import { dbQuery, expect, test } from "../tenants";

async function open(page: Page, email: string, password: string, url: string) {
  await blockOtherSites(page.context());
  await login(page, email, password);
  await page.goto(url);
}

test("the scanner's on-screen keyboard is off until its button turns it on, and stays as chosen", async ({ page, tenants: { a, password } }) => {
  await open(page, a.users.full.email, password, "/maintenance/barcode.php");
  const input = page.locator("#barcodeScanTextInput"), button = page.locator("#barcodeScanKeyboardButton");
  await expect(input).toHaveAttribute("inputmode", "none");
  await expect(button).toHaveAttribute("aria-pressed", "false");
  await expect(input).toBeFocused();
  // Read-only while it takes the focus, so no browser opens a keyboard; what is scanned meanwhile arrives whole
  const typed = await page.evaluate(async () => {
    const field = document.querySelector("#barcodeScanTextInput") as HTMLInputElement;
    (window as any).scans = [];
    (window as any).barcodeScanned = (value: string, type: string, done: () => void) => { (window as any).scans.push(value); done(); };
    field.blur();
    (window as any).barcodeScanner[""].focus();
    const during = field.readOnly;
    for (const key of ["A", "B", "1"]) field.dispatchEvent(new KeyboardEvent("keydown", { key, bubbles: true, cancelable: true }));
    await new Promise((done) => setTimeout(done, 200));
    return { during, after: field.readOnly, value: field.value };
  });
  expect(typed).toEqual({ during: true, after: false, value: "AB1" });
  await page.keyboard.type("23");
  await page.keyboard.press("Enter");
  await expect.poll(() => page.evaluate(() => (window as any).scans)).toEqual(["AB123"]);

  await button.click();
  await expect(button).toHaveAttribute("aria-pressed", "true");
  await expect(input).toHaveAttribute("inputmode", "text");
  await expect(input).toBeFocused();
  await page.keyboard.type("XY");
  await page.keyboard.press("Enter");
  await expect(input).toHaveAttribute("inputmode", "text"); // A scan doesn't turn it off
  await page.reload();
  await expect(button).toHaveAttribute("aria-pressed", "true");
  await button.click();
  await page.reload();
  await expect(input).toHaveAttribute("inputmode", "none");
});

test("a job number that is taken leaves the new job's form as it was typed", async ({ page, asA, tenants: { a, password } }) => {
  const taken = `E2E-${Date.now()}`, other = await newProject(asA, a, a.users.full.id, { start: "2036-01-01 08:00", end: "2036-01-02 08:00" } as any);
  dbQuery("UPDATE projects SET projects_number = ? WHERE projects_id = ?", [taken, other]);
  await open(page, a.users.full.email, password, "/project/new.php");
  await page.locator("#projects_name").fill("Kept by e2e");
  await page.locator("#projects_description").fill("Also kept");
  await page.locator("#projects_number").fill(taken);
  await page.locator("#saveButton").click();
  const alert = page.locator(".bootbox-alert");
  await expect(alert).toContainText("is already used by");
  await expect(async () => { // A dialog that is still opening doesn't close
    if (await alert.count()) await alert.locator(".btn-primary").click({ timeout: 1000 });
    await expect(alert).toHaveCount(0, { timeout: 1000 });
  }).toPass();
  await expect(page.locator("#projects_name")).toHaveValue("Kept by e2e");
  await expect(page.locator("#projects_description")).toHaveValue("Also kept");
  await page.locator("#projects_number").fill(`${taken}-2`);
  await page.locator("#saveButton").click();
  await page.waitForURL(/\/project\/\?id=\d+/);
});

test("every asset page shows the availability, however many units the type has", async ({ asA, tenants: { a } }) => {
  for (const units of [0, 1, 3]) {
    const type = newType(a, `R11 ${units}`, units), body = (await asA.page(`/asset.php?id=${type.id}`)).body;
    expect(body, `${units} units`).toContain('id="availability"');
    expect(body, `${units} units`).toContain('href="#assets"');
    // The numbers first, and the availability is the tab that is open
    expect(body.indexOf('data-stock="Units"')).toBeLessThan(body.indexOf('class="nav nav-pills"'));
    expect(body).toContain('class="nav-link active" href="#availability"');
    expect(body, `${units} units`).not.toContain('id="calendarBoxAsset"');
    if (!units) continue;
    const unit = (await asA.page(`/asset.php?id=${type.id}&asset=${type.assets[0]}`)).body;
    expect(unit).toContain('id="availability"');
    expect(unit).toContain('id="calendarBoxAsset"');
    expect(unit).toContain('class="nav-link active" href="#availability"');
    expect(unit).toContain(`name="asset" value="${type.assets[0]}"`);
  }
});

test("the document settings have no German texts", async ({ asA }) => {
  const body = (await asA.page("/instances/configuration/invoices.php")).body;
  for (const word of ["Kleinunternehmer", "UStG", "USt-Id", "Steuernummer", "Geschäftsführer", "Handelsregister", "Moin", "Produktion", "Kunde", "Fahrzeug", "Zeitraum"]) expect(body, word).not.toContain(word);
});

test("the cable colours open, and a new row saves by itself", async ({ page, tenants: { a, password } }) => {
  const before = dbQuery<{ c: string | null }>("SELECT instances_cableColours c FROM instances WHERE instances_id = ?", [a.instanceId])[0].c;
  await open(page, a.users.full.email, password, "/maintenance/barcodeGenerator.php");
  await expect(page.locator("#addNewCableColourOption")).toBeHidden();
  await page.locator("#cableColours [data-card-widget=collapse]").click();
  await page.locator("#addNewCableColourOption").click();
  await page.locator("#cableColours [data-type=length]").last().fill("77");
  await page.locator("#cableColours [data-type=colour]").last().evaluate((input) => (window as any).$(input).spectrum("set", "#123456"));
  await page.locator("#cableColours [data-type=length]").last().press("Tab");
  await page.locator("#cableColours [data-type=colour]").last().evaluate((input) => (window as any).$(input).trigger("change"));
  await expect(page.locator("#cableColoursState")).toHaveText(/^Saved \d\d:\d\d$/);
  expect(JSON.parse(dbQuery<{ c: string }>("SELECT instances_cableColours c FROM instances WHERE instances_id = ?", [a.instanceId])[0].c)["77"].background).toBe("#123456");
  dbQuery("UPDATE instances SET instances_cableColours = ? WHERE instances_id = ?", [before, a.instanceId]);
});

test("a business without file uploads can't add images to labels, but keeps those it has", async ({ asA, tenants: { a } }) => {
  const png = (n: string) => `data:image/png;base64,iVBORw0KGgo${n}`;
  const design = (source: string) => JSON.stringify({ page: { w: 50, h: 25 }, cell: { w: 50, h: 25 }, grid: { cols: 1, rows: 1 }, dpi: 203, elements: [{ kind: "image", x: 1, y: 1, w: 5, h: 5, source }] });
  const save = async (source: string) => (await asA.api("/api/labels/save.php", { instances_id: a.instanceId, name: "Images", design: design(source) })).json;
  const own = png("AAAA");
  dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_ENABLED', 'Enabled')");
  expect((await save(own)).result).toBe(true);
  dbQuery("UPDATE instances SET instances_storageEnabled = 0 WHERE instances_id = ?", [a.instanceId]);
  try {
    expect(await save(png("BBBB"))).toMatchObject({ result: false, error: { message: "File uploads are turned off" } });
    expect((await save(own)).result).toBe(true);
    expect((await save("logo")).result).toBe(true);
    dbQuery("UPDATE instances SET instances_storageEnabled = 1 WHERE instances_id = ?", [a.instanceId]);
    expect((await save(png("BBBB"))).result).toBe(true);
  } finally {
    dbQuery("DELETE FROM config WHERE config_key = 'FILES_ENABLED'");
    dbQuery("UPDATE instances SET instances_storageEnabled = 1 WHERE instances_id = ?", [a.instanceId]);
  }
});

test("Labels belong to the scanner page, not to the sidebar", async ({ page, tenants: { a, password } }) => {
  await open(page, a.users.full.email, password, "/maintenance/barcode.php");
  await expect(page.locator(".main-sidebar a[href$='barcodeGenerator.php']")).toHaveCount(0);
  await page.locator(".barcode-lookup a", { hasText: "Labels" }).click();
  await expect(page.locator("#labelPrint[data-ready]")).toBeVisible();
  await expect(page.locator(".main-sidebar .nav-link.active")).toContainText("Barcode Scanner");
});

test("Inspections fits a handheld scanner, with the scan field in view", async ({ page, tenants: { a, password } }) => {
  await page.setViewportSize({ width: 320, height: 450 });
  await open(page, a.users.full.email, password, "/inspections/");
  const input = page.locator("#barcodeScanTextInputInspect");
  await expect(input).toBeInViewport();
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0);
  expect((await input.boundingBox())!.y).toBeLessThan(130);
});

test("a cable length without its own colour gets those of its digits", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "R11 cable", 1), asset = type.assets[0];
  const before = dbQuery<{ c: string | null }>("SELECT instances_cableColours c FROM instances WHERE instances_id = ?", [a.instanceId])[0].c;
  const colour = (background: string) => ({ background, text: "#000000" });
  dbQuery("UPDATE instances SET instances_cableColours = ? WHERE instances_id = ?", [JSON.stringify({ 1: colour("#ffff00"), 5: colour("#0000ff"), 20: colour("#ff0000") }), a.instanceId]);
  dbQuery("UPDATE assetTypes SET assetTypes_definableFields = 'Length' WHERE assetTypes_id = ?", [type.id]);
  try {
    for (const [length, colours] of [["1", ["#ffff00"]], ["15", ["#ffff00", "#0000ff"]], ["51", ["#0000ff", "#ffff00"]], ["55", ["#0000ff", "#0000ff"]], ["20", ["#ff0000"]], ["25", ["#ff0000"]], ["1.5", ["#ffff00"]]] as const) {
      dbQuery("UPDATE assets SET asset_definableFields_1 = ? WHERE assets_id = ?", [length, asset]);
      const answer = await asA.api("/api/labels/data.php", { instances_id: a.instanceId, ids: asset, types: "" });
      expect(answer.json.response.labels[0].colours, length).toEqual(colours);
    }
  } finally { dbQuery("UPDATE instances SET instances_cableColours = ? WHERE instances_id = ?", [before, a.instanceId]); }
});

test("the maintenance list has one filter, whose counts are what each choice shows", async ({ page, tenants: { a, password } }) => {
  await open(page, a.users.full.email, password, "/maintenance/");
  const views = page.locator(".listFilter a:not(.listFilterSwitch)");
  await expect(views).toHaveText([/^Open/, /^Overdue/, /^Nobody assigned/, /^Flagged or blocked/, /^Completed/, /^All/]);
  await expect(page.locator(".listTools .dropdown")).toHaveCount(0);
  for (let i = 0; i < 6; i++) {
    const count = Number(await views.nth(i).locator(".listFilterCount").textContent());
    await views.nth(i).click();
    await expect(views.nth(i)).toHaveAttribute("aria-current", "true");
    await expect(page.locator(".listFilter [aria-current]")).toHaveCount(1);
    await expect(page.locator(".jobListRow")).toHaveCount(Math.min(count, 60));
  }
  // The switch and the search keep the choice; older links still work
  await page.locator(".listFilterSwitch").click();
  await expect(page.locator(".listFilterSwitch")).toHaveAttribute("aria-checked", "true");
  await expect(views.nth(5)).toHaveAttribute("aria-current", "true");
  await page.locator(".listSearch input[name=q]").fill("nothing has this name");
  await page.locator(".listSearch button").click();
  await expect(views.nth(5)).toHaveAttribute("aria-current", "true");
  await expect(views.nth(5).locator(".listFilterCount")).toHaveText("0");
  await page.goto(`/maintenance/?asset=${a.assetId}&completed`);
  await expect(views.nth(4)).toHaveAttribute("aria-current", "true");
  await page.locator(".listFilterLimit").click();
  await expect(page.locator(".listFilterLimit")).toHaveCount(0);
});

test("the other lists have the same filter", async ({ page, tenants: { a, password } }) => {
  await open(page, a.users.full.email, password, "/");
  for (const [url, other] of [["/clients.php", "Archived"], ["/vehicles.php", "Archived"], ["/location/", "Archived"], ["/cms/list.php", "Archived"], ["/training/", "Drafts"], ["/manufacturers.php", "All"], ["/assetTypes.php", "Unused"], ["/project/crew/vacancies.php", "My applications"]]) {
    await page.goto(url);
    await expect(page.locator(".listFilter [aria-current]"), url).toHaveCount(1);
    await page.locator(".listFilter a:not(.listFilterSwitch)", { hasText: other }).click();
    await expect(page.locator(".listFilter [aria-current]"), url).toContainText(other);
  }
  await page.goto("/clients.php?archive");
  await page.locator(".listSearch input[name=q]").fill("x");
  await page.locator(".listSearch button").click();
  await expect(page.locator(".listFilter [aria-current]")).toContainText("Archived");
});
