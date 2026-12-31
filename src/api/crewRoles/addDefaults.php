<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Instances/Defaults.php';

/* Adds the standard crew roles that the business has none of the same name of (v2) */
if (!$AUTH->instancePermissionCheck("BUSINESS:CREW_ROLES:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
try {
    $added = Defaults::addCrewRoles((int) $AUTH->data['instance']['instances_id']);
} catch (Exception $e) {
    finish(false, ["code" => "SAVE-ERROR", "message" => $e->getMessage()]);
}
if ($added) $bCMS->auditLog("INSERT", "crewRoles", "Standard crew roles added: " . implode(", ", $added), $AUTH->data['users_userid']);
finish(true, null, ["added" => $added]);

/** @OA\Post(
 *     path="/crewRoles/addDefaults.php",
 *     summary="Add the standard crew roles",
 *     description="Requires Instance Permission BUSINESS:CREW_ROLES:EDIT",
 *     operationId="addDefaultCrewRoles",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="added (names)"),
 * )
 */
