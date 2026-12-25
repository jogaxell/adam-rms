import { cacheCdn } from "../cdn";
import { auditPage, summarise } from "../contrast";
import { login } from "../fixtures";
import { dbQuery, expect, test, type Session, type Tenant } from "../tenants";
import type { Page } from "@playwright/test";

/**
 * The document settings page (fork): the company details, look and texts per document in one form, with a live
 * preview of every document made by the same templates as the real ones.
 */

const PAGE = "/instances/configuration/invoices.php";
const COLUMNS = ["instances_name", "instances_address", "instances_phone", "instances_email", "instances_website", "instances_documentSettings",
  "instances_termsAndPayment", "instances_quoteTerms", "instances_documentTexts", "instances_documentDefaults", "instances_crewmailSettings"];
const row = (t: Tenant) => dbQuery<Record<string, string | null>>(`SELECT ${COLUMNS.join(", ")} FROM instances WHERE instances_id = ?`, [t.instanceId])[0];
const save = (session: Session, t: Tenant, values: Record<string, unknown>) => session.api("/api/instances/documentSettings.php", { instances_id: t.instanceId, ...values } as any);
const document_ = async (session: Session, t: Tenant, type: string) => (await session.page(`/project/projectInvoice.php?id=${t.projectId}&type=${type}&finance=1&prices=1&paymentTerms=1`)).body;

let before: Record<string, string | null>;
test.beforeEach(({ tenants: { a } }) => {
  before = row(a);
  dbQuery("UPDATE instances SET instances_documentSettings = NULL WHERE instances_id = ?", [a.instanceId]);
});
test.afterEach(({ tenants: { a } }) => {
  dbQuery(`UPDATE instances SET ${COLUMNS.map((c) => `${c} = ?`).join(", ")} WHERE instances_id = ?`, [...COLUMNS.map((c) => before[c]), a.instanceId]);
});

test("details, footers and numbering are saved and printed", async ({ asA, tenants: { a } }) => {
  // Saving here leaves the business's basics alone
  expect((await save(asA, a, { business: { name: "Elsewhere" } })).json.result).toBe(true);
  expect(row(a).instances_name).toBe(before.instances_name);
  const plain = await document_(asA, a, "invoice");
  expect(plain).toContain('"Date:"');
  expect(plain).not.toContain("Due date:");
  expect(plain).toContain("pageMargins: [ 40, 40, 40, 40 ]");

  const saved = await save(asA, a, {
    details: { vatId: "DE123456789", taxNumber: "14/123/4567", managingDirector: "Erika Muster", register: "HRB 1234", iban: "DE02 1203 0000 0000 2020 51", bic: "BYLADEM1001", bankName: "DKB", bankHolder: "A Ltd", taxNote: "No VAT here", paymentDays: "14", quoteDays: "30", invoiceNumber: "1", accent: "#18e7d3" },
    terms: { invoice: "Pay by {due_date} & quote {job_number}", quote: "Quote terms" },
  });
  expect(saved.json).toMatchObject({ result: true });
  expect(JSON.parse(row(a).instances_documentSettings!)).toMatchObject({ vatId: "DE123456789", paymentDays: 14, quoteDays: 30, invoiceNumber: true, accent: "#18E7D3" });

  const invoice = await document_(asA, a, "invoice");
  for (const text of ["Invoice number:", "Due date:", "DE123456789", "BYLADEM1001", "No VAT here", "VAT ID:"]) expect(invoice, text).toContain(text);
  expect(invoice).toMatch(/Pay by \d\d\.\d\d\.\d{4} (\\u0026|&) quote/);
  expect(invoice).not.toContain("{due_date}");
  expect(invoice).toContain("pageMargins: [ 40, 40, 40, 105 ]");
  expect(invoice).toMatch(/color: '#[0-9A-F]{6}'/);
  expect(invoice).not.toContain("color: '#18E7D3'"); // too light to read on paper, so darkened

  const quote = await document_(asA, a, "quote");
  expect(quote).toContain("Valid until:");
  expect(quote).toContain("Quote terms");
  expect(quote).not.toContain("Invoice number:");
  // A delivery note has the company footer but no bank details; a picking list has neither
  const delivery = await document_(asA, a, "deliveryNote");
  expect(delivery).toContain("DE123456789");
  expect(delivery).not.toContain("IBAN:");
  expect(await document_(asA, a, "pickingList")).not.toContain("DE123456789");

  // Only what is sent changes
  expect((await save(asA, a, { details: { vatId: "" } })).json.result).toBe(true);
  const left = JSON.parse(row(a).instances_documentSettings!);
  expect(left.vatId).toBeUndefined();
  expect(left.iban).toBe("DE02 1203 0000 0000 2020 51");
});

test("bad input and people without the permission are refused", async ({ asA, asLimitedA, tenants: { a, b } }) => {
  for (const values of [{ details: { paymentDays: "-1" } }, { details: { paymentDays: "400" } }, { details: { accent: "red" } }, { details: { bic: "x".repeat(12) } },
    { texts: "nonsense" }, { defaults: "nonsense" }]) {
    expect((await save(asA, a, values)).json.result, JSON.stringify(values)).toBe(false);
  }
  expect((await save(asLimitedA, a, { details: { vatId: "X" } })).json.result).toBe(false);
  expect((await asLimitedA.api("/api/instances/documentPreview.php", { type: "invoice" })).json.result).toBe(false);
  expect(row(a)).toEqual(before);
  // Another business's job can't be previewed
  const foreign = await asA.api("/api/instances/documentPreview.php", { instances_id: a.instanceId, type: "invoice", job: b.projectId } as any);
  expect(foreign.body).not.toContain(b.marker);
  // A preview stores nothing
  const preview = await asA.api("/api/instances/documentPreview.php", { instances_id: a.instanceId, type: "invoice", details: { vatId: "Unsaved" } } as any);
  expect(preview.json.response.definition).toContain("Unsaved");
  expect(row(a)).toEqual(before);
});

test("money options that never applied to a delivery note are gone", async ({ asA }) => {
  const page = (await asA.page(PAGE)).body;
  expect(page).toContain('id="tick-invoice-transport"');
  for (const gone of ["tick-deliveryNote-transport", "tick-deliveryNote-paymentTerms", "tick-deliveryNote-sales", "crewmailAccent", "documentText-deliveryNote-grandTotal", "documentText-invoice-closing"]) {
    expect(page, gone).not.toContain(gone);
  }
});

async function rendered(page: Page, type: string) {
  await expect(page.locator(`#documentPreviewFrame[data-type="${type}"]`)).toHaveAttribute("src", /^data:application\/pdf/, { timeout: 30_000 });
  return page.evaluate(() => JSON.stringify((window as any).documentPreviewDefinition, (_key, value) => (typeof value === "function" ? String(value) : value)));
}

test("the live preview renders every document and follows the form", async ({ page, tenants: { a, password } }) => {
  test.setTimeout(150_000);
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await page.goto(PAGE);
  await rendered(page, "invoice");
  for (const type of ["quote", "deliveryNote", "pickingList", "returnNote", "crewmail", "invoice"]) {
    await page.selectOption("#previewType", type);
    const definition = await rendered(page, type);
    expect(definition, type).toContain(type === "crewmail" ? "120 Jahre Pauli Jazznacht" : "Summer festival");
  }
  // With an accent colour every document still renders
  await page.click('#documentTabs a[href="#look"]');
  await page.check("#accentOn");
  for (const type of ["returnNote", "pickingList", "deliveryNote", "quote", "crewmail", "invoice"]) {
    await page.selectOption("#previewType", type);
    await expect.poll(async () => page.evaluate(() => JSON.stringify((window as any).documentPreviewDefinition)), { timeout: 30_000 }).toContain('"color":"#1F6FB2"');
    await rendered(page, type);
    await expect(page.locator("#previewState")).not.toHaveClass(/text-danger/);
  }
  // Unsaved changes show at once. Name and address are edited in General, only shown here
  await page.click('#documentTabs a[href="#business"]');
  await expect(page.locator("#businessBasics")).toContainText(`${a.marker} Ltd`);
  await expect(page.locator('#documentSettings a[href$="/instances/settings.php"]')).toHaveText("Edit in General settings");
  await page.fill("#details-vatId", "DE999999999");
  await expect.poll(async () => page.evaluate(() => JSON.stringify((window as any).documentPreviewDefinition, (_k, v) => (typeof v === "function" ? String(v) : v))), { timeout: 30_000 }).toContain("DE999999999");
  await rendered(page, "invoice");
  // The latest job, through the same templates
  const latest = await page.locator("#previewJob option").nth(1).getAttribute("value");
  await page.selectOption("#previewJob", latest!);
  await expect.poll(async () => page.evaluate(() => JSON.stringify((window as any).documentPreviewDefinition)), { timeout: 30_000 }).not.toContain("Summer festival");
  await page.selectOption("#previewType", "crewmail");
  await rendered(page, "crewmail");
  expect(row(a)).toEqual(before);
  await expect(page.locator("#previewState")).not.toHaveClass(/text-danger/);

  // Saving through the page
  await page.click('#documentTabs a[href="#quote"]');
  await page.fill("#terms-quote", "Valid as long as stocks last");
  await page.fill("#documentText-quote-title", "Angebot");
  await page.uncheck("#tick-quote-venue");
  await page.click("#documentSave");
  await expect.poll(() => row(a).instances_quoteTerms).toBe("Valid as long as stocks last");
  expect(row(a).instances_name).toBe(before.instances_name);
  expect(JSON.parse(row(a).instances_documentTexts!).quote).toEqual({ title: "Angebot" });
  expect(JSON.parse(row(a).instances_documentDefaults!).quote.venue).toBe(false);
  await expect(page.locator("#tick-quote-venue")).not.toBeChecked();
  expect(errors).toEqual([]);
});

for (const mode of [{ name: "dark", dark: 1 }, { name: "light", dark: 0 }]) {
  test(`the settings page is readable in ${mode.name} mode`, async ({ page, tenants: { a, password } }) => {
    test.setTimeout(150_000);
    dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [mode.dark, a.users.full.id]);
    try {
      await cacheCdn(page.context());
      await login(page, a.users.full.email, password);
      const findings = [];
      for (const tab of ["business", "look", "invoice", "crewmail"]) {
        await page.goto("about:blank");
        findings.push(...(await auditPage(page, `${PAGE}#${tab}`)));
        await page.evaluate(() => (window as any).jQuery("details").attr("open", "open"));
      }
      expect(summarise(findings)).toEqual([]);
    } finally {
      dbQuery("UPDATE users SET users_dark_mode = 0 WHERE users_userid = ?", [a.users.full.id]);
    }
  });
}
