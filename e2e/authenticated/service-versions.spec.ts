import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { rmSync, writeFileSync } from "node:fs";
import { createServer, type Server } from "node:http";
import type { AddressInfo } from "node:net";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";
import { BASE_URL, TEST_USER } from "../env";
import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { dbQuery, expect, newSession, test } from "../tenants";

/** Server settings > Updates: the versions of the database and MinIO, and whether there are newer ones (ServiceVersions) */

const root = resolve(__dirname, "../..");
const series = [
  { cycle: "9.7", eol: "2099-04-30", latest: "9.7.4", lts: true }, { cycle: "9.6", eol: "2020-01-01", latest: "9.6.1", lts: false },
  { cycle: "8.4", eol: "2098-04-30", latest: "8.4.13", lts: true }, { cycle: "8.0", eol: "2026-04-30", latest: "8.0.99", lts: "2023-07-18" },
];
const releases = [{ tag_name: "RELEASE.2027-01-05T00-00-00Z", prerelease: true }, { tag_name: "RELEASE.2026-10-26T00-00-00Z" }, { tag_name: "RELEASE.2026-08-04T00-00-00Z" }];
const php = (call: string, ...args: unknown[]) => JSON.parse(execFileSync(process.env.PHP_BINARY ?? "php", ["-r",
  `require "src/common/libs/ServiceVersions.php"; echo json_encode(ServiceVersions::${call}(...json_decode($argv[1], true)));`, JSON.stringify(args)], { cwd: root, encoding: "utf8" }));

test("versions are compared within their series, and one that ended names the next with long support", () => {
  expect(php("database", "8.0.32", series)).toMatchObject({ name: "MySQL", version: "8.0.32", newest: "8.4.13", status: "ended", ended: "2026-04-30" });
  expect(php("database", "8.4.9", series)).toMatchObject({ newest: "8.4.13", status: "update", ended: null });
  expect(php("database", "8.4.13-0ubuntu1", series)).toMatchObject({ version: "8.4.13", status: "current" });
  expect(php("database", "8.4.13", null)).toMatchObject({ version: "8.4.13", newest: null, status: "unknown" });
  expect(php("database", "5.5.5-10.11.6-MariaDB-1", [{ cycle: "10.11", eol: "2099-01-01", latest: "10.11.20", lts: true }])).toMatchObject({ name: "MariaDB", version: "10.11.6", status: "update" });
  expect(php("storage", "2026-08-04T00:00:00Z", releases)).toMatchObject({ name: "MinIO", version: "2026-08-04", newest: "2026-10-26", status: "update" });
  expect(php("storage", "2026-10-26T00:00:00Z", releases)).toMatchObject({ name: "Silo (MinIO)", status: "current" });
  expect(php("storage", "", releases)).toMatchObject({ version: null, newest: "2026-10-26", status: "unknown" });
});

test("the Updates page shows them, only to server admins", async ({ page, playwright, asA }) => {
  const caches = [["https://endoflife.date/api/mysql.json", series], ["https://api.github.com/repos/pgsty/silo/releases?per_page=20", releases]].map(([url, list]) => {
    const file = join(tmpdir(), `adamrms-versions-${createHash("md5").update(url as string).digest("hex")}.json`);
    writeFileSync(file, JSON.stringify(list), { mode: 0o666 });
    return file;
  });
  let healthy = 200, allowed = true;
  const asked: string[] = [];
  const minio: Server = createServer((request, response) => {
    asked.push(request.url!);
    if (request.url === "/minio/health/live") return response.writeHead(healthy).end();
    if (!allowed || !request.headers.authorization?.startsWith("AWS4-HMAC-SHA256 Credential=versionskey/")) return response.writeHead(403).end("{}");
    response.end(JSON.stringify({ servers: [{ version: "2026-08-04T00:00:00Z" }] }));
  });
  await new Promise<void>((done) => minio.listen(0, "127.0.0.1", done));
  const config: Record<string, string> = { FILES_ENABLED: "Enabled", FILES_STORAGE_DRIVER: "S3", AWS_S3_SERVER_ENDPOINT: `http://127.0.0.1:${(minio.address() as AddressInfo).port}`, AWS_S3_KEY: "versionskey", AWS_S3_SECRET: "versionssecret" };
  const keys = Object.keys(config);
  const before = dbQuery<{ config_key: string; config_value: string }>(`SELECT * FROM config WHERE config_key IN (${keys.map(() => "?").join()})`, keys);
  const admin = await newSession(await playwright.request.newContext({ baseURL: BASE_URL }), TEST_USER.email, TEST_USER.password);
  const services = async () => (await admin.api("/api/server/updates.php", { action: "services" })).json.response.services;
  try {
    for (const key of keys) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, config[key]]);
    expect((await asA.api("/api/server/updates.php", { action: "services" })).json.result).toBe(false);
    await blockOtherSites(page.context());
    await login(page, TEST_USER.email, TEST_USER.password);
    await page.goto("/server/updates.php");
    const row = (key: string) => page.locator(`#services tr[data-service=${key}]`);
    await expect(row("storage")).toHaveText(/MinIO\s*Update available\s*How to update\s*04\.08\.2026\s*26\.10\.2026/);
    await expect(row("storage").locator("a")).toHaveAttribute("href", /install\/updating\.md#minio$/);
    await expect(row("database")).toContainText(/^(MySQL|MariaDB).*How to update\d+\.\d+\.\d+/);
    await expect(row("database").locator("a")).toHaveAttribute("href", /install\/updating\.md#database$/);

    allowed = false; // A user for the bucket only
    expect((await services())[1]).toMatchObject({ key: "storage", version: null, status: "unknown" });
    healthy = 404; // Another S3 service: no row, and no signed request
    asked.length = 0;
    expect((await services()).map((service: any) => service.key)).toEqual(["database"]);
    expect(asked).toEqual(["/minio/health/live"]);
    healthy = 200;
    dbQuery("REPLACE INTO config (config_key, config_value) VALUES ('FILES_STORAGE_DRIVER', 'Local')");
    expect((await services()).map((service: any) => service.key)).toEqual(["database"]);
  } finally {
    dbQuery(`DELETE FROM config WHERE config_key IN (${keys.map(() => "?").join()})`, keys);
    for (const entry of before) dbQuery("INSERT INTO config (config_key, config_value) VALUES (?, ?)", [entry.config_key, entry.config_value]);
    minio.close();
    for (const file of caches) rmSync(file, { force: true });
  }
});
