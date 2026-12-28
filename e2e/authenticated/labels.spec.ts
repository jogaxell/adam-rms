import fs from "fs";
import type { Page } from "@playwright/test";
import { cacheCdn } from "../cdn";
import { login } from "../fixtures";
import { newType } from "../projects";
import { dbQuery, expect, test, type Session, type Tenant } from "../tenants";

/** Labels: templates, the designer, what is on the labels and in the PDF, and reading Micro QR with the camera */

const tagOf = (asset: number) => dbQuery<{ tag: string }>("SELECT assets_tag tag FROM assets WHERE assets_id = ?", [asset])[0].tag;
const designOf = (id: number) => JSON.parse(dbQuery<{ design: string }>("SELECT labelTemplates_design design FROM labelTemplates WHERE labelTemplates_id = ?", [id])[0].design);
async function template(session: Session, t: Tenant, values: Record<string, unknown>) {
  const answer = await session.api("/api/labels/save.php", { instances_id: t.instanceId, name: `Label ${Date.now()}`, ...values } as any);
  expect(answer.json, JSON.stringify(values)).toMatchObject({ result: true });
  return answer.json.response.labelTemplates_id as number;
}
async function open(page: Page, email: string, password: string, url: string, ready: string) {
  await cacheCdn(page.context());
  await login(page, email, password);
  await page.goto(url);
  await expect(page.locator(`${ready}[data-ready]`)).toBeVisible();
}
/** Reads every code in the shown page with the app's own reader */
const scanPreview = (page: Page) => page.evaluate(async () => {
  const w = window as any, svg = document.querySelector("#labelPreview svg")!.cloneNode(true) as SVGElement;
  if (!w.ZXingWASM) {
    await new Promise((done) => { const s = document.createElement("script"); s.src = "/static-assets/libs/zxing-wasm/reader.v3.1.9.js"; s.onload = done; document.head.append(s); });
    await w.ZXingWASM.prepareZXingModule({ overrides: { locateFile: () => "/static-assets/libs/zxing-wasm/zxing_reader.v3.1.9.wasm" }, fireImmediately: true });
  }
  const [, , width, height] = svg.getAttribute("viewBox")!.split(" ").map(Number), scale = width > 150 ? 12 : 24;
  svg.setAttribute("width", String(width * scale));
  svg.setAttribute("height", String(height * scale));
  const image = new Image();
  image.src = "data:image/svg+xml;charset=utf-8," + encodeURIComponent(new XMLSerializer().serializeToString(svg));
  await image.decode();
  const canvas = document.createElement("canvas");
  canvas.width = width * scale + 80;
  canvas.height = height * scale + 80;
  const context = canvas.getContext("2d")!;
  context.fillStyle = "#fff";
  context.fillRect(0, 0, canvas.width, canvas.height);
  context.drawImage(image, 40, 40);
  const found = await w.ZXingWASM.readBarcodes(context.getImageData(0, 0, canvas.width, canvas.height), { tryHarder: true, maxNumberOfSymbols: 200 });
  return found.map((one: any) => `${one.format} ${one.text}`).sort();
});

test("the starting templates print codes that scan, a page for each label", async ({ page, asA, tenants: { a, password } }) => {
  const type = newType(a, "LBL", 5), tags = type.assets.map(tagOf);
  dbQuery("UPDATE labelTemplates SET labelTemplates_deleted = 0 WHERE instances_id = ?", [a.instanceId]);
  dbQuery("DELETE FROM labelTemplates WHERE instances_id = ?", [a.instanceId]);
  // Short ones, as a Micro QR holds up to 21 capitals and digits
  type.assets.forEach((asset, i) => { tags[i] = `L${asset}-${i}`; dbQuery("UPDATE assets SET assets_tag = ? WHERE assets_id = ?", [tags[i], asset]); });
  await open(page, a.users.full.email, password, `/maintenance/barcodeGenerator.php?type=${type.id}`, "#labelPrint");
  await expect(page.locator(".labelTemplate")).toHaveCount(5);
  await expect(page.locator("#labelPages")).toHaveText("Page 1 of 5 · 5 labels");
  expect(await scanPreview(page)).toEqual([`Code128 ${tags[0]}`, `QRCode ${tags[0]}`]);
  await page.locator("[data-page='1']").click();
  await expect(page.locator("#labelPages")).toContainText("Page 2");
  expect(await scanPreview(page)).toEqual([`Code128 ${tags[1]}`, `QRCode ${tags[1]}`]);

  // All on one label, with places left out
  await page.locator(".labelTemplate > button", { hasText: "Tiny codes" }).click();
  await expect(page.locator("#labelPages")).toHaveText("Page 1 of 1 · 5 labels");
  expect(await scanPreview(page)).toEqual(tags.map((tag) => `MicroQRCode ${tag}`).sort());
  await page.locator("#labelStart").fill("23");
  await expect(page.locator("#labelPages")).toHaveText("Page 1 of 2 · 5 labels");
  await page.locator("#labelCopies").fill("2");
  await expect(page.locator("#labelPages")).toHaveText("Page 1 of 2 · 10 labels");

  // Nothing is registered before the PDF is made; its pages are exactly the label
  const registered = () => dbQuery("SELECT assetsBarcodes_id FROM assetsBarcodes WHERE assetsBarcodes_type = 'MICRO_QR_CODE' AND assets_id IN (" + type.assets.join(",") + ")").length;
  expect(registered()).toBe(0);
  const [download] = await Promise.all([page.waitForEvent("download"), page.locator("#labelDownload").click()]);
  const pdf = fs.readFileSync((await download.path())!, "latin1");
  expect(download.suggestedFilename()).toBe("Tiny codes 24 on 57 x 32.pdf");
  expect(pdf.match(/\/Type \/Page\b(?!s)/g)).toHaveLength(2);
  expect(pdf).toMatch(/\/MediaBox \[0 0 161\.57\d* 90\.70\d*\]/);
  expect(pdf).toContain("/PrintScaling /None");
  expect(registered()).toBe(5);
});

test("bars use the full width of their box, and still scan", async ({ page, asA, tenants: { a, password } }) => {
  const type = newType(a, "LBLwide", 1);
  dbQuery("UPDATE assets SET assets_tag = ? WHERE assets_id = ?", [`SCH-05-${type.assets[0]}`, type.assets[0]]);
  const id = await template(asA, a, { layout: "full", w: 32, h: 57 });
  for (const dpi of [203, 300]) {
    const design = { ...designOf(id), dpi };
    await asA.api("/api/labels/save.php", { instances_id: a.instanceId, labelTemplates_id: id, name: "Wide", design: JSON.stringify(design) });
    if (dpi === 203) await open(page, a.users.full.email, password, `/maintenance/barcodeGenerator.php?type=${type.id}&template=${id}`, "#labelPrint");
    else { await page.reload(); await expect(page.locator("#labelPrint[data-ready]")).toBeVisible(); }
    const box = await page.locator("#labelPreview svg path").first().evaluate((path) => { const { x, width } = (path as SVGPathElement).getBBox(); return { x, width }; });
    expect(box.width, `${dpi} dpi`).toBeGreaterThan(29.7);
    expect(box.width).toBeLessThanOrEqual(30.01);
    expect(await scanPreview(page)).toContain(`Code128 SCH-05-${type.assets[0]}`);
  }
});

test("a cable's length is the field named so, and gives the colour", async ({ asA, tenants: { a } }) => {
  const type = newType(a, "LBLcable", 1), asset = type.assets[0];
  const colours = dbQuery<{ c: string | null }>("SELECT instances_cableColours c FROM instances WHERE instances_id = ?", [a.instanceId])[0].c;
  dbQuery("UPDATE instances SET instances_cableColours = ? WHERE instances_id = ?", [JSON.stringify({ 5: { background: "#00aa00", text: "#ffffff" }, 10: { background: "#aa0000", text: "#ffffff" } }), a.instanceId]);
  const label = async () => (await asA.api("/api/labels/data.php", { instances_id: a.instanceId, ids: asset, types: "" })).json.response.labels[0];
  dbQuery("UPDATE assetTypes SET assetTypes_definableFields = 'Cores,Cable length' WHERE assetTypes_id = ?", [type.id]);
  dbQuery("UPDATE assets SET asset_definableFields_1 = '3', asset_definableFields_2 = '10 m' WHERE assets_id = ?", [asset]);
  expect(await label()).toMatchObject({ Length: "10 m", colour: "#aa0000" });
  dbQuery("UPDATE assetTypes SET assetTypes_definableFields = 'Meter' WHERE assetTypes_id = ?", [type.id]);
  dbQuery("UPDATE assets SET asset_definableFields_1 = '5' WHERE assets_id = ?", [asset]);
  expect(await label()).toMatchObject({ Length: "5 m", colour: "#00aa00" });
  dbQuery("UPDATE instances SET instances_cableColours = ? WHERE instances_id = ?", [colours, a.instanceId]);
});

test("the table of barcodes lists the chosen assets", async ({ page, tenants: { a, password } }) => {
  const type = newType(a, "LBLtable", 2);
  await open(page, a.users.full.email, password, `/maintenance/barcodeGenerator.php?type=${type.id}`, "#labelPrint");
  const [table] = await Promise.all([page.waitForEvent("popup"), page.locator("#labelTable").click()]);
  await expect(table.locator("tr")).toHaveCount(3);
  await expect(table.locator("table")).toContainText(String(tagOf(type.assets[1])));
});

test("what a code type can't hold is left out and named", async ({ page, asA, tenants: { a, password } }) => {
  const type = newType(a, "LBLlong", 2);
  dbQuery("UPDATE assets SET assets_tag = ? WHERE assets_id = ?", [`S${type.assets[0]}`, type.assets[0]]);
  dbQuery("UPDATE assets SET assets_tag = ? WHERE assets_id = ?", [`much-too-long-for-this-${type.assets[1]}`, type.assets[1]]);
  const id = await template(asA, a, { layout: "tiny", w: 50, h: 25 });
  await open(page, a.users.full.email, password, `/maintenance/barcodeGenerator.php?type=${type.id}&template=${id}`, "#labelPrint");
  await expect(page.locator("#labelPages")).toHaveText("Page 1 of 1 · 1 label");
  await expect(page.locator("#labelProblems")).toContainText("1 asset is left out: much-too-long");
});

test("a label is designed by dragging, and saved", async ({ page, asA, tenants: { a, password } }) => {
  const id = await template(asA, a, { layout: "qr", w: 57, h: 32 });
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await open(page, a.users.full.email, password, `/maintenance/labelDesigner.php?id=${id}`, "#labelDesigner");
  const before = designOf(id).elements;
  await page.locator("[data-add=text]").click();
  await page.locator("[data-key=text]").fill("Halle ");
  await page.locator("[data-field='Storage location']").click();
  await expect(page.locator("[data-key=text]")).toHaveValue("Halle {Storage location}");
  await page.locator("[data-key=x]").fill("5");
  await page.locator("[data-key=y]").fill("5");
  await page.locator("[data-key=w]").fill("20");
  const box = (await page.locator(".labelHit.is-selected").boundingBox())!;
  await page.mouse.move(box.x + 30, box.y + 10);
  await page.mouse.down();
  await page.mouse.move(box.x + 130, box.y + 80, { steps: 6 });
  await page.mouse.up();
  const x = Number(await page.locator("[data-key=x]").inputValue());
  expect(x).toBeGreaterThan(7);
  const moved = page.locator(".labelHit.is-selected");
  await page.keyboard.press("Control+z");
  await expect(moved).toHaveAttribute("x", "5");
  await page.keyboard.press("Control+y");
  await expect(moved).toHaveAttribute("x", String(x));
  await page.keyboard.press("ArrowRight");
  await expect(moved).toHaveAttribute("x", String(x + 0.5));
  await expect(page.locator("#labelState")).toHaveText("Not saved");
  await page.locator("#labelSave").click();
  await expect(page.locator(".labelSaved")).toContainText("Template saved");
  await page.locator(".labelSaved .btn", { hasText: "Keep editing" }).click();
  await expect(page.locator(".labelSaved")).toHaveCount(0);
  await expect(page.locator("#labelState")).toHaveText(/^Saved \d\d:\d\d$/);
  await expect(page.locator("#labelSave")).toBeDisabled();
  await expect.poll(() => designOf(id).elements.length).toBe(before.length + 1);
  expect(designOf(id).elements.at(-1)).toMatchObject({ kind: "text", text: "Halle {Storage location}", x: x + 0.5, w: 20 });

  // A quarter turn takes the contents along; a grid makes smaller labels of the page
  await page.keyboard.press("Escape");
  await page.locator("#labelTurn").click();
  await expect(page.locator("[data-key='page.w']")).toHaveValue("32");
  await page.locator("[data-key='grid.cols']").fill("2");
  await expect(page.locator("#labelSheet svg")).toBeVisible();
  await expect(page.locator("[data-key='cell.w']")).toHaveValue("16");
  await page.locator("#labelSave").click();
  await expect.poll(() => designOf(id).grid.cols).toBe(2);
  expect(designOf(id).elements[0].turn).toBe(90);
  expect(errors).toEqual([]);
});

test("a new template starts from a size and a layout; bad designs are refused", async ({ page, asA, tenants: { a, password } }) => {
  await open(page, a.users.full.email, password, "/maintenance/barcodeGenerator.php", "#labelPrint");
  await page.locator("#labelNew").click();
  await page.locator("#labelNewName").fill("Dymo portrait");
  await page.locator("#labelNewSize").selectOption({ label: "89 × 36 mm (99012)" });
  await expect(page.locator("#labelNewDpi")).toHaveValue("300");
  await page.locator("#labelNewTurn").selectOption("1");
  await page.locator(".bootbox .btn-primary").click();
  await expect(page.locator("#labelDesigner[data-ready]")).toBeVisible();
  expect(designOf(Number(new URL(page.url()).searchParams.get("id")))).toMatchObject({ page: { w: 36, h: 89 }, dpi: 300 });

  const good = { page: { w: 50, h: 25 }, cell: { w: 50, h: 25 }, grid: { cols: 1, rows: 1 }, dpi: 203, elements: [] as unknown[] };
  const save = async (design: unknown) => (await asA.api("/api/labels/save.php", { instances_id: a.instanceId, name: "Check", design: JSON.stringify(design) })).json.result;
  expect(await save(good)).toBe(true);
  for (const bad of [null, { ...good, page: { w: 0, h: 25 } }, { ...good, grid: { cols: 3, rows: 1 } }, { ...good, elements: [{ kind: "script", x: 0, y: 0, w: 1, h: 1 }] },
    { ...good, elements: [{ kind: "image", x: 0, y: 0, w: 5, h: 5, source: "https://example.com/x.png" }] }, { ...good, elements: [{ kind: "image", x: 0, y: 0, w: 5, h: 5, source: "data:image/svg+xml;base64,AAAA" }] }]) expect(await save(bad), JSON.stringify(bad)).toBe(false);
});

test("the camera scanner reads Micro QR and the other codes", async ({ page, tenants: { a, password } }) => {
  await page.addInitScript(() => {
    // The camera shows whatever the test draws
    const canvas = document.createElement("canvas");
    canvas.width = 1280;
    canvas.height = 720;
    (window as any).cameraCanvas = canvas;
    canvas.getContext("2d")!.fillRect(0, 0, 1280, 720);
    navigator.mediaDevices.enumerateDevices = async () => [{ kind: "videoinput", deviceId: "one", label: "Test camera", groupId: "" } as any];
    navigator.mediaDevices.getUserMedia = async () => canvas.captureStream(15);
  });
  await cacheCdn(page.context());
  await login(page, a.users.full.email, password);
  await page.goto("/maintenance/barcode.php");
  await page.addScriptTag({ url: "/static-assets/libs/bwip-js/bwip-js.v4.11.4.min.js" });
  await page.evaluate(() => { (window as any).read = []; (window as any).barcodeScanned = (value: string, type: string, done: () => void) => { (window as any).read.push(`${type} ${value}`); done(); }; });
  await page.locator("#barcodeScanCameraButton").click();
  const show = (bcid: string, text: string) => page.evaluate(([bcid, text]) => {
    const w = window as any, code = document.createElement("canvas"), context = w.cameraCanvas.getContext("2d");
    w.bwipjs.toCanvas(code, { bcid, text, scale: 5, padding: 5, backgroundcolor: "FFFFFF", includecheck: bcid === "code93" });
    clearInterval(w.showing);
    // Drawn again and again, as a still canvas sends no pictures
    w.showing = setInterval(() => { context.fillStyle = "#666"; context.fillRect(0, 0, 1280, 720); context.save(); context.translate(640, 360); context.rotate(0.08); context.drawImage(code, -code.width / 2, -code.height / 2); context.restore(); }, 60);
  }, [bcid, text]);
  const read = () => page.evaluate(() => (window as any).read);
  for (const [bcid, text, expected] of [["microqrcode", "LX-SPOT-004", "MICRO_QR_CODE LX-SPOT-004"], ["qrcode", "LX-SPOT-005", "QR_CODE LX-SPOT-005"], ["datamatrix", "LX-SPOT-006", "DATA_MATRIX LX-SPOT-006"],
    ["code128", "LX-SPOT-007", "CODE_128 LX-SPOT-007"], ["code39", "LX-8", "CODE_39 LX-8"], ["code93", "LX-9", "CODE_93 LX-9"], ["ean13", "4006381333931", "EAN_13 4006381333931"], ["upca", "036000291452", "UPC_A 036000291452"], ["upce", "01234565", "UPC_E 01234565"]]) {
    await show(bcid, text);
    await expect.poll(read, { message: expected, timeout: 15000 }).toContain(expected);
  }
  await page.locator("#barcodeScanCameraButton").click();
  await expect(page.locator("#barcodeScanCameraPanel")).toBeHidden();
});
