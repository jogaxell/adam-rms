<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:MANUFACTURERS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$DBLIB->where("manufacturers_id", $_POST['manufacturers_id'] ?? 0);
$manufacturer = $DBLIB->getOne("manufacturers", ["manufacturers_id", "manufacturers_name", "instances_id"]);
if (!$manufacturer) finish(false, ["code" => "PARAM-ERROR", "message" => "Manufacturer not found"]);
if ($manufacturer['instances_id'] === null) {
    if (!$AUTH->serverPermissionCheck("ASSETS:EDIT:ANY_ASSET_TYPE")) finish(false, ["code" => "AUTH-ERROR", "message" => "Only server admins can delete shared manufacturers"]);
} elseif ($manufacturer['instances_id'] != $AUTH->data['instance']['instances_id']) finish(false, ["code" => "PARAM-ERROR", "message" => "Manufacturer not found"]);

// Deleting cascades to asset types, so even a deleted type keeps its manufacturer
$DBLIB->where("manufacturers_id", $manufacturer['manufacturers_id']);
if ($DBLIB->getValue("assetTypes", "count(*)") > 0) finish(false, ["code" => "IN-USE", "message" => "Asset types use this manufacturer, so it can't be deleted."]);

$DBLIB->where("manufacturers_id", $manufacturer['manufacturers_id']);
if (!$DBLIB->delete("manufacturers", 1)) finish(false);

$bCMS->auditLog("DELETE", "manufacturers", json_encode($manufacturer), $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/manufacturer/delete.php",
 *     summary="Delete Manufacturer",
 *     description="Delete a manufacturer no asset type uses. Requires Instance Permission ASSETS:MANUFACTURERS:EDIT; shared manufacturers also need the server permission ASSETS:EDIT:ANY_ASSET_TYPE",
 *     operationId="deleteManufacturer",
 *     tags={"manufacturers"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="manufacturers_id", in="query", description="Manufacturer ID", required="true", @OA\Schema(type="integer")),
 * )
 */
