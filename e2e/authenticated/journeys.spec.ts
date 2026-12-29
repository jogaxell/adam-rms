import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { assign, bookings, linesOf, newAsset, newProject, newType } from "../projects";
import { dbQuery, expect, formData, test } from "../tenants";

/**
 * The everyday jobs, done through the pages as a user would: clicking the buttons and filling in the forms.
 * The API tests check the endpoints; these check the pages still call them with the right things. Records are
 * set up through the API where the page under test isn't the one that creates them.
 */

test.beforeEach(async ({ page, tenants: { a, password } }) => {
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
});

test("creating a project from the New Project page", async ({ page, tenants: { a } }) => {
  const name = `Journey project ${Date.now()}`;
  await page.goto("/project/new.php");
  await page.locator("#projects_name").fill(name);
  await page.locator("#projects_description").fill("Made by clicking through");
  await page.locator("#saveButton").click();

  await page.waitForURL(/\/project\/\?id=\d+/);
  const id = Number(new URL(page.url()).searchParams.get("id"));
  await expect(page.locator('#nav-bar a[href="#details-view"]')).toHaveText(name);
  expect(dbQuery("SELECT projects_name, projects_description, projects_manager, instances_id FROM projects WHERE projects_id = ?", [id])).toEqual([
    { projects_name: name, projects_description: "Made by clicking through", projects_manager: a.users.full.id, instances_id: a.instanceId },
  ]);
});

test("adding an asset to a project from the assets page", async ({ page, asA, tenants: { a } }) => {
  // A type with only this asset, so the page shows the asset's own "Add to project" button
  const typeName = `Journey type ${Date.now()}`;
  const type = await asA.api("/api/assets/newAssetType.php", { instances_id: a.instanceId, formData: formData({
    manufacturers_id: a.manufacturerId, assetCategories_id: a.categoryId, assetTypes_name: typeName, assetTypes_dayRate: "1.00",
  }) });
  const asset = (await asA.api("/api/assets/newAssetFromType.php", { instances_id: a.instanceId, formData: formData({ assetTypes_id: type.json.response.assetTypes_id }) })).json.response.assets_id as number;
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-07-01 09:00:00", end: "2036-07-02 18:00:00" });

  await page.goto(`/assets.php?project=${project}&keyword[]=${encodeURIComponent(typeName)}`);
  await page.locator(`.assetAdd[data-asset="${asset}"]`).click();
  await expect(page.locator(`.assetTake[data-asset="${asset}"]`)).toBeVisible();
  expect(bookings(asset)).toEqual([project]);

  // ...and it's on the project's asset list
  await page.goto(`/project/?id=${project}`);
  await page.locator('a.nav-link[href="#assets-view"]').click();
  await expect(page.locator("#assets-view")).toContainText(typeName);
});

// Issue #1074: "add all" booked every asset of the type, not just the ones the search found
test("adding the assets a search found on the assets page doesn't add the others of their type", async ({ page, asA, tenants: { a } }) => {
  const typeName = `Journey add-all type ${Date.now()}`;
  const type = await asA.api("/api/assets/newAssetType.php", { instances_id: a.instanceId, formData: formData({
    manufacturers_id: a.manufacturerId, assetCategories_id: a.categoryId, assetTypes_name: typeName, assetTypes_dayRate: "1.00",
  }) });
  const typeId = type.json.response.assetTypes_id as number;
  const assets: number[] = [];
  for (let i = 0; i < 3; i++) {
    assets.push((await asA.api("/api/assets/newAssetFromType.php", { instances_id: a.instanceId, formData: formData({ assetTypes_id: typeId }) })).json.response.assets_id);
  }
  const tags = assets.map((id) => `ADDALL${id}X`);
  for (const [i, id] of assets.entries()) {
    await expect(asA.api("/api/assets/editAsset.php", { instances_id: a.instanceId, formData: formData({ assets_id: id, assets_tag: tags[i] }) }))
      .resolves.toMatchObject({ json: { result: true } });
  }
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-07-05 09:00:00", end: "2036-07-06 18:00:00" });

  // Search for two of the three by tag, as scanning their barcodes into the tag search does
  await page.goto(`/assets.php?project=${project}&tags[]=${tags[0]}&tags[]=${tags[1]}`);
  // The type's dialog lists the two assets found, and the third isn't there to add
  const dialog = page.locator(`#assetModal${typeId}`);
  await page.locator(`button[data-target="#assetModal${typeId}"]`).click();
  await expect(dialog.locator(".assetAdd")).toHaveCount(2);
  await expect(dialog.locator(`.assetAdd[data-asset="${assets[2]}"]`)).toHaveCount(0);
  for (const asset of [assets[0], assets[1]]) {
    await dialog.locator(`.assetAdd[data-asset="${asset}"]`).click();
    // The dialog stays open, and shows the asset on the job
    await expect(dialog.locator(`.assetTake[data-asset="${asset}"]`)).toBeVisible();
    expect(bookings(asset)).toEqual([project]);
  }

  expect(assets.map((id) => bookings(id))).toEqual([[project], [project], []]);
});

test("recording a payment from the project's Finance tab", async ({ page, asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-07-03 09:00:00", end: "2036-07-04 18:00:00" });
  await page.goto(`/project/?id=${project}`);
  await page.locator('a.nav-link[href="#payments-view"]').click();
  await page.locator('button.newPayment[data-type="1"]').click();
  const modal = page.locator("#newPaymentModal");
  await expect(modal).toBeVisible();
  await modal.locator('input[name="payments_reference"]').fill("JOURNEY-REF");
  await modal.locator('input[name="payments_amount"]').fill("12.50");
  await page.locator("#newPaymentModal-button").click();

  await page.waitForLoadState("load");
  await expect.poll(() => dbQuery("SELECT payments_type, payments_amount, payments_reference FROM payments WHERE projects_id = ? AND payments_deleted = 0", [project]))
    .toEqual([{ payments_type: 1, payments_amount: 1250, payments_reference: "JOURNEY-REF" }]);
  await page.locator('a.nav-link[href="#payments-view"]').click();
  await expect(page.locator("#payments-view")).toContainText("£12.50");
});

test("dispatching an asset on Asset Dispatch, from its menu and by typing its tag", async ({ page, asA, tenants: { a } }) => {
  // Two statuses of our own
  const statuses = ["Journey out", "Journey back"].map((name, i) => {
    dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_order, assetsAssignmentsStatus_deleted) VALUES (?, ?, ?, 0)",
      [a.instanceId, name, 900 + i]);
    return dbQuery<{ id: number }>("SELECT MAX(assetsAssignmentsStatus_id) id FROM assetsAssignmentsStatus WHERE instances_id = ?", [a.instanceId])[0].id;
  });
  try {
    const asset = await newAsset(asA, a);
    const [{ tag }] = dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset]);
    const project = await newProject(asA, a, a.users.full.id, { start: "2036-07-05 09:00:00", end: "2036-07-06 18:00:00" });
    await assign(asA, a, project, asset);
    const [{ id: assignment }] = dbQuery<{ id: number }>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ?", [project]);
    await asA.api("/api/projects/assets/setStatus.php", { instances_id: a.instanceId, assetsAssignments_id: assignment, assetsAssignments_status: statuses[0] });
    const status = () => dbQuery<{ s: number }>("SELECT assetsAssignmentsStatus_id s FROM assetsAssignments WHERE assetsAssignments_id = ?", [assignment])[0].s;

    await page.goto(`/project/?id=${project}`);
    await page.locator('a[href="#assets-board"]').click();
    const line = page.locator(".dLine").first();
    await expect(line.locator(".dChip").first()).toHaveText("Journey out");
    await line.locator("button.dToggle").click();
    const unit = line.locator(`.dUnit[data-asset="${asset}"]`);
    await expect(unit).toContainText(tag);
    await unit.locator(".dUnitMenu").click();
    await unit.locator(`.dSetStatus[data-status="${statuses[1]}"]`).click();
    await expect(unit.locator(".dUnitStatus")).toHaveText("Journey back");
    await expect.poll(status).toBe(statuses[1]);

    await page.locator("#dScanStatus").selectOption(String(statuses[0]));
    await page.locator("#barcodeScanTextInputDispatch").fill(tag);
    await page.locator("#barcodeScanTextInputDispatch").press("Enter");
    await expect.poll(status).toBe(statuses[0]);
    await expect(unit.locator(".dUnitStatus")).toHaveText("Journey out");
  } finally {
    dbQuery(`UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_deleted = 1 WHERE assetsAssignmentsStatus_id IN (${statuses.join(",")})`);
  }
});

test("reporting a fault on an asset from the New Maintenance Job page", async ({ page, asA, tenants: { a } }) => {
  const asset = await newAsset(asA, a);
  const [{ tag }] = dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset]);
  await page.goto("/maintenance/job.php");
  await page.locator('input[name="maintenanceJobs_title"]').fill("Journey fault");
  await page.locator('textarea[name="maintenanceJobs_faultDescription"]').fill("It rattles");
  // The asset picker searches as you type (api/maintenance/searchAsset.php)
  await page.locator("#addAssetModal-assets + .select2 .select2-selection").click();
  await page.locator(".select2-search__field").fill(tag);
  await page.locator(".select2-results__option", { hasText: tag }).click();
  await page.getByRole("button", { name: "Create" }).click();

  await page.waitForURL(/\/maintenance\/job\.php\?id=\d+/);
  const id = Number(new URL(page.url()).searchParams.get("id"));
  expect(dbQuery("SELECT maintenanceJobs_title, maintenanceJobs_faultDescription, maintenanceJobs_assets, instances_id FROM maintenanceJobs WHERE maintenanceJobs_id = ?", [id])).toEqual([
    { maintenanceJobs_title: "Journey fault", maintenanceJobs_faultDescription: "It rattles", maintenanceJobs_assets: String(asset), instances_id: a.instanceId },
  ]);
  await expect(page.locator("body")).toContainText("Journey fault");
});

test("changing the business address on Business Settings without a website", async ({ page, tenants: { a } }) => {
  // A business doesn't need a website, so leaving it empty mustn't stop the form saving
  const address = () => dbQuery<{ address: string; website: string | null }>("SELECT instances_address address, instances_website website FROM instances WHERE instances_id = ?", [a.instanceId])[0];
  expect(address().website).toBeNull();
  try {
    await page.goto("/instances/settings.php");
    await page.locator('#basicSettings textarea[name="instances_address"]').fill("1 New Street");
    await page.locator("#basicSettings").getByRole("button", { name: "Save" }).click();
    await expect.poll(address).toEqual({ address: "1 New Street", website: null });
  } finally {
    dbQuery("UPDATE instances SET instances_address = ? WHERE instances_id = ?", [`${a.marker} address`, a.instanceId]);
  }
});

// Fork: comments, custom prices and discounts are edited in the material list itself and saved together
test("editing comments, prices and discounts in a project's material list and saving them in one go", async ({ page, asA, tenants: { a } }) => {
  const project = await newProject(asA, a, a.users.full.id, { start: "2036-07-10 09:00:00", end: "2036-07-11 18:00:00" });
  // Two types of their own, so there are two lines (10.00 a day each)
  const types = [newType(a, "Journey lamp", 1), newType(a, "Journey desk", 1)];
  for (const type of types) expect((await assign(asA, a, project, type.assets[0])).json).toMatchObject({ result: true });
  const [first, second] = linesOf(project).map((line) => line.id);
  const field = (id: number, name: string) => page.locator(`#materialLine${id} [data-field="${name}"]`);

  await page.goto(`/project/?id=${project}`);
  await page.locator('a.nav-link[href="#assets-view"]').click();
  await expect(field(first, "comment")).toBeVisible();

  const stored = () => linesOf(project).map((line) => [line.comment, line.price, line.discount]);
  // Each field saves when it is left (or Enter), without a button
  await field(first, "comment").fill("Needs a new lamp");
  await field(first, "customPrice").fill("15.00");
  await expect.poll(() => stored()[0][0]).toBe("Needs a new lamp");
  await field(first, "customPrice").press("Enter");
  await field(second, "discount").fill("25");
  await field(second, "discount").press("Tab");
  await expect.poll(stored).toEqual([["Needs a new lamp", 1500, 0], [null, null, 25]]);
  await expect(page.locator("#materialSaveBar")).toHaveCount(0);

  // The toolbar fills in the field of the ticked lines and saves it
  await page.locator(`#materialLine${second} .materialLineCheck`).check();
  await page.locator('.materialFill[data-field="comment"]').click();
  await page.locator(".bootbox-input").fill("Spare");
  await page.locator(".bootbox-accept").click();
  await expect.poll(stored).toEqual([["Needs a new lamp", 1500, 0], ["Spare", null, 25]]);
  // After saving, the list shows what was saved
  await expect(field(first, "comment")).toHaveValue("Needs a new lamp");
  await expect(field(first, "customPrice")).toHaveValue("15.00");
  await expect(field(second, "discount")).toHaveValue("25");
  // 2 days x 10.00, less 25%
  await expect(page.locator(`#materialLine${second} .materialDiscountPrice`)).toContainText("15.00");

  // An invalid value is marked, nothing is sent and the saved value is back
  await field(second, "discount").fill("150");
  await field(second, "discount").press("Enter");
  await expect(field(second, "discount")).toHaveClass(/is-invalid/);
  await expect(field(second, "discount")).toHaveValue("25");
  expect(linesOf(project)[1].discount).toBe(25);
});
