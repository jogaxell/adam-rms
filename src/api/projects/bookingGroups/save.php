<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

/*
 * Adds a booking group to a project's material list, or renames one when projectsBookingGroups_id is given (fork).
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id'] ?? 0);
$project = $DBLIB->getOne("projects", ["projects_id"]);
if (!$project) finish(false, ["code" => "NOT-FOUND", "message" => "Project not found"]);

$name = trim((string) ($_POST['projectsBookingGroups_name'] ?? ''));
if ($name === '' or mb_strlen($name) > 100) finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the group a name (up to 100 characters)"]);

if (isset($_POST['projectsBookingGroups_id']) and $_POST['projectsBookingGroups_id'] !== '') {
    $DBLIB->where("projectsBookingGroups_id", $_POST['projectsBookingGroups_id']);
    $DBLIB->where("projects_id", $project['projects_id']);
    $DBLIB->where("projectsBookingGroups_deleted", 0);
    $group = $DBLIB->getOne("projectsBookingGroups", ["projectsBookingGroups_id"]);
    if (!$group) finish(false, ["code" => "NOT-FOUND", "message" => "Group not found"]);
    $DBLIB->where("projectsBookingGroups_id", $group['projectsBookingGroups_id']);
    if (!$DBLIB->update("projectsBookingGroups", ["projectsBookingGroups_name" => $name])) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the group"]);
    $id = (int) $group['projectsBookingGroups_id'];
} else {
    $DBLIB->where("projects_id", $project['projects_id']);
    $rank = (int) $DBLIB->getValue("projectsBookingGroups", "COALESCE(MAX(projectsBookingGroups_rank), -1)") + 1;
    $id = $DBLIB->insert("projectsBookingGroups", ["projects_id" => $project['projects_id'], "instances_id" => $AUTH->data['instance']['instances_id'], "projectsBookingGroups_name" => $name, "projectsBookingGroups_rank" => $rank]);
    if (!$id) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the group"]);
}
$bCMS->auditLog("SAVE-BOOKING-GROUP", "projectsBookingGroups", $name, $AUTH->data['users_userid'], null, $project['projects_id'], $id);
finish(true, null, ["projectsBookingGroups_id" => (int) $id]);

/** @OA\Post(
 *     path="/projects/bookingGroups/save.php",
 *     summary="Save Booking Group",
 *     description="Add a booking group to a project, or rename one when projectsBookingGroups_id is given.
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS
",
 *     operationId="saveBookingGroup",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projects_id", in="query", description="Project ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsBookingGroups_id", in="query", description="Group to rename", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsBookingGroups_name", in="query", description="Name", required="true", @OA\Schema(type="string")),
 * )
 */
