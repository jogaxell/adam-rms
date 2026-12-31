import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { book, linesOf, newProject, newType, type Dates } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/** v2 feedback round 8: case types with a content list, booked with their contents as one block */

const DATES: Dates = { start: "2036-03-04 09:00:00", end: "2036-03-06 18:00:00" };
const run = Date.now().toString(36).toUpperCase();

const caseType = async (session: Session, t: Tenant, type: number, values: Record<string, unknown>) =>
  (await session.api("/api/assets/caseType.php", { instances_id: t.instanceId, assetTypes_id: type, ...values } as any)).json;
const putIn = async (session: Session, t: Tenant, unit: number, into: number) =>
  (await session.api("/api/assets/linkAsset.php", { instances_id: t.instanceId, assets_id: unit, assets_linkedTo: into })).json;
const post = async (session: Session, t: Tenant, endpoint: string, project: number, values: Record<string, unknown>) =>
  (await session.api(`/api/projects/material/${endpoint}.php`, { instances_id: t.instanceId, projects_id: project, ...values } as any)).json;
const onJob = (project: number) =>
  dbQuery<any>("SELECT assets_id asset, projectsLines_id line, assetsAssignments_takenOut takenOut FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0 ORDER BY assets_id", [project]);
const assetsOn = (project: number) => onJob(project).map((row) => row.asset);
const sorted = (ids: number[]) => [...ids].sort((x, y) => x - y);
const tagOf = (asset: number) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag;
const nameOf = (type: number) => dbQuery<{ name: string }>("SELECT assetTypes_name name FROM assetTypes WHERE assetTypes_id = ?", [type])[0].name;
const block = (project: number) => linesOf(project).map((line) => [line.type, line.quantity, line.parent !== null, line.dayRate]);
const freeOf = async (session: Session, t: Tenant, project: number, type: number) =>
  (await post(session, t, "search", project, { term: nameOf(type) })).response.types.find((found: any) => found.id === type).free as number;
const newJob = (session: Session, t: Tenant, dates: Dates = DATES) => newProject(session, t, t.users.full.id, dates);

/** Two racks, each listed to hold two receivers; the first is filled, the second has one of the two */
async function racks(session: Session, t: Tenant, name: string, priceIncludes = 0) {
  const rack = newType(t, `${name} rack`, 2);
  const receiver = newType(t, `${name} receiver`, 6);
  expect(await caseType(session, t, rack.id, { isCase: 1, fixed: 1, priceIncludes, contents: JSON.stringify([{ id: receiver.id, quantity: 2 }]) })).toMatchObject({ result: true });
  for (const [unit, into] of [[0, 0], [1, 0], [2, 1]]) expect((await putIn(session, t, receiver.assets[unit], rack.assets[into])).result).toBe(true);
  return { rack, receiver };
}

test("a type's content list is saved, changed and cleared, inside its business only", async ({ asA, request, tenants }) => {
  const a = tenants.a;
  const rack = newType(a, "CT Crud rack", 1);
  const receiver = newType(a, "CT Crud receiver", 1);
  const cable = newType(a, "CT Crud cable", 1);
  const list = (items: unknown[]) => ({ contents: JSON.stringify(items) });

  expect((await caseType(asA, a, rack.id, list([{ id: receiver.id, quantity: 1 }]))).result).toBe(false); // Not a case type yet
  expect((await caseType(asA, a, rack.id, { isCase: 1, fixed: 1, ...list([{ id: receiver.id, quantity: 2 }]) })).response).toEqual({ isCase: true, fixed: true, priceIncludes: false, contents: [{ id: receiver.id, quantity: 2 }] });
  expect((await caseType(asA, a, rack.id, { priceIncludes: 1, ...list([{ id: cable.id, quantity: 4 }]) })).response).toEqual({ isCase: true, fixed: true, priceIncludes: true, contents: [{ id: cable.id, quantity: 4 }] });
  for (const bad of [[{ id: rack.id, quantity: 1 }], [{ id: receiver.id, quantity: 0 }], [{ id: 999999, quantity: 1 }]]) expect((await caseType(asA, a, rack.id, list(bad))).result).toBe(false);
  // No loops
  expect((await caseType(asA, a, cable.id, { isCase: 1, ...list([{ id: rack.id, quantity: 1 }]) })).error.message).toContain("Holds");

  // Another business can neither change it nor list this one's types in its own case
  const asB = await newSession(request, tenants.b.users.full.email, tenants.password);
  expect((await caseType(asB, tenants.b, rack.id, { isCase: 0 })).result).toBe(false);
  const theirs = newType(tenants.b, "CT Crud theirs", 1);
  expect((await caseType(asB, tenants.b, theirs.id, { isCase: 1, ...list([{ id: receiver.id, quantity: 1 }]) })).result).toBe(false);
  expect((await putIn(asB, tenants.b, receiver.assets[0], rack.assets[0])).result).toBe(false);

  // Only unmarked while every unit is empty
  expect((await putIn(asA, a, receiver.assets[0], rack.assets[0])).result).toBe(true);
  expect((await caseType(asA, a, rack.id, { isCase: 0 })).error.message).toContain("Not empty");
  expect((await putIn(asA, a, receiver.assets[0], 0)).result).toBe(true);
  expect((await caseType(asA, a, rack.id, { isCase: 0 })).response).toEqual({ isCase: false, fixed: false, priceIncludes: false, contents: [] });
  expect(dbQuery<any>("SELECT COUNT(*) n FROM assetTypesCaseContents WHERE assetTypes_id = ?", [rack.id])[0].n).toBe(0);
});

test("a case unit is complete, missing or has extra, and only complete ones are free", async ({ asA, tenants: { a } }) => {
  const { rack, receiver } = await racks(asA, a, "CT Fill");
  const spare = newType(a, "CT Fill spare", 1);
  const unitPage = async (unit: number) => (await asA.page(`/asset.php?id=${rack.id}&asset=${unit}`)).body;
  expect(await unitPage(rack.assets[0])).toContain(">Complete<");
  expect(await unitPage(rack.assets[1])).toContain(`Missing 1 × ${nameOf(receiver.id)}`);
  await putIn(asA, a, spare.assets[0], rack.assets[0]);
  expect(await unitPage(rack.assets[0])).toContain(`Extra 1 × ${nameOf(spare.id)}`);
  expect((await asA.page(`/asset.php?id=${receiver.id}&asset=${receiver.assets[0]}`)).body).toContain("In case");

  const project = await newJob(asA, a);
  // Three of the six receivers are inside a case, and only one rack is complete
  expect(await freeOf(asA, a, project, receiver.id)).toBe(3);
  expect(await freeOf(asA, a, project, rack.id)).toBe(1);
});

test("booking a case type books a locked block", async ({ asA, tenants: { a } }) => {
  const { rack, receiver } = await racks(asA, a, "CT Block");
  await putIn(asA, a, receiver.assets[3], rack.assets[1]);
  const project = await newJob(asA, a);
  expect((await book(asA, a, project, rack.id, 1)).json.result).toBe(true);
  expect(block(project)).toEqual([[rack.id, 1, false, 1000], [receiver.id, 2, true, 1000]]);
  const [main, content] = linesOf(project);

  expect((await post(asA, a, "remove", project, { "projectsLines_id[]": content.id })).result).toBe(false);
  expect((await post(asA, a, "edit", project, { changes: JSON.stringify([{ id: content.id, quantity: "1" }]) })).result).toBe(false);
  expect((await post(asA, a, "edit", project, { changes: JSON.stringify([{ id: main.id, quantity: "2" }]) })).result).toBe(true);
  expect(block(project).map((line) => line[1])).toEqual([2, 4]);
  // The contents aren't counted against the loose receivers
  expect(await freeOf(asA, a, project, receiver.id)).toBe(2);
  expect((await post(asA, a, "remove", project, { "projectsLines_id[]": main.id })).result).toBe(true);
  expect(linesOf(project)).toEqual([]);
});

test("price includes contents", async ({ asA, tenants: { a } }) => {
  const { rack, receiver } = await racks(asA, a, "CT Price", 1);
  const project = await newJob(asA, a);
  await book(asA, a, project, rack.id, 1);
  expect(block(project)).toEqual([[rack.id, 1, false, 1000], [receiver.id, 2, true, 0]]);
  const page = (await asA.page(`/project/?id=${project}`)).body;
  expect(page).toContain("Included");
});

test("an asset inside a case: book the case, or take it out for this job", async ({ asA, tenants: { a } }) => {
  const { rack, receiver } = await racks(asA, a, "CT Ask");
  const [first, second] = receiver.assets;
  const whole = await newJob(asA, a);
  expect(await post(asA, a, "add", whole, { assets_id: first })).toMatchObject({ result: false, error: { code: "INCASE", message: `In case ${tagOf(rack.assets[0])}` } });
  expect(assetsOn(whole)).toEqual([]);
  expect((await post(asA, a, "add", whole, { assets_id: first, inCase: "book" })).result).toBe(true);
  expect(assetsOn(whole)).toEqual(sorted([rack.assets[0], first, second]));
  expect(block(whole)).toEqual([[rack.id, 1, false, 1000], [receiver.id, 2, true, 1000]]);
  await post(asA, a, "remove", whole, { "projectsLines_id[]": linesOf(whole)[0].id });
  expect(assetsOn(whole)).toEqual([]);

  const alone = await newJob(asA, a);
  expect(await post(asA, a, "add", alone, { assets_id: second, inCase: "takeout" })).toMatchObject({ result: true });
  expect(onJob(alone)).toEqual([expect.objectContaining({ asset: second, takenOut: rack.assets[0] })]);
  expect(block(alone)).toEqual([[receiver.id, 1, false, 1000]]);

  // For those dates the case is incomplete: it isn't free, and goes with a warning
  const same = await newJob(asA, a);
  expect(await freeOf(asA, a, same, rack.id)).toBe(0);
  expect((await post(asA, a, "add", same, { assets_id: rack.assets[0] })).result).toBe(true);
  expect(assetsOn(same)).toEqual(sorted([rack.assets[0], first]));
  expect((await asA.page(`/project/?id=${same}`)).body).toContain(`Missing 1 × ${nameOf(receiver.id)}`);
  await post(asA, a, "remove", same, { "projectsLines_id[]": linesOf(same)[0].id });
  const later = await newJob(asA, a, { start: "2036-05-04 09:00:00", end: "2036-05-06 18:00:00" });
  expect(await freeOf(asA, a, later, rack.id)).toBe(1);
  const told = `${tagOf(rack.assets[0])} incomplete: ${nameOf(receiver.id)} ${tagOf(second)} on`;
  expect((await asA.page(`/asset.php?id=${rack.id}&asset=${rack.assets[0]}`)).body).toContain(told);
  expect((await asA.page(`/asset.php?id=${rack.id}&from=2036-03-01&to=2036-03-20`)).body).toContain("typeIncomplete");

  // Taken off the job, the case is whole again
  await post(asA, a, "remove", alone, { "projectsLines_id[]": linesOf(alone)[0].id });
  expect(await freeOf(asA, a, same, rack.id)).toBe(1);
});

test("a case asset chosen or scanned later assigns what is in it", async ({ asA, tenants: { a } }) => {
  const { rack, receiver } = await racks(asA, a, "CT Later");
  const [first, second] = receiver.assets;
  const project = await newJob(asA, a);
  await book(asA, a, project, rack.id, 1);
  const [main, content] = linesOf(project);
  expect((await post(asA, a, "setUnits", project, { projectsLines_id: main.id, "choose[]": rack.assets[0] })).result).toBe(true);
  expect(onJob(project).map((row) => [row.asset, row.line])).toEqual(sorted([rack.assets[0], first, second]).map((asset) => [asset, asset === rack.assets[0] ? main.id : content.id]));
  expect((await post(asA, a, "releaseUnits", project, { "assetsAssignments_id[]": dbQuery<any>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [project, first])[0].id })).error.message).toBe("Part of a case");
});

test("assets beyond the list follow their case asset, also on a swap", async ({ asA, tenants: { a } }) => {
  const box = newType(a, "CT Swap box", 2);
  const lamp = newType(a, "CT Swap lamp", 2);
  await caseType(asA, a, box.id, { isCase: 1, fixed: 1, contents: "[]" });
  for (const i of [0, 1]) await putIn(asA, a, lamp.assets[i], box.assets[i]);
  const project = await newJob(asA, a);
  expect((await post(asA, a, "add", project, { assets_id: box.assets[0] })).result).toBe(true);
  const booking = dbQuery<any>("SELECT assetsAssignments_id id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0", [project, box.assets[0]])[0].id;
  expect(await post(asA, a, "swapUnit", project, { assetsAssignments_id: booking, assets_id: box.assets[1] })).toEqual(expect.objectContaining({ result: true }));
  expect(assetsOn(project)).toEqual(sorted([box.assets[1], lamp.assets[1]]));
  expect(block(project).map((line) => line.slice(0, 3))).toEqual([[box.id, 1, false], [lamp.id, 1, true]]);
});

test("scanning an asset inside a case asks the same question", async ({ asA, tenants: { a } }) => {
  const { rack, receiver } = await racks(asA, a, "CT Scan");
  const [first, second] = receiver.assets;
  dbQuery("INSERT INTO assetsAssignmentsStatus (instances_id, assetsAssignmentsStatus_name, assetsAssignmentsStatus_step, assetsAssignmentsStatus_order) VALUES (?, ?, 'out', 60)", [a.instanceId, `out T${run}`]);
  const out = dbQuery<{ id: number }>("SELECT MAX(assetsAssignmentsStatus_id) id FROM assetsAssignmentsStatus WHERE assetsAssignmentsStatus_name = ?", [`out T${run}`])[0].id;
  const scan = async (project: number, asset: number, extra: Record<string, unknown> = {}) =>
    (await asA.api("/api/projects/assets/setStatusByTag.php", { instances_id: a.instanceId, projects_id: project, text: tagOf(asset), assetsAssignments_status: out, ...extra } as any)).json;

  const alone = await newJob(asA, a);
  await book(asA, a, alone, receiver.id, 1);
  expect(await scan(alone, first)).toMatchObject({ result: false, error: { code: "INCASE", message: `In case ${tagOf(rack.assets[0])}` } });
  expect(await scan(alone, first, { inCase: "takeout" })).toMatchObject({ result: true });
  expect(onJob(alone)).toEqual([expect.objectContaining({ asset: first, takenOut: rack.assets[0] })]);

  // Booking the case takes its contents out of it too
  const whole = await newJob(asA, a, { start: "2036-08-04 09:00:00", end: "2036-08-06 18:00:00" });
  await book(asA, a, whole, rack.id, 1);
  expect((await scan(whole, second, { inCase: "book" })).result).toBe(true);
  expect(assetsOn(whole)).toEqual(sorted([rack.assets[0], first, second]));
  expect(linesOf(whole)).toHaveLength(2);
});

test("in the browser: the question, the block, and the two Contents lists", async ({ asA, page, tenants: { a, password } }) => {
  const { rack, receiver } = await racks(asA, a, "CT Ui");
  const project = await newJob(asA, a);
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);

  await page.goto(`/project/?id=${project}#assets-view`);
  await page.locator("#materialAddSearch").fill(tagOf(receiver.assets[0]));
  await expect(page.locator("#materialAddResults .dropdown-item.active")).toBeVisible();
  await page.locator("#materialAddSearch").press("Enter");
  const question = page.locator(".caseQuestion");
  await expect(question).toContainText(`In case ${tagOf(rack.assets[0])}`);
  await expect(question.getByRole("button", { name: "Take out for this job" })).toBeVisible();
  await question.getByRole("button", { name: "Book case" }).click();
  await expect.poll(() => assetsOn(project).length).toBe(3);
  await expect(page.locator("tr.materialContent")).toHaveCount(1);
  await expect(page.locator("tr.materialContent input[type=checkbox]")).toHaveCount(0);

  await page.goto(`/asset.php?id=${rack.id}`);
  await expect(page.locator("#caseTypeCard")).toContainText(`Missing 1 × ${nameOf(receiver.id)}`);
  await page.goto(`/asset.php?id=${rack.id}&asset=${rack.assets[1]}`);
  await expect(page.locator("#caseContentsCard tr[data-unit]")).toHaveCount(1);
  await page.locator("#caseContentsCard .caseRemove").click();
  await expect(page.locator("#caseContentsCard")).toContainText("Empty");
});
