import { blockOtherSites } from "../offline";
import { BASE_URL } from "../env";
import { login } from "../fixtures";
import { dbQuery, expect, newSession, test } from "../tenants";

/**
 * Server-wide branding (fork): a header title, an accent colour and a logo set in the server config apply to
 * every business and the login page. Left empty, everything keeps the AdamRMS look. The H&B footer and the
 * Bithell copyright stay either way.
 */

const keys = ["BRANDING_TITLE", "BRANDING_ACCENT_COLOUR", "BRANDING_LOGO", "BRANDING_LOGIN_BACKGROUND"];
function setBranding(values: Record<string, string>) {
  dbQuery(`DELETE FROM config WHERE config_key IN (${keys.map(() => "?").join(",")})`, keys);
  for (const [key, value] of Object.entries(values)) dbQuery("INSERT INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
}

test.afterEach(() => setBranding({}));

test("without branding the app keeps the AdamRMS name, logo and colours", async ({ asA, request }) => {
  setBranding({});
  const page = (await asA.page("/")).body;
  expect(page).not.toContain('id="brandingStyle"');
  expect(page).toContain("static-assets/img/logoicon-white.png");
  expect(page).toMatch(/<title>Dashboard \| AdamRMS/);
  const login = await (await request.get("/login/")).text();
  expect(login).toContain("static-assets/img/login/logo.svg");
  expect(login).not.toContain('id="brandingTitle"');
});

test("a title, accent colour and logo apply to the app and the login page, for every business", async ({ asA, request, playwright, tenants: { b, password } }) => {
  const asB = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), b.users.full.email, password);
  setBranding({ BRANDING_TITLE: "H&B Verleih", BRANDING_ACCENT_COLOUR: "#1E88E5", BRANDING_LOGO: "/static-assets/img/hb-branch.svg" });
  for (const session of [asA, asB]) {
    const page = (await session.page("/")).body;
    expect(page).toMatch(/<title>Dashboard \| H&amp;B Verleih/);
    expect(page).toContain('<span class="brand-text font-weight-light">H&amp;B Verleih</span>');
    expect(page).toContain('id="brandingStyle"');
    expect(page).toContain("--hb-accent: #1e88e5; --hb-accent-contrast: #000000;");
    expect(page).toMatch(/<img src="[^"]*\/static-assets\/img\/hb-branch\.svg" alt="H&amp;B Verleih Logo" class="brand-image brandingLogo">/);
    // The permanent H&B branding and the copyright stay
    expect(page).toContain("H&amp;B Branch");
    expect(page).toContain("Bithell Studios");
  }
  const login = await (await request.get("/login/")).text();
  expect(login).toContain("<title>H&amp;B Verleih</title>");
  expect(login).toContain('<h3 id="brandingTitle">H&amp;B Verleih</h3>');
  expect(login).toMatch(/id="bCMSLogoHeader"/);
  expect(login).toContain("/static-assets/img/hb-branch.svg");
  expect(login).toContain("H&amp;B Branch");
});

test("a dark accent gets white text on it; values that aren't a colour or an image link are ignored", async ({ asA }) => {
  setBranding({ BRANDING_ACCENT_COLOUR: "#202060", BRANDING_LOGO: "javascript:alert(1)" });
  let page = (await asA.page("/")).body;
  expect(page).toContain("--hb-accent: #202060; --hb-accent-contrast: #ffffff;");
  expect(page).not.toContain("javascript:alert");
  expect(page).toContain("static-assets/img/logoicon-white.png");

  // Set by environment or straight in the database, a bad value can't get into the page
  setBranding({ BRANDING_ACCENT_COLOUR: "red;}</style><script>alert(1)</script>", BRANDING_LOGO: '/x" onerror="alert(1)', BRANDING_TITLE: "<b>Bold</b>" });
  page = (await asA.page("/")).body;
  expect(page).not.toContain('id="brandingStyle"');
  expect(page).not.toContain("<script>alert(1)");
  expect(page).not.toContain('onerror="alert(1)');
  expect(page).toContain("&lt;b&gt;Bold&lt;/b&gt;");
});

test("an https logo's host is allowed by the content security policy", async ({ asA }) => {
  setBranding({ BRANDING_LOGO: "https://cdn.example.com/logo.png" });
  const response = await asA.request.get("/");
  const csp = response.headers()["content-security-policy"];
  if (csp) expect(csp).toMatch(/img-src[^;]*https:\/\/cdn\.example\.com/);
  expect(await response.text()).toContain('src="https://cdn.example.com/logo.png"');
});

test("in the server config, a logo image is dropped or chosen instead of typing a link", async ({ page }) => {
  setBranding({});
  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await blockOtherSites(page.context());
  await login(page); // The seeded super admin
  await page.goto("/server/config.php?section=branding");
  await expect(page.locator("#brandingLogoDrop")).toBeVisible();
  await expect(page.locator("#BRANDING_LOGO")).toBeHidden();
  // A 1200 x 600 PNG, made in the page, dropped anywhere on it: scaled down to fit the field
  await page.evaluate(async () => {
    const canvas = document.createElement("canvas");
    canvas.width = 1200; canvas.height = 600;
    const ctx = canvas.getContext("2d")!;
    for (let i = 0; i < 400; i++) { ctx.fillStyle = `hsl(${i * 7}, 70%, 50%)`; ctx.fillRect((i * 37) % 1200, (i * 53) % 600, 60, 60); }
    const blob: Blob = await new Promise((resolve) => canvas.toBlob((b) => resolve(b!), "image/png"));
    const transfer = new DataTransfer();
    transfer.items.add(new File([blob], "logo.png", { type: "image/png" }));
    (document.querySelector(".content-wrapper") ?? document.body).dispatchEvent(new DragEvent("dragover", { bubbles: true, cancelable: true, dataTransfer: transfer }));
    (document.querySelector(".content-wrapper") ?? document.body).dispatchEvent(new DragEvent("drop", { bubbles: true, cancelable: true, dataTransfer: transfer }));
  });
  await expect.poll(() => page.locator("#BRANDING_LOGO").inputValue()).toMatch(/^data:image\/(png|webp|jpeg);base64,/);
  const value = await page.locator("#BRANDING_LOGO").inputValue();
  expect(value.length).toBeLessThanOrEqual(60000);
  await expect(page.locator("#brandingLogoPreview")).toBeVisible();
  await Promise.all([page.waitForEvent("domcontentloaded"), page.getByRole("button", { name: "Save", exact: false }).click()]);
  await expect.poll(() => dbQuery<{ v: string }>("SELECT config_value v FROM config WHERE config_key = 'BRANDING_LOGO'")[0]?.v ?? "").toBe(value);

  // Choosing an SVG keeps it an SVG; Remove clears it
  await page.goto("/server/config.php?section=branding");
  await page.locator("#brandingLogoFile").setInputFiles({ name: "logo.svg", mimeType: "image/svg+xml", buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="#f998b1"/></svg>') });
  await expect.poll(() => page.locator("#BRANDING_LOGO").inputValue()).toMatch(/^data:image\/svg\+xml;base64,/);
  await page.locator("#brandingLogoRemove").click();
  await expect(page.locator("#BRANDING_LOGO")).toHaveValue("");
  expect(errors).toEqual([]);
});
