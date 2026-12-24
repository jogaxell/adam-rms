<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/Instances/Defaults.php';

/* Adds the standard asset statuses that the business has none of the same name of (v2) */
if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
try {
    $added = Defaults::addAssetStatuses((int) $AUTH->data['instance']['instances_id']);
} catch (Exception $e) {
    finish(false, ["code" => "SAVE-ERROR", "message" => $e->getMessage()]);
}
if ($added) $bCMS->auditLog("INSERT", "assetsAssignmentsStatus", "Standard asset statuses added: " . implode(", ", $added), $AUTH->data['users_userid']);
finish(true, null, ["added" => $added]);

/** @OA\Post(
 *     path="/instances/assetAssignmentStatus/addDefaults.php",
 *     summary="Add the standard asset statuses",
 *     description="Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT",
 *     operationId="addDefaultAssetStatuses",
 *     tags={"assetAssignmentStatus"},
 *     @OA\Response(response="200", description="added (names)"),
 * )
 */
