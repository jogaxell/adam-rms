<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/Booking/AssetBarcodes.php';

if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:EDIT:ASSOCIATE_UNNASOCIATED_BARCODES_WITH_ASSETS")) die("Sorry - you can't access this page");

if (!isset($_POST['id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$instanceId = $AUTH->data['instance']['instances_id'];
$value = trim((string) ($_POST['text'] ?? ''));
$type = trim((string) ($_POST['type'] ?? ''));
if ($value === '' or $type === '' or mb_strlen($value) > 500 or mb_strlen($type) > 500) finish(false, ["code" => "PARAM-ERROR", "message" => "Enter a code and a type"]);

$DBLIB->where("assets.instances_id", $instanceId);
$DBLIB->where("assets.assets_id", $_POST['id']);
$asset = $DBLIB->getone("assets", ["assets_id", "assetTypes_id"]);
if (!$asset) finish(false, ["message" => "Asset not found"]);

$usedBy = AssetBarcodes::usedBy($value, $instanceId, $asset['assets_id']);
if ($usedBy) finish(false, ["code" => "BARCODE-NOT-UNIQUE", "message" => htmlspecialchars("This code is already used as " . $usedBy)]);

$barcodeId = $DBLIB->insert("assetsBarcodes", [
    "assetsBarcodes_value" => $value,
    "assetsBarcodes_type" => $type,
    "assetsBarcodes_notes" => isset($_POST['notes']) && trim($_POST['notes']) !== '' ? trim($_POST['notes']) : null,
    "users_userid" => $AUTH->data['users_userid'],
    "assetsBarcodes_added" => date("Y-m-d H:i:s"),
    "assets_id" => $asset['assets_id']
]);
if (!$barcodeId) finish(false, ["message" => "Barcode insert error"]);
AssetBarcodes::fixMain($asset['assets_id']);
$asset['barcodeId'] = $barcodeId;

$bCMS->auditLog("ASSOCIATE", "assetsBarcodes", $barcodeId . " set to " . $asset['assets_id'], $AUTH->data['users_userid'], null);
finish(true, null, $asset);


/** @OA\Post(
 *     path="/assets/barcodes/assign.php", 
 *     summary="Assign Barcode", 
 *     description="Add a barcode to an asset. The value must not be used by another asset code, a location code or another asset's tag in the business. The first code of an asset becomes its main code.  
Requires Instance Permission ASSETS:ASSET_BARCODES:EDIT:ASSOCIATE_UNNASOCIATED_BARCODES_WITH_ASSETS
", 
 *     operationId="assignBarcode", 
 *     tags={"barcodes"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ),  
 *     @OA\Parameter(name="id", in="query", description="The id of the Asset to assign a barcode to", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="text", in="query", description="The value of the barcode", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="type", in="query", description="The Barcode type", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="notes", in="query", description="Notes", required="false", @OA\Schema(type="string")),
 * )
 */
