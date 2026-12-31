<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/Instances/Defaults.php';

/* Adds the standard project types that the business has none of the same name of (v2) */
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_TYPES:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
try {
    $added = Defaults::addProjectTypes((int) $AUTH->data['instance']['instances_id']);
} catch (Exception $e) {
    finish(false, ["code" => "SAVE-ERROR", "message" => $e->getMessage()]);
}
if ($added) $bCMS->auditLog("INSERT", "projectsTypes", "Standard project types added: " . implode(", ", $added), $AUTH->data['users_userid']);
finish(true, null, ["added" => $added]);

/** @OA\Post(
 *     path="/instances/projectTypes/addDefaults.php",
 *     summary="Add the standard project types",
 *     description="Requires Instance Permission PROJECTS:PROJECT_TYPES:CREATE",
 *     operationId="addDefaultProjectTypes",
 *     tags={"projectTypes"},
 *     @OA\Response(response="200", description="added (names)"),
 * )
 */
