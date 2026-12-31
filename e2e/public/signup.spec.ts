import net from "net";
import { test, expect, type Page } from "@playwright/test";
import { blockOtherSites } from "../offline";
import { dbQuery, newSession, seedTenants, type Tenants } from "../tenants";

/** The login card, signing up, and verifying an email address with the emailed code or link. */

/** An SMTP server that keeps what it is sent, so the tests can read the emails the app really sends */
const emails: string[] = [];
const mailServer = net.createServer((socket) => {
  let buffer = "";
  let data: string | null = null;
  socket.write("220 e2e ready\r\n");
  socket.on("data", (chunk) => {
    buffer += chunk.toString();
    for (let end = buffer.indexOf("\r\n"); end >= 0; end = buffer.indexOf("\r\n")) {
      const line = buffer.slice(0, end);
      buffer = buffer.slice(end + 2);
      if (data !== null) {
        if (line === ".") {
          emails.push(data.replace(/=\n/g, "").replace(/=3D/g, "="));
          data = null;
          socket.write("250 kept\r\n");
        } else data += line + "\n";
      } else if (/^DATA/i.test(line)) {
        data = "";
        socket.write("354 go on\r\n");
      } else if (/^QUIT/i.test(line)) socket.end("221 bye\r\n");
      else socket.write("250 ok\r\n");
    }
  });
});

let tenants: Tenants;
const email = `e2e-verify-${Date.now()}@example.com`;
const username = `e2everify${Date.now()}`;
const password = "e2e long password 123";

const config = (values: Record<string, string>) => {
  for (const [key, value] of Object.entries(values)) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
};
const CONFIG_KEYS = ["EMAILS_ENABLED", "EMAILS_PROVIDER", "EMAILS_SMTP_SERVER", "EMAILS_SMTP_PORT", "EMAILS_SMTP_ENCRYPTION", "EMAILS_FROMEMAIL",
  "AUTH_SIGNUP_ENABLED", "AUTH_PROVIDERS_GOOGLE_KEYS_ID", "AUTH_PROVIDERS_GOOGLE_KEYS_SECRET", "AUTH_PROVIDERS_MICROSOFT_APP_ID", "AUTH_PROVIDERS_MICROSOFT_KEYS_SECRET"];
let previousConfig: { config_key: string; config_value: string }[] = [];
const restoreConfig = () => {
  for (const key of CONFIG_KEYS) dbQuery("DELETE FROM config WHERE config_key = ?", [key]);
  for (const row of previousConfig) config({ [row.config_key]: row.config_value });
};

test.beforeAll(async () => {
  tenants = seedTenants();
  previousConfig = dbQuery(`SELECT config_key, config_value FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?")})`, CONFIG_KEYS);
  await new Promise<void>((resolve) => mailServer.listen(0, "127.0.0.1", resolve));
});
test.afterAll(() => {
  mailServer.close();
});
test.beforeEach(async ({ page }) => {
  await blockOtherSites(page.context());
  emails.length = 0;
  config({
    EMAILS_ENABLED: "Enabled", EMAILS_PROVIDER: "SMTP", EMAILS_SMTP_SERVER: "127.0.0.1", EMAILS_SMTP_ENCRYPTION: "None",
    EMAILS_SMTP_PORT: String((mailServer.address() as net.AddressInfo).port), EMAILS_FROMEMAIL: "e2e@example.com", AUTH_SIGNUP_ENABLED: "Enabled",
  });
});
test.afterEach(() => {
  restoreConfig();
  dbQuery("DELETE FROM users WHERE users_email = ?", [email]);
  // Recent codes would make later specs wait before they can ask for one
  dbQuery("DELETE FROM emailVerificationCodes WHERE users_userid = ?", [tenants.a.users.limited.id]);
  seedTenants();
});

type Code = { emailVerificationCodes_id: number; emailVerificationCodes_code: string; emailVerificationCodes_pin: string; emailVerificationCodes_valid: number; emailVerificationCodes_attempts: number };
const userId = (address = email) => dbQuery<{ users_userid: number }>("SELECT users_userid FROM users WHERE users_email = ?", [address])[0].users_userid;
const codes = (id: number) => dbQuery<Code>("SELECT * FROM emailVerificationCodes WHERE users_userid = ? ORDER BY emailVerificationCodes_id", [id]);
const latest = (id: number) => codes(id).at(-1)!;
const verified = (id: number) => dbQuery<{ v: number }>("SELECT users_emailVerified v FROM users WHERE users_userid = ?", [id])[0].v;
/** Lets another email be asked for without waiting */
const age = (id: number) => dbQuery("UPDATE emailVerificationCodes SET emailVerificationCodes_timestamp = DATE_SUB(emailVerificationCodes_timestamp, INTERVAL 1 MINUTE) WHERE users_userid = ?", [id]);
const wrong = (pin: string) => String((Number(pin) + 1) % 1000000).padStart(6, "0");

/** The test server runs in DEV_MODE, where only accounts with USE-DEV may use the site */
const allowDevSite = (id: number) =>
  dbQuery("INSERT INTO userPositions (users_userid, positions_id, userPositions_show) SELECT ?, positions_id, 1 FROM positions WHERE positions_displayName = 'E2E tenant user' LIMIT 1", [id]);

async function signUp(page: Page) {
  await page.goto("/login/?signup");
  await page.getByLabel("First name").fill("E2E");
  await page.getByLabel("Last name").fill("Verify");
  await page.getByLabel("Email address").fill(email);
  await page.getByLabel("Username").fill(username);
  await page.getByLabel("Password").fill(password);
  await page.getByRole("button", { name: "Sign Up" }).click();
  await expect(page.getByRole("heading", { name: "Check your email" })).toBeVisible();
  allowDevSite(userId());
}
async function enter(page: Page, code: string) {
  await page.getByLabel("Verification code").fill(code);
  await page.getByRole("button", { name: "Verify email" }).click();
}

test("the login card has the form first, then Google and Microsoft, then creating an account", async ({ page }) => {
  config({ AUTH_PROVIDERS_GOOGLE_KEYS_ID: "e2e", AUTH_PROVIDERS_GOOGLE_KEYS_SECRET: "e2e", AUTH_PROVIDERS_MICROSOFT_APP_ID: "e2e", AUTH_PROVIDERS_MICROSOFT_KEYS_SECRET: "e2e" });
  await page.goto("/login/");
  const order = ["#emailInput", "#passwordInput", "#loginForm [type=submit]", "#passwordResetButton", "#googleLoginButton", "#microsoftLoginButton", "#createAccountButton"];
  const tops = [];
  for (const selector of order) tops.push((await page.locator(selector).boundingBox())!.y);
  expect(tops).toEqual([...tops].sort((a, b) => a - b));
  await expect(page.locator(".stage")).toHaveAttribute("aria-hidden", "true");

  restoreConfig();
  config({ AUTH_SIGNUP_ENABLED: "Disabled" });
  await page.reload();
  await expect(page.locator("#emailInput")).toBeVisible();
  for (const selector of ["#googleLoginButton", "#microsoftLoginButton", "#createAccountButton"]) await expect(page.locator(selector)).toHaveCount(0);
});

test("the background stands still for people who ask for less motion", async ({ page }) => {
  await page.goto("/login/");
  const animations = () => page.evaluate(() => [...document.querySelectorAll(".stage-head, .stage-pool, .stage-haze")].map((el) => getComputedStyle(el).animationName));
  expect(await animations()).not.toContain("none");
  await page.emulateMedia({ reducedMotion: "reduce" });
  expect([...new Set(await animations())]).toEqual(["none"]);
});

test("signing up asks for the emailed code on the same page, and the right code logs in", async ({ page }) => {
  await signUp(page);
  await expect(page).toHaveURL(/\/login\/\?signup$/);
  await expect(page.locator("#signupForm")).toBeHidden();
  await expect(page.locator("#verifyEmailAddress")).toHaveText(email);
  const input = page.getByLabel("Verification code");
  await expect(input).toHaveAttribute("autocomplete", "one-time-code");
  await expect(input).toHaveAttribute("inputmode", "numeric");
  await expect(input).toBeFocused();

  // One email, with both the code and the link
  const code = latest(userId());
  expect(code.emailVerificationCodes_pin).toMatch(/^\d{6}$/);
  expect(emails).toHaveLength(1);
  expect(emails[0]).toContain(`>${code.emailVerificationCodes_pin}<`);
  expect(emails[0]).toContain(`/api/account/verifyEmail.php?code=${code.emailVerificationCodes_code}`);

  // A code pasted with spaces in it
  await input.fill(` ${code.emailVerificationCodes_pin.slice(0, 3)} ${code.emailVerificationCodes_pin.slice(3)} `);
  await expect(input).toHaveValue(code.emailVerificationCodes_pin);
  await page.getByRole("button", { name: "Verify email" }).click();
  await page.waitForURL((url) => !url.pathname.startsWith("/login"));
  await expect(page.getByRole("heading", { name: "Check your email" })).toHaveCount(0);
  expect(verified(userId())).toBe(1);
  expect(latest(userId()).emailVerificationCodes_valid).toBe(0);
});

test("five wrong codes use up the code; resending gives a new one and ends the old", async ({ page }) => {
  await signUp(page);
  const id = userId();
  const first = latest(id);
  const error = page.locator("#verifyError");
  await enter(page, "12");
  await expect(error).toHaveText("Enter the 6 digits from the email.");
  expect(latest(id).emailVerificationCodes_attempts).toBe(0);
  for (const left of ["4 tries", "3 tries", "2 tries", "1 try"]) {
    await enter(page, wrong(first.emailVerificationCodes_pin));
    await expect(error).toContainText(`${left} left`);
  }
  await enter(page, wrong(first.emailVerificationCodes_pin));
  await expect(error).toContainText("5 wrong codes");
  await expect(error).toHaveAttribute("role", "alert");
  // Now even the right one is refused
  await enter(page, first.emailVerificationCodes_pin);
  await expect(error).toContainText("Resend email");
  expect(verified(id)).toBe(0);

  await page.getByRole("button", { name: "Resend email" }).click();
  await expect(error).toContainText("Please wait");
  age(id);
  await page.getByRole("button", { name: "Resend email" }).click();
  await expect(page.locator("#verifyInfo")).toContainText("A new email is on its way");
  const second = latest(id);
  expect(second.emailVerificationCodes_id).not.toBe(first.emailVerificationCodes_id);
  expect(codes(id).filter((code) => code.emailVerificationCodes_valid === 1)).toHaveLength(1);
  expect(emails).toHaveLength(2);

  if (first.emailVerificationCodes_pin !== second.emailVerificationCodes_pin) {
    await enter(page, first.emailVerificationCodes_pin);
    await expect(error).toContainText("4 tries left");
  }
  await page.request.get(`/api/account/verifyEmail.php?code=${first.emailVerificationCodes_code}`, { maxRedirects: 0 });
  expect(verified(id), "the old link").toBe(0);
  await enter(page, second.emailVerificationCodes_pin);
  await page.waitForURL((url) => !url.pathname.startsWith("/login"));
  expect(verified(id)).toBe(1);
});

test("the link verifies from another device, and the waiting page then carries on", async ({ page, playwright, baseURL }) => {
  await signUp(page);
  const id = userId();
  const code = latest(id);
  const elsewhere = await playwright.request.newContext({ baseURL });
  const response = await elsewhere.get(`/api/account/verifyEmail.php?code=${code.emailVerificationCodes_code}`, { maxRedirects: 0 });
  expect(response.status()).toBe(302);
  await elsewhere.dispose();
  expect(verified(id)).toBe(1);
  await enter(page, wrong(code.emailVerificationCodes_pin));
  await page.waitForURL((url) => !url.pathname.startsWith("/login"));
});

test("logging in unverified shows the code step, and sends a code if there is none", async ({ page }) => {
  const { a } = tenants;
  const id = a.users.limited.id;
  dbQuery("DELETE FROM emailVerificationCodes WHERE users_userid = ?", [id]);
  dbQuery("UPDATE users SET users_emailVerified = 0 WHERE users_userid = ?", [id]);
  await page.goto("/login/");
  await page.locator("#emailInput").fill(a.users.limited.email);
  await page.locator("#passwordInput").fill(tenants.password);
  await page.getByRole("button", { name: "Login" }).click();
  await expect(page.getByRole("heading", { name: "Check your email" })).toBeVisible();
  await expect(page.locator("#verifyEmailAddress")).toHaveText(a.users.limited.email);
  await expect(page.locator("#verifyInfo")).toContainText("A new email is on its way");
  expect(codes(id)).toHaveLength(1);

  // Opening another page shows it again, without another email
  await page.goto("/assets.php");
  await expect(page.getByLabel("Verification code")).toBeVisible();
  expect(codes(id)).toHaveLength(1);

  // An expired code is refused
  dbQuery("UPDATE emailVerificationCodes SET emailVerificationCodes_timestamp = DATE_SUB(NOW(), INTERVAL 3 DAY) WHERE users_userid = ?", [id]);
  await enter(page, latest(id).emailVerificationCodes_pin);
  await expect(page.locator("#verifyError")).toContainText("expired");
  await page.getByRole("button", { name: "Resend email" }).click();
  await expect(page.locator("#verifyInfo")).toContainText("A new email is on its way");
  await enter(page, latest(id).emailVerificationCodes_pin);
  await expect(page.getByLabel("Verification code")).toHaveCount(0);
  await expect(page).toHaveURL(/\/assets\.php/);
  expect(verified(id)).toBe(1);
});

test("asking for new codes doesn't give unlimited guesses, and another site can't send one", async ({ request }) => {
  const { a } = tenants;
  const id = a.users.limited.id;
  dbQuery("DELETE FROM emailVerificationCodes WHERE users_userid = ?", [id]);
  dbQuery("UPDATE users SET users_emailVerified = 0 WHERE users_userid = ?", [id]);
  const session = await newSession(request, a.users.limited.email, tenants.password);
  const send = () => session.api("/api/account/reSendVerificationEmail.php");
  const check = (code: string) => session.api("/api/account/verifyEmailCode.php", { code });
  for (let round = 0; round < 5; round++) {
    age(id);
    expect((await send()).json.result).toBe(true);
    for (let guess = 0; guess < 5; guess++) expect((await check(wrong(latest(id).emailVerificationCodes_pin))).json.result).toBe(false);
  }
  age(id);
  expect((await send()).json.result).toBe(true);
  expect((await check(latest(id).emailVerificationCodes_pin)).json.error.message).toContain("Too many wrong codes today");

  const crossSite = await request.post("/api/account/verifyEmailCode.php", { form: { code: "123456" }, headers: { "Sec-Fetch-Site": "cross-site" } });
  expect(crossSite.status()).toBe(403);
  expect(verified(id)).toBe(0);
});
