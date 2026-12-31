<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Auth/instanceActions.php';
require_once __DIR__ . '/../../common/libs/Auth/DefaultRoles.php';

/* Adds the server's standard roles (Project manager, Warehouse ...) that the business has no role of the same name for (v2) */
if (!$AUTH->instancePermissionCheck("BUSINESS:ROLES_AND_PERMISSIONS:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
try {
    $added = DefaultRoles::addTo((int) $AUTH->data['instance']['instances_id'], $instanceActions);
} catch (Exception $e) {
    finish(false, ["code" => "SAVE-ERROR", "message" => $e->getMessage()]);
}
if ($added) $bCMS->auditLog("INSERT", "instancePositions", "Standard roles added: " . implode(", ", array_keys($added)), $AUTH->data['users_userid'], null, $AUTH->data['instance']['instances_id']);
finish(true, null, ["added" => array_keys($added)]);

/** @OA\Post(
 *     path="/permissions/addDefaultRoles.php",
 *     summary="Add the standard roles",
 *     description="Requires Instance Permission BUSINESS:ROLES_AND_PERMISSIONS:CREATE",
 *     operationId="addDefaultRoles",
 *     tags={"permissions"},
 *     @OA\Response(response="200", description="added (names)"),
 * )
 */
