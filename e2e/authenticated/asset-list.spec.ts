import type { Browser, Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { BASE_URL } from "../env";
import { auditOpen, summarise } from "../contrast";
import { login } from "../fixtures";
import { effectStatus, linesOf, newProject, newType, type Dates } from "../projects";
import { dbQuery, expect, formData, newSession, test, type Session, type Tenant } from "../tenants";

/**
 * The asset list (assets.php): cards or a table, packages and every type of stock, and booking from it being the same as
 * booking on the job's Material tab
 */

const run = Date.now().toString(36).toUpperCase();
const dates = (month: string): Dates => ({ start: `2035-${month}-03 09:00:00`, end: `2035-${month}-05 18:00:00` });
const nameOf = (type: number) => dbQuery<{ name: string }>("SELECT assetTypes_name name FROM assetTypes WHERE assetTypes_id = ?", [type])[0].name;
const post = async (session: Session, t: Tenant, endpoint: string, params: Record<string, unknown>) => {
  const answer = (await session.api(`/api/${endpoint}.php`, { instances_id: t.instanceId, ...params } as any)).json;
  expect(answer.result, `${endpoint}: ${JSON.stringify(answer.error)}`).toBe(true);
  return answer.response;
};

/** Everything a booking leaves behind on a job, without the ids that differ between two jobs */
function booked(project: number) {
  const lines = linesOf(project);
  const section = (id: number | null) => (id === null ? null : dbQuery<any>("SELECT projectsSections_name n FROM projectsSections WHERE projectsSections_id = ?", [id])[0].n);
  const typeOfLine = new Map(lines.map((line) => [line.id, line.type ?? line.kind]));
  return lines.map(({ id, parent, section: s, ...line }) => ({
    ...line,
    parent: parent === null ? null : typeOfLine.get(parent),
    section: section(s),
    stock: dbQuery<any>("SELECT projectsLines_stockInstance s FROM projectsLines WHERE projectsLines_id = ?", [id])[0].s,
    units: dbQuery<any>("SELECT assets_id FROM assetsAssignments WHERE projectsLines_id = ? AND assetsAssignments_deleted = 0 ORDER BY assets_id", [id]).map((row) => row.assets_id),
  }));
}

/** What is free of each type for another job on the same dates */
async function freeFor(session: Session, t: Tenant, probe: number, types: number[]) {
  const free: number[] = [];
  for (const type of types) free.push((await post(session, t, "projects/material/pick", { projects_id: probe, assetTypes_id: type })).free);
  return free;
}

async function onJob(page: Page, project: number) {
  await page.goto(`/project/?id=${project}#assets-view`);
  await page.locator('#nav-bar a[href="#assets-view"]').click();
  await expect(page.locator("#materialAddSearch")).toBeVisible();
}
async function findOnJob(page: Page, name: string) {
  await page.locator("#materialAddSearch").fill(name);
  await page.locator("#materialAddResults .dropdown-item", { hasText: name }).first().click();
}
const onList = (page: Page, project: number, term: string) => page.goto(`/assets.php?project=${project}&simple_keyword=${encodeURIComponent(term)}&resultsperpage=100`);
const quantityBox = (page: Page, type: number) => page.locator(`#assetSearchResults .assetQuantity[data-type="${type}"]`);
const dialogAdd = async (page: Page) => {
  // Bootstrap ignores a click that closes a dialog still fading in, so wait until it is fully shown
  await expect(page.locator(".bootbox.show")).toBeVisible();
  await page.waitForFunction(() => { const box = document.querySelector(".bootbox .modal-dialog"); return !!box && getComputedStyle(box).transform === "none"; });
  await page.locator(".bootbox .modal-footer .btn-primary").click();
  await expect(page.locator(".bootbox")).toHaveCount(0);
};

test("booking a type, a package and a case from the asset list is the same as on the job", async ({ page, asA, tenants: { a, password } }) => {
  test.setTimeout(150000);
  const book = effectStatus(a, "book");
  const sections = dbQuery<any>("SELECT instances_defaultSections s FROM instances WHERE instances_id = ?", [a.instanceId])[0].s;
  dbQuery("UPDATE instances SET instances_defaultSections = ? WHERE instances_id = ?", [JSON.stringify(["Sound", "Light"]), a.instanceId]);
  try {
    const main = newType(a, "Eqmain", 2);
    const along = newType(a, "Eqalong", 12);
    const extra = newType(a, "Eqextra", 12);
    const other = newType(a, "Eqother", 5);
    const rack = newType(a, "Eqrack", 1);
    const inside = newType(a, "Eqinside", 1);
    await post(asA, a, "assets/linkTypeToType", { assetTypes_id: main.id, linkedAssetTypes_id: along.id, quantity: 2, preTicked: 1 });
    await post(asA, a, "assets/linkTypeToType", { assetTypes_id: main.id, linkedAssetTypes_id: extra.id, quantity: 1, preTicked: 0 });
    await post(asA, a, "assets/linkAlternative", { assetTypes_id: main.id, alternativeAssetTypes_id: other.id });
    await post(asA, a, "assets/linkAsset", { assets_id: inside.assets[0], assets_linkedTo: rack.assets[0] });
    const packageName = `Eqpack ${run}`;
    await post(asA, a, "packages/save", { name: packageName, items: JSON.stringify([{ assetTypes_id: other.id, quantity: 1 }, { assetTypes_id: along.id, quantity: 1 }]) });
    const types = [main.id, along.id, extra.id, other.id, rack.id, inside.id];
    const newJob = async (month: string) => {
      const id = await newProject(asA, a, a.users.full.id, dates(month));
      dbQuery("UPDATE projects SET projectsStatuses_id = ?, projects_booked = NOW() WHERE projects_id = ?", [book, id]);
      return id;
    };
    const [viaJob, viaList, probeJob, probeList] = [await newJob("01"), await newJob("03"), await newJob("01"), await newJob("03")];
    dbQuery("UPDATE projects SET projectsStatuses_id = ? WHERE projects_id IN (?, ?)", [a.projectStatusIds.first, probeJob, probeList]);
    const before = await freeFor(asA, a, probeJob, types);
    await blockOtherSites(page.context());
    await login(page, a.users.full.email, password);

    /* A type: more than there is, with the optional item ticked and an alternative for the rest, into the second section */
    const choose = async () => {
      const dialog = page.locator(".bootbox");
      await dialog.locator("#materialPickQuantity").fill("4");
      await dialog.locator(".materialPickRow", { hasText: nameOf(extra.id) }).locator(".custom-control-label").click();
      await dialog.locator("#materialPickOffers .materialPickRow", { hasText: nameOf(other.id) }).locator(".materialPickAlternative").click();
      await dialog.locator("#materialPickSection").selectOption({ label: "Light" });
      await expect(dialog.locator("#materialPickChosen")).toContainText(nameOf(other.id));
      const shown = await dialog.locator("#materialPickStock, #materialPickReferences, #materialPickChosen").allInnerTexts();
      await dialogAdd(page);
      return shown;
    };
    await onJob(page, viaJob);
    await findOnJob(page, nameOf(main.id));
    const shownOnJob = await choose();
    await expect.poll(() => linesOf(viaJob).length).toBe(4);
    await onList(page, viaList, nameOf(main.id));
    await quantityBox(page, main.id).locator(".assetQuantityAdd").click();
    expect(await choose()).toEqual(shownOnJob);
    await expect(page.locator(".swal2-title")).toContainText("Added to Booking test 2035-03-03");
    await expect.poll(() => booked(viaList)).toEqual(booked(viaJob));
    expect(booked(viaList).map((l) => [l.type, l.quantity, l.parent, l.section])).toEqual([
      [main.id, 2, null, "Light"], [along.id, 4, main.id, "Light"], [extra.id, 2, main.id, "Light"], [other.id, 2, null, "Light"],
    ]);
    await expect(quantityBox(page, main.id).locator(".assetQuantityTake")).toBeEnabled();

    /* A package, into the section that is preselected */
    await onJob(page, viaJob);
    await findOnJob(page, packageName);
    await dialogAdd(page);
    await expect.poll(() => linesOf(viaJob).length).toBe(7);
    await onList(page, viaList, packageName);
    await page.locator("#assetSearchResults .assetPackageAdd").click();
    await dialogAdd(page);
    await expect.poll(() => booked(viaList)).toEqual(booked(viaJob));
    expect(booked(viaList).filter((l) => l.kind === "package").map((l) => l.section)).toEqual(["Sound"]);

    /* One asset with something in it: both say what comes with it first */
    const came = async () => {
      const text = await page.locator(".bootbox .modal-body").innerText();
      await dialogAdd(page);
      return text;
    };
    await onJob(page, viaJob);
    await page.locator("#materialAddSearch").fill(dbQuery<{ t: string }>("SELECT assets_tag t FROM assets WHERE assets_id = ?", [rack.assets[0]])[0].t);
    await page.locator("#materialAddResults .dropdown-item", { hasText: "this asset" }).click();
    const saidOnJob = await came();
    expect(saidOnJob).toContain(nameOf(inside.id));
    await expect.poll(() => linesOf(viaJob).length).toBe(9);
    await onList(page, viaList, nameOf(rack.id));
    await page.locator(`#assetSearchResults .assetAdd[data-asset="${rack.assets[0]}"]`).click();
    expect(await came()).toBe(saidOnJob);
    await expect(page.locator(".swal2-title")).toContainText("With it:");
    await expect.poll(() => booked(viaList)).toEqual(booked(viaJob));
    expect(booked(viaList).flatMap((l) => l.units).sort()).toEqual([rack.assets[0], inside.assets[0]].sort());

    /* The same is taken from the stock either way */
    const afterJob = await freeFor(asA, a, probeJob, types);
    expect(await freeFor(asA, a, probeList, types)).toEqual(afterJob);
    expect(afterJob).not.toEqual(before);
    expect(afterJob[0]).toBe(0);
  } finally {
    dbQuery("UPDATE instances SET instances_defaultSections = ? WHERE instances_id = ?", [sections, a.instanceId]);
  }
});

test("case types and assets inside cases are booked from the list as on the job", async ({ page, asA, tenants: { a, password } }) => {
  test.setTimeout(150000);
  const rack = newType(a, "Cqrack", 2);
  const receiver = newType(a, "Cqreceiver", 5);
  const tag = (asset: number) => dbQuery<{ t: string }>("SELECT assets_tag t FROM assets WHERE assets_id = ?", [asset])[0].t;
  await post(asA, a, "assets/caseType", { assetTypes_id: rack.id, isCase: 1, fixed: 1, contents: JSON.stringify([{ id: receiver.id, quantity: 2 }]) });
  for (const i of [0, 1, 2, 3]) await post(asA, a, "assets/linkAsset", { assets_id: receiver.assets[i], assets_linkedTo: rack.assets[i < 2 ? 0 : 1] });
  const viaJob = await newProject(asA, a, a.users.full.id, dates("10"));
  const viaList = await newProject(asA, a, a.users.full.id, dates("11"));
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  const same = () => expect.poll(() => booked(viaList)).toEqual(booked(viaJob));

  /* The case type: both dialogs list what is in it */
  const contents = async () => {
    await expect(page.locator(".bootbox #materialPickCase")).toContainText(`2× ${nameOf(receiver.id)}`);
    await dialogAdd(page);
  };
  await onJob(page, viaJob);
  await findOnJob(page, nameOf(rack.id));
  await contents();
  await expect.poll(() => linesOf(viaJob).length).toBe(2);
  await onList(page, viaList, nameOf(rack.id));
  await quantityBox(page, rack.id).locator(".assetQuantityAdd").click();
  await contents();
  await same();

  /* An asset inside a case: the same question on both */
  const question = page.locator(".caseQuestion");
  const askOnJob = async (asset: number) => {
    await onJob(page, viaJob);
    await page.locator("#materialAddSearch").fill(tag(asset));
    await page.locator("#materialAddResults .dropdown-item", { hasText: "this asset" }).click();
  };
  const askOnList = async (asset: number) => {
    await onList(page, viaList, nameOf(receiver.id));
    // Several assets of a type are listed in a dialog of their own
    await page.locator("#assetSearchResults [data-toggle='modal']:has(.fa-list)").click();
    const listed = page.locator(".modal.show");
    await expect(listed).toBeVisible();
    await listed.locator(`.assetAdd[data-asset="${asset}"]`).click();
  };
  const answer = async (asset: number, rackUnit: number, button: string) => {
    await expect(question).toContainText(`In case ${tag(rackUnit)}`);
    await question.getByRole("button", { name: button }).click();
    await expect(question).toHaveCount(0);
  };

  // Closed unanswered: nothing is booked and nothing else is said
  await askOnList(receiver.assets[0]);
  await expect(question).toBeVisible();
  await question.locator(".bootbox-close-button").click();
  await expect(question).toHaveCount(0);
  await expect(page.locator(".swal2-title")).toHaveCount(0);
  expect(booked(viaList)).toEqual(booked(viaJob));

  // Book case: the case is added as adding the asset itself would, so one more on the line
  await askOnJob(receiver.assets[0]);
  await answer(receiver.assets[0], rack.assets[0], "Book case");
  await expect.poll(() => booked(viaJob).flatMap((line) => line.units).length).toBe(3);
  await askOnList(receiver.assets[0]);
  await answer(receiver.assets[0], rack.assets[0], "Book case");
  await same();
  expect(booked(viaList).map((line) => [line.type, line.quantity, line.parent])).toEqual([[rack.id, 2, null], [receiver.id, 4, rack.id]]);

  // Take out: the asset alone, on a line of its own
  await askOnJob(receiver.assets[2]);
  await answer(receiver.assets[2], rack.assets[1], "Take out for this job");
  await expect.poll(() => booked(viaJob).flatMap((line) => line.units).length).toBe(4);
  await askOnList(receiver.assets[2]);
  await answer(receiver.assets[2], rack.assets[1], "Take out for this job");
  await same();
  expect(dbQuery<any>("SELECT assetsAssignments_takenOut c FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [viaList, receiver.assets[2]])[0].c).toBe(rack.assets[1]);
});

test("another business's stock is booked from the list as on the job", async ({ page, playwright, tenants: { a, b, sharedUser, password } }) => {
  const theirs = newType(b, "Eqtheirs", 4);
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const session = await newSession(request, sharedUser.email, password);
  const viaJob = await newProject(session, a, sharedUser.id, dates("05"));
  const viaList = await newProject(session, a, sharedUser.id, dates("07"));
  await blockOtherSites(page.context());
  await login(page, sharedUser.email, password);
  await page.request.post("/api/instances/switch.php", { form: { instances_id: String(a.instanceId) } });

  await onJob(page, viaJob);
  await page.locator("#materialStockFrom").selectOption(String(b.instanceId));
  await findOnJob(page, nameOf(theirs.id));
  await page.locator(".bootbox #materialPickQuantity").fill("3");
  await dialogAdd(page);
  await expect.poll(() => linesOf(viaJob).length).toBe(1);

  await page.goto(`/assets.php?project=${viaList}&instance_id=${b.instanceId}&simple_keyword=${encodeURIComponent(nameOf(theirs.id))}`);
  await quantityBox(page, theirs.id).locator(".assetQuantityInput").fill("3");
  await quantityBox(page, theirs.id).locator(".assetQuantityAdd").click();
  await expect(page.locator(".bootbox .modal-title .badge")).toBeVisible();
  await dialogAdd(page);
  await expect.poll(() => booked(viaList)).toEqual(booked(viaJob));
  expect(booked(viaList)[0]).toMatchObject({ stock: b.instanceId, quantity: 3 });
});

test("the table view lists packages, types without assets and assets in cases, and is remembered for the user", async ({ page, browser, asA, tenants: { a, password } }) => {
  const rack = newType(a, "Lvrack", 1);
  const inside = newType(a, "Lvinside", 2);
  const none = newType(a, "Lvnone", 0);
  await post(asA, a, "assets/linkAsset", { assets_id: inside.assets[0], assets_linkedTo: rack.assets[0], fixed: 1 });
  const packageName = `Lvpack ${run}`;
  await post(asA, a, "packages/save", { name: packageName, items: JSON.stringify([{ assetTypes_id: rack.id, quantity: 1 }]) });
  const project = await newProject(asA, a, a.users.full.id, dates("09"));
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  const results = page.locator("#assetSearchResults");
  try {
    // Cards show the same things
    await page.goto(`/assets.php?simple_keyword=Lv&resultsperpage=100`);
    for (const name of [packageName, nameOf(rack.id), nameOf(inside.id), nameOf(none.id)]) await expect(results).toContainText(name);
    await expect(results.locator("table.assetList")).toHaveCount(0);

    await results.locator('.assetView[data-view="list"]').click();
    const table = results.locator("table.assetList");
    await expect(table).toBeVisible();
    await expect(table.locator("img")).toHaveCount(0);
    await expect(table.locator("th")).toHaveText(["Tag", "Type", "Category", "Manufacturer", "Free", "Location", "Status", ""]);
    await expect(table.locator(".assetListPackage", { hasText: packageName })).toContainText("Package");
    await expect(table.locator(`.assetListType[data-type="${none.id}"]`)).toContainText("0 assets");
    // One asset folds out like several, so a type's row has one way to add
    await table.locator(`.assetListToggle[data-type="${rack.id}"]`).click();
    await expect(table.locator(`.assetListUnit[data-of="${rack.id}"]`)).toHaveCount(1);
    await table.locator(`.assetListToggle[data-type="${inside.id}"]`).click();
    await expect(table.locator(`.assetListUnit[data-of="${inside.id}"]`)).toHaveCount(2);
    await expect(table.locator(`.assetListUnit[data-of="${inside.id}"]`).first()).toContainText("in ");

    // For a job: the asset inside a case can be added too (the question comes then), and types without assets have nothing to add
    await page.goto(`/assets.php?project=${project}&simple_keyword=Lv&resultsperpage=100`);
    await table.locator(`.assetListToggle[data-type="${inside.id}"]`).click();
    await expect(table.locator(`.assetAdd[data-asset="${inside.assets[0]}"]`)).toBeVisible();
    await expect(table.locator(`.assetAdd[data-asset="${inside.assets[1]}"]`)).toBeVisible();
    await expect(table.locator(`.assetListType[data-type="${none.id}"] .assetQuantity`)).toHaveCount(0);
    await table.locator(`.assetListType[data-type="${inside.id}"] .assetQuantityAdd`).click();
    await dialogAdd(page);
    await expect.poll(() => linesOf(project).map((l) => [l.type, l.quantity])).toEqual([[inside.id, 1]]);

    // Readable light and dark, without sideways scrolling on a phone
    try {
      for (const dark of [0, 1]) {
        dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, a.users.full.id]);
        await page.goto(`/assets.php?project=${project}&simple_keyword=Lv&resultsperpage=100`);
        await page.addStyleTag({ content: "*, *::before, *::after { transition: none !important; animation: none !important; }" });
        await table.locator(`.assetListToggle[data-type="${inside.id}"]`).click();
        await page.mouse.move(0, 0);
        expect(summarise(await auditOpen(page, "assets", "list", "body")).filter((x: any) => /assetList|assetView|assetQuantity/.test(JSON.stringify(x))), `dark=${dark}`).toEqual([]);
      }
    } finally {
      dbQuery("UPDATE users SET users_dark_mode = 0 WHERE users_userid = ?", [a.users.full.id]);
    }
    await page.setViewportSize({ width: 360, height: 740 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0);

    // Another browser of the same user starts with the table
    const context = await (browser as Browser).newContext({ baseURL: BASE_URL });
    const fresh = await context.newPage();
    await blockOtherSites(context);
    await login(fresh, a.users.full.email, password);
    await fresh.goto(`/assets.php?simple_keyword=Lv`);
    await expect(fresh.locator("table.assetList")).toBeVisible();
    await fresh.locator('.assetView[data-view="grid"]').click();
    await expect(fresh.locator("table.assetList")).toHaveCount(0);
    await context.close();
    expect((await asA.api("/api/account/assetView.php", { instances_id: a.instanceId, view: "tiles" } as any)).json.result).toBe(false);
  } finally {
    dbQuery("UPDATE users SET users_assetView = 'grid' WHERE users_userid = ?", [a.users.full.id]);
  }
});
