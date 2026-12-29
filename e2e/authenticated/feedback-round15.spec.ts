import { blockOtherSites } from "../offline";
import { auditPage, summarise } from "../contrast";
import { login } from "../fixtures";
import { newProject } from "../projects";
import { dbQuery, expect, newSession, test, type Session, type Tenant } from "../tenants";

/** Feedback round 15: the login pages' own background, open crew places on the public site, required training */

const pairs = (values: Record<string, string | number | (string | number)[]>) =>
  Object.entries(values).flatMap(([name, value]) => [value].flat().map((v) => ({ name, value: v })));

test("an image set in the server settings replaces the moving heads", async ({ page, browser, baseURL }) => {
  const clear = () => dbQuery("DELETE FROM config WHERE config_key = 'BRANDING_LOGIN_BACKGROUND'");
  clear();
  try {
    await blockOtherSites(page.context());
    await login(page); // The seeded super admin
    await page.goto("/server/config.php?section=branding");
    const picture = await page.evaluate(() => {
      const canvas = document.createElement("canvas");
      canvas.width = 3200; canvas.height = 1800;
      const context = canvas.getContext("2d")!;
      context.fillStyle = "#ffffff"; context.fillRect(0, 0, 3200, 1800);
      return canvas.toDataURL("image/png").split(",")[1];
    });
    await page.locator("#loginBackgroundFile").setInputFiles({ name: "hall.png", mimeType: "image/png", buffer: Buffer.from(picture, "base64") });
    await expect.poll(() => page.locator("#BRANDING_LOGIN_BACKGROUND").inputValue()).toMatch(/^data:image\/jpeg;base64,/);
    await expect(page.locator("#BRANDING_LOGO")).toHaveValue("");
    await Promise.all([page.waitForEvent("domcontentloaded"), page.getByRole("button", { name: "Save" }).click()]);

    const context = await browser.newContext({ baseURL });
    await blockOtherSites(context);
    const guest = await context.newPage();
    for (const url of ["/login/", "/login/?magiclink"]) {
      await guest.goto(url);
      await expect(guest.locator("#loginBackground")).toBeVisible();
      await expect(guest.locator(".stage")).toHaveCount(0);
      await expect(guest.locator("#loginSourceLink")).toBeVisible();
    }
    const address = await guest.locator("#loginBackground").evaluate((e) => getComputedStyle(e).backgroundImage.slice(5, -2));
    const image = await guest.request.get(address);
    expect(image.status()).toBe(200);
    expect(image.headers()["content-type"]).toBe("image/jpeg");

    // What isn't a picture is ignored, also when it got in without the form
    dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('BRANDING_LOGIN_BACKGROUND', ?)", ["javascript:alert(1)"]);
    await guest.goto("/login/");
    await expect(guest.locator(".stage")).toHaveCount(1);
    expect((await guest.request.get("/login/background.php")).status()).toBe(404);
    await context.close();
  } finally {
    clear();
  }
});

async function openBooking(session: Session, t: Tenant, title: string) {
  const project = await newProject(session, t, t.users.full.id, { start: "2037-05-02 09:00:00", end: "2037-05-04 18:00:00" });
  const [type] = dbQuery<{ id: number }>("SELECT resourceTypes_id id FROM resourceTypes WHERE instances_id = ? AND resourceTypes_kind = 'crew' AND resourceTypes_deleted = 0 LIMIT 1", [t.instanceId]);
  const { insertId } = dbQuery<any>("INSERT INTO projectsResources (projects_id, instances_id, resourceTypes_id, projectsResources_title, projectsResources_start, projectsResources_end, projectsResources_quantity, projectsResources_status) VALUES (?, ?, ?, ?, '2037-05-02 09:00:00', '2037-05-02 18:00:00', 3, 'planned')", [project, t.instanceId, type.id, title]) as any;
  const id = insertId ?? dbQuery<{ id: number }>("SELECT MAX(projectsResources_id) id FROM projectsResources WHERE projects_id = ?", [project])[0].id;
  return { project, booking: id as number };
}

test("open crew places are put on the public site with a switch, also without crew applications", async ({ page, asA, asLimitedA, request, tenants: { a, password } }) => {
  const [before] = dbQuery<{ c: string | null; m: string | null }>("SELECT instances_publicConfig c, instances_modules m FROM instances WHERE instances_id = ?", [a.instanceId]);
  const title = `Rigger ${Date.now()}`;
  const { project, booking } = await openBooking(asA, a, title);
  const site = async () => (await request.get(`/public/embed/jobs.php?i=${a.instanceId}`)).text();
  try {
    dbQuery("UPDATE projectsVacantRoles SET projectsVacantRoles_showPublic = 0 WHERE projectsVacantRoles_id = ?", [a.vacantRoleId]);
    dbQuery("UPDATE instances SET instances_publicConfig = NULL, instances_modules = '{\"crewApplications\": false}' WHERE instances_id = ?", [a.instanceId]);
    // Not while the public site is off
    expect((await asA.page(`/project/crew/vacancies.php?job=${project}`)).body).not.toContain("custom-control-input vacancyPublic");
    expect((await asA.api("/api/projects/crew/crewRoles/public.php", { projectsResources_id: booking, public: 1 })).json).toMatchObject({ result: false });

    await blockOtherSites(page.context());
    await login(page, a.users.full.email, password);
    await page.goto("/instances/public.php");
    await expect(page.locator("#publicApply")).toContainText("Module: Crew applications");
    await page.locator("label[for=public_enabled]").click();
    await page.locator("label[for=public_enableVacancies]").click();
    await Promise.all([page.waitForEvent("load"), page.locator("#basicSettings button[type=submit]").click()]);
    await expect(page.locator("#public_enableVacancies")).toBeChecked();
    expect(await site()).toContain("No open crew places");

    await page.goto(`/project/crew/vacancies.php?job=${project}`);
    await Promise.all([page.waitForEvent("load"), page.locator(`label[for=public_r${booking}]`).click()]);
    await expect(page.locator(`#public_r${booking}`)).toBeChecked();
    let shown = await site();
    expect(shown).toContain(title);
    expect(shown).toContain("3 places open");
    expect(shown).not.toContain("Log in to apply");
    await page.goto("/instances/public.php");
    await expect(page.locator("#publicPlaces")).toContainText(title);

    // With applications there is a way to apply; a full booking leaves the page; switched off, it's gone and on again there is still one vacancy
    dbQuery("UPDATE instances SET instances_modules = NULL WHERE instances_id = ?", [a.instanceId]);
    expect(await site()).toContain("Log in to apply");
    dbQuery("UPDATE projectsResources SET projectsResources_quantity = 0 WHERE projectsResources_id = ?", [booking]);
    expect(await site()).not.toContain(title);
    dbQuery("UPDATE projectsResources SET projectsResources_quantity = 3 WHERE projectsResources_id = ?", [booking]);
    const set = (on: number) => asA.api("/api/projects/crew/crewRoles/public.php", { projectsResources_id: booking, public: on });
    expect((await set(0)).json).toMatchObject({ result: true });
    expect(await site()).not.toContain(title);
    expect((await set(1)).json).toMatchObject({ result: true });
    expect(await site()).toContain(title);
    expect(dbQuery("SELECT projectsVacantRoles_id FROM projectsVacantRoles WHERE projectsResources_id = ?", [booking])).toHaveLength(1);
    expect((await asLimitedA.api("/api/projects/crew/crewRoles/public.php", { projectsResources_id: booking, public: 0 })).json?.result ?? false).toBe(false);
    expect(await site()).toContain(title);

    // Another open place can be advertised right from the list
    const second = await openBooking(asA, a, `${title} B`);
    expect((await asA.page(`/project/crew/vacancies.php?job=${second.project}`)).body).toContain(`vacantCrew.php?id=${second.project}&booking=${second.booking}`);
  } finally {
    dbQuery("UPDATE instances SET instances_publicConfig = ?, instances_modules = ? WHERE instances_id = ?", [before.c, before.m, a.instanceId]);
  }
});

test.describe("training", () => {
  const made: number[] = [];
  test.afterEach(() => { for (const id of made.splice(0)) dbQuery("DELETE FROM modules WHERE modules_id = ?", [id]); });
  const newModule = async (asA: Session, name: string, type: number, settings: Record<string, any> = {}, steps = 0) => {
    const created = await asA.api("/api/modules/new.php", { formData: pairs({ modules_name: name, modules_type: type }) });
    const id = created.json.response.modules_id as number;
    made.push(id);
    const stepIds: number[] = [];
    for (let i = 1; i <= steps; i++) {
      const step = await asA.api("/api/modules/steps/new.php", { formData: pairs({ modules_id: id, modulesSteps_name: `Step ${i}`, modulesSteps_type: 1 }) });
      stepIds.push(step.json.response.modulesSteps_id);
      expect((await asA.api("/api/modules/steps/edit.php", { formData: pairs({ modulesSteps_id: stepIds[i - 1], modulesSteps_name: `Step ${i}`, modulesSteps_content: `<p>Content ${i}</p>`, modulesSteps_show: "on" }) })).json).toMatchObject({ result: true });
    }
    expect((await asA.api("/api/modules/edit.php", { formData: pairs({ modules_id: id, modules_name: name, modules_type: type, modules_show: 1, requirements: 1, ...settings }) })).json).toMatchObject({ result: true });
    return { id, stepIds };
  };
  const matrix = (body: string, user: number, module: number) => body.split(`<tr data-user="${user}">`)[1]?.split("</tr>")[0].match(new RegExp(`data-module="${module}" data-state="(\\w+)"`))?.[1];

  test("a required module is worked through step by step, counted in the sidebar and shown in the crew overview", async ({ page, asA, tenants: { a, password } }) => {
    const name = `Rigging ${Date.now()}`;
    const { id } = await newModule(asA, name, 1, { modules_requiredUsers: [a.users.full.id], modules_dueDays: 14, modules_validMonths: 12 }, 2);
    const overview = async () => matrix((await asA.page("/training/crew.php")).body, a.users.full.id, id);
    expect(await overview()).toBe("none");

    await blockOtherSites(page.context());
    await login(page, a.users.full.email, password);
    await page.goto("/training/?show=todo");
    await expect(page.locator("#trainingTodo")).toHaveText("1");
    const card = page.locator(`[data-module="${id}"]`);
    await expect(card).toContainText("Required");
    await expect(card).toContainText("Due");
    await card.getByRole("link", { name: "Start" }).click();
    await expect(page.locator(".stepSelector").nth(1)).toBeDisabled();
    await page.locator(".markCompleted:visible").click();
    await expect(page.getByText("Content 2")).toBeVisible();
    await expect(page.locator("#trainingProgress")).toContainText("1 / 2");
    expect(await overview()).toBe("started");
    await Promise.all([page.waitForEvent("load"), page.locator(".markCompleted:visible").click()]);
    await expect(page.locator("#completedModule")).toBeVisible();
    await expect(page.locator("#trainingTodo")).toHaveCount(0);
    expect(await overview()).toBe("done");
    await page.goto("/training/?show=done");
    await expect(page.locator(`[data-module="${id}"]`)).toContainText("Valid until");

    // After its validity it is to be repeated, from the first step; what was done before stays on record
    dbQuery("UPDATE userModules SET userModules_completed = '2020-01-31 10:00:00', userModules_updated = '2020-01-31 10:00:00' WHERE modules_id = ?", [id]);
    expect(await overview()).toBe("expired");
    await page.goto(`/training/module.php?id=${id}`);
    await expect(page.locator("#trainingTodo")).toHaveText("1");
    await Promise.all([page.waitForEvent("load"), page.locator("#trainingRepeat").click()]);
    await expect(page.locator("#trainingProgress")).toContainText("0 / 2");
    await page.locator(".markCompleted:visible").click();
    await expect(page.getByText("Content 2")).toBeVisible();
    await Promise.all([page.waitForEvent("load"), page.locator(".markCompleted:visible").click()]);
    expect(await overview()).toBe("done");
    expect(dbQuery("SELECT userModules_id FROM userModules WHERE modules_id = ?", [id])).toHaveLength(2);
    // Nothing to repeat yet
    expect((await asA.api("/api/training/repeat.php", { modules_id: id })).json).toMatchObject({ result: false });
  });

  test("several people are signed off at once for a module done in person; it expires and can be revoked", async ({ page, asA, tenants: { a, b, password } }) => {
    const name = `Forklift ${Date.now()}`;
    const { id } = await newModule(asA, name, 3, { modules_requiredGroups: [a.positions.limited], modules_validMonths: 1 });
    await blockOtherSites(page.context());
    await login(page, a.users.full.email, password);
    await page.goto(`/training/module.php?id=${id}&users`);
    for (const user of [a.users.full, a.users.limited]) await page.locator(`#user-${user.id} .pick`).check();
    await expect(page.locator("#signOffPicked")).toHaveText("Sign off 2 people");
    await page.locator("#signOffPicked").click();
    await expect(page.locator("#signOffModal")).toBeVisible();
    await page.locator("#signOffComment").fill("Drove <b>well</b>");
    await Promise.all([page.waitForEvent("load"), page.locator("#signOffForm button[type=submit]").click()]);
    await expect(page.locator(`#user-${a.users.limited.id} .trainingState`)).toHaveAttribute("data-state", "done");
    await expect(page.locator(`#user-${a.users.limited.id}`)).toContainText("Drove <b>well</b>");

    const certify = (values: Record<string, any>) => asA.api("/api/training/certify.php", { modules_id: id, ...values });
    expect((await certify({ userids: [a.users.full.id, b.users.full.id] })).json).toMatchObject({ result: false });
    expect((await certify({ userid: a.users.full.id, date: "2099-01-01" })).json).toMatchObject({ result: false });
    expect(dbQuery("SELECT 1 FROM userModulesCertifications WHERE modules_id = ?", [id])).toHaveLength(2);

    dbQuery("UPDATE userModulesCertifications SET userModulesCertifications_timestamp = '2020-01-31 10:00:00' WHERE modules_id = ?", [id]);
    await page.goto(`/training/module.php?id=${id}&users&required`);
    await expect(page.locator("#trainingCrew tbody tr")).toHaveCount(1);
    await expect(page.locator("#trainingCrew")).toContainText("29.02.2020"); // A month from 31 January
    await page.locator(`#user-${a.users.limited.id} .revokeButton`).click();
    await Promise.all([page.waitForEvent("load"), page.locator(".bootbox .btn-danger").click()]);
    await expect(page.locator(`#user-${a.users.limited.id} .trainingState`)).toHaveAttribute("data-state", "none");
  });

  test("only what is offered to someone can be worked through; requiring it offers it", async ({ asA, request, tenants: { a, b, password } }) => {
    const role = dbQuery<{ p: string }>("SELECT instancePositions_actions p FROM instancePositions WHERE instancePositions_id = ?", [a.positions.limited])[0];
    try {
      dbQuery("UPDATE instancePositions SET instancePositions_actions = 'TRAINING:VIEW' WHERE instancePositions_id = ?", [a.positions.limited]);
      const asLimited = await newSession(request, a.users.limited.email, password);
      const name = `Limited ${Date.now()}`;
      const { id, stepIds } = await newModule(asA, name, 1, { modules_visibleToGroups: [a.positions.full] }, 1);
      const complete = () => asLimited.api("/api/training/completeStep.php", { id: stepIds[0] });
      expect((await asLimited.page("/training/")).body).not.toContain(name);
      expect((await asLimited.page(`/training/module.php?id=${id}`)).body).toContain("Oops! Page not found.");
      expect((await complete()).json).toMatchObject({ result: false });
      // People and roles of another business aren't taken
      await asA.api("/api/modules/edit.php", { formData: pairs({ modules_id: id, modules_name: name, modules_show: 1, requirements: 1, modules_visibleToGroups: [a.positions.full], modules_requiredUsers: [a.users.limited.id, b.users.full.id], modules_requiredGroups: [b.positions.full] }) });
      expect(dbQuery("SELECT modules_requiredUsers u, modules_requiredGroups g FROM modules WHERE modules_id = ?", [id])).toEqual([{ u: String(a.users.limited.id), g: null }]);
      expect((await asLimited.page("/training/")).body).toContain(name);
      expect((await complete()).json).toMatchObject({ result: true });
      // A form without the requirements leaves them as they are
      await asA.api("/api/modules/edit.php", { formData: pairs({ modules_id: id, modules_name: name, modules_show: 1 }) });
      expect(dbQuery<{ u: string }>("SELECT modules_requiredUsers u FROM modules WHERE modules_id = ?", [id])[0].u).toBe(String(a.users.limited.id));
      for (const url of ["/training/crew.php"]) expect((await asLimited.page(url)).body).toContain("Oops! Page not found.");
      expect((await asLimited.api("/api/training/remind.php", { userids: [a.users.full.id] })).body).toContain("404");
      // Reminding someone of another business reaches nobody
      expect((await asA.api("/api/training/remind.php", { userids: [b.users.full.id] })).json).toMatchObject({ result: true, response: { sent: 0 } });
    } finally {
      dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [role.p, a.positions.limited]);
    }
  });

  test("a module is created, gets a video step and settings in the browser, readable in light and dark", async ({ page, tenants: { a, password } }) => {
    const errors: string[] = [];
    page.on("pageerror", (error) => errors.push(error.message));
    await blockOtherSites(page.context());
    await login(page, a.users.full.email, password);
    await page.goto("/training/");
    await page.getByRole("button", { name: "New module" }).click();
    await page.locator("#newModuleName").fill(`Browser ${Date.now()}`);
    await Promise.all([page.waitForURL(/module\.php\?id=\d+&steps/), page.locator("#newModuleForm button[type=submit]").click()]);
    const id = Number(new URL(page.url()).searchParams.get("id"));
    made.push(id);
    await page.getByRole("button", { name: "New step" }).click();
    await page.locator("#newStepName").fill("Watch");
    await page.locator("#newStepType").selectOption("3");
    await Promise.all([page.waitForURL(/edit=\d+/), page.locator("#saveNew").click()]);
    const dialog = page.locator(".modal.show");
    await dialog.getByLabel("YouTube link").fill("https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10");
    await Promise.all([page.waitForURL((url) => !url.search.includes("edit=")), dialog.getByRole("button", { name: "Save" }).click()]);
    expect(dbQuery("SELECT modulesSteps_content c, modulesSteps_show s FROM modulesSteps WHERE modules_id = ?", [id])).toEqual([{ c: "dQw4w9WgXcQ", s: 1 }]);

    await page.goto(`/training/module.php?id=${id}&settings`);
    await page.locator("label[for=moduleShow]").click();
    await page.locator("#requiredGroups").evaluate((select: HTMLSelectElement) => { select.options[0].selected = true; select.dispatchEvent(new Event("change", { bubbles: true })); });
    await page.locator("#dueDays").fill("7");
    await Promise.all([page.waitForEvent("load"), page.locator("#moduleForm button[type=submit]").click()]);
    await expect(page.locator("#dueDays")).toHaveValue("7");
    expect(dbQuery<{ s: number; g: string }>("SELECT modules_show s, modules_requiredGroups g FROM modules WHERE modules_id = ?", [id])[0]).toMatchObject({ s: 1, g: expect.stringMatching(/^\d+$/) });

    for (const dark of [0, 1]) {
      dbQuery("UPDATE users SET users_dark_mode = ? WHERE users_userid = ?", [dark, a.users.full.id]);
      for (const url of ["/training/", "/training/crew.php", ...["", "&users", "&steps", "&settings"].map((view) => `/training/module.php?id=${id}${view}`)]) {
        await page.goto(url);
        expect(summarise(await auditPage(page, url, `training, dark=${dark}`)), url).toEqual([]);
      }
    }
    dbQuery("UPDATE users SET users_dark_mode = 0 WHERE users_userid = ?", [a.users.full.id]);
    expect(errors).toEqual([]);
  });
});
