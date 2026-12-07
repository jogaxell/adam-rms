<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_TYPES:EDIT") or !isset($_POST['assetTypes_id'])) die("404");

// Only this business's own types - shared types belong to the whole server
$DBLIB->where("assetTypes_id", $_POST['assetTypes_id']);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assetTypes_deleted", 0);
$type = $DBLIB->getOne("assetTypes", ["assetTypes_id", "assetTypes_name"]);
if (!$type) finish(false, ["code" => "NOT-FOUND", "message" => "Asset type not found"]);

$DBLIB->where("assetTypes_id", $type['assetTypes_id']);
$DBLIB->where("assets_deleted", 0);
if ($DBLIB->getValue("assets", "COUNT(*)") > 0) finish(false, ["code" => "IN-USE", "message" => "This type still has assets. Delete or move them first."]);

$DBLIB->where("assetTypes_id", $type['assetTypes_id']);
if (!$DBLIB->update("assetTypes", ["assetTypes_deleted" => 1], 1)) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not delete the asset type"]);
$bCMS->auditLog("DELETE", "assetTypes", $type['assetTypes_id'] . " - " . $type['assetTypes_name'], $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/assets/deleteAssetType.php",
 *     summary="Delete Asset Type",
 *     description="Soft-deletes one of the business's own asset types, when no business has any (not deleted) assets of it
Requires Instance Permission ASSETS:ASSET_TYPES:EDIT
",
 *     operationId="deleteAssetType",
 *     tags={"assets"},
 *     @OA\Response(response="200", description="Success, or an error with code NOT-FOUND, IN-USE or UPDATE-FAIL"),
 *     @OA\Parameter(name="assetTypes_id", in="query", description="Asset Type ID", required="true", @OA\Schema(type="number")),
 * )
 */
