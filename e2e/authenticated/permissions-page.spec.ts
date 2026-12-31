import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { dbQuery, expect, test } from "../tenants";

// Issue #485: the page used to reload after every change, which sent it back to the top, so changing several
// permissions meant scrolling down again for each one
test("ticking a permission on the business permissions page saves it without reloading the page", async ({ page, tenants: { a, password } }) => {
  const VIEW = "ASSETS:ASSET_CATEGORIES:VIEW";
  const EDIT = "ASSETS:ASSET_CATEGORIES:EDIT"; // Needs VIEW
  const actions = () => dbQuery<{ actions: string }>("SELECT instancePositions_actions actions FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited])[0].actions.split(",");
  expect(actions(), "the limited role starts without either permission").not.toEqual(expect.arrayContaining([VIEW]));
  expect(actions()).not.toContain(EDIT);

  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto("/instances/permissions.php");
  await page.evaluate(() => { (window as any).e2eSamePage = true; });
  const samePage = () => page.evaluate(() => (window as any).e2eSamePage === true);

  const box = (permission: string) => page.locator(`input[type=checkbox][data-positionid="${a.positions.limited}"][data-permissionid="${permission}"]`);
  const waitingOn = page.locator("td", { has: box(EDIT) }).locator(".badge-warning");
  await expect(box(EDIT)).toBeEnabled();
  await expect(waitingOn).toHaveAttribute("title", `Also selects ${VIEW}`);

  // Ticking one that needs another ticks both
  await box(EDIT).click();
  await expect.poll(actions).toEqual(expect.arrayContaining([VIEW, EDIT]));
  await expect(box(VIEW)).toBeChecked();
  await expect(waitingOn).toHaveCount(0);
  await expect(page.locator("#loading")).toBeHidden();
  expect(await samePage()).toBe(true);

  // Taking VIEW away again leaves EDIT ticked and marked, as the page shows it when it's loaded
  await box(VIEW).click();
  await expect.poll(actions).not.toContain(VIEW);
  await expect(box(EDIT)).toBeEnabled();
  await expect(box(EDIT)).toBeChecked();
  await expect(waitingOn).toHaveAttribute("title", `Also selects ${VIEW}`);
  expect(await samePage()).toBe(true);

  await page.reload();
  await expect(box(VIEW)).not.toBeChecked();
  await expect(box(EDIT)).toBeEnabled();
  await expect(box(EDIT)).toBeChecked();
  await expect(waitingOn).toHaveCount(1);

  // Put the role back as it was
  await box(VIEW).click();
  await expect(box(EDIT)).toBeEnabled();
  await box(EDIT).click();
  await expect.poll(actions).not.toContain(EDIT);
  await expect(page.locator("#loading")).toBeHidden();
  await box(VIEW).click();
  await expect.poll(actions).not.toContain(VIEW);
});
