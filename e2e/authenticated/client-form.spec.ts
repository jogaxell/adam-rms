import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { auditOpen, summarise } from "../contrast";
import { login } from "../fixtures";
import { dbQuery, expect, test } from "../tenants";

/** The one client form (common/macros/clientForm.twig), and the settings sidebar's way to the business pages */

test.beforeEach(async ({ page, tenants: { a, password } }) => {
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
});

const values = (stamp: number) => ({
  Name: `Form client ${stamp}`,
  Email: `client${stamp}@example.com`,
  Phone: "+49 5131 123456",
  Address: "Hauptstr. 1\n30823 Garbsen",
  Website: "https://example.com",
  Notes: "Back door\n<b>\"quoted\"</b>",
});

const stored = (name: string) => dbQuery<any>(
  "SELECT instances_id business, clients_name Name, clients_email Email, clients_phone Phone, clients_address Address, clients_website Website, clients_notes Notes, clients_supplier supplier FROM clients WHERE clients_name = ? AND clients_deleted = 0", [name]);

async function fill(page: Page, fields: Record<string, string>) {
  const modal = page.locator("#clientModal");
  for (const [label, value] of Object.entries(fields)) await modal.getByLabel(label).fill(value);
}

const forget = (stamp: number) => dbQuery("UPDATE clients SET clients_deleted = 1 WHERE clients_name LIKE ?", [`%${stamp}%`]);

test("the clients page creates and edits with the same form, saving every field", async ({ page, tenants: { a } }) => {
  const stamp = Date.now(), client = values(stamp);
  const modal = page.locator("#clientModal");
  try {
    await page.goto("/clients.php");
    await page.locator("#newClientButton").click();
    await expect(modal.locator(".modal-title")).toHaveText("New client");
    // No name, no client
    await modal.getByRole("button", { name: "Create client" }).click();
    await expect(modal.getByText("A client needs a name")).toBeVisible();

    await fill(page, client);
    await modal.getByText("Supplier: jobs can sub-hire").click();
    // Saving reloads the page: another address before that would be aborted
    await Promise.all([page.waitForEvent("load"), modal.getByRole("button", { name: "Create client" }).click()]);
    await expect.poll(() => stored(client.Name)).toEqual([{ ...client, business: a.instanceId, supplier: 1 }]);

    await page.goto(`/clients.php?q=${stamp}`);
    await page.getByRole("button", { name: `Edit ${client.Name}` }).click();
    for (const [label, value] of Object.entries(client)) await expect(modal.getByLabel(label)).toHaveValue(value);
    await expect(modal.locator("#clientSupplier")).toBeChecked();
    await modal.getByLabel("Phone").fill("0170 1");
    await modal.getByText("Supplier: jobs can sub-hire").click();
    // Saving reloads the page: another address before that would be aborted
    await Promise.all([page.waitForEvent("load"), modal.getByRole("button", { name: "Save changes" }).click()]);
    await expect.poll(() => stored(client.Name)).toEqual([{ ...client, Phone: "0170 1", business: a.instanceId, supplier: 0 }]);

    // The form is emptied for the next new client
    await page.goto(`/clients.php?q=${stamp}`);
    await page.getByRole("button", { name: `Edit ${client.Name}` }).click();
    await modal.getByRole("button", { name: "Cancel" }).click();
    await expect(modal).toBeHidden();
    await page.locator("#newClientButton").click();
    for (const label of Object.keys(client)) await expect(modal.getByLabel(label)).toHaveValue("");
  } finally {
    forget(stamp);
  }
});

test("the New Project form opens the whole client form and picks the new client; cancelling picks none", async ({ page, tenants: { a } }) => {
  const stamp = Date.now(), client = values(stamp);
  const modal = page.locator("#clientModal");
  const typeName = async (name: string) => {
    await page.locator("#client + .select2 .select2-selection").click();
    await page.locator(".select2-container--open .select2-search__field:visible").last().fill(name);
    await page.locator(".select2-container--open .select2-results__option").filter({ hasText: "Create client" }).click();
    await expect(modal.getByLabel("Name")).toHaveValue(name);
  };
  try {
    await page.goto("/project/new.php");
    await typeName(`Typed ${stamp}`);
    await modal.getByRole("button", { name: "Cancel" }).click();
    await expect(page.locator("#client")).toBeEnabled();
    await expect(page.locator("#client")).toHaveValue("");

    await typeName(`Typed ${stamp}`);
    await fill(page, client); // Also renames it
    await modal.getByRole("button", { name: "Create client" }).click();
    await expect.poll(() => stored(client.Name)).toEqual([{ ...client, business: a.instanceId, supplier: 0 }]);
    await expect(page.locator("#client + .select2")).toContainText(client.Name);
    await expect(page.locator("#client option:checked")).toHaveText(client.Name);
    expect(stored(`Typed ${stamp}`)).toEqual([]);
  } finally {
    forget(stamp);
  }
});

test("creating and editing check the same things and write nothing else", async ({ asA, tenants: { a, b } }) => {
  const stamp = Date.now(), name = `Checked ${stamp}`;
  const form = (fields: Record<string, unknown>) => ({ formData: Object.entries(fields).map(([name, value]) => ({ name, value })) }) as any;
  try {
    const sneaky = { clients_name: name, instances_id: b.instanceId, clients_deleted: 1, clients_archived: 1 };
    const created = (await asA.api("/api/clients/new.php", form(sneaky))).json;
    expect(created.result).toBe(true);
    const id = created.response.clients_id;
    expect((await asA.api("/api/clients/edit.php", form({ ...sneaky, clients_id: id }))).json.result).toBe(true);
    expect(dbQuery<any>("SELECT instances_id i, clients_deleted d, clients_archived a FROM clients WHERE clients_id = ?", [id])).toEqual([{ i: a.instanceId, d: 0, a: 0 }]);
    for (const bad of [{ clients_name: "  " }, { clients_name: "x".repeat(501) }, { clients_name: name, clients_phone: "1".repeat(501) }]) {
      expect((await asA.api("/api/clients/new.php", form(bad))).json).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
      expect((await asA.api("/api/clients/edit.php", form({ ...bad, clients_id: id }))).json).toMatchObject({ result: false, error: { code: "PARAM-ERROR" } });
    }
    expect(stored(name)).toHaveLength(1);
  } finally {
    forget(stamp);
  }
});

test("the client form is readable in dark mode", async ({ page, tenants: { a } }) => {
  dbQuery("UPDATE users SET users_dark_mode = 1 WHERE users_userid = ?", [a.users.full.id]);
  try {
    await page.goto("/clients.php");
    for (const button of ["#newClientButton", ".editClientButton >> nth=0"]) {
      await page.locator(button).click();
      await expect(page.locator("#clientModal")).toBeVisible();
      await page.waitForTimeout(400); // The fade
      expect(summarise(await auditOpen(page, "/clients.php", button, "#clientModal"))).toEqual(summarise([]));
      await page.locator("#clientModal .close").click();
      await expect(page.locator("#clientModal")).toBeHidden();
    }
  } finally {
    dbQuery("UPDATE users SET users_dark_mode = 0 WHERE users_userid = ?", [a.users.full.id]);
  }
});

test("Clients, Vehicles and the other business pages are in the settings sidebar", async ({ page, tenants: { a } }) => {
  const sidebar = page.locator(".main-sidebar .nav-sidebar");
  // By the label alone: an icon font's glyph is part of a link's name
  const link = (label: string) => sidebar.locator("a.nav-link").filter({ has: page.locator("p", { hasText: new RegExp(`^\\s*${label}\\s*$`) }) });
  const pages = { Clients: "/clients.php", Vehicles: "/vehicles.php", Payments: "/ledger.php", "Job calendar": "/instances/calendar.php" };
  try {
    for (const [label, url] of Object.entries(pages)) {
      await page.goto("/instances/settings.php");
      await link(label).click();
      await page.waitForURL((to) => to.pathname === url);
      // An everyday page: it keeps the main menu
      await expect(sidebar.locator(".nav-header", { hasText: "BUSINESS SETTINGS" })).toHaveCount(0);
      await expect(link("Assets")).toBeVisible();
    }
    dbQuery("UPDATE instances SET instances_modules = ? WHERE instances_id = ?", [JSON.stringify({ vehicles: false, finance: false }), a.instanceId]);
    await page.goto("/instances/settings.php");
    await expect(link("Clients")).toBeVisible();
    await expect(link("Vehicles")).toHaveCount(0);
    await expect(link("Payments")).toHaveCount(0);
  } finally {
    dbQuery("UPDATE instances SET instances_modules = NULL WHERE instances_id = ?", [a.instanceId]);
  }
});

test("someone without settings pages doesn't get a settings menu for the shortcuts alone", async ({ browser, baseURL, tenants: { a, password } }) => {
  const context = await browser.newContext({ baseURL });
  await blockOtherSites(context);
  const page = await context.newPage();
  await login(page, a.users.limited.email, password);
  await page.goto("/");
  await expect(page.locator(".main-sidebar").getByRole("link", { name: "Business settings" })).toHaveCount(0);
  await context.close();
});

test("a client's website is only a link when it's a web address", async ({ page, tenants: { a } }) => {
  const stamp = Date.now();
  dbQuery("INSERT INTO clients (clients_name, instances_id, clients_website, clients_deleted) VALUES (?, ?, 'javascript:alert(1)', 0), (?, ?, 'example.com/rent', 0)",
    [`Script site ${stamp}`, a.instanceId, `Plain site ${stamp}`, a.instanceId]);
  await page.goto("/clients.php");
  await expect(page.locator("tr", { hasText: `Script site ${stamp}` }).locator("a[href^='javascript']")).toHaveCount(0);
  await expect(page.locator("tr", { hasText: `Plain site ${stamp}` }).locator("a[href='https://example.com/rent']")).toHaveCount(1);
  forget(stamp);
});
