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

    /** @return array<int, string[]> The codes of assets, by assets_id */
    public static function codes(array $assetIds): array
    {
        global $DBLIB;
        if (!$assetIds) return [];
        $codes = [];
        foreach ($DBLIB->rawQuery("SELECT assets_id, assetsBarcodes_value FROM assetsBarcodes WHERE assetsBarcodes_deleted = 0 AND assets_id IN (" . implode(",", array_map('intval', $assetIds)) . ")") as $row) $codes[(int) $row['assets_id']][] = $row['assetsBarcodes_value'];
        return $codes;
    }

    /**
     * One code of each asset to record where it is. An asset without a code gets its tag as one, as new assets do
     * @param array[] $assets assets_id, assets_tag and instances_id
     * @return array<int, int> assetsBarcodes_id by assets_id. Left out: assets without a code whose tag is something else's
     */
    public static function toRecord(array $assets, string $userId): array
    {
        global $DBLIB;
        if (!$assets) return [];
        $ids = implode(",", array_map('intval', array_column($assets, 'assets_id')));
        $codes = array_map('intval', array_column($DBLIB->rawQuery("SELECT assets_id, MIN(assetsBarcodes_id) AS code FROM assetsBarcodes WHERE assetsBarcodes_deleted = 0 AND assets_id IN ($ids) GROUP BY assets_id"), 'code', 'assets_id'));
        foreach ($assets as $asset) {
            $id = (int) $asset['assets_id'];
            if (isset($codes[$id]) or (string) $asset['assets_tag'] === '' or self::usedBy((string) $asset['assets_tag'], (int) $asset['instances_id'], $id)) continue;
            $code = $DBLIB->insert("assetsBarcodes", ["assetsBarcodes_value" => $asset['assets_tag'], "assetsBarcodes_type" => "QR_CODE", "assets_id" => $id, "users_userid" => $userId, "assetsBarcodes_added" => date("Y-m-d H:i:s"), "assetsBarcodes_main" => 1]);
            if ($code) $codes[$id] = (int) $code;
        }
        return $codes;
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
