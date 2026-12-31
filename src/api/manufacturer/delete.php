<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:MANUFACTURERS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$instanceId = (int) $AUTH->data['instance']['instances_id'];
// A server admin may delete a shared manufacturer for every business; anyone else only removes it from their own
$everyBusiness = !empty($_POST['everyBusiness']);
if ($everyBusiness) {
    if (!$AUTH->serverPermissionCheck("ASSETS:EDIT:ANY_ASSET_TYPE")) finish(false, ["code" => "AUTH-ERROR", "message" => "Only server admins can delete shared manufacturers"]);
    $DBLIB->where("manufacturers_id", $_POST['manufacturers_id'] ?? 0);
    $DBLIB->where("(instances_id IS NULL OR instances_id = ?)", [$instanceId]);
    $manufacturer = $DBLIB->getOne("manufacturers");
} else $manufacturer = SharedLists::find("manufacturers", $instanceId, $_POST['manufacturers_id'] ?? 0);
if (!$manufacturer) finish(false, ["code" => "PARAM-ERROR", "message" => "Manufacturer not found"]);
$id = (int) $manufacturer['manufacturers_id'];
$inUse = ["code" => "IN-USE", "message" => "Asset types use this manufacturer, so it can't be deleted."];

if ($manufacturer['instances_id'] === null and !$everyBusiness) {
    if (SharedLists::usedBy("manufacturers", $id, $instanceId)) finish(false, $inUse);
    if (!SharedLists::hide("manufacturers", $id, $instanceId)) finish(false);
} else {
    // Deleting cascades to asset types, so even a deleted type keeps its manufacturer
    // (but a business's copy of a shared one gives its deleted types back to that one first)
    $DBLIB->where("manufacturers_id", $id);
    if ($manufacturer['instances_id'] !== null and SharedLists::originalOf("manufacturers", $instanceId, $id) !== null) $DBLIB->where("assetTypes_deleted", 0);
    if ($DBLIB->getValue("assetTypes", "count(*)") > 0) finish(false, $inUse);

    if ($manufacturer['instances_id'] !== null) SharedLists::beforeDelete("manufacturers", $instanceId, $id);
    $DBLIB->where("manufacturers_id", $id);
    if (!$DBLIB->delete("manufacturers", 1)) finish(false);
    if ($manufacturer['instances_id'] === null) SharedLists::forget("manufacturers", $id);
}

$bCMS->auditLog("DELETE", "manufacturers", json_encode($manufacturer), $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/manufacturer/delete.php",
 *     summary="Delete Manufacturer",
 *     description="Delete a manufacturer no asset type uses. Requires Instance Permission ASSETS:MANUFACTURERS:EDIT; a shared manufacturer is only removed from your business, unless everyBusiness is set (needs the server permission ASSETS:EDIT:ANY_ASSET_TYPE)",
 *     operationId="deleteManufacturer",
 *     tags={"manufacturers"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="manufacturers_id", in="query", description="Manufacturer ID", required="true", @OA\Schema(type="integer")),
 * )
 */
