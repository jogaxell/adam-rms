import { test, expect } from "@playwright/test";

test("api/onlineCheck.php reports the database is reachable", async ({ request }) => {
  const response = await request.get("/api/onlineCheck.php");
  expect(response.status()).toBe(200);
  expect(await response.text()).toBe("OK");
});

test("public/embed/jobs.php shows nothing without a business", async ({ request }) => {
  expect(await (await request.get("/public/embed/jobs.php")).text()).toBe("");
});

// H&B Branch: the permanent branding and the version from the VERSION file, on the login page
test("the login page shows the H&B Branch logo and the version", async ({ request }) => {
  const version = (await import("fs")).readFileSync(`${__dirname}/../../VERSION`, "utf8").trim();
  const page = await (await request.get("/login/index.php")).text();
  expect(page).toContain('class="hbBranch"');
  expect(page).toContain("H&amp;B Branch");
  expect(page).toContain(`>v${version}</a>`);
  expect(page).toContain("<svg"); // the logo is inline, so it takes the text colour
});
