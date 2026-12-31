import fs from "fs";
import os from "os";
import path from "path";
import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { dbQuery, expect, test } from "../tenants";

/**
 * Drag and drop from anywhere on the page (fork): an image dropped on a page with an image uploader opens that
 * uploader (its tab here) with the image added, and uploads like one picked by hand. Other files are refused.
 */

const PNG = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==";
const CONFIG_KEYS = ["FILES_ENABLED", "FILES_STORAGE_DRIVER", "FILES_LOCAL_PATH"];
let folder: string;

test.beforeAll(() => {
  folder = fs.mkdtempSync(path.join(os.tmpdir(), "adamrms-e2e-drop-"));
  for (const [key, value] of Object.entries({ FILES_ENABLED: "Enabled", FILES_STORAGE_DRIVER: "Local", FILES_LOCAL_PATH: folder })) dbQuery("REPLACE INTO config (config_key, config_value) VALUES (?, ?)", [key, value]);
});
test.afterAll(() => {
  dbQuery(`DELETE FROM config WHERE config_key IN (${CONFIG_KEYS.map(() => "?").join(",")})`, CONFIG_KEYS);
  dbQuery("DELETE FROM s3files WHERE s3files_storage = 'Local'");
  fs.rmSync(folder, { recursive: true, force: true });
});

/** Drags a file over the page and drops it on the page's main content, as a browser does */
async function dropOnPage(page: import("@playwright/test").Page, name: string, type: string, base64: string, drop = true) {
  await page.evaluate(({ name, type, base64, drop }) => {
    const bytes = Uint8Array.from(atob(base64), (c) => c.charCodeAt(0));
    const transfer = new DataTransfer();
    transfer.items.add(new File([bytes], name, { type }));
    const target = document.querySelector(".content-wrapper") ?? document.body;
    for (const kind of drop ? ["dragenter", "dragover", "drop"] : ["dragenter", "dragover"]) {
      target.dispatchEvent(new DragEvent(kind, { bubbles: true, cancelable: true, dataTransfer: transfer }));
    }
  }, { name, type, base64, drop });
}

test("an image dropped anywhere on the asset type page goes to its thumbnail uploader", async ({ page, tenants: { a, password } }) => {
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/asset.php?id=${a.assetTypeId}`);
  await expect(page.locator("#thumbnail")).not.toHaveClass(/active/);

  await dropOnPage(page, "photo.png", "image/png", PNG, false);
  await expect(page.locator(".hbDropOverlay")).toContainText("Drop the image to upload it");
  await page.evaluate(() => document.querySelector(".content-wrapper")!.dispatchEvent(new DragEvent("drop", { bubbles: true, cancelable: true, dataTransfer: new DataTransfer() })));
  await expect(page.locator(".hbDropOverlay")).toHaveCount(0);

  await dropOnPage(page, "photo.png", "image/png", PNG);
  await expect(page.locator(".hbDropOverlay")).toHaveCount(0);
  await expect(page.locator("#thumbnail")).toHaveClass(/active/);
  await expect(page.locator("#thumbnail .uppy-Dashboard-Item")).toHaveCount(1);

  const before = dbQuery<{ n: number }>("SELECT COUNT(*) n FROM s3files WHERE s3files_meta_type = 2 AND s3files_meta_subType = ?", [a.assetTypeId])[0].n;
  await page.locator("#thumbnail .uppy-StatusBar-actionBtn--upload").click();
  await expect.poll(() => dbQuery<{ n: number }>("SELECT COUNT(*) n FROM s3files WHERE s3files_meta_type = 2 AND s3files_meta_subType = ?", [a.assetTypeId])[0].n, { timeout: 15000 }).toBe(before + 1);
});

test("a file that isn't an image isn't taken by an image uploader", async ({ page, tenants: { a, password } }) => {
  await blockOtherSites(page.context());
  await login(page, a.users.full.email, password);
  await page.goto(`/asset.php?id=${a.assetTypeId}`);
  await dropOnPage(page, "notes.txt", "text/plain", btoa("hello"));
  await expect(page.locator(".bootbox")).toContainText("Only images can be uploaded here.");
  await expect(page.locator("#thumbnail .uppy-Dashboard-Item")).toHaveCount(0);
});
