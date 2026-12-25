<?php
require_once __DIR__ . '/common.php';

/* Whether a sub-job's crew and vehicle bookings can use the main job's periods */
if (!$AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$project = crewmailProject();
$on = ($_POST['use'] ?? '') == '1';
$DBLIB->where("projects_id", $project['projects_id']);
$DBLIB->where("projects_parent_project_id IS NOT NULL");
if (!$DBLIB->getValue("projects", "projects_id")) crewmailFail("Only a sub-job has a main job");
$DBLIB->where("projects_id", $project['projects_id']);
if (!$DBLIB->update("projects", ["projects_useParentPeriods" => $on ? 1 : 0])) crewmailFail("Could not save");
$bCMS->auditLog("EDIT-PERIODS", "projects", ($on ? "Uses" : "No longer uses") . " the main job's periods", $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/crewmail/useParentPeriods.php",
 *     summary="Let a sub-job use its main job's periods",
 *     description="Requires Instance Permission PROJECTS:RESOURCES:EDIT",
 *     operationId="crewmailUseParentPeriods",
 *     tags={"crewmail"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="use", in="query", description="1 or 0", required="true", @OA\Schema(type="number")),
 * )
 */
