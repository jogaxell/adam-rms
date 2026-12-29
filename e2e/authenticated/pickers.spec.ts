import type { Locator, Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { dbQuery, expect, test } from "../tenants";

/**
 * The pickers (static-assets/js/pickers.js, common/macros/pickers.twig): locations in tree order, working inside
 * dialogs, saving what they always saved, and only ever offering the business's own records.
 */

test.beforeEach(async ({ page, tenants: { a, password } }) => {
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
});

const open = (page: Page, select: string | Locator) =>
  (typeof select === "string" ? page.locator(select) : select).locator("xpath=following-sibling::span[contains(@class,'select2')][1]").locator(".select2-selection").click();
const options = (page: Page) => page.locator(".select2-container--open .select2-results__option[role=option], .select2-container--open .select2-results__option[aria-selected]");
const search = (page: Page) => page.locator(".select2-container--open .select2-search__field:visible").last();
const names = (page: Page) => options(page).locator(".picker-main").allTextContents();

/** A shelf inside business A's location, and a bay on the shelf, removed again afterwards */
function subLocations(a: { instanceId: number; locationId: number }) {
  const stamp = Date.now();
  const add = (name: string, parent: number) => {
    dbQuery("INSERT INTO locations (instances_id, locations_name, locations_subOf, locations_deleted, locations_archived) VALUES (?, ?, ?, 0, 0)", [a.instanceId, name, parent]);
    return dbQuery<{ id: number }>("SELECT locations_id id FROM locations WHERE locations_name = ?", [name])[0].id;
  };
  const shelfName = `Shelf ${stamp}`, bayName = `Bay ${stamp}`;
  const shelf = add(shelfName, a.locationId);
  const bay = add(bayName, shelf);
  return { shelf, bay, shelfName, bayName, remove: () => dbQuery("UPDATE locations SET locations_deleted = 1 WHERE locations_id IN (?, ?)", [shelf, bay]) };
}

test("a location picker lists sub-locations indented under their parent, and searching says whose they are", async ({ page, tenants: { a } }) => {
  const sub = subLocations(a);
  try {
    await page.goto("/project/new.php");
    await open(page, "#venue");
    const parent = `${a.marker} location`;
    const listed = await names(page);
    const at = listed.indexOf(parent);
    expect(at).toBeGreaterThanOrEqual(0);
    expect(listed.slice(at + 1, at + 3)).toEqual([`↳ ${sub.shelfName}`, `↳ ${sub.bayName}`]);
    const indent = (name: string) => options(page).filter({ hasText: name }).locator(".picker-result").evaluate((row) => parseFloat(getComputedStyle(row).paddingLeft));
    expect(await indent(sub.shelfName)).toBeGreaterThan(await indent(parent));
    expect(await indent(sub.bayName)).toBeGreaterThan(await indent(sub.shelfName));

    await search(page).fill(sub.bayName);
    await expect(options(page)).toHaveCount(1);
    await expect(options(page).locator(".picker-main")).toHaveText(`${parent} › ${sub.shelfName} › ${sub.bayName}`);
    // A parent's name finds what's inside it too
    await search(page).fill(parent);
    await expect(options(page).filter({ hasText: sub.bayName })).toHaveCount(1);
    await options(page).filter({ hasText: sub.bayName }).click();
    await expect(page.locator("#venue")).toHaveValue(String(sub.bay));
    await expect(page.locator("#venue + .select2 .select2-selection__rendered")).toContainText(`${parent} › ${sub.shelfName} › ${sub.bayName}`);
  } finally {
    sub.remove();
  }
});

test("a picker inside a dialog can be searched and chosen from, and is submitted", async ({ page, tenants: { a } }) => {
  const sub = subLocations(a);
  const name = `Dialog location ${Date.now()}`;
  try {
    await page.goto("/location/");
    await page.getByRole("button", { name: "New location" }).click();
    const modal = page.locator("#createLocationModal");
    await modal.locator('input[name="locations_name"]').fill(name);
    await open(page, modal.locator('select[name="locations_subOf"]'));
    await search(page).pressSequentially(sub.shelfName);
    // Searching finds the shelf and what is on it: the keyboard picks the first
    await expect(options(page)).toHaveCount(2);
    await page.keyboard.press("Enter");
    await expect(modal.locator('select[name="locations_subOf"]')).toHaveValue(String(sub.shelf));
    await open(page, modal.locator('select[name="clients_id"]'));
    await options(page).filter({ hasText: `${a.marker} client` }).click();
    await modal.locator("button.btn-primary, button[type=submit]").first().click();
    await expect.poll(() => dbQuery("SELECT locations_subOf, clients_id FROM locations WHERE locations_name = ?", [name])).toEqual([{ locations_subOf: sub.shelf, clients_id: a.clientId }]);
  } finally {
    dbQuery("UPDATE locations SET locations_deleted = 1 WHERE locations_name = ?", [name]);
    sub.remove();
  }
});

test("client and venue pickers save the same values on creating and editing a project", async ({ page, asA, tenants: { a } }) => {
  const name = `Picker project ${Date.now()}`;
  const saved = (id: number) => dbQuery("SELECT clients_id, locations_id, projects_manager FROM projects WHERE projects_id = ?", [id])[0];
  await page.goto("/project/new.php");
  await page.locator("#projects_name").fill(name);
  await open(page, "#client");
  await options(page).filter({ hasText: `${a.marker} client` }).click();
  await open(page, "#venue");
  await options(page).filter({ hasText: `${a.marker} location` }).click();
  await page.locator("#saveButton").click();
  await page.waitForURL(/\/project\/\?id=\d+/);
  const id = Number(new URL(page.url()).searchParams.get("id"));
  expect(saved(id)).toEqual({ clients_id: a.clientId, locations_id: a.locationId, projects_manager: a.users.full.id });

  // A second client to change to
  const other = `Second client ${Date.now()}`;
  dbQuery("INSERT INTO clients (instances_id, clients_name, clients_deleted, clients_archived) VALUES (?, ?, 0, 0)", [a.instanceId, other]);
  const [{ clientId }] = dbQuery<{ clientId: number }>("SELECT clients_id clientId FROM clients WHERE clients_name = ?", [other]);
  try {
    await page.reload();
    await open(page, "#editProjectClient");
    await options(page).filter({ hasText: other }).click();
    await expect.poll(() => saved(id)).toMatchObject({ clients_id: clientId });
    await page.waitForLoadState("load");
    await expect(page.locator("#editProjectClient + .select2")).toContainText(other);

    // The venue has a clear button
    await page.locator("#editProjectAddress + .select2 .select2-selection__clear").click();
    await expect.poll(() => saved(id)).toMatchObject({ locations_id: null });
    await page.waitForLoadState("load");
    await open(page, "#editProjectAddress");
    await options(page).filter({ hasText: `${a.marker} location` }).click();
    await expect.poll(() => saved(id)).toMatchObject({ locations_id: a.locationId });

    await page.waitForLoadState("load");
    await open(page, "#editProjectManager");
    await options(page).filter({ hasText: a.users.limited.email.split("@")[0] }).or(options(page).nth(1)).first().click();
    await expect.poll(() => (saved(id) as { projects_manager: number }).projects_manager).not.toBe(a.users.full.id);
  } finally {
    dbQuery("UPDATE clients SET clients_deleted = 1 WHERE clients_id = ?", [clientId]);
  }
});

test("a new client can still be created from the client picker", async ({ page, tenants: { a } }) => {
  const name = `Typed client ${Date.now()}`;
  await page.goto("/project/new.php");
  await open(page, "#client");
  await search(page).fill(name);
  await options(page).filter({ hasText: "Create client" }).click();
  await page.locator("#clientModal").getByRole("button", { name: "Create client" }).click();
  await expect.poll(() => dbQuery("SELECT instances_id FROM clients WHERE clients_name = ?", [name])).toEqual([{ instances_id: a.instanceId }]);
  await expect(page.locator("#client + .select2")).toContainText(name);
  dbQuery("UPDATE clients SET clients_deleted = 1 WHERE clients_name = ?", [name]);
});

test("pickers only offer the business's own records", async ({ page, asA, tenants: { a, b } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-08-01 09:00:00", end: "2036-08-02 18:00:00" });
  /** Everything a picker offers: its options for a list, what it finds for a searching one */
  async function offered(select: string, term?: string) {
    await open(page, select);
    if (term) {
      await search(page).fill(term);
      await page.waitForResponse((response) => response.url().includes("/api/"));
    }
    await expect(page.locator(".select2-container--open .loading-results")).toHaveCount(0);
    const text = (await page.locator(".select2-container--open .select2-results").innerText()).toLowerCase();
    await page.keyboard.press("Escape");
    return text;
  }
  const check = (text: string, own?: string) => {
    expect(text).not.toContain(b.marker.toLowerCase());
    if (own) expect(text).toContain(own.toLowerCase());
  };

  await page.goto("/project/new.php");
  check(await offered("#client"), `${a.marker} client`);
  check(await offered("#venue"), `${a.marker} location`);
  check(await offered("#manager"));
  check(await offered("#parent"));

  await page.goto(`/project/?id=${project}`);
  check(await offered("#editProjectClient"), `${a.marker} client`);
  check(await offered("#editProjectAddress"), `${a.marker} location`);
  check(await offered("#editProjectManager"));

  await page.goto("/newAsset.php");
  check(await offered("#manufacturer"), `${a.marker} manufacturer`);
  // Asset types are searched for under the chosen manufacturer
  await open(page, "#manufacturer");
  await options(page).filter({ has: page.getByText(`${a.marker} manufacturer`, { exact: true }) }).click();
  check(await offered("#assetType", "asset type"), `${a.marker} asset type`);

  await page.goto("/assets.php");
  await page.locator("#assetSearchAdvanced").evaluate((box) => ((box as HTMLElement).style.display = "block"));
  check(await offered('#assetSearchForm select[name="manufacturer[]"]', "E2E_TENANT"), `${a.marker} manufacturer`);
  check(await offered('#assetSearchForm select[name="category[]"]', "E2E_TENANT"), `${a.marker} category`);

  await page.goto("/maintenance/job.php");
  check(await offered("#addAssetModal-assets", "E2E_TENANT"), `${a.marker} asset type`);
});
