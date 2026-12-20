<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

/*
 * Moves assets on a project into a booking group, or out of any (fork). Assets linked to one that moves go with it.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$ids = $_POST['assetsAssignments'] ?? [];
if (!is_array($ids) or count($ids) < 1 or count($ids) > 5000) finish(false, ["code" => "PARAM-ERROR", "message" => "Please select the assets to move"]);
$ids = array_values(array_unique(array_map('intval', $ids)));

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id'] ?? 0);
$project = $DBLIB->getOne("projects", ["projects_id"]);
if (!$project) finish(false, ["code" => "NOT-FOUND", "message" => "Project not found"]);

// Every assignment must be on this project
$DBLIB->where("projects_id", $project['projects_id']);
$DBLIB->where("assetsAssignments_deleted", 0);
$DBLIB->where("assetsAssignments_id", $ids, "IN");
if ((int) $DBLIB->getValue("assetsAssignments", "COUNT(*)") !== count($ids)) finish(false, ["code" => "PARAM-ERROR", "message" => "Some of those assets aren't on this project"]);

$groupId = null;
if (isset($_POST['projectsBookingGroups_id']) and $_POST['projectsBookingGroups_id'] !== '') {
    $DBLIB->where("projectsBookingGroups_id", $_POST['projectsBookingGroups_id']);
    $DBLIB->where("projects_id", $project['projects_id']);
    $DBLIB->where("projectsBookingGroups_deleted", 0);
    $group = $DBLIB->getOne("projectsBookingGroups", ["projectsBookingGroups_id"]);
    if (!$group) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose one of this project's groups"]);
    $groupId = (int) $group['projectsBookingGroups_id'];
}

$DBLIB->startTransaction();
$DBLIB->where("projects_id", $project['projects_id']);
$DBLIB->where("assetsAssignments_deleted", 0);
$placeholders = implode(",", array_fill(0, count($ids), "?"));
$DBLIB->where("(assetsAssignments_id IN (" . $placeholders . ") OR assetsAssignments_linkedTo IN (" . $placeholders . "))", array_merge($ids, $ids));
if ($DBLIB->update("assetsAssignments", ["projectsBookingGroups_id" => $groupId]) === false) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-ERROR", "message" => "Could not move the assets"]);
}
$moved = $DBLIB->count;
$DBLIB->commit();
$bCMS->auditLog("SET-BOOKING-GROUP", "assetsAssignments", json_encode(["group" => $groupId, "assignments" => $ids]), $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true, null, ["moved" => $moved]);

/** @OA\Post(
 *     path="/projects/assets/setGroup.php",
 *     summary="Set Assets' Booking Group",
 *     description="Move assets on a project into a booking group, or out of any (empty projectsBookingGroups_id). Linked assets go with them.
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS
",
 *     operationId="setAssetsBookingGroup",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projects_id", in="query", description="Project ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="assetsAssignments", in="query", description="Assignment IDs", required="true", @OA\Schema(type="array", @OA\Items(type="number"))),
 *     @OA\Parameter(name="projectsBookingGroups_id", in="query", description="Group (empty for none)", required="false", @OA\Schema(type="number")),
 * )
 */
