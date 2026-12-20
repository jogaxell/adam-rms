<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

/*
 * Removes a booking group (fork). What was in it - assets and free text lines - stays on the project, ungrouped.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS") or !isset($_POST['projectsBookingGroups_id'])) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$DBLIB->where("projectsBookingGroups.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsBookingGroups.projectsBookingGroups_deleted", 0);
$DBLIB->where("projectsBookingGroups.projectsBookingGroups_id", $_POST['projectsBookingGroups_id']);
$group = $DBLIB->getOne("projectsBookingGroups", ["projectsBookingGroups_id", "projects_id", "projectsBookingGroups_name"]);
if (!$group) finish(false, ["code" => "NOT-FOUND", "message" => "Group not found"]);

$DBLIB->startTransaction();
$DBLIB->where("projectsBookingGroups_id", $group['projectsBookingGroups_id']);
$ok = $DBLIB->update("projectsBookingGroups", ["projectsBookingGroups_deleted" => 1]);
$DBLIB->where("projectsBookingGroups_id", $group['projectsBookingGroups_id']);
$ok = $ok && $DBLIB->update("assetsAssignments", ["projectsBookingGroups_id" => null]) !== false;
$DBLIB->where("projectsBookingGroups_id", $group['projectsBookingGroups_id']);
$ok = $ok && $DBLIB->update("projectsFreeLines", ["projectsBookingGroups_id" => null]) !== false;
if (!$ok) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-ERROR", "message" => "Could not remove the group"]);
}
$DBLIB->commit();
$bCMS->auditLog("DELETE-BOOKING-GROUP", "projectsBookingGroups", $group['projectsBookingGroups_name'], $AUTH->data['users_userid'], null, $group['projects_id'], $group['projectsBookingGroups_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/bookingGroups/delete.php",
 *     summary="Delete Booking Group",
 *     description="Remove a booking group; its assets and free text lines stay on the project, ungrouped.
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS
",
 *     operationId="deleteBookingGroup",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projectsBookingGroups_id", in="query", description="Group ID", required="true", @OA\Schema(type="number")),
 * )
 */
