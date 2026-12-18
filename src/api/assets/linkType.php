<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:EDIT")) die("404");

// Links an asset to a number of a by-quantity asset type: whenever the asset is booked, that many of the type are
// booked with it as unpicked placeholders. A quantity of 0 removes the link.
$assetsId = intval($_POST['assets_id'] ?? 0);
$assetTypesId = intval($_POST['assetTypes_id'] ?? 0);
$quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0, "max_range" => 100]]);
if ($assetsId < 1 or $assetTypesId < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
if ($quantity === false) finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter a quantity between 0 and 100"]);

$DBLIB->where("assets.assets_id", $assetsId);
$DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assets.assets_deleted", 0);
$DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
$asset = $DBLIB->getOne("assets", ["assets.assets_id", "assets.assets_tag", "assets.assetTypes_id", "assetTypes.assetTypes_quantityBooking"]);
if (!$asset) finish(false, ["code" => "PARAM-ERROR", "message" => "Asset not found"]);
// A by-quantity asset is never booked on its own, so a link on it would do nothing - its type is linked instead (linkTypeToType.php)
if ($asset['assetTypes_quantityBooking'] == 1 and $quantity > 0) finish(false, ["code" => "PARAM-ERROR", "message" => "This asset is booked by quantity - link its type instead"]);

$DBLIB->where("assetTypes.assetTypes_id", $assetTypesId);
$DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$AUTH->data['instance']['instances_id']]);
$DBLIB->where("assetTypes.assetTypes_deleted", 0);
$assetType = $DBLIB->getOne("assetTypes", ["assetTypes_id", "assetTypes_name", "assetTypes_quantityBooking"]);
if (!$assetType) finish(false, ["code" => "PARAM-ERROR", "message" => "Asset type not found"]);
if ($assetType['assetTypes_quantityBooking'] != 1) finish(false, ["code" => "PARAM-ERROR", "message" => $assetType['assetTypes_name'] . " isn't booked by quantity - link one of its assets instead"]);
if ($asset['assetTypes_id'] == $assetType['assetTypes_id']) finish(false, ["code" => "PARAM-ERROR", "message" => "An asset can't come with its own type"]);

$DBLIB->where("assetsLinkedTypes.assets_id", $asset['assets_id']);
$DBLIB->where("assetsLinkedTypes.assetTypes_id", $assetType['assetTypes_id']);
$DBLIB->where("assetsLinkedTypes.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assetsLinkedTypes.assetsLinkedTypes_deleted", 0);
$existing = $DBLIB->getOne("assetsLinkedTypes", ["assetsLinkedTypes_id", "assetsLinkedTypes_quantity"]);

$tag = $bCMS->aTag($asset['assets_tag']);
if ($quantity == 0) {
    if (!$existing) finish(true, null, ["assetsLinkedTypes_id" => null]);
    $DBLIB->where("assetsLinkedTypes_id", $existing['assetsLinkedTypes_id']);
    if (!$DBLIB->update("assetsLinkedTypes", ["assetsLinkedTypes_deleted" => 1])) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not remove the link"]);
    $bCMS->auditLog("UNLINK-TYPE", "assets", $tag . " no longer comes with " . $assetType['assetTypes_name'], $AUTH->data['users_userid'], null, null, $asset['assets_id']);
    finish(true, null, ["assetsLinkedTypes_id" => null]);
}
if ($existing) {
    $DBLIB->where("assetsLinkedTypes_id", $existing['assetsLinkedTypes_id']);
    if (!$DBLIB->update("assetsLinkedTypes", ["assetsLinkedTypes_quantity" => $quantity])) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not update the link"]);
    $linkId = $existing['assetsLinkedTypes_id'];
} else {
    $linkId = $DBLIB->insert("assetsLinkedTypes", [
        "instances_id" => $AUTH->data['instance']['instances_id'],
        "assets_id" => $asset['assets_id'],
        "assetTypes_id" => $assetType['assetTypes_id'],
        "assetsLinkedTypes_quantity" => $quantity
    ]);
    if (!$linkId) finish(false, ["code" => "INSERT-FAIL", "message" => "Could not link the type"]);
}
$bCMS->auditLog("LINK-TYPE", "assets", $tag . " comes with " . $quantity . "× " . $assetType['assetTypes_name'], $AUTH->data['users_userid'], null, null, $asset['assets_id']);
finish(true, null, ["assetsLinkedTypes_id" => $linkId]);

/** @OA\Post(
 *     path="/assets/linkType.php",
 *     summary="Link a by-quantity type to an asset",
 *     description="Makes an asset come with a number of a type booked by quantity: whenever the asset is booked on a project, that many of the type are booked with it. A quantity of 0 removes the link.
Requires Instance Permission ASSETS:EDIT
",
 *     operationId="linkTypeToAsset",
 *     tags={"assets"},
 *     @OA\Response(response="200", description="Success: assetsLinkedTypes_id (null once removed)"),
 *     @OA\Parameter(name="assets_id", in="query", description="The asset the type comes with", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="assetTypes_id", in="query", description="A type booked by quantity", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="quantity", in="query", description="How many (0-100, 0 removes the link)", required="true", @OA\Schema(type="number")),
 * )
 */
