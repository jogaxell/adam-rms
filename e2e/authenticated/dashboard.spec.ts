import { test, expect } from "../fixtures";

test("the seeded super admin can log in and reach the app", async ({ page }) => {
  await page.goto("/", { waitUntil: "domcontentloaded" });
  await expect(page).not.toHaveURL(/\/login/);
  // The super admin belongs to no business, so headSecure.php drops them into the first business on the
  // server as a server admin (globalSetup always creates at least the tenant isolation businesses). Which
  // one that is depends on the database, so only check they reach a business's dashboard.
  await expect(page).toHaveTitle(/Dashboard/);
});

test("logging out returns to the login page", async ({ page }) => {
  await page.goto("/login/?logout");
  await page.goto("/");
  await expect(page.getByText("No token found")).toBeVisible();
});

// H&B Branch: the branding sits with the version at the bottom of every page, and the Bithell copyright stays
test("the footer shows the H&B Branch logo and version next to the Bithell Studios copyright", async ({ page }) => {
  const version = (await import("fs")).readFileSync(`${__dirname}/../../VERSION`, "utf8").trim();
  await page.goto("/", { waitUntil: "domcontentloaded" });
  const footer = page.locator("#main-footer");
  await expect(footer.locator(".hbBranch")).toContainText("H&B Branch");
  await expect(footer.locator(".hbBranchVersion")).toHaveText(`v${version}`);
  await expect(footer.locator(".hbBranchLogo svg")).toBeVisible();
  await expect(footer).toContainText("Bithell Studios Ltd");
});
