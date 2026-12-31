import type { Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { auditPage, summarise } from "../contrast";
import { login } from "../fixtures";
import { newProject, type Dates } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/**
 * The dashboard and calendar timelines scroll sideways without an end, with arrows for the next months; a job's spans its own days; a parent job's schedule and Crewmail
 * include its sub-jobs, and a long schedule goes over several pages.
 */

const crewType = (t: Tenant) => dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 ORDER BY resourceTypes_rank, resourceTypes_id LIMIT 1", [t.instanceId])[0].id;
const monthName = (year: number, month: number) => new Date(year, month, 1).toLocaleDateString("en-GB", { month: "long", year: "numeric" });
/** The title's months start with this one (a view over two months has both) */
const startsIn = (year: number, month: number) => {
  const date = new Date(year, month, 1), [long, short] = (["long", "short"] as const).map((style) => date.toLocaleDateString("en-GB", { month: style }));
  return new RegExp(`^(${long} ${date.getFullYear()}$|${short}( ${date.getFullYear()})? – )`);
};
const scrollLeft = (page: Page, id: string) => page.locator(id).evaluate((el) => el.scrollLeft);

async function drag(page: Page, id: string, by: number) {
  // Its top clear of the page's header, however many rows it has
  await page.locator(id).evaluate((el) => window.scrollBy(0, el.getBoundingClientRect().top - 150));
  const box = (await page.locator(id).boundingBox())!;
  const x = box.x + box.width * 0.6, y = box.y + 20;
  await page.mouse.move(x, y);
  await page.mouse.down();
  await page.mouse.move(x + by, y, { steps: 8 });
  await page.mouse.up();
}

async function open(page: Page, email: string, password: string, url: string) {
  await blockOtherSites(page.context());
  await page.route(/static-assets\/npm\/pdfmake\//, (route) => route.fulfill({ contentType: "application/javascript", body: "" }));
  await login(page, email, password);
  await page.goto(url);
}

test("the dashboard and calendar timelines are dragged; the arrows go to the next months", async ({ page, asA, tenants: { a, password } }) => {
  const now = new Date();
  const project = await newProject(asA, a, a.users.full.id, { start: "2035-01-01 08:00:00", end: "2035-01-02 08:00:00" });
  dbQuery("UPDATE projects SET projects_dates_deliver_start = DATE_SUB(NOW(), INTERVAL 3 DAY), projects_dates_deliver_end = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE projects_id = ?", [project]);
  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await open(page, a.users.full.email, password, "/");
  for (const url of ["/", "/instances/calendar.php#timeline"]) {
    if (url !== "/") await page.goto(url);
    const card = page.locator("#timelineCard"), tl = page.locator("#timeline");
    await expect(card.locator(".card-title")).toHaveText(startsIn(now.getFullYear(), now.getMonth()));
    const day = await tl.evaluate((el) => parseFloat((el as HTMLElement).style.getPropertyValue("--tl-day")));
    const shown = (await tl.evaluate((el) => el.clientWidth)) / day;
    expect(shown).toBeGreaterThan(7);
    expect(shown).toBeLessThan(18);
    // Today is in view from the start
    await expect(card.locator(".tl-day.is-today")).toBeInViewport();

    // Next month starts at its first day; dragging moves through it, and doesn't open what was dragged
    await card.locator(".timelineMove[data-move='1']").click();
    await expect(card.locator(".card-title")).toHaveText(monthName(now.getFullYear(), now.getMonth() + 1));
    const first = await scrollLeft(page, "#timeline");
    const address = page.url();
    await drag(page, "#timeline", -300);
    expect((await scrollLeft(page, "#timeline")) - first).toBeGreaterThan(250);
    await drag(page, "#timeline", 100);
    expect((await scrollLeft(page, "#timeline")) - first).toBeLessThan(250);
    await drag(page, "#timeline", 200);
    expect(page.url()).toBe(address);
    await card.locator(".timelineMove[data-move='-1']").click();
    await expect(card.locator(".card-title")).toHaveText(monthName(now.getFullYear(), now.getMonth()));
    await card.locator(".timelineMove[data-move='-1']").click();
    await expect(card.locator(".card-title")).toHaveText(monthName(now.getFullYear(), now.getMonth() - 1));
    await card.locator(".timelineMove[data-move='0']").click();
    await expect(card.locator(".card-title")).toHaveText(startsIn(now.getFullYear(), now.getMonth()));
    await expect(card.locator(".tl-day.is-today")).toBeInViewport();
  }
  expect(errors).toEqual([]);
});

async function family(session: Session, t: Tenant, dates: Dates, childDay: string) {
  await session.page(`/instances/resourceTypes.php`);
  const parent = await newProject(session, t, t.users.full.id, dates);
  const child = await newProject(session, t, t.users.full.id, dates);
  const name = `Foyer party ${Date.now()}`;
  dbQuery("UPDATE projects SET projects_name = ? WHERE projects_id = ?", [name, child]);
  expect((await session.api("/api/projects/changeSubProject.php", { instances_id: t.instanceId, projects_id: child, projects_parent_project_id: parent })).json.result).toBe(true);
  const periods = async (project: number, list: { name: string; start: string; end: string }[]) =>
    expect((await session.api("/api/projects/crewmail/periods.php", { instances_id: t.instanceId, projects_id: project, periods: list.map((p) => ({ id: "", ...p })) })).json.result).toBe(true);
  const book = async (project: number, start: string, end: string, person: number) =>
    expect((await session.api("/api/projects/resources/save.php", { instances_id: t.instanceId, projects_id: project, resourceTypes_id: crewType(t), projectsResources_start: start, projectsResources_end: end, people: [String(person)] })).json.result).toBe(true);
  const first = dates.start.slice(0, 10);
  await periods(parent, [{ name: "Main show", start: `${first} 10:00`, end: `${first} 22:00` }]);
  await periods(child, [{ name: "Party", start: `${childDay} 18:00`, end: `${childDay} 23:00` }]);
  await book(parent, `${first}T09:00`, `${first}T19:00`, t.users.full.id);
  await book(child, `${childDay}T17:00`, `${childDay}T23:00`, t.users.limited.id);
  return { parent, child, name };
}

const definition = (page: Page, data: unknown) => page.evaluate((d) => {
  const doc = (window as any).CrewmailPdf.docDefinition(d);
  const svgs: string[] = doc.content.filter((node: any) => node.svg).map((node: any) => node.svg);
  return { svgs, turned: doc.content.filter((node: any) => node.pageOrientation === "landscape").length, size: doc.content.filter((node: any) => node.svg).map((node: any) => [node.width, Number(/height="([\d.]+)"/.exec(node.svg)![1])]) };
}, data);

test("a parent job's schedule and Crewmail include its sub-jobs, which can be left out", async ({ page, asA, request, tenants: { a, b, password } }) => {
  const asB = await newSession(request, b.users.full.email, password);
  const { parent, child, name } = await family(asA, a, { start: "2035-05-07 08:00:00", end: "2035-05-08 23:30:00" }, "2035-05-08");
  const data = async (subJobs?: number) => (await asA.api("/api/projects/crewmail/data.php", { instances_id: a.instanceId, projects_id: parent, ...(subJobs === undefined ? {} : { subJobs }) })).json.response;
  const withSubs = await data();
  expect(withSubs.timeline.groups).toEqual([expect.objectContaining({ projects_id: child, name: expect.stringContaining(name), periods: [expect.objectContaining({ name: "Party" })] })]);
  expect(withSubs.timeline.groups[0].rows.map((r: any) => r.bars.map((bar: any) => bar.start))).toEqual([["2035-05-08 17:00:00"]]);
  expect(withSubs.timeline.to).toBe("2035-05-08 23:00:00");
  expect(withSubs.recipients.map((r: any) => r.key)).toContain(`u${a.users.limited.id}`);
  const without = await data(0);
  expect(without.timeline.groups).toEqual([]);
  expect(without.recipients.map((r: any) => r.key)).not.toContain(`u${a.users.limited.id}`);
  // A job of another business isn't a sub-job whatever it points at
  const foreign = await newProject(asB, b, b.users.full.id, { start: "2035-05-07 08:00:00", end: "2035-05-08 20:00:00" });
  dbQuery("UPDATE projects SET projects_parent_project_id = ? WHERE projects_id = ?", [parent, foreign]);
  expect((await data()).timeline.groups).toHaveLength(1);
  dbQuery("UPDATE projects SET projects_parent_project_id = NULL WHERE projects_id = ?", [foreign]);

  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await open(page, a.users.full.email, password, `/project/?id=${parent}#crew-view`);
  const tl = page.locator("#cmTimeline");
  // The job's own days, not the month, and no arrows
  await expect(page.locator("#cmSpan")).toHaveText("Mon 07.05. – Tue 08.05.2035");
  await expect(page.locator("#cmTimelineCard .cmMove")).toHaveCount(0);
  await expect(tl.locator(".tl-group")).toContainText(name);
  await expect(tl.locator(".tl-person")).toHaveCount(2);
  await page.locator("#cmTimelineCard .card-header").evaluate((el) => el.scrollIntoView({ block: "center" }));
  await expect(tl.locator(".tl-bar.tl-period", { hasText: "Main show" })).toBeInViewport();
  expect(await tl.evaluate((el) => el.scrollWidth - el.clientWidth)).toBeLessThan(3); // Two days fit
  await page.locator("label[for='cmViewSubJobs']").click();
  await expect(tl.locator(".tl-group")).toHaveCount(0);
  await expect(tl.locator(".tl-person")).toHaveCount(1);
  await expect(page.locator("#cmSubJobs")).toBeChecked();

  const pdf = await definition(page, withSubs);
  expect(pdf.svgs).toHaveLength(1);
  expect(pdf.svgs[0]).toContain(name.slice(0, 12));
  expect(pdf.svgs[0]).toContain("Party");
  expect((await definition(page, without)).svgs[0]).not.toContain("Party");
  expect(errors).toEqual([]);

  // Text on the Crew tab, with the sub-job's group, is readable in dark and light
  for (const dark of [1, 0]) {
    dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, a.users.full.id]);
    const findings = await auditPage(page, `/project/?id=${parent}#crew-view`, `crew tab, ${dark ? "dark" : "light"}`);
    expect.soft(summarise(findings)).toEqual([]);
  }
});

test("a long schedule goes onto further pages at the same scale, leaving out empty weeks", async ({ page, asA, tenants: { a, password } }) => {
  const { parent } = await family(asA, a, { start: "2035-07-01 08:00:00", end: "2035-07-30 20:00:00" }, "2035-07-29");
  const data = (await asA.api("/api/projects/crewmail/data.php", { instances_id: a.instanceId, projects_id: parent })).json.response;
  await open(page, a.users.full.email, password, `/project/?id=${parent}#crew-view`);
  await expect(page.locator("#cmTimeline .tl-person")).toHaveCount(2);
  await expect(page.locator("#cmSpan")).toHaveText("Sun 01.07. – Mon 30.07.2035");
  await page.locator("#cmTimelineCard .card-header").evaluate((el) => el.scrollIntoView({ block: "center" }));
  await drag(page, "#cmTimeline", -400);
  expect(await scrollLeft(page, "#cmTimeline")).toBeGreaterThan(300);
  const pdf = await definition(page, data);
  expect(pdf.svgs).toHaveLength(2); // The first and the last week; nothing happens in between
  expect(pdf.turned).toBe(2);
  expect(pdf.svgs[0]).toContain("01.07. – 07.07. (1/2)");
  expect(pdf.svgs[1]).toContain("29.07. – 04.08. (2/2)");
  expect(pdf.svgs[0]).toContain("Main show");
  expect(pdf.svgs[1]).toContain("Party");

  // Many people: the rows are shared out too, and no page is higher than it has room for
  const row = data.timeline.rows[0];
  data.timeline.rows = Array.from({ length: 60 }, (_, i) => ({ ...row, name: `Person ${i}` }));
  const tall = await definition(page, data);
  expect(tall.svgs.length).toBeGreaterThanOrEqual(3);
  for (const [width, height] of tall.size) {
    expect(width).toBe(761);
    expect(height).toBeLessThanOrEqual(415);
  }
});
