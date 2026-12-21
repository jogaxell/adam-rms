<?php

/** Rules for the codes of an asset: unique in the business, exactly one main code per asset */
class AssetBarcodes
{
    /** What else in the business already uses this value, as plain text, or null if it is free. The asset's own codes and tag don't count: a scan still finds the same asset */
    public static function usedBy(string $value, int $instanceId, int $assetId, int $exceptBarcodeId = 0, int $exceptPackageId = 0): ?string
    {
        global $DBLIB;
        $row = $DBLIB->rawQuery("SELECT assets.assets_id, assets.assets_tag FROM assetsBarcodes JOIN assets ON assets.assets_id = assetsBarcodes.assets_id
            WHERE assets.instances_id = ? AND assets.assets_deleted = 0 AND assetsBarcodes.assetsBarcodes_deleted = 0
            AND assetsBarcodes.assetsBarcodes_value = ? AND assetsBarcodes.assetsBarcodes_id != ? AND assetsBarcodes.assets_id != ? LIMIT 1", [$instanceId, $value, $exceptBarcodeId, $assetId]);
        if ($row) return "another asset's code (" . $row[0]['assets_tag'] . ")";
        $row = $DBLIB->rawQuery("SELECT locations.locations_name FROM locationsBarcodes JOIN locations ON locations.locations_id = locationsBarcodes.locations_id
            WHERE locations.instances_id = ? AND locations.locations_deleted = 0 AND locationsBarcodes.locationsBarcodes_deleted = 0
            AND locationsBarcodes.locationsBarcodes_value = ? LIMIT 1", [$instanceId, $value]);
        if ($row) return "a location's code (" . $row[0]['locations_name'] . ")";
        $row = $DBLIB->rawQuery("SELECT assets_tag FROM assets WHERE instances_id = ? AND assets_deleted = 0 AND assets_id != ? AND assets_tag = ? LIMIT 1", [$instanceId, $assetId, $value]);
        if ($row) return "the asset tag of " . $row[0]['assets_tag'];
        $row = $DBLIB->rawQuery("SELECT packages_name FROM packages WHERE instances_id = ? AND packages_deleted = 0 AND packages_barcode = ? AND packages_id != ? LIMIT 1", [$instanceId, $value, $exceptPackageId]);
        if ($row) return "the package " . $row[0]['packages_name'];
        return null;
    }

    /** Gives the asset exactly one main code: the current one if there is one, otherwise the oldest */
    public static function fixMain(int $assetId, ?int $mainId = null): void
    {
        global $DBLIB;
        $codes = $DBLIB->rawQuery("SELECT assetsBarcodes_id, assetsBarcodes_main FROM assetsBarcodes WHERE assets_id = ? AND assetsBarcodes_deleted = 0 ORDER BY assetsBarcodes_added, assetsBarcodes_id", [$assetId]);
        if (!$codes) return;
        if (!$mainId) {
            $mainId = $codes[0]['assetsBarcodes_id'];
            foreach ($codes as $code) if ($code['assetsBarcodes_main']) {
                $mainId = $code['assetsBarcodes_id'];
                break;
            }
        }
        $DBLIB->rawQuery("UPDATE assetsBarcodes SET assetsBarcodes_main = (assetsBarcodes_id = ?) WHERE assets_id = ? AND assetsBarcodes_deleted = 0", [$mainId, $assetId]);
    }
}
