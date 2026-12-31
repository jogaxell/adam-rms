<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/AssetBarcodes.php';
require_once __DIR__ . '/../../common/libs/Booking/JobTotals.php';
use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;

if (!$AUTH->instancePermissionCheck("ASSETS:EDIT")) die("Sorry - you can't access this page");
$array = [];

foreach ($_POST as $key=>$value) {
    if ($key == "formData") continue;
    if ($value == '') $value = null;
    $array[$key] = $value;
}
foreach ($_POST['formData'] as $item) {
    if ($item['value'] == '') $item['value'] = null;
    $array[$item['name']] = $item['value'];
}
if (strlen($array['assets_id']) < 1) finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);
$currencies = new ISOCurrencies();
$moneyParser = new DecimalMoneyParser($currencies);
$array['assets_value'] = ($array['assets_value'] == null ? null : $moneyParser->parse($array['assets_value'], $AUTH->data['instance']['instances_config_currency'])->getAmount());
$array['assets_dayRate'] = ($array['assets_dayRate'] == null ? null : $moneyParser->parse($array['assets_dayRate'], $AUTH->data['instance']['instances_config_currency'])->getAmount());
$array['assets_weekRate'] = ($array['assets_weekRate'] == null ? null : $moneyParser->parse($array['assets_weekRate'], $AUTH->data['instance']['instances_config_currency'])->getAmount());

$DBLIB->where("assets_id", $array['assets_id']);
$DBLIB->where("assets.instances_id",$AUTH->data['instance']["instances_id"]);
$DBLIB->join("assetTypes","assets.assetTypes_id=assetTypes.assetTypes_id","LEFT");
$asset = $DBLIB->getone("assets", ['assets.assets_dayRate','assets.assets_tag','assets.assets_weekRate','assets.assets_mass','assets.assets_value','assetTypes.assetTypes_mass','assetTypes.assetTypes_value',"assetTypes.assetTypes_dayRate","assetTypes.assetTypes_weekRate"]);
if (!$asset) finish(false, ["code" => "NOT-FOUND", "message"=> "Asset not found"]); //Otherwise the finance updates below would still run for its projects
if (isset($array['assetTypes_id'])) { //Shared asset types, or this business's own
    $DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$AUTH->data['instance']['instances_id']]);
    $DBLIB->where("assetTypes_id", $array['assetTypes_id']);
    $DBLIB->where("assetTypes_deleted", 0);
    if (!$DBLIB->getOne("assetTypes", ["assetTypes_id"])) finish(false, ["code" => "PARAM-ERROR", "message"=> "Asset type not found"]);
}
if (isset($array['assets_linkedTo'])) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("assets_id", $array['assets_linkedTo']);
    if (!$DBLIB->getOne("assets", ["assets_id"])) finish(false, ["code" => "PARAM-ERROR", "message"=> "Linked asset not found"]);
}

if (isset($array['assets_tag']) and $array['assets_tag'] != $asset['assets_tag']) {
    $DBLIB->where("assets.instances_id",$AUTH->data['instance']['instances_id']);
    $DBLIB->where("assets.assets_tag", $array['assets_tag']);
    $DBLIB->where("assets.assets_deleted", 0); //Deleted assets can't be restored, so can be used
    $duplicateAssetTag = $DBLIB->getValue ("assets", "count(*)");
    if ($duplicateAssetTag > 0) finish(false,["message" => "Sorry that Asset Tag is a duplicate of one already in your Business"]);
}

require_once __DIR__ . '/../../common/libs/Booking/Cases.php';
if (isset($array['assetTypes_id']) and Cases::inside([(int) $array['assets_id']])) {
    $case = Cases::type((int) $array['assetTypes_id'], (int) $AUTH->data['instance']['instances_id']);
    if ($case and !$case['fixed']) finish(false, ["message" => "The case isn't empty"]);
}
$DBLIB->where("assets_id", $array['assets_id']);
$DBLIB->where("assets.instances_id",$AUTH->data['instance']["instances_id"]);
$result = $DBLIB->update("assets", array_intersect_key($array, array_flip(['assets_linkedTo', 'assetTypes_id', 'assets_notes', 'assets_tag', 'asset_definableFields_1', 'asset_definableFields_2', 'asset_definableFields_3', 'asset_definableFields_4', 'asset_definableFields_5', 'asset_definableFields_6', 'asset_definableFields_7', 'asset_definableFields_8', 'asset_definableFields_9', 'asset_definableFields_10', 'assets_value', 'assets_dayRate', 'assets_weekRate', 'assets_mass', 'assets_storageLocation'])));
if (!$result) finish(false, ["code" => "UPDATE-FAIL", "message"=> "Could not update asset"]);
else {
    // A unit that holds others stays a case under another type
    if (isset($array['assetTypes_id'])) {
        if (Cases::inside([(int) $array['assets_id']])) Cases::markType((int) $array['assetTypes_id'], (int) $AUTH->data['instance']['instances_id']);
    }
    if (isset($array['assets_tag']) and $array['assets_tag'] != $asset['assets_tag']) {
        // A barcode generated from the old tag still scans (stickers already on the kit keep working),
        // but a new one carrying the new tag is added for each such barcode type, so labels printed
        // from now on show the new tag (#926)
        $DBLIB->where("assets_id", $array['assets_id']);
        $DBLIB->where("assetsBarcodes_deleted", 0);
        $DBLIB->where("assetsBarcodes_value", $asset['assets_tag']);
        $oldTagBarcodeTypes = array_unique(array_column($DBLIB->get("assetsBarcodes", null, ["assetsBarcodes_type"]), "assetsBarcodes_type"));
        foreach ($oldTagBarcodeTypes as $barcodeType) {
            $DBLIB->where("assetsBarcodes_value", $array['assets_tag']);
            $DBLIB->where("assetsBarcodes_type", $barcodeType);
            $DBLIB->where("assetsBarcodes_deleted", 0);
            $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
            $DBLIB->where("assets.assets_deleted", 0);
            $DBLIB->join("assets", "assets.assets_id=assetsBarcodes.assets_id", "INNER");
            if ($DBLIB->getValue("assetsBarcodes", "count(*)") > 0) continue; // Already in use, so the print falls back to a fresh one
            if (AssetBarcodes::usedBy($array['assets_tag'], (int) $AUTH->data['instance']['instances_id'], (int) $array['assets_id'])) continue;
            $newCode = $DBLIB->insert("assetsBarcodes", [
                "assetsBarcodes_value" => $array['assets_tag'],
                "assetsBarcodes_type" => $barcodeType,
                "assets_id" => $array['assets_id'],
                "users_userid" => $AUTH->data['users_userid'],
                "assetsBarcodes_added" => date("Y-m-d H:i:s")
            ]);
            if ($newCode) AssetBarcodes::fixMain((int) $array['assets_id'], $newCode); // Labels print the new tag from now on
        }
    }
    // Jobs keep the price they were booked at, but weigh and are worth what the asset is now
    $DBLIB->where("assets_id", $array['assets_id']);
    $DBLIB->where("assetsAssignments_deleted", 0);
    $jobs = array_map('intval', array_column($DBLIB->get("assetsAssignments", null, ["projects_id"]), 'projects_id'));
    JobTotals::refresh(...$jobs);
    $bCMS->auditLog("EDIT-ASSET", "assets", json_encode($array), $AUTH->data['users_userid'],null, $array['assets_id']);
    finish(true);
}

/** @OA\Post(
 *     path="/assets/editAsset.php", 
 *     summary="Edit an Asset", 
 *     description="Edits an asset's data  
Requires Instance Permission ASSETS:EDIT
", 
 *     operationId="editAsset", 
 *     tags={"assets"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *                 @OA\Property(
 *                     property="message", 
 *                     type="null", 
 *                     description="an empty array",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="default", 
 *         description="Error",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *                 @OA\Property(
 *                     property="error", 
 *                     type="array", 
 *                     description="An Array containing an error code and a message",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="formData",
 *         in="query",
 *         description="The data to update the asset with",
 *         required="true", 
 *         @OA\Schema(
 *             type="object", 
 *             @OA\Property(
 *                 property="assets_id", 
 *                 type="integer", 
 *                 description="The ID of the asset to update",
 *             ),
 *             @OA\Property(
 *                 property="assets_value", 
 *                 type="number", 
 *                 description="The value of the asset",
 *             ),
 *             @OA\Property(
 *                 property="assets_dayRate", 
 *                 type="number", 
 *                 description="The day rate of the asset",
 *             ),
 *             @OA\Property(
 *                 property="assets_weekRate", 
 *                 type="number", 
 *                 description="The week rate of the asset",
 *             ),
 *             @OA\Property(
 *                 property="assets_tag", 
 *                 type="string", 
 *                 description="The tag of the asset",
 *             ),
 *             @OA\Property(
 *                 property="assets_mass", 
 *                 type="number", 
 *                 description="The weight of the asset",
 *             ),
 *             @OA\Property(
 *                 property="assets_linkedTo", 
 *                 type="integer", 
 *                 description="The ID of the asset this asset is linked to",
 *             ),
 *             @OA\Property(
 *                 property="assetTypes_id", 
 *                 type="integer", 
 *                 description="The ID of the asset type",
 *             ),
 *             @OA\Property(
 *                 property="assets_notes", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="asset_definableFields_1", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="asset_definableFields_2", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="asset_definableFields_3", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="asset_definableFields_4", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="asset_definableFields_5", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="asset_definableFields_6", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="asset_definableFields_7", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="asset_definableFields_8", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="asset_definableFields_9", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="asset_definableFields_10", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *              @OA\Property(
 *                 property="assets_storageLocation", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *         ),
 *     ), 
 * )
 */