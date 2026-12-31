<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/Instances/Defaults.php';

/* Adds the standard project statuses that the business has none of the same name of (v2) */
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_STATUSES:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
try {
    $added = Defaults::addProjectStatuses((int) $AUTH->data['instance']['instances_id']);
} catch (Exception $e) {
    finish(false, ["code" => "SAVE-ERROR", "message" => $e->getMessage()]);
}
if ($added) $bCMS->auditLog("INSERT", "projectsStatuses", "Standard project statuses added: " . implode(", ", $added), $AUTH->data['users_userid']);
finish(true, null, ["added" => $added]);

/** @OA\Post(
 *     path="/instances/projectStatus/addDefaults.php",
 *     summary="Add the standard project statuses",
 *     description="Requires Instance Permission PROJECTS:PROJECT_STATUSES:CREATE",
 *     operationId="addDefaultProjectStatuses",
 *     tags={"projectStatus"},
 *     @OA\Response(response="200", description="added (names)"),
 * )
 */
