<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/Booking/JobTotals.php';
require_once __DIR__ . '/../../../common/libs/Booking/Crewmail.php';
require_once __DIR__ . '/../../../common/libs/Booking/Vacancies.php';
require_once __DIR__ . '/../../../common/libs/Booking/ResourcePeriods.php';

/*
 * Changes only the status of one or more bookings (v2): planned, confirmed or cancelled. Nothing else about them
 * changes. A booking that counts again may clash with another one; those come back as "conflicts".
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$instanceId = $AUTH->data['instance']['instances_id'];
$status = (string) ($_POST['status'] ?? '');
if (!in_array($status, ['planned', 'confirmed', 'cancelled'], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose a status"]);
$ids = $_POST['projectsResources_id'] ?? '';
if (!is_array($ids)) $ids = explode(",", (string) $ids);
$ids = array_values(array_unique(array_filter(array_map('intval', array_filter($ids, 'is_scalar')), fn($id) => $id > 0)));
if (!$ids or count($ids) > 500) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose bookings"]);

$DBLIB->where("projectsResources.instances_id", $instanceId);
$DBLIB->where("projectsResources.projectsResources_deleted", 0);
$DBLIB->where("projectsResources.projectsResources_id", $ids, "IN");
$DBLIB->where("projects.instances_id", $instanceId);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->join("projects", "projectsResources.projects_id=projects.projects_id", "LEFT");
$DBLIB->join("resourceTypes", "projectsResources.resourceTypes_id=resourceTypes.resourceTypes_id", "LEFT");
$resources = $DBLIB->get("projectsResources", null, ["projectsResources.*", "resourceTypes.resourceTypes_kind", "resourceTypes.resourceTypes_name"]);
if (count($resources) !== count($ids)) finish(false, ["code" => "NOT-FOUND", "message" => "Booking not found"]);
// Vehicles module off: stored vehicle bookings stay as they are
if (!$AUTH->data['instance']['modules']['vehicles'] and in_array('vehicle', array_column($resources, 'resourceTypes_kind'), true)) finish(false, ["code" => "MODULE-OFF", "message" => "Vehicles are switched off"]);

$changed = array_values(array_filter($resources, fn($resource) => $resource['projectsResources_status'] !== $status));
$conflicts = [];
if ($changed) {
    $DBLIB->startTransaction();
    $DBLIB->where("projectsResources_id", array_column($changed, 'projectsResources_id'), "IN");
    if (!$DBLIB->update("projectsResources", ["projectsResources_status" => $status])) {
        $DBLIB->rollback();
        finish(false, ["code" => "SAVE-ERROR", "message" => "Could not change the status"]);
    }
    foreach (array_unique(array_column($changed, 'projects_id')) as $projectId) {
        JobTotals::refresh((int) $projectId);
        Crewmail::changed((int) $projectId);
        Vacancies::release((int) $projectId);
    }
    $DBLIB->commit();
    $people = $bCMS->resourcePeople(array_column($changed, 'projectsResources_id'));
    foreach ($changed as $resource) {
        $bCMS->auditLog("EDIT-RESOURCE", "projectsResources", "Status of " . ($resource['projectsResources_title'] ?: $resource['resourceTypes_name']) . ": " . $status, $AUTH->data['users_userid'], null, $resource['projects_id'], $resource['projectsResources_id']);
        // Only what was cancelled and counts again can newly clash
        if ($resource['projectsResources_status'] !== 'cancelled') continue;
        array_push($conflicts, ...$bCMS->resourceConflicts($instanceId, array_column($people[$resource['projectsResources_id']] ?? [], 'key'), $resource['vehicles_id'], ResourcePeriods::times($resource), $resource['projectsResources_id']));
    }
}
finish(true, null, ["changed" => count($changed), "conflicts" => $conflicts]);

/** @OA\Post(
 *     path="/projects/resources/status.php",
 *     summary="Set Booking Status",
 *     description="Set the status of one or more bookings.
Requires Instance Permission PROJECTS:RESOURCES:EDIT
",
 *     operationId="setProjectResourceStatus",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projectsResources_id", in="query", description="One booking, or several separated by commas", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="status", in="query", description="planned, confirmed or cancelled", required="true", @OA\Schema(type="string")),
 * )
 */
