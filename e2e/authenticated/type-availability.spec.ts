import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { auditOpen, auditPage, summarise } from "../contrast";
import { BASE_URL } from "../env";
import { login } from "../fixtures";
import { book, effectStatus, linesOf, newProject, newType, type Dates } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/**
 * v2 feedback round 7: alternatives from every business the user may book from, adding material by category, and the
 * asset type's availability page that the shortage chips lead to.
 */

const DATES: Dates = { start: "2036-05-02 09:00:00", end: "2036-05-04 18:00:00" };
const run = Date.now().toString(36).toUpperCase();
const SHOTS = process.env.SHOTS;

const material = async (session: Session, t: Tenant, endpoint: string, project: number, values: Record<string, unknown> = {}) =>
  (await session.api(`/api/projects/material/${endpoint}.php`, { instances_id: t.instanceId, projects_id: project, ...values } as any)).json;
const nameOf = (type: number) => dbQuery<{ n: string }>("SELECT assetTypes_name n FROM assetTypes WHERE assetTypes_id = ?", [type])[0].n;
const businessName = (t: Tenant) => dbQuery<{ n: string }>("SELECT instances_name n FROM instances WHERE instances_id = ?", [t.instanceId])[0].n;
const lines = (project: number) => dbQuery<any>("SELECT projectsLines_id id, assetTypes_id type, projectsLines_quantity + 0 quantity, projectsLines_stockInstance stock FROM projectsLines WHERE projects_id = ? AND projectsLines_deleted = 0 ORDER BY projectsLines_rank, projectsLines_id", [project])
  .map((row) => ({ ...row, quantity: Number(row.quantity) }));
/** A category every business sees */
function sharedCategory(name: string) {
  const group = dbQuery<{ id: number }>("SELECT assetCategoriesGroups_id id FROM assetCategoriesGroups WHERE instances_id IS NULL AND assetCategoriesGroups_deleted = 0 LIMIT 1")[0].id;
  dbQuery("INSERT INTO assetCategories (assetCategories_name, assetCategories_fontAwesome, assetCategories_rank, assetCategoriesGroups_id, instances_id) VALUES (?, 'fas fa-cube', 900, ?, NULL)", [name, group]);
  return dbQuery<{ id: number }>("SELECT MAX(assetCategories_id) id FROM assetCategories WHERE assetCategories_name = ?", [name])[0].id;
}
const inCategory = (type: number, category: number) => dbQuery("UPDATE assetTypes SET assetCategories_id = ? WHERE assetTypes_id = ?", [category, type]);
const removeCategory = (category: number) => {
  dbQuery("UPDATE assetTypes SET assetCategories_id = (SELECT MIN(assetCategories_id) FROM assetCategories WHERE instances_id IS NULL AND assetCategories_id != ?) WHERE assetCategories_id = ?", [category, category]);
  dbQuery("UPDATE assetCategories SET assetCategories_deleted = 1 WHERE assetCategories_id = ?", [category]);
};

async function open(page: Page, email: string, password: string, url: string) {
  await cacheCdn(page.context());
  await login(page, email, password);
  await page.goto(url);
}
async function shot(page: Page, name: string) {
  if (!SHOTS) return;
  for (const [mode, dark] of [["light", 0], ["dark", 1]] as const) {
    await page.evaluate((on) => document.body.classList.toggle("dark-mode", !!on), dark);
    await page.waitForTimeout(400);
    await page.screenshot({ path: `${SHOTS}/${name}-${mode}.png`, fullPage: false });
  }
  await page.evaluate(() => document.body.classList.remove("dark-mode"));
}

test("alternatives come from every business the user may book from, and are booked from that business", async ({ page, playwright, asA, tenants: { a, b, sharedUser, password } }) => {
  const category = sharedCategory(`Zz desks ${run}`);
  const wanted = newType(a, "Alt desk ours", 1), theirs = newType(b, "Alt desk theirs", 3);
  inCategory(wanted.id, category);
  inCategory(theirs.id, category);
  // A shared type both have: B's units of it are an alternative too
  const shared = newType(a, "Alt desk shared", 1);
  inCategory(shared.id, category);
  dbQuery("UPDATE assetTypes SET instances_id = NULL WHERE assetTypes_id = ?", [shared.id]);
  for (let i = 1; i <= 2; i++) dbQuery("INSERT INTO assets (assets_tag, assetTypes_id, instances_id) VALUES (?, ?, ?)", [`SHB-${run}-${i}`, shared.id, b.instanceId]);
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  try {
    const asShared = await newSession(request, sharedUser.email, password);
    const project = await newProject(asShared, a, sharedUser.id, DATES);

    const offered = (await material(asShared, a, "pick", project, { assetTypes_id: wanted.id })).response.alternatives;
    expect(offered).toEqual(expect.arrayContaining([
      expect.objectContaining({ id: theirs.id, stockInstance: b.instanceId, business: businessName(b), free: 3 }),
      expect.objectContaining({ id: shared.id, stockInstance: a.instanceId, business: businessName(a), free: 1 }),
      expect.objectContaining({ id: shared.id, stockInstance: b.instanceId, free: 2 }),
    ]));
    const ofShared = (await material(asShared, a, "pick", project, { assetTypes_id: shared.id })).response.alternatives;
    expect(ofShared[0], "the same type elsewhere first").toMatchObject({ id: shared.id, stockInstance: b.instanceId, free: 2 });

    // Someone who only belongs to A sees nothing of B, and can't book it as an alternative
    const alone = (await material(asA, a, "pick", project, { assetTypes_id: wanted.id })).response.alternatives;
    expect(alone.map((o: any) => [o.id, o.stockInstance])).toEqual([[shared.id, a.instanceId]]);
    expect(alone[0].business).toBeNull();
    const searched = (await material(asA, a, "search", project, { term: "Alt desk", all: 1 })).response.types;
    expect(searched.map((o: any) => o.stockInstance)).not.toContain(b.instanceId);
    const refused = await material(asA, a, "add", project, { assetTypes_id: wanted.id, quantity: 1, references: "[]", alternatives: JSON.stringify([{ id: theirs.id, quantity: 1, stockInstance: b.instanceId }]) });
    expect(refused.result).toBe(false);
    expect(refused.error.message).toContain("business");
    expect(lines(project)).toEqual([]);
    // Nor another business's type from their own stock
    expect((await material(asShared, a, "add", project, { assetTypes_id: wanted.id, quantity: 1, references: "[]", alternatives: JSON.stringify([{ id: theirs.id, quantity: 1 }]) })).result).toBe(false);

    const everywhere = (await material(asShared, a, "search", project, { term: "Alt desk", all: 1 })).response.types;
    expect(everywhere).toEqual(expect.arrayContaining([expect.objectContaining({ id: theirs.id, stockInstance: b.instanceId, business: businessName(b) })]));

    await open(page, sharedUser.email, password, "/");
    await page.goto(`/api/instances/switch.php?instances_id=${a.instanceId}`);
    await page.goto(`/project/?id=${project}#assets-view`);
    await page.locator("#materialAddSearch").fill(nameOf(wanted.id));
    await page.locator("#materialAddResults .dropdown-item").first().click();
    await page.locator("#materialPickQuantity").fill("5");
    const offer = page.locator("#materialPickOffers .materialPickRow", { hasText: nameOf(theirs.id) });
    await expect(offer.locator(".badge-info")).toHaveText(businessName(b));
    await offer.getByRole("button").click();
    await page.locator("#materialPickOffers .materialPickRow", { hasText: nameOf(shared.id) }).filter({ hasText: businessName(b) }).getByRole("button").click();
    await expect(page.locator(".materialPickChosenRow")).toHaveCount(2);
    await expect(page.locator("#materialPickSummary")).toContainText(`${nameOf(theirs.id)} (${businessName(b)}) + 1×`);
    expect(summarise(await auditOpen(page, "/", "alternatives", ".bootbox"))).toEqual([]);
    await page.locator("#materialPickOffers").scrollIntoViewIfNeeded();
    await shot(page, "alternatives-desktop");
    await page.setViewportSize({ width: 390, height: 844 });
    await page.locator("#materialPickChosen").scrollIntoViewIfNeeded();
    await shot(page, "alternatives-phone");
    await page.locator(".bootbox .btn-primary", { hasText: /^Add$/ }).click();
    await expect(page.locator(".bootbox")).toHaveCount(0);
    expect(lines(project).map((l) => [l.type, l.quantity, l.stock])).toEqual([[wanted.id, 1, a.instanceId], [theirs.id, 3, b.instanceId], [shared.id, 1, b.instanceId]]);
  } finally {
    await request.dispose();
    removeCategory(category);
  }
});

test("adding material finds a category, or its group, with all its types", async ({ page, asA, tenants: { a, password } }) => {
  const category = sharedCategory(`Mixing desks ${run}`);
  const one = newType(a, "Qsys One", 2), two = newType(a, "Qsys Two", 1), loose = newType(a, `Mixing desk ${run} cover`, 1);
  inCategory(one.id, category);
  inCategory(two.id, category);
  try {
    const project = await newProject(asA, a, a.users.full.id, DATES);
    const found = (await material(asA, a, "search", project, { term: `mixing desk ${run}` })).response;
    expect(found.categories).toMatchObject([{ name: `Mixing desks ${run}`, types: [{ id: one.id, free: 2 }, { id: two.id, free: 1 }] }]);
    expect(found.types.map((t: any) => t.id), "normal name matches as well").toContain(loose.id);
    expect(found.types.map((t: any) => t.id)).not.toContain(one.id);
    const group = dbQuery<{ n: string }>("SELECT g.assetCategoriesGroups_name n FROM assetCategories c JOIN assetCategoriesGroups g ON g.assetCategoriesGroups_id = c.assetCategoriesGroups_id WHERE c.assetCategories_id = ?", [category])[0].n;
    const byGroup = (await material(asA, a, "search", project, { term: group })).response.categories;
    expect(byGroup.map((c: any) => c.name)).toContain(`Mixing desks ${run}`);

    await open(page, a.users.full.email, password, `/project/?id=${project}#assets-view`);
    await page.locator("#materialAddSearch").fill(`Mixing desk ${run}`);
    await expect(page.locator("#materialAddResults .materialAddCategory")).toContainText(`Category: Mixing desks ${run}`);
    const items = page.locator("#materialAddResults .dropdown-item");
    await expect(items).toHaveCount(3);
    await expect(items.nth(0)).toContainText("Qsys One");
    await expect(items.nth(2)).toContainText("cover");
    expect(summarise(await auditOpen(page, "/", "category search", "#materialAddResults"))).toEqual([]);
    await shot(page, "category-search-desktop");
    await page.setViewportSize({ width: 390, height: 844 });
    await page.locator("#materialAddSearch").scrollIntoViewIfNeeded();
    await shot(page, "category-search-phone");
    // Keyboard: down to the second type, Enter opens it
    await page.locator("#materialAddSearch").press("ArrowDown");
    await page.locator("#materialAddSearch").press("Enter");
    await expect(page.locator(".bootbox .modal-title")).toContainText("Qsys Two");
  } finally {
    removeCategory(category);
  }
});

test("shortage chips lead to the type's availability, which shows who has it", async ({ page, asA, tenants: { a, password } }) => {
  const type = newType(a, "Avail lamp", 3);
  const booked = effectStatus(a, "book");
  const first = await newProject(asA, a, a.users.full.id, DATES), later = await newProject(asA, a, a.users.full.id, DATES);
  dbQuery("UPDATE projects SET projects_name = 'First job' WHERE projects_id = ?", [first]);
  dbQuery("UPDATE projects SET projects_name = 'Later job' WHERE projects_id = ?", [later]);
  for (const [id, when] of [[first, "2036-01-01 10:00:00"], [later, "2036-01-02 10:00:00"]] as const) {
    await asA.api("/api/projects/changeStatus.php", { instances_id: a.instanceId, projects_id: id, projectsStatuses_id: booked });
    dbQuery("UPDATE projects SET projects_booked = ? WHERE projects_id = ?", [when, id]);
  }
  await book(asA, a, later, type.id, 3);
  await book(asA, a, first, type.id, 2);

  await open(page, a.users.full.email, password, `/project/?id=${first}#assets-view`);
  const others = page.locator(".materialOthersShort");
  await expect(others).toHaveText("Others 2 short");
  await expect(others).toHaveAttribute("href", new RegExp(`/asset\\.php\\?id=${type.id}&focus=${first}#availability$`));
  await others.click();
  await expect(page.locator("#availability")).toBeVisible();
  await expect(page.locator("#typeFrom")).toHaveValue("2036-04-29");
  await expect(page.locator("#typeTo")).toHaveValue("2036-05-07");
  const jobs = page.locator(".typeJob");
  await expect(jobs).toHaveCount(2);
  await expect(page.locator(`.typeJob[data-job="${later}"]`)).toContainText("Later job");
  await expect(page.locator(`.typeJob[data-job="${later}"] .typeJobShort`)).toHaveText("2 short");
  await expect(page.locator(`.typeJob[data-job="${later}"] .typeJobQuantity`)).toContainText("3×");
  await expect(page.locator(`.typeJob[data-job="${first}"]`)).toHaveClass(/is-focus/);
  await expect(page.locator(".typeShortages")).toContainText("2 short on Later job");
  await expect(page.locator(".typeShortages a", { hasText: "Later job" })).toHaveAttribute("href", new RegExp(`/project/\\?id=${later}#assets-view`));
  await expect(page.locator(".typeBar.is-over")).toHaveCount(3);
  await expect(page.locator('[data-stock="Units"] b')).toHaveText("3");
  await expect(page.locator("#assets table")).toContainText("Avail lamp");
  await shot(page, "availability-desktop");
  await page.setViewportSize({ width: 390, height: 844 });
  await page.locator("#availability").scrollIntoViewIfNeeded();
  await shot(page, "availability-phone");
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
  for (const [dark, calendar] of [[1, "timeline"], [0, "classic"]] as const) {
    dbQuery("UPDATE users SET users_dark_mode = ?, users_calendarStyle = ? WHERE users_userid = ?", [dark, calendar, a.users.full.id]);
    expect(summarise(await auditPage(page, `/asset.php?id=${type.id}&focus=${first}`)), `dark ${dark}`).toEqual([]);
  }
  dbQuery("UPDATE users SET users_dark_mode = 0, users_calendarStyle = 'timeline' WHERE users_userid = ?", [a.users.full.id]);

  // The job that is short links there too
  const theirs = (await asA.page(`/project/?id=${later}`)).body;
  expect(theirs).toContain(`focus=${later}#availability`);
  // A range without them
  const empty = (await asA.page(`/asset.php?id=${type.id}&from=2037-01-01&to=2037-02-01`)).body;
  expect(empty).toContain("No job has this in these dates.");
  expect((await asA.page(`/asset.php?id=${type.id}&from=x&to[]=1&focus=abc`)).body).toContain('id="availability"');
});

test("availability never names jobs of a business the user doesn't belong to, and keeps to its own types", async ({ playwright, asA, tenants: { a, b, sharedUser, password } }) => {
  const theirs = newType(b, "Lent truss", 4);
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const bRequest = await playwright.request.newContext({ baseURL: BASE_URL });
  try {
    const asShared = await newSession(request, sharedUser.email, password);
    const asB = await newSession(bRequest, b.users.full.email, password);
    const project = await newProject(asShared, a, sharedUser.id, DATES);
    dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [`Secret gala ${run}`, project]);
    expect((await material(asShared, a, "add", project, { assetTypes_id: theirs.id, quantity: 2, stockInstance: b.instanceId })).result).toBe(true);
    expect(linesOf(project)).toHaveLength(1);

    const ofB = (await asB.page(`/asset.php?id=${theirs.id}&from=2036-05-01&to=2036-05-10`)).body;
    expect(ofB).toContain("A job of another business");
    expect(ofB).not.toContain(`Secret gala ${run}`);
    expect(ofB).not.toContain(businessName(a));
    expect(ofB).not.toContain(`/project/?id=${project}`);
    // A's job can't be used to look around from B
    expect((await asB.page(`/asset.php?id=${theirs.id}&focus=${project}`)).body).not.toContain(`Secret gala ${run}`);
    // Someone in both sees whose it is
    await asShared.api("/api/instances/switch.php?instances_id=" + b.instanceId);
    const both = (await asShared.page(`/asset.php?id=${theirs.id}&from=2036-05-01&to=2036-05-10`)).body;
    expect(both).toContain(`Secret gala ${run}`);
    // A can't open B's type, with or without units
    expect((await asA.page(`/asset.php?id=${theirs.id}`)).body).not.toContain("Lent truss");
    const none = newType(b, "Unowned truss", 0);
    expect((await asA.page(`/asset.php?id=${none.id}`)).body).not.toContain("Unowned truss");
    expect((await asB.page(`/asset.php?id=${none.id}`)).body).toContain("No units.");
  } finally {
    await request.dispose();
    await bRequest.dispose();
  }
});
