import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { auditOpen, summarise } from "../contrast";
import { login } from "../fixtures";
import { book, type Dates, effectStatus, linesOf, newProject, newType } from "../projects";
import { dbQuery, expect, mentions, test, type Session, type Tenant } from "../tenants";

/**
 * The compact job page (v2 step 15): the "Needs attention" line, the list that scrolls in the page, the toolbar,
 * a business's default sections, copying from another job, CSV export and import and the keyboard shortcuts.
 */

const DATES: Dates = { start: "2037-03-02 09:00:00", end: "2037-03-04 18:00:00" };

const api = async (session: Session, t: Tenant, endpoint: string, project: number, params: Record<string, unknown> = {}) =>
  (await session.api(`/api/projects/material/${endpoint}.php`, { instances_id: t.instanceId, projects_id: project, ...params } as any)).json;
const sectionsOf = (project: number) =>
  dbQuery<{ id: number; name: string }>("SELECT projectsSections_id id, projectsSections_name name FROM projectsSections WHERE projects_id = ? AND projectsSections_deleted = 0 ORDER BY projectsSections_rank, projectsSections_id", [project]);
const exported = async (session: Session, project: number) => (await session.page(`/api/projects/material/export.php?projects_id=${project}`)).body.replace(/^\uFEFF/, "").trim().split("\n");

async function openMaterial(page: Page, t: Tenant, password: string, project: number) {
  await blockOtherSites(page.context());
  await login(page, t.users.full.email, password);
  await page.goto(`/project/?id=${project}#assets-view`);
  await page.locator('#nav-bar a[href="#assets-view"]').click();
  await expect(page.locator(".materialLine").first()).toBeVisible();
}

test("one line of counts above the list; a chip filters the lines or opens a panel", async ({ page, asA, tenants: { a, password } }) => {
  const scarce = newType(a, "Scarce", 1), plenty = newType(a, "Plenty", 5);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, scarce.id, 3);
  await book(asA, a, project, plenty.id, 2);
  await asA.api("/api/projects/changeStatus.php", { instances_id: a.instanceId, projects_id: project, projectsStatuses_id: effectStatus(a, "hold"), confirmed: 1 });
  await openMaterial(page, a, password, project);
  const bar = page.locator("#needsAttention");
  await expect(bar.locator('[data-attention="short"]')).toHaveText("2 short");
  // Only shortages: what is still to choose or pick isn't a warning here
  await expect(bar.locator('[data-attention="choose"], [data-attention="pick"]')).toHaveCount(0);
  await expect(page.locator(".materialChooseAhead")).toHaveCount(0);
  await expect(bar.locator('[data-attention="reserved"]')).toHaveText("Reserved only");
  // Nothing else repeats it above the list
  await expect(page.locator("#assets-view .alert-danger")).toHaveCount(0);

  await bar.locator('[data-attention="short"]').click();
  await expect(page.locator(".materialLine:visible")).toHaveCount(1);
  await expect(page.locator("#materialAttentionNotice")).toBeVisible();
  await page.locator("#materialAttentionClear").click();
  await expect(page.locator(".materialLine:visible")).toHaveCount(2);

  const reserved = bar.locator('[data-attention="reserved"]');
  await reserved.click();
  await expect(page.locator("#jobPanel-reserved")).toBeVisible();
  await reserved.click();
  await expect(page.locator("#jobPanel-reserved")).toBeHidden();

  // The counts follow a change to the list
  const quantity = page.locator(".materialLine", { hasText: "Scarce" }).locator('[data-field="quantity"]');
  await quantity.fill("1");
  await quantity.press("Enter");
  await expect(bar.locator('[data-attention="short"]')).toHaveCount(0);

  await asA.api("/api/projects/changeStatus.php", { instances_id: a.instanceId, projects_id: project, projectsStatuses_id: effectStatus(a, "release"), confirmed: 1 });
  await page.reload();
  await expect(bar.locator('[data-attention="released"]')).toHaveText("Stock not held");
});

test("the list scrolls inside the page on a desktop, not on a phone; the toolbar is always there", async ({ page, asA, tenants: { a, password } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  for (let i = 1; i <= 40; i++) await api(asA, a, "addText", project, { name: `Item ${i}` });
  await api(asA, a, "saveSection", project, { name: "Later" });
  await page.setViewportSize({ width: 1920, height: 1080 });
  await openMaterial(page, a, password, project);

  const box = () => page.locator(".materialScroll").evaluate((e) => ({ scrolls: e.scrollHeight > e.clientHeight + 20, bottom: e.getBoundingClientRect().bottom, overflow: getComputedStyle(e).overflowY }));
  await expect.poll(async () => (await box()).scrolls).toBe(true);
  expect((await box()).bottom).toBeLessThanOrEqual(1080);
  await expect(page.locator(".materialScroll tfoot td").first()).toBeInViewport();
  // High up on the screen, apart from the development mode banner
  const banner = await page.locator(".content .alert").first().evaluate((e) => e.getBoundingClientRect().height).catch(() => 0);
  const top = await page.locator(".materialLine").first().evaluate((e) => e.getBoundingClientRect().top);
  expect(top - banner).toBeLessThan(450);
  expect(await page.locator(".materialLine").first().evaluate((e) => e.getBoundingClientRect().height)).toBeLessThan(45);

  await expect(page.locator("#nav-bar")).not.toContainText("Add Asset");
  await expect(page.locator('a[href*="assets.php?project="]')).toHaveCount(0);

  const actions = page.locator("#materialSelection .materialAction");
  await expect(actions).toHaveCount(7);
  for (const button of await actions.all()) {
    await expect(button).toBeVisible();
    await expect(button).toBeDisabled();
    await expect(button).toHaveAttribute("title", "Select lines first");
  }
  await page.locator(".materialLineCheck").first().check();
  await expect(page.locator("#materialRemove")).toBeEnabled();
  await expect(page.locator("#materialMove")).toBeEnabled();
  // A free text line has no assets to set a status for
  await expect(page.locator("#materialStatus")).toBeDisabled();
  await expect(page.locator("#materialRelease")).toBeDisabled();

  await page.setViewportSize({ width: 390, height: 844 });
  await expect.poll(async () => (await box()).scrolls).toBe(false);
  await expect(page.locator("#materialRemove")).toBeVisible();
});

test("keyboard shortcuts, and the dialogs put the cursor in their first field", async ({ page, asA, tenants: { a, password } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  for (const name of ["One", "Two"]) await api(asA, a, "addText", project, { name });
  await openMaterial(page, a, password, project);
  const current = page.locator(".materialLine.is-current");

  await page.keyboard.press("ArrowDown");
  await page.keyboard.press("ArrowDown");
  await expect(current.locator('[data-field="name"]')).toHaveValue("Two");
  await page.keyboard.press("ArrowUp");
  await page.keyboard.press("Space");
  await expect(page.locator(".materialLineCheck:checked")).toHaveCount(1);
  await page.keyboard.press("Control+a");
  await expect(page.locator(".materialLineCheck:checked")).toHaveCount(2);
  await page.keyboard.press("Escape");
  await expect(page.locator(".materialLineCheck:checked")).toHaveCount(0);

  await page.keyboard.press("/");
  await expect(page.locator("#materialAddSearch")).toBeFocused();
  // Typing in a field is typing
  await page.keyboard.type("ns");
  await expect(page.locator("#materialAddSearch")).toHaveValue("ns");
  await expect(page.locator(".bootbox")).toHaveCount(0);
  await page.locator("#materialAddSearch").fill("");
  await page.locator("#materialAddSearch").blur();

  await page.keyboard.press("n");
  await expect(page.locator('.bootbox [name="name"]')).toBeFocused();
  await page.keyboard.press("Escape");
  await expect(page.locator(".bootbox")).toHaveCount(0);
  await page.keyboard.press("s");
  await expect(page.locator(".bootbox-input-text")).toBeFocused();
  await page.keyboard.press("Escape");
  await expect(page.locator(".bootbox")).toHaveCount(0);

  await page.locator("#materialShortcuts").click();
  await expect(page.locator(".popover .materialKeys")).toContainText("New free text line");

  await page.locator(".materialLineCheck").first().check();
  await page.locator(".materialLineCheck").first().blur();
  await page.keyboard.press("Delete");
  await page.locator(".bootbox-accept").click();
  await expect(page.locator(".materialLine")).toHaveCount(1);
});

test("choosing assets starts in the search field", async ({ page, asA, tenants: { a, password } }) => {
  const type = newType(a, "Finder", 2);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 1);
  await openMaterial(page, a, password, project);
  await page.locator(".materialChoose").click();
  await expect(page.locator("#materialUnitFind")).toBeFocused();
});

test("a business's default sections: new businesses, jobs and material, and changing them", async ({ asA, asLimitedA, tenants: { a } }) => {
  const created = (await asA.api("/api/instances/new.php", { instances_name: `Sections ${Date.now()}`, instances_website: "", instances_email: "", instances_phone: "", role: "Owner" })).json;
  expect(created.result).toBe(true);
  const fresh = created.response.instanceid;
  expect(dbQuery<any>("SELECT instances_defaultSections s FROM instances WHERE instances_id = ?", [fresh])[0].s).toBe('["Artikel"]');
  dbQuery("UPDATE instances SET instances_deleted = 1 WHERE instances_id = ?", [fresh]);

  // A business that was there before has none, and its jobs none
  const before = await newProject(asA, a, a.users.full.id, DATES);
  expect(sectionsOf(before)).toEqual([]);

  const save = async (session: Session, sections: unknown) => (await session.api("/api/instances/editDefaultSections.php", { instances_id: a.instanceId, sections: JSON.stringify(sections) })).json;
  expect((await save(asLimitedA, ["Nope"]))?.result ?? false).toBe(false);
  for (const bad of ["text", Array(21).fill("x"), ["x".repeat(101)], [["nested"]]]) expect(await save(asA, bad), JSON.stringify(bad)).toMatchObject({ result: false });
  try {
    expect(await save(asA, [" Artikel ", "", "Personal"])).toMatchObject({ result: true });
    expect((await asA.page("/instances/jobSettings.php")).body).toContain('value="Personal"');

    const project = await newProject(asA, a, a.users.full.id, DATES);
    const sections = sectionsOf(project);
    expect(sections.map((s) => s.name)).toEqual(["Artikel", "Personal"]);
    const sub = (await asA.api("/api/projects/new.php", { instances_id: a.instanceId, projects_name: "Sub", projects_manager: a.users.full.id, projectsType_id: a.projectTypeId, projects_parent_project_id: project })).json.response.projects_id;
    expect(sectionsOf(sub).map((s) => s.name)).toEqual(["Artikel", "Personal"]);

    // Without a section it goes into the first one; "0" means none
    const type = newType(a, "Default", 3);
    await book(asA, a, project, type.id, 1);
    await api(asA, a, "addText", project, { name: "Loose", projectsSections_id: "0" });
    await api(asA, a, "addText", project, { name: "Plain" });
    expect(linesOf(project).map((line) => line.section)).toEqual([sections[0].id, null, sections[0].id]);

    // A copy of a job brings its own sections, not the defaults again
    const copy = (await asA.api("/api/projects/clone.php", { instances_id: a.instanceId, projects_id: before, projects_name: "Copy" })).json;
    expect(copy.result).toBe(true);
    expect(sectionsOf(dbQuery<any>("SELECT MAX(projects_id) id FROM projects WHERE instances_id = ?", [a.instanceId])[0].id)).toEqual([]);
  } finally {
    expect(await save(asA, [])).toMatchObject({ result: true });
  }
  expect(dbQuery<any>("SELECT instances_defaultSections s FROM instances WHERE instances_id = ?", [a.instanceId])[0].s).toBeNull();
});

test("sections are copied from another job of the business, and shortages are told", async ({ page, asA, tenants: { a, b, password } }) => {
  const type = newType(a, "Truss", 3);
  const source = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [`Source ${source}`, source]);
  const stage = (await api(asA, a, "saveSection", source, { name: "Stage" })).response.section;
  await book(asA, a, source, type.id, 2, { projectsSections_id: stage });
  await api(asA, a, "addText", source, { name: "Rigging", customPrice: "12.50", discount: "10", comment: "by hand", projectsSections_id: stage });
  const other = (await api(asA, a, "saveSection", source, { name: "Not wanted" })).response.section;
  await api(asA, a, "addText", source, { name: "Left behind", projectsSections_id: other });

  const project = await newProject(asA, a, a.users.full.id, DATES);
  await api(asA, a, "addText", project, { name: "Already here" });
  // More than there is, so the copy is short
  dbQuery("UPDATE assets SET assets_deleted = 1 WHERE assets_id IN (?, ?)", [type.assets[1], type.assets[2]]);

  expect((await api(asA, a, "searchJobs", project, { term: `Source ${source}` })).response.map((job: any) => job.projects_id)).toEqual([source]);
  expect((await api(asA, a, "jobSections", project, { from: source })).response.sections.map((s: any) => [s.name, s.lines.length])).toEqual([["Stage", 2], ["Not wanted", 1]]);
  // Another business's jobs can't be found, read or copied
  expect((await api(asA, a, "searchJobs", project, { term: b.marker })).response).toEqual([]);
  for (const [endpoint, params] of [["jobSections", { from: b.projectId }], ["copySections", { from: b.projectId, sections: [0] }]] as const) {
    const refused = await asA.api(`/api/projects/material/${endpoint}.php`, { instances_id: a.instanceId, projects_id: project, ...params } as any);
    expect(refused.json.result).toBe(false);
    expect(mentions(refused, b.marker)).toBe(false);
  }

  await openMaterial(page, a, password, project);
  await page.locator("#materialCopy").click();
  await page.locator(".select2-container--open .select2-search__field").fill(`Source ${source}`);
  await page.locator(".select2-results__option", { hasText: `Source ${source}` }).click();
  await page.locator(`label[for="materialCopySection${other}"]`).click();
  await page.locator(".materialCopyGo").click();
  await expect(page.locator(".materialShortList")).toContainText("Truss");
  await page.getByRole("button", { name: "OK" }).click();
  await expect(page.locator(".materialSectionName")).toHaveText("Stage");
  await expect(page.locator(".materialLine")).toHaveCount(3);
  expect(linesOf(project).map((line) => [line.type, line.quantity, line.comment])).toEqual([[null, 1, null], [type.id, 2, null], [null, 1, "by hand"]]);
  expect(linesOf(project)[2]).toMatchObject({ price: 1250, discount: 10 });
});

test("the list goes out as CSV and comes back in, after a preview", async ({ page, asA, asLimitedA, tenants: { a, b, password } }) => {
  const type = newType(a, "Wedge", 10);
  const name = dbQuery<{ n: string }>("SELECT assetTypes_name n FROM assetTypes WHERE assetTypes_id = ?", [type.id])[0].n;
  const source = await newProject(asA, a, a.users.full.id, DATES);
  const floor = (await api(asA, a, "saveSection", source, { name: "Floor" })).response.section;
  await book(asA, a, source, type.id, 2, { projectsSections_id: floor });
  await api(asA, a, "addText", source, { name: "=SUM(A1)", quantity: "1.5", customPrice: "3.00", projectsSections_id: floor });
  const file = await exported(asA, source);
  expect(file[0]).toBe('Section,Kind,Type,"Type ID","Asset tags",Quantity,"Price each","Discount %",Comment');
  expect(file).toHaveLength(3);
  expect(file.join("\n")).toContain(` - ${name}",${type.id},,2`);
  expect(file.join("\n")).toContain("Floor,text,'=SUM(A1),,,1.5,3.00");
  const foreign = await asA.page(`/api/projects/material/export.php?projects_id=${b.projectId}`);
  expect(foreign.body).toBe("404");

  const project = await newProject(asA, a, a.users.full.id, DATES);
  const csv = [...file, `,type,${name.toUpperCase()},,,1,,,`, ",type,Nothing like this,,,1,,,", `,type,,${b.assetTypeId},,1,,,`, `,type,${name},,,none,,,`].join("\n");
  const preview = (await api(asA, a, "import", project, { csv, mode: "preview" })).response.rows;
  expect(preview.map((row: any) => row.problem === null)).toEqual([true, true, true, false, false, false]);
  expect(linesOf(project), "a preview books nothing").toEqual([]);

  expect((await api(asLimitedA, a, "import", project, { csv }))?.result ?? false).toBe(false);
  expect(await api(asA, a, "import", b.projectId, { csv })).toMatchObject({ result: false });
  dbQuery("UPDATE instances SET instances_blockOverbooking = 1 WHERE instances_id = ?", [a.instanceId]);
  try {
    dbQuery("UPDATE projects SET projectsStatuses_id = ?, projects_booked = NOW() WHERE projects_id = ?", [effectStatus(a, "book"), project]);
    expect(await api(asA, a, "import", project, { csv: `Type ID,Quantity\n${type.id},11` })).toMatchObject({ result: false });
    expect(linesOf(project)).toEqual([]);
  } finally {
    dbQuery("UPDATE instances SET instances_blockOverbooking = 0 WHERE instances_id = ?", [a.instanceId]);
  }

  await api(asA, a, "addText", project, { name: "Already here" });
  await openMaterial(page, a, password, project);
  await page.locator("#materialCsvButton").click();
  await page.locator("#materialImport").click();
  await page.locator("#materialCsvFile").setInputFiles({ name: "material.csv", mimeType: "text/csv", buffer: Buffer.from(csv) });
  await expect(page.locator(".materialCsvBad")).toHaveCount(3);
  await page.locator(".materialCsvGo").click();
  await expect(page.locator(".materialSectionName")).toHaveText("Floor");
  const booked = linesOf(project).filter((line) => line.type === type.id);
  expect(booked.reduce((total, line) => total + line.quantity, 0)).toBe(3);
  expect(sectionsOf(project).map((s) => s.name)).toEqual(["Floor"]);

  await page.locator("#materialCsvButton").click();
  const download = page.waitForEvent("download");
  await page.locator("#materialExport").click();
  expect((await download).suggestedFilename()).toMatch(/^material-.*\.csv$/);
});

test("the tab bar holds only the tabs; status, dates, client and venue are on the overview", async ({ page, asA, tenants: { a, password } }) => {
  const type = newType(a, "Header", 3);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 5);
  const [{ name }] = dbQuery<{ name: string }>("SELECT projects_name name FROM projects WHERE projects_id = ?", [project]);
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}`);
  const tabs = page.locator("#nav-bar a");
  await expect(tabs.first()).toHaveText(name);
  await expect(tabs.nth(1)).toHaveText("Material");
  await expect(tabs.nth(2)).toHaveText("Asset Dispatch");
  await expect(page.locator(".jobHeader")).toHaveText(new RegExp(`^\\s*${name}\\s+Material\\s+Asset Dispatch\\s+[^]*Crew`));
  await expect(page.locator(".jobHeader #needsAttention")).toHaveCount(0);
  await expect(page.locator("#needsAttention")).toBeHidden();
  for (const id of ["#editProjectStatus", "#datePickerInput", "#projectClientContainer", "#projectVenueContainer"]) await expect(page.locator(`#details-view ${id}`)).toBeVisible();
  await tabs.nth(1).click();
  await expect(page.locator("#assets-view #needsAttention")).toBeVisible();
  await tabs.first().click();
  await expect(page.locator("#details-view")).toBeVisible();
});

test("each page says what is its own to sort out", async ({ page, asA, tenants: { a, password } }) => {
  const type = newType(a, "Elsewhere", 3);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 2);
  await asA.api("/api/projects/changeStatus.php", { instances_id: a.instanceId, projects_id: project, projectsStatuses_id: effectStatus(a, "release"), confirmed: 1 });
  // A quote made before the last change, and a crew place nobody has
  dbQuery("UPDATE projects SET projects_changed = NOW() WHERE projects_id = ?", [project]);
  dbQuery(`INSERT INTO s3files (instances_id, s3files_path, s3files_name, s3files_filename, s3files_extension, s3files_meta_size, s3files_meta_type, s3files_meta_uploaded, s3files_meta_subType, s3files_meta_public)
    VALUES (?, 'e2e', 'Old quote', 'quote', 'pdf', 1, 21, '2024-01-01 00:00:00', ?, 0)`, [a.instanceId, project]);
  dbQuery(`INSERT INTO projectsResources (instances_id, projects_id, resourceTypes_id, projectsResources_quantity, projectsResources_start, projectsResources_end, projectsResources_deleted)
    SELECT instances_id, ?, resourceTypes_id, 2, ?, ?, 0 FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' LIMIT 1`, [project, DATES.start, DATES.end, a.instanceId]);
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${project}`);
  const tab = (href: string) => page.locator(`#nav-bar a[href="${href}"]`).click();
  await tab("#assets-board");
  await expect(page.locator("#dispatchAttention")).toContainText("doesn't hold any stock");
  await tab("#payments-view");
  await expect(page.locator("#payments-view .quoteOutOfDate")).toBeVisible();
  await tab("#file-view");
  await expect(page.locator("#file-view .quoteOutOfDate")).toBeVisible();
  await tab("#crew-view");
  await expect(page.locator("#crewAttention")).toContainText("2 places still to assign");
  await tab("#assets-view");
  await expect(page.locator('#needsAttention [data-attention="released"]')).toBeVisible();
});

test("a field saves on its own while the next one is typed in; a refused change is taken back", async ({ page, asA, tenants: { a, password } }) => {
  const type = newType(a, "Autosave", 9);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, type.id, 1);
  await api(asA, a, "addText", project, { name: "Extra" });
  await openMaterial(page, a, password, project);
  const [booked, text] = linesOf(project).map((line) => page.locator(`#materialLine${line.id} [data-field="comment"]`));
  const stored = () => linesOf(project).map((line) => line.comment);
  // Text is also saved while the cursor stays in the field, and the typing goes on where it was
  await booked.click();
  await booked.pressSequentially("front");
  await expect.poll(stored).toEqual(["front", null]);
  await expect(page.locator(".materialTick")).toBeVisible();
  await expect(booked).toBeFocused();
  await booked.pressSequentially(" light");
  // Clicked straight on to the next field: both are kept
  await text.click();
  await text.pressSequentially("spare");
  await expect.poll(stored).toEqual(["front light", "spare"]);
  await expect(text).toBeFocused();
  await expect(text).toHaveValue("spare");
  await expect(page.locator(".materialTick")).toHaveCount(0, { timeout: 8000 });

  await page.route("**/material/edit.php", (route) => route.fulfill({ json: { result: false, error: { message: "No room" } } }));
  const quantity = page.locator('.materialLine [data-field="quantity"]').first();
  await quantity.fill("3");
  await quantity.press("Enter");
  await expect(page.locator(".swal2-toast")).toContainText("Not saved. No room");
  await expect(quantity).toHaveValue("1");
  await expect(quantity).toHaveClass(/is-invalid/);
  await page.unroute("**/material/edit.php");
});

test("Enter in the free text dialog adds the line", async ({ page, asA, tenants: { a, password } }) => {
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await api(asA, a, "addText", project, { name: "First" });
  await openMaterial(page, a, password, project);
  await page.locator("#materialAddText").click();
  await page.locator("#materialTextName").fill("Rigging point");
  await page.locator("#materialTextQuantity").fill("4");
  await page.locator("#materialTextQuantity").press("Enter");
  await expect(page.locator(".bootbox")).toHaveCount(0);
  await expect(page.locator(".materialLine")).toHaveCount(2);
  expect(linesOf(project).map((line) => line.quantity)).toEqual([1, 4]);
});

test("the job page is readable in light and dark mode", async ({ page, asA, tenants: { a, password } }) => {
  const scarce = newType(a, "Contrast", 1);
  const project = await newProject(asA, a, a.users.full.id, DATES);
  await book(asA, a, project, scarce.id, 3);
  await api(asA, a, "addText", project, { name: "Text" });
  await asA.api("/api/projects/changeStatus.php", { instances_id: a.instanceId, projects_id: project, projectsStatuses_id: effectStatus(a, "hold"), confirmed: 1 });
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  try {
    for (const dark of [0, 1]) {
      dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, a.users.full.id]);
      await page.goto(`/project/?id=${project}#assets-view`);
      await page.reload();
      await page.locator('#nav-bar a[href="#assets-view"]').click();
      await page.addStyleTag({ content: "*, *::before, *::after { transition: none !important; animation: none !important; }" });
      await page.locator('#needsAttention [data-attention="reserved"]').click();
      await page.locator('#needsAttention [data-attention="short"]').click();
      await page.locator(".materialLineCheck:visible").first().check();
      await page.mouse.move(0, 0);
      expect(summarise(await auditOpen(page, "job", "filtered", "body")), `dark=${dark}`).toEqual([]);
      await page.locator("#materialShortcuts").click();
      expect(summarise(await auditOpen(page, "job", "shortcuts", ".popover")), `dark=${dark}`).toEqual([]);
      for (const tab of ["#details-view", "#assets-board", "#payments-view", "#crew-view"]) {
        await page.locator(`#nav-bar a[href="${tab}"]`).click();
        expect(summarise(await auditOpen(page, "job", tab, `.jobHeader, ${tab} .jobNotice, #dispatchAttention`)), `dark=${dark} ${tab}`).toEqual([]);
      }
    }
  } finally {
    dbQuery("UPDATE users SET users_dark_mode = 0 WHERE users_userid = ?", [a.users.full.id]);
  }
});
