<?php
require_once __DIR__ . '/../apiHeadSecure.php';

// Names a type that can be booked instead of another when that one is short. "remove" = 1 takes it off the list again
if (!$AUTH->instancePermissionCheck("ASSETS:EDIT")) die("404");
$instanceId = $AUTH->data['instance']['instances_id'];
$assetTypesId = intval($_POST['assetTypes_id'] ?? 0);
$alternativeId = intval($_POST['alternativeAssetTypes_id'] ?? 0);
$remove = ($_POST['remove'] ?? '') === '1';
if ($assetTypesId < 1 or $alternativeId < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
if ($assetTypesId == $alternativeId) finish(false, ["code" => "PARAM-ERROR", "message" => "A type can't be its own alternative"]);

$types = [];
foreach ([$assetTypesId, $alternativeId] as $typeId) {
    $DBLIB->where("assetTypes.assetTypes_id", $typeId);
    $DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$instanceId]);
    $DBLIB->where("assetTypes.assetTypes_deleted", 0);
    $type = $DBLIB->getOne("assetTypes", ["assetTypes_id", "assetTypes_name"]);
    if (!$type) finish(false, ["code" => "PARAM-ERROR", "message" => "Asset type not found"]);
    $types[] = $type;
}

$DBLIB->where("assetTypes_id", $assetTypesId);
$DBLIB->where("alternativeAssetTypes_id", $alternativeId);
$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("assetTypesAlternatives_deleted", 0);
$existing = $DBLIB->getOne("assetTypesAlternatives", ["assetTypesAlternatives_id"]);
if ($remove === (bool) $existing) {
    if ($remove) {
        $DBLIB->where("assetTypesAlternatives_id", $existing['assetTypesAlternatives_id']);
        $saved = $DBLIB->update("assetTypesAlternatives", ["assetTypesAlternatives_deleted" => 1]);
    } else $saved = $DBLIB->insert("assetTypesAlternatives", ["instances_id" => $instanceId, "assetTypes_id" => $assetTypesId, "alternativeAssetTypes_id" => $alternativeId]);
    if (!$saved) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not save"]);
    $bCMS->auditLog($remove ? "UNLINK-TYPE" : "LINK-TYPE", "assetTypes", $types[1]['assetTypes_name'] . ($remove ? " is no longer" : " is") . " an alternative for " . $types[0]['assetTypes_name'], $AUTH->data['users_userid'], null, null, $assetTypesId);
}
finish(true);

/** @OA\Post(
 *     path="/assets/linkAlternative.php",
 *     summary="Alternative asset type",
 *     description="Names a type that can be booked instead of another when that one is short. Requires Instance Permission ASSETS:EDIT",
 *     operationId="linkAlternativeType",
 *     tags={"assets"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="assetTypes_id", in="query", description="The type that may be short", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="alternativeAssetTypes_id", in="query", description="The type that can stand in for it", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="remove", in="query", description="1 to take it off the list", required="false", @OA\Schema(type="number")),
 * )
 */
