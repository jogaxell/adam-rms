<?php
/* A plain table of assets with their codes. Labels are printed from barcodeGenerator.php */
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Booking/AssetBarcodes.php';
if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:VIEW") or !isset($_GET['ids'])) die($TWIG->render('404.twig', $PAGEDATA));

$ids = explode(",", $_GET['ids']);
$PAGEDATA['assets'] = [];
// All of the instance's locations, so each asset's storage location can be shown as its full path (Warehouse › Shelf 3)
$DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("locations.locations_deleted", 0);
$locationsById = [];
foreach ($DBLIB->get("locations", null, ["locations_id", "locations_name", "locations_subOf"]) as $location) {
    $locationsById[$location['locations_id']] = $location;
}
function locationPath($locationId, $locationsById)
{
    $names = [];
    $seen = [];
    while ($locationId and isset($locationsById[$locationId]) and !isset($seen[$locationId])) {
        $seen[$locationId] = true;
        array_unshift($names, $locationsById[$locationId]['locations_name']);
        $locationId = $locationsById[$locationId]['locations_subOf'];
    }
    return implode(" › ", $names);
}
foreach ($ids as $id) {
    if ($id == null) continue;
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
    $DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", (int) $AUTH->data['instance']['instances_id']), "LEFT");
    $DBLIB->join("assetCategories", SharedLists::on("assetCategories", "assetTypes.assetCategories_id", (int) $AUTH->data['instance']['instances_id']), "LEFT");
    $DBLIB->where("assets.assets_deleted", 0);
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("assets.assets_id", $id);
    $DBLIB->where("(assets.assets_endDate IS NULL OR assets.assets_endDate >= CURRENT_TIMESTAMP())");
    $asset = $DBLIB->getOne("assets", ["assets.assets_id", "assetTypes.assetTypes_definableFields", "assets.asset_definableFields_1", "assetCategories.assetCategories_name", "assetTypes.assetTypes_name", "assets.assets_mass", "assetTypes.assetTypes_mass", "assets.assets_tag", "assets.assets_storageLocation", "manufacturers.manufacturers_name"]);
    if ($asset) {
        // The asset's main code, otherwise the one matching its tag, otherwise its newest; with barcodeType only of that type
        $wanted = is_string($_GET['barcodeType'] ?? null) ? $_GET['barcodeType'] : null;
        $barcodeType = $wanted ?? "CODE_128";
        $asset['barcode'] = $DBLIB->rawQueryOne("SELECT * FROM assetsBarcodes WHERE assets_id = ? AND (? IS NULL OR assetsBarcodes_type = ?) AND assetsBarcodes_deleted = 0
            ORDER BY assetsBarcodes_main DESC, assetsBarcodes_value = ? DESC, assetsBarcodes_added DESC, assetsBarcodes_id DESC LIMIT 1", [$asset['assets_id'], $wanted, $wanted, (string) $asset['assets_tag']]);
        if (!$asset['barcode']) {
            $tagUnusable = ($asset['assets_tag'] === null or $asset['assets_tag'] === '');
            $assetBarcodeData = [
                "assetsBarcodes_value" => $tagUnusable ? (string) mt_rand(1000, 999999) : $asset['assets_tag'],
                "assetsBarcodes_type" => $barcodeType,
                "assets_id" => $asset['assets_id'],
                "users_userid" => $AUTH->data['users_userid'],
                "assetsBarcodes_added" => date("Y-m-d H:i:s")
            ];
            while (AssetBarcodes::usedBy($assetBarcodeData["assetsBarcodes_value"], $AUTH->data['instance']['instances_id'], $asset['assets_id'])) {
                $assetBarcodeData["assetsBarcodes_value"] = (string) mt_rand(1000, 999999);
            }
            $insert = $DBLIB->insert("assetsBarcodes", $assetBarcodeData);
            if (!$insert) continue; //Don't handle this asset
            AssetBarcodes::fixMain($asset['assets_id']);
            $assetBarcodeData['assetsBarcodes_id'] = $insert;
            $asset['barcode'] = $assetBarcodeData;
        }

        $asset['assetTypes_definableFields'] = explode(",", $asset['assetTypes_definableFields']);
        $asset['locations_path'] = locationPath($asset['assets_storageLocation'], $locationsById);
        $asset['isAsset'] = true;
        $PAGEDATA['assets'][] = $asset;
    }
}
$PAGEDATA['GET'] = $_GET;
die($TWIG->render('maintenance/barcodePrint-table.twig', $PAGEDATA));
