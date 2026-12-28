import { newAsset } from "../projects";
import { dbQuery, expect, formData, test, type Session, type Tenant } from "../tenants";

/** The code api/labels/data.php puts on an asset's label. Exporting (create) registers it, as the PDF does */
async function printed(session: Session, t: Tenant, asset: number, type = "CODE_128", create = true) {
  const answer = await session.api("/api/labels/data.php", { instances_id: t.instanceId, ids: asset, types: type, ...(create ? { create: 1 } : {}) });
  expect(answer.json.result).toBe(true);
  return answer.json.response.labels[0].codes[type] as string;
}
const retag = (session: Session, t: Tenant, asset: number, tag: string) => session.api("/api/assets/editAsset.php", { instances_id: t.instanceId, formData: formData({ assets_id: asset, assets_tag: tag }) });
const codes = (asset: number, type: string) => dbQuery<{ value: string }>("SELECT assetsBarcodes_value value FROM assetsBarcodes WHERE assets_id = ? AND assetsBarcodes_type = ? AND assetsBarcodes_deleted = 0 ORDER BY assetsBarcodes_id", [asset, type]).map((row) => row.value);

// Issue #926: the generator kept printing the barcode made from the asset's first tag
test("a label has the code of the asset's current tag after the tag is changed", async ({ asA, tenants: { a } }) => {
  const asset = await newAsset(asA, a);
  // Tags no other business's asset has: a tag that's already someone's barcode gets a random number instead
  const firstTag = `E2E926A${asset}`, newTag = `E2E926B${asset}`;
  await expect(retag(asA, a, asset, firstTag)).resolves.toMatchObject({ json: { result: true } });
  expect(await printed(asA, a, asset, "CODE_128", false), "a preview registers nothing").toBe(firstTag);
  expect(codes(asset, "CODE_128")).toEqual([]);
  expect(await printed(asA, a, asset)).toBe(firstTag);
  await expect(retag(asA, a, asset, newTag)).resolves.toMatchObject({ json: { result: true } });
  expect(await printed(asA, a, asset)).toBe(newTag);
  // Printing again doesn't make another barcode, and stickers already on the kit still scan
  expect(await printed(asA, a, asset)).toBe(newTag);
  expect(codes(asset, "CODE_128")).toEqual([firstTag, newTag]);
});

test("a label has the asset's own mass, and the code it already has when it has no tag", async ({ asA, tenants: { a } }) => {
  const asset = await newAsset(asA, a), tag = `E2ENOTAG${asset}`;
  await expect(asA.api("/api/assets/editAsset.php", { instances_id: a.instanceId, formData: formData({ assets_id: asset, assets_mass: 42.5, assets_tag: tag }) })).resolves.toMatchObject({ json: { result: true } });
  const answer = await asA.api("/api/labels/data.php", { instances_id: a.instanceId, ids: asset, types: "" });
  expect(answer.json.response.labels[0].Weight).toBe("42.5 kg");
  expect(await printed(asA, a, asset)).toBe(tag);
  dbQuery("UPDATE assets SET assets_tag = NULL WHERE assets_id = ?", [asset]);
  expect(await printed(asA, a, asset)).toBe(tag);
});

test("codes of digits get a valid number, blank labels unused ones", async ({ asA, tenants: { a } }) => {
  const asset = await newAsset(asA, a);
  for (const [type, length] of [["EAN_13", 13], ["EAN_8", 8], ["UPC_A", 12]] as const) {
    const code = await printed(asA, a, asset, type);
    expect(code).toMatch(new RegExp(`^\\d{${length}}$`));
    const sum = [...code].reverse().reduce((total, digit, i) => total + Number(digit) * (i % 2 ? 3 : 1), 0);
    expect(sum % 10, code).toBe(0);
    expect(await printed(asA, a, asset, type)).toBe(code);
  }
  const blanks = (await asA.api("/api/labels/data.php", { instances_id: a.instanceId, ids: "", types: "QR_CODE", blanks: 30 })).json.response.labels;
  expect(new Set(blanks.map((one: any) => one.Code)).size).toBe(30);
});
