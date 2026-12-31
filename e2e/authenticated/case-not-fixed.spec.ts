import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { book, linesOf, newProject, newType, type Dates } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/** Cases whose contents are chosen on the job, and what a scan of a fixed one does */

const DATES: Dates = { start: "2037-03-04 09:00:00", end: "2037-03-06 18:00:00" };
const run = Date.now().toString(36).toUpperCase();

const json = async (session: Session, t: Tenant, url: string, values: Record<string, unknown>) => (await session.api(url, { instances_id: t.instanceId, ...values } as any)).json;
const caseType = (session: Session, t: Tenant, type: number, values: Record<string, unknown>) => json(session, t, "/api/assets/caseType.php", { assetTypes_id: type, ...values });
const post = (session: Session, t: Tenant, endpoint: string, project: number, values: Record<string, unknown>) => json(session, t, `/api/projects/material/${endpoint}.php`, { projects_id: project, ...values });
const tagOf = (asset: number) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag;
const nameOf = (type: number) => dbQuery<{ name: string }>("SELECT assetTypes_name name FROM assetTypes WHERE assetTypes_id = ?", [type])[0].name;
const onJob = (project: number) =>
  dbQuery<any>("SELECT assets_id asset, projectsLines_id line, assetsAssignments_case packedIn, assetsAssignmentsStatus_id status FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0 ORDER BY assets_id", [project]);
const one = (project: number, asset: number) => onJob(project).find((row) => row.asset === asset);
const lines = (project: number) => linesOf(project).map((line) => [line.type, line.quantity, line.parent !== null, line.dayRate]);
function status(t: Tenant, step: string) {
  const name = `${step} N${run}`;
  const find = () => dbQuery<{ id: number }>("SELECT MAX(assetsAssignmentsStatus_id) id FROM assetsAssignmentsStatus WHERE instances_id = ? AND assetsAssignmentsStatus_name = ?", [t.instanceId, name])[0].id;
  if (!find()) dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, ?, ?, 60)", [t.instanceId, name, step]);
  return find();
}
const scan = (session: Session, t: Tenant, project: number, asset: number, statusId: number, extra: Record<string, unknown> = {}) =>
  json(session, t, "/api/projects/assets/setStatusByTag.php", { projects_id: project, text: tagOf(asset), assetsAssignments_status: statusId, ...extra });
const freeOf = async (session: Session, t: Tenant, project: number, type: number) =>
  (await post(session, t, "search", project, { term: nameOf(type) })).response.types.find((found: any) => found.id === type).free as number;

/** A case that holds two lamps and a cable, which ones being chosen on the job */
async function crates(session: Session, t: Tenant, name: string, values: Record<string, unknown> = {}) {
  const crate = newType(t, `${name} crate`, 2);
  const lamp = newType(t, `${name} lamp`, 6);
  const cable = newType(t, `${name} cable`, 3);
  const saved = await caseType(session, t, crate.id, { isCase: 1, contents: JSON.stringify([{ id: lamp.id, quantity: 2 }, { id: cable.id, quantity: 1 }]), ...values });
  expect(saved.response).toMatchObject({ isCase: true, fixed: false });
  return { crate, lamp, cable };
}

test("booking it adds its contents as ordinary lines below it", async ({ asA, tenants: { a } }) => {
  const { crate, lamp, cable } = await crates(asA, a, "NF Book");
  const project = await newProject(asA, a, a.users.full.id, DATES);
  expect((await book(asA, a, project, crate.id, 2)).json.result).toBe(true);
  expect(lines(project)).toEqual([[crate.id, 2, false, 1000], [cable.id, 2, true, 1000], [lamp.id, 4, true, 1000]]);
  // They count as stock of their type, and the empty case is free
  expect(await freeOf(asA, a, project, lamp.id)).toBe(2);
  expect(await freeOf(asA, a, project, crate.id)).toBe(0);

  const [main, cables, lamps] = linesOf(project);
  expect((await post(asA, a, "edit", project, { changes: JSON.stringify([{ id: lamps.id, quantity: "6" }]) })).result).toBe(true);
  expect((await post(asA, a, "remove", project, { "projectsLines_id[]": cables.id })).result).toBe(true);
  expect(lines(project)).toEqual([[crate.id, 2, false, 1000], [lamp.id, 6, true, 1000]]);
  // They follow the number of cases
  expect((await post(asA, a, "edit", project, { changes: JSON.stringify([{ id: main.id, quantity: "1" }]) })).result).toBe(true);
  expect(lines(project)).toEqual([[crate.id, 1, false, 1000], [lamp.id, 3, true, 1000]]);

  // A copied job has the same lines, not the contents twice
  const copy = await newProject(asA, a, a.users.full.id, { start: "2037-04-04 09:00:00", end: "2037-04-06 18:00:00" });
  expect((await post(asA, a, "copy", copy, { from: project })).result).toBe(true);
  expect(lines(copy)).toEqual(lines(project));
  // Nor does a CSV file bring them twice
  const file = (await asA.page(`/api/projects/material/export.php?projects_id=${project}`)).body.replace(/^\uFEFF/, "").trim();
  const imported = await newProject(asA, a, a.users.full.id, { start: "2037-05-04 09:00:00", end: "2037-05-06 18:00:00" });
  expect((await post(asA, a, "import", imported, { csv: file })).result).toBe(true);
  expect(lines(imported).map((line) => line.slice(0, 2))).toEqual(lines(project).map((line) => line.slice(0, 2)));
});

test("price includes contents", async ({ asA, tenants: { a } }) => {
  const { crate, lamp, cable } = await crates(asA, a, "NF Price", { priceIncludes: 1 });
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, crate.id, 1);
  expect(lines(project)).toEqual([[crate.id, 1, false, 1000], [cable.id, 1, true, 0], [lamp.id, 2, true, 0]]);
  expect((await asA.page(`/project/?id=${project}`)).body).toContain("Included");
  const copy = await newProject(asA, a, a.users.full.id, { start: "2037-04-04 09:00:00", end: "2037-04-06 18:00:00" });
  await post(asA, a, "copy", copy, { from: project });
  expect(lines(copy)).toEqual(lines(project));
});

test("nothing is fixed in it, and changing the kind changes booked cases with it", async ({ asA, tenants: { a } }) => {
  const { crate, lamp, cable } = await crates(asA, a, "NF Kind");
  expect((await json(asA, a, "/api/assets/linkAsset.php", { assets_id: lamp.assets[0], assets_linkedTo: crate.assets[0] })).error.message).toContain("isn't a fixed case");
  expect((await asA.page(`/asset.php?id=${crate.id}&asset=${crate.assets[0]}`)).body).not.toContain("caseContentsCard");

  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, crate.id, 1);
  const perCase = () => dbQuery<any>("SELECT projectsLines_perCase n FROM projectsLines WHERE projects_id = ? AND projectsLines_parent IS NOT NULL AND projectsLines_deleted = 0 ORDER BY projectsLines_id", [project]).map((row) => row.n);
  expect(perCase()).toEqual([null, null]);
  expect((await caseType(asA, a, crate.id, { fixed: 1 })).response.fixed).toBe(true);
  expect(perCase()).toEqual([1, 2]);
  expect((await json(asA, a, "/api/assets/linkAsset.php", { assets_id: lamp.assets[0], assets_linkedTo: crate.assets[0] })).result).toBe(true);
  expect((await caseType(asA, a, crate.id, { fixed: 0 })).error.message).toContain("Not empty");
  await json(asA, a, "/api/assets/linkAsset.php", { assets_id: lamp.assets[0], assets_linkedTo: 0 });
  expect((await caseType(asA, a, crate.id, { fixed: 0 })).response.fixed).toBe(false);
  expect(perCase()).toEqual([null, null]);
  expect(cable.assets.length).toBe(3);
});

test("its scan asks for the contents, which go and come back with it", async ({ asA, request, tenants }) => {
  const a = tenants.a;
  const out = status(a, "out"), back = status(a, "back");
  const { crate, lamp, cable } = await crates(asA, a, "NF Scan");
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, crate.id, 2);
  const [first, second] = crate.assets;
  const units = (id: number) => json(asA, a, "/api/warehouse/caseUnits.php", { projects_id: project, case: id });

  expect((await units(first)).result).toBe(false); // Not picked or out yet
  expect((await scan(asA, a, project, first, out)).response).toMatchObject({ caseContents: first, inside: 0, inspection: null });
  expect(onJob(project).map((row) => row.asset)).toEqual([first]); // Nothing is chosen by itself
  const offered = (await units(first)).response;
  expect(offered.lines.map((line: any) => [line.name, line.limit, line.open, line.units.length])).toEqual([[nameOf(cable.id), 1, 2, 3], [nameOf(lamp.id), 2, 4, 6]]);

  // No more than belongs in it, nothing else, and not from another business
  const send = (assets: number[]) => json(asA, a, "/api/warehouse/casePack.php", { projects_id: project, case: first, assets_id: assets });
  expect((await send(lamp.assets.slice(0, 3))).result).toBe(false);
  expect((await send([second])).result).toBe(false);
  const asB = await newSession(request, tenants.b.users.full.email, tenants.password);
  expect((await json(asB, tenants.b, "/api/warehouse/caseUnits.php", { projects_id: project, case: first })).result).toBe(false);
  expect(onJob(project)).toHaveLength(1);

  const packed = await send([lamp.assets[0], lamp.assets[1], cable.assets[0]]);
  expect(packed.response).toMatchObject({ count: 3, packedInto: tagOf(first) });
  for (const id of [lamp.assets[0], lamp.assets[1], cable.assets[0]]) expect(one(project, id)).toMatchObject({ packedIn: first, status: out });
  expect((await scan(asA, a, project, first, out)).response).toMatchObject({ caseContents: null, inside: 3 });

  // Undone, they are off the job again
  expect((await json(asA, a, "/api/warehouse/penUndo.php", { undo: JSON.stringify(packed.response.undo) })).result).toBe(true);
  expect(onJob(project).map((row) => row.asset)).toEqual([first]);
  await send([lamp.assets[0], cable.assets[0]]);

  // The second asks for its own
  expect((await scan(asA, a, project, second, out)).response.caseContents).toBe(second);
  // One already chosen for the line is offered, and one packed elsewhere isn't
  const rest = (await units(second)).response.lines.find((line: any) => line.name === nameOf(lamp.id));
  expect(rest.units.map((unit: any) => unit.assets_id)).not.toContain(lamp.assets[0]);

  const checkIn = (await json(asA, a, "/api/warehouse/checkIn.php", { text: tagOf(first), status: back })).response;
  expect(checkIn.message).toContain("2 inside");
  expect([first, lamp.assets[0], cable.assets[0]].map((id) => one(project, id).status)).toEqual([back, back, back]);
  expect(dbQuery<any>("SELECT COUNT(*) n FROM assets WHERE assets_linkedTo = ?", [first])[0].n).toBe(0); // Not tied to it
});

test("scanning a fixed case records on what is inside, and says what is missing", async ({ asA, tenants: { a } }) => {
  const out = status(a, "out");
  const rack = newType(a, "NF Rec rack", 1);
  const amp = newType(a, "NF Rec amp", 2);
  await caseType(asA, a, rack.id, { isCase: 1, fixed: 1, contents: JSON.stringify([{ id: amp.id, quantity: 2 }]) });
  await json(asA, a, "/api/assets/linkAsset.php", { assets_id: amp.assets[0], assets_linkedTo: rack.assets[0] });
  for (const id of [rack.assets[0], amp.assets[0]]) dbQuery("INSERT INTO assetsBarcodes (assets_id, assetsBarcodes_value, assetsBarcodes_type, assetsBarcodes_added) VALUES (?, ?, 'CODE_128', NOW())", [id, `NF${run}${id}`]);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, rack.id, 1);
  const answer = await json(asA, a, "/api/projects/assets/setStatusBarcode.php", { projects_id: project, text: `NF${run}${rack.assets[0]}`, type: "CODE_128", assetsAssignments_status: out });
  expect(answer.response).toMatchObject({ inside: 1, caseContents: null });
  expect(answer.response.inspection).toContain(`Missing 1 × ${nameOf(amp.id)}`);
  expect(one(project, amp.assets[0]).status).toBe(out);
  const scans = (asset: number) => dbQuery<any>("SELECT COUNT(*) n FROM assetsBarcodesScans INNER JOIN assetsBarcodes USING (assetsBarcodes_id) WHERE assets_id = ?", [asset])[0].n;
  expect(scans(amp.assets[0])).toBe(1);
  // Looked up without a job, too
  await json(asA, a, "/api/assets/barcodes/search.php", { text: `NF${run}${rack.assets[0]}`, type: "CODE_128" });
  expect(scans(amp.assets[0])).toBe(2);
});

for (const place of ["scanner page", "Asset Dispatch"]) {
  test(`in the browser: the contents window on the ${place}`, async ({ asA, page, tenants: { a, password } }) => {
    const out = status(a, "out"), scanner = place === "scanner page";
    const { crate, lamp, cable } = await crates(asA, a, `NF ${scanner ? "Page" : "Disp"}`);
    const project = await newProject(asA, a, a.users.full.id, DATES);
    await book(asA, a, project, crate.id, 1);
    dbQuery("UPDATE assets SET assets_endDate = '2037-01-01 00:00:00' WHERE assets_id = ?", [lamp.assets[5]]); // Gone before the job
    await blockOtherSites(page.context());
    await login(page, a.users.full.email, password);
    const input = page.locator(scanner ? "#barcodeScanTextInput" : "#barcodeScanTextInputDispatch");
    if (scanner) {
      await page.goto("/maintenance/barcode.php");
      await page.locator("[data-mode=checkout]").click();
      await page.locator(`.pkJob[data-job="${project}"]`).click();
      await page.locator("#checkOutStatus").selectOption(String(out));
      await expect(input).toBeFocused();
    } else {
      await page.goto(`/project/?id=${project}#assets-board`);
      await page.locator("#dScanStatus").selectOption(String(out));
      await input.focus();
    }
    const enter = async (code: string) => {
      await page.keyboard.type(code);
      await page.keyboard.press("Enter");
    };
    const dialog = page.locator(".bootbox"), confirm = dialog.locator(".dPickConfirm");
    await enter(tagOf(crate.assets[0]));
    await expect(dialog).toContainText(`Contents of ${tagOf(crate.assets[0])}`);
    await expect(dialog.locator(".dPickGroup")).toHaveText([`${nameOf(cable.id)}0 / 1`, `${nameOf(lamp.id)}0 / 2`]);
    await expect(dialog.locator("input:checked")).toHaveCount(0); // Nothing is chosen by itself
    await page.waitForTimeout(400);
    await dialog.getByRole("button", { name: "Skip" }).click();
    await expect(dialog).toHaveCount(0);
    expect(onJob(project).map((row) => row.asset)).toEqual([crate.assets[0]]);

    dbQuery("INSERT INTO assetsBarcodes (assets_id, assetsBarcodes_value, assetsBarcodes_type, assetsBarcodes_added) VALUES (?, ?, 'CODE_128', NOW())", [lamp.assets[0], `X${lamp.assets[0]}X`]);
    // Scanned again it asks again; what is scanned now is ticked, and no more than fits
    await input.focus();
    await enter(tagOf(crate.assets[0]));
    await expect(dialog).toBeVisible();
    await page.waitForTimeout(400);
    // The window's own scan field takes any code of the asset, and says what it can't tick
    const own = dialog.locator("#barcodeScanTextInputDialog");
    await expect(own).toBeFocused();
    await enter("NOSUCHCODE");
    await expect(dialog.locator(".dPickSaid")).toHaveText("NOSUCHCODE isn't in this list");
    // One that isn't free is hidden until it is scanned
    await expect(dialog.getByText(tagOf(lamp.assets[5]), { exact: true })).toBeHidden();
    await enter(tagOf(lamp.assets[5]));
    await expect(dialog.getByText(tagOf(lamp.assets[5]), { exact: true })).toBeVisible();
    await expect(dialog.getByLabel(tagOf(lamp.assets[5]))).toBeDisabled();
    await enter(`X${lamp.assets[0]}X`);
    await expect(dialog.getByLabel(tagOf(lamp.assets[0]))).toBeChecked();
    await dialog.getByLabel(tagOf(lamp.assets[1])).check();
    await expect(dialog.getByLabel(tagOf(lamp.assets[2]))).toBeDisabled();
    await dialog.getByLabel(tagOf(cable.assets[0])).check();
    await expect(confirm).toHaveText("Check out 3");
    await confirm.click();
    await expect.poll(() => onJob(project).filter((row) => row.packedIn === crate.assets[0] && row.status === out).length).toBe(3);
    const line = page.locator(scanner ? "#checkInLog .alert" : "#dLog .dLogLine").first();
    await expect(line).toContainText(tagOf(crate.assets[0]));
    await line.getByRole("button", { name: "Undo" }).click();
    await expect.poll(() => onJob(project).length).toBe(1);
  });
}

test("adding a type offers the cases it goes in", async ({ asA, page, tenants: { a, password } }) => {
  const { crate, lamp, cable } = await crates(asA, a, "NF Offer");
  const project = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("INSERT INTO assetTypesLinkedTypes (assetTypes_id, linkedAssetTypes_id, instances_id, assetTypesLinkedTypes_quantity, assetTypesLinkedTypes_preTicked) VALUES (?, ?, ?, 1, 1)", [lamp.id, cable.id, a.instanceId]);
  const offered = (await post(asA, a, "pick", project, { assetTypes_id: lamp.id })).response.cases;
  expect(offered).toEqual([expect.objectContaining({ id: crate.id, holds: 2, free: 2, others: [{ id: cable.id, name: nameOf(cable.id), quantity: 1 }] })]);
  expect((await post(asA, a, "pick", project, { assetTypes_id: crate.id })).response.cases).toEqual([]);
  // Only a case it really goes in
  expect((await post(asA, a, "add", project, { assetTypes_id: cable.id, quantity: 1, references: "[]", case: JSON.stringify({ id: lamp.id, quantity: 1 }) })).result).toBe(false);

  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}#assets-view`);
  await page.locator("#materialAddSearch").fill(nameOf(lamp.id));
  await page.locator("#materialAddResults .dropdown-item", { hasText: nameOf(lamp.id) }).first().click();
  const row = page.locator(".materialPickCaseRow");
  await expect(row).toContainText(nameOf(crate.id));
  await expect(row.getByRole("checkbox")).not.toBeChecked();
  const along = page.locator("#materialPickReferences").getByRole("checkbox");
  await expect(along).toBeChecked();
  await page.locator("#materialPickQuantity").fill("3");
  await row.locator("label").first().click();
  await expect(row.locator("input.form-control")).toHaveValue("2");
  await expect(along).not.toBeChecked(); // It comes in the case
  await expect(row).toContainText(`with 2× ${nameOf(cable.id)}`);
  await page.locator(".bootbox").getByRole("button", { name: "Add", exact: true }).click();
  await expect.poll(() => lines(project)).toEqual([[crate.id, 2, false, 1000], [cable.id, 2, true, 1000], [lamp.id, 3, true, 1000]]);
});

test("what is set by hand on Asset Dispatch is recorded with its location", async ({ asA, page, tenants: { a, password } }) => {
  const out = status(a, "out"), back = status(a, "back");
  const type = newType(a, "NF Hand", 2);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 1);
  const lineId = linesOf(project)[0].id;
  await post(asA, a, "setUnits", project, { projectsLines_id: lineId, "choose[]": type.assets[0] });
  const venue = dbQuery<any>("SELECT locations_id id FROM locationsBarcodes WHERE locationsBarcodes_id = ?", [a.locationBarcodeId])[0].id;
  dbQuery("UPDATE projects SET locations_id = ? WHERE projects_id = ?", [venue, project]);
  dbQuery("DELETE FROM assetsBarcodes WHERE assets_id = ?", [type.assets[0]]); // Without any code
  const scans = () => dbQuery<any>("SELECT locationsBarcodes_id place, assetsBarcodesScans_barcodeWasScanned scanned FROM assetsBarcodesScans INNER JOIN assetsBarcodes USING (assetsBarcodes_id) WHERE assets_id = ? ORDER BY assetsBarcodesScans_id", [type.assets[0]]);
  const logged = () => dbQuery<any>("SELECT COUNT(*) n FROM auditLog WHERE projects_id = ? AND auditLog_actionType = 'EDIT-STATUS'", [project])[0].n;

  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}#assets-board`);
  await expect(page.locator("#dScanLocation")).toHaveValue("project");
  await page.locator(`.dLine[data-line="${lineId}"] button.dToggle`).click();
  await page.locator(".dUnitMenu").first().click();
  await page.locator(`.dSetStatus[data-status="${out}"]`).click();
  await expect.poll(scans).toEqual([{ place: a.locationBarcodeId, scanned: 0 }]);
  expect(one(project, type.assets[0]).status).toBe(out);
  expect(logged()).toBe(1);

  // Back at its storage location, not at the venue. Without one, it says so
  await page.waitForTimeout(800);
  await page.locator(".dUnitMenu").first().click();
  await page.locator(`.dSetStatus[data-status="${back}"]`).click();
  await expect(page.locator(".swal2-popup")).toContainText("No storage location set");
  expect(scans()).toHaveLength(1);
  expect(logged()).toBe(2);
});
