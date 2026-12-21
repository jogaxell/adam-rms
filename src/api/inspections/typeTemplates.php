<?php
require_once __DIR__ . '/common.php';

/* Which of the business's inspections an asset type needs */
if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_TYPES:EDIT") and !$AUTH->instancePermissionCheck("INSPECTIONS:TEMPLATES:EDIT")) die("404");
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$typeId = (int) ($_POST['assetTypes_id'] ?? 0);
if (!$DBLIB->rawQueryOne("SELECT assetTypes_id FROM assetTypes WHERE assetTypes_id = ? AND assetTypes_deleted = 0 AND (instances_id IS NULL OR instances_id = ?)", [$typeId, $instanceId])) inspectionFail("Asset type not found");
try {
    Inspections::setTypeTemplates($typeId, array_filter((array) ($_POST['templates'] ?? []), 'is_numeric'), $instanceId);
} catch (BookingException $error) {
    inspectionFail($error->getMessage());
}
$bCMS->auditLog("EDIT-INSPECTION-TYPES", "assetTypes", implode(",", (array) ($_POST['templates'] ?? [])), $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/inspections/typeTemplates.php",
 *     summary="Set the inspections an asset type needs",
 *     description="Replaces the business's templates for the type. Requires Instance Permission ASSETS:ASSET_TYPES:EDIT or INSPECTIONS:TEMPLATES:EDIT",
 *     operationId="setTypeInspections",
 *     tags={"inspections"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="assetTypes_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="templates[]", in="query", description="Template ids; none to need no inspection", required="false", @OA\Schema(type="array", @OA\Items(type="number"))),
 * )
 */
