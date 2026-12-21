<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/Booking/AssetBarcodes.php';

if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:EDIT:ASSOCIATE_UNNASOCIATED_BARCODES_WITH_ASSETS")) die("Sorry - you can't access this page");

if (!is_numeric($_POST['barcodes_id'] ?? null)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$instanceId = $AUTH->data['instance']['instances_id'];

$DBLIB->join("assets", "assets.assets_id=assetsBarcodes.assets_id");
$DBLIB->where("assets.instances_id", $instanceId);
$DBLIB->where("assetsBarcodes.assetsBarcodes_id", $_POST['barcodes_id']);
$DBLIB->where("assetsBarcodes.assetsBarcodes_deleted", 0);
$barcode = $DBLIB->getone("assetsBarcodes", ["assetsBarcodes.assetsBarcodes_id", "assetsBarcodes.assets_id"]);
if (!$barcode) finish(false, ["code" => "NOT-FOUND", "message" => "Barcode not found"]);

if (isset($_POST['text']) or isset($_POST['type']) or array_key_exists('notes', $_POST)) {
    $value = trim((string) ($_POST['text'] ?? ''));
    $type = trim((string) ($_POST['type'] ?? ''));
    if ($value === '' or $type === '' or mb_strlen($value) > 500 or mb_strlen($type) > 500) finish(false, ["code" => "PARAM-ERROR", "message" => "Enter a code and a type"]);
    $usedBy = AssetBarcodes::usedBy($value, $instanceId, $barcode['assets_id'], $barcode['assetsBarcodes_id']);
    if ($usedBy) finish(false, ["code" => "BARCODE-NOT-UNIQUE", "message" => htmlspecialchars("This code is already used as " . $usedBy)]);
    $notes = trim((string) ($_POST['notes'] ?? ''));
    $DBLIB->where("assetsBarcodes_id", $barcode['assetsBarcodes_id']);
    $DBLIB->update("assetsBarcodes", ["assetsBarcodes_value" => $value, "assetsBarcodes_type" => $type, "assetsBarcodes_notes" => $notes === '' ? null : $notes]);
}
if (($_POST['main'] ?? null) == 1) AssetBarcodes::fixMain($barcode['assets_id'], $barcode['assetsBarcodes_id']);

$bCMS->auditLog("EDIT", "assetsBarcodes", json_encode(array_intersect_key($_POST, array_flip(["barcodes_id", "text", "type", "notes", "main"]))), $AUTH->data['users_userid'], null);
finish(true);


/** @OA\Post(
 *     path="/assets/barcodes/edit.php", 
 *     summary="Edit Barcode", 
 *     description="Change the value, type and notes of an asset's barcode (same uniqueness rules as assigning), and/or make it the main code of its asset with main=1  
Requires Instance Permission ASSETS:ASSET_BARCODES:EDIT:ASSOCIATE_UNNASOCIATED_BARCODES_WITH_ASSETS
", 
 *     operationId="editBarcode", 
 *     tags={"barcodes"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ),  
 *     @OA\Parameter(name="barcodes_id", in="query", description="The barcode to change", required="true", @OA\Schema(type="integer")),
 *     @OA\Parameter(name="text", in="query", description="The new value", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="type", in="query", description="The new type", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="notes", in="query", description="The new notes", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="main", in="query", description="1 to make this the main code", required="false", @OA\Schema(type="integer")),
 * )
 */
