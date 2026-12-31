import { existsSync, readFileSync, readdirSync } from "node:fs";
import { dirname, join, relative, resolve } from "node:path";
import { TEST_USER } from "../env";
import { login } from "../fixtures";
import { blockOtherSites } from "../offline";
import { businessPages, serverPages } from "../pages";
import { expect, test } from "../tenants";

/** The guide (docs/guide) and the Help links to it, see src/common/libs/Help.php */
const root = resolve(__dirname, "../..");
const guide = join(root, "docs/guide");
const base = "https://github.com/jogaxell/adam-rms/blob/main/docs/guide/";

/** The headings of a page as GitHub names them in links */
function anchors(file: string) {
  const text = readFileSync(file, "utf8").replace(/^```[\s\S]*?^```/gm, "");
  return [...text.matchAll(/^#+ (.+)$/gm)].map((m) => m[1].trim().toLowerCase().replace(/[^\p{L}\p{N}\s_-]/gu, "").replace(/\s/g, "-"));
}

function expectTarget(target: string, from: string, folder = guide) {
  const [path, anchor] = target.split("#");
  const file = resolve(folder, path);
  expect(existsSync(file), `${from} links to ${target}`).toBe(true);
  if (anchor !== undefined) expect(anchors(file), `${from} links to ${target}`).toContain(anchor);
}

const markdown = readdirSync(guide, { recursive: true, encoding: "utf8" }).filter((f) => f.endsWith(".md")).map((f) => join(guide, f));

test("The guide's links, pictures and index are complete", () => {
  const index = readFileSync(join(guide, "README.md"), "utf8");
  const pictures = new Set<string>();
  for (const file of markdown) {
    const name = relative(guide, file).replace(/\\/g, "/");
    const text = readFileSync(file, "utf8").replace(/^```[\s\S]*?^```/gm, "");
    for (const [, target] of text.matchAll(/\]\(([^)\s]+)\)/g)) {
      if (/^https?:/.test(target)) continue;
      if (target.startsWith("#")) expect(anchors(file), `${name} links to ${target}`).toContain(target.slice(1));
      else expectTarget(target, name, dirname(file));
      if (target.endsWith(".png")) pictures.add(resolve(dirname(file), target));
    }
    if (name !== "README.md") expect(index, `${name} is in the index`).toContain(`(${name}`);
  }
  for (const picture of readdirSync(join(guide, "images"))) expect(pictures, `${picture} is used`).toContain(join(guide, "images", picture));
});

test("Every address in Help.php and the templates is a page of the guide", () => {
  const help = readFileSync(join(root, "src/common/libs/Help.php"), "utf8");
  const targets = [...help.matchAll(/=> "([^"]+\.md[^"]*)"/g)].map((m) => m[1]);
  expect(targets.length).toBeGreaterThan(80);
  for (const target of targets) expectTarget(target, "Help.php");
  for (const template of readdirSync(join(root, "src"), { recursive: true, encoding: "utf8" }).filter((f) => f.endsWith(".twig") && !f.includes("static-assets"))) {
    const text = readFileSync(join(root, "src", template), "utf8");
    expect(text, template).not.toContain("LINKS_USERGUIDEURL");
    for (const [, target] of text.matchAll(/guide\('([^']+)'\)/g)) expectTarget(target, template);
  }
});

test("Every page has one Help link at the top, into the guide", async ({ browser, tenants: { a, password } }) => {
  test.setTimeout(240_000);
  for (const [user, addresses] of [
    [{ email: a.users.full.email, password }, businessPages.map(({ url }) => url(a))],
    [TEST_USER, serverPages],
  ] as const) {
    const context = await browser.newContext();
    await blockOtherSites(context);
    const page = await context.newPage();
    await login(page, user.email, user.password);
    for (const address of addresses) {
      const html = await (await page.request.get(address)).text();
      if (!html.includes('id="breadcrumbs"')) continue; // Documents and print views
      const links = [...html.matchAll(/<a\b[^>]*href="([^"]*)"[^>]*>(?:(?!<\/a>)[\s\S])*<\/a>/g)].filter(([link, href]) => href.startsWith(base) && (/>\s*Help\s*<\/a>/.test(link) || link.includes('title="Help"')));
      if (address.startsWith("/project/?")) expect(links.length, address).toBeGreaterThan(0); // Its tabs have some of their own
      else expect(links.length, `Help links on ${address}`).toBe(1);
      for (const [, href] of links) expectTarget(href.slice(base.length), address);
    }
    await context.close();
  }
});

test("On a job, Help follows the tab", async ({ page, tenants: { a, password } }) => {
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/project/?id=${a.projectId}`);
  const help = page.locator("#pageHelp");
  await expect(help).toHaveAttribute("href", base + "jobs/jobs.md");
  await page.locator('#nav-bar a[href="#assets-board"]').click();
  await expect(help).toHaveAttribute("href", base + "jobs/dispatch.md");
  await page.locator('#nav-bar a[href="#assets-view"]').click();
  await expect(help).toBeHidden(); // The list has its own
  await expect(page.locator("#assets-view").getByRole("link", { name: "Help", exact: true })).toHaveAttribute("href", base + "jobs/material.md");
  await page.locator('#nav-bar a[href="#details-view"]').click();
  await expect(help).toBeVisible();
});
