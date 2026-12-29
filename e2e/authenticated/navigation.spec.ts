import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { auditPage, summarise, type Finding } from "../contrast";
import { BASE_URL, TEST_USER } from "../env";
import { login } from "../fixtures";
import { businessPages, placeholders, serverPages } from "../pages";
import { dbQuery, expect, test, type Tenant } from "../tenants";

/**
 * Every page says where it is: one breadcrumb path starting at Home, and one marked entry in the sidebar.
 */

/** Documents and print views: no menu, so neither */
const BARE = [/noteExport\.php/, /projectInvoice\.php/, /barcodePrint\.php/, /location\/barcode\.php/];
/** Pages that belong to no sidebar entry (they are reached from the top bar) */
const UNMARKED = [/\/search\.php/, /\/instances\/(join|new)\.php/];

async function check(page: Page, url: string) {
  await page.goto(url, { waitUntil: "load" });
  if (BARE.some((pattern) => pattern.test(url))) {
    await expect(page.locator("#breadcrumbs")).toHaveCount(0);
    return;
  }
  const nav = page.locator("nav[aria-label=breadcrumb]");
  await expect(nav).toHaveCount(1);
  await expect(nav.locator("li").first()).toHaveText("Home");
  await expect(nav.locator("li").first().locator("a")).toHaveAttribute("href", `${BASE_URL}/`);
  await expect(nav.locator("li[aria-current=page]")).toHaveCount(1);
  // Every crumb above the page is a link
  await expect(nav.locator("li:not(:last-child) a")).toHaveCount((await nav.locator("li").count()) - 1);
  // The marked entry, not counting the groups it is in
  const marked = page.locator(".main-sidebar a.active:not(.has-treeview > a)");
  await expect(marked).toHaveCount(UNMARKED.some((pattern) => pattern.test(url)) ? 0 : 1);
}

const path = async (page: Page) => (await page.locator("#breadcrumbs li").allInnerTexts()).map((text) => text.trim()).join(" / ");
const marked = async (page: Page) => (await page.locator(".main-sidebar a.active:not(.has-treeview > a)").innerText()).replace(/\s+/g, " ").trim();

test.describe("as business A's full user", () => {
  test.beforeEach(async ({ page, tenants: { a, password } }) => {
    await blockOtherSites(page.context());
    await login(page, a.users.full.email, password);
  });
  for (const c of [...businessPages, { url: () => "/user.php" }, { url: (t: Tenant) => `/maintenance/?asset=${t.assetId}` }]) {
    test(`${c.url(placeholders)} shows where it is`, async ({ page, tenants: { a } }) => {
      await check(page, c.url(a));
    });
  }

  test("sub-pages keep their section marked", async ({ page, tenants: { a } }) => {
    const expected: [string, RegExp, string][] = [
      ["/inspections/templates.php", /^Home \/ Inspections \/ Templates$/, "Inspections"],
      [`/asset.php?id=${a.assetTypeId}&asset=${a.assetId}`, /^Home \/ Assets \/ .+ \/ .+$/, "Assets"],
      ["/instances/jobSettings.php", /^Home \/ Business settings \/ Jobs \/ Job settings$/, "Job settings"],
      [`/user.php?id=${a.users.limited.id}`, /^Home \/ Business settings \/ People \/ Users \/ .+$/, "Users"],
      [`/location/?id=${a.locationId}&files`, /^Home \/ Business settings \/ Assets \/ Locations \/ .+ files$/, "Locations"],
      [`/assets.php?project=${a.projectId}`, /^Home \/ Projects \/ .+ \/ Add assets$/, ""],
      [`/project/?id=${a.subProjectId}`, /^Home \/ Projects \/ .+ \/ .+$/, ""],
    ];
    for (const [url, crumbs, entry] of expected) {
      await page.goto(url);
      expect(await path(page), url).toMatch(crumbs);
      if (entry) expect(await marked(page), url).toBe(entry);
      else await expect(page.locator(".main-sidebar a.active[href*='/project/?id=']").first()).toBeAttached();
    }
  });

  test("a job's tabs end the path, and the job's name leads back", async ({ page, tenants: { a } }) => {
    await page.goto(`/project/?id=${a.projectId}#assets-view`);
    await expect(page.locator("#breadcrumbs li").last()).toHaveText("Material");
    await page.locator("#nav-bar a[href='#file-view']").click();
    await expect(page.locator("#breadcrumbs li.crumbTab")).toHaveCount(1);
    await page.locator("#breadcrumbs li.crumbParent a").click();
    await expect(page.locator("#details-view")).toBeVisible();
    await expect(page.locator("#breadcrumbs li.crumbTab")).toHaveCount(0);
    await expect(page.locator("#breadcrumbs li").last()).toHaveAttribute("aria-current", "page");
  });

  test("a phone shows the way up", async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 800 });
    await page.goto("/inspections/templates.php");
    await expect(page.locator("#breadcrumbs li:visible")).toHaveText(["Inspections"]);
    await page.locator("#breadcrumbs li:visible a").click();
    await expect(page).toHaveURL(/\/inspections\/$/);
  });

  for (const dark of [0, 1]) {
    test(`the path is readable in ${dark ? "dark" : "light"} mode`, async ({ page, tenants: { a } }) => {
      dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, a.users.full.id]);
      try {
        const findings: Finding[] = [];
        for (const url of ["/inspections/templates.php", "/instances/jobSettings.php", `/project/?id=${a.projectId}#assets-view`]) {
          findings.push(...(await auditPage(page, url)));
        }
        expect(summarise(findings.filter((finding) => JSON.stringify(finding).includes("breadcrumb")))).toEqual([]);
      } finally {
        dbQuery("UPDATE users SET users_dark_mode = 0 WHERE users_userid = ?", [a.users.full.id]);
      }
    });
  }
});

test.describe("as the super admin", () => {
  test.beforeEach(async ({ page }) => {
    await blockOtherSites(page.context());
    await login(page, TEST_USER.email, TEST_USER.password);
  });
  for (const url of serverPages) {
    test(`${url} shows where it is`, async ({ page }) => {
      await check(page, url);
      expect(await path(page)).toMatch(/^Home \/ Server settings \/ /);
    });
  }
});
