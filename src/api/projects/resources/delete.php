<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/Booking/JobTotals.php';
require_once __DIR__ . '/../../../common/libs/Booking/Crewmail.php';
require_once __DIR__ . '/../../../common/libs/Booking/Vacancies.php';

/*
 * Removes a resource from a project (fork). A crew booking's price leaves the project's staff total.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT") or !isset($_POST['projectsResources_id'])) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$DBLIB->where("projectsResources.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsResources.projectsResources_deleted", 0);
$DBLIB->where("projectsResources.projectsResources_id", $_POST['projectsResources_id']);
$DBLIB->join("resourceTypes", "projectsResources.resourceTypes_id=resourceTypes.resourceTypes_id", "LEFT");
$resource = $DBLIB->getOne("projectsResources", ["projectsResources.*", "resourceTypes.resourceTypes_name", "resourceTypes.resourceTypes_kind"]);
if (!$resource) finish(false, ["code" => "NOT-FOUND", "message" => "Resource not found"]);

if ($resource['resourceTypes_kind'] === 'vehicle' and !$AUTH->data['instance']['modules']['vehicles']) finish(false, ["code" => "MODULE-OFF", "message" => "Vehicles are switched off"]);

$DBLIB->startTransaction();
$DBLIB->where("projectsResources_id", $resource['projectsResources_id']);
if (!$DBLIB->update("projectsResources", ["projectsResources_deleted" => 1])) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-ERROR", "message" => "Could not remove the resource"]);
}
JobTotals::refresh((int) $resource['projects_id']);
if (in_array($resource['resourceTypes_kind'], ['crew', 'vehicle'], true)) Crewmail::changed((int) $resource['projects_id']);
Vacancies::release((int) $resource['projects_id']);
$DBLIB->commit();
$bCMS->auditLog("DELETE-RESOURCE", "projectsResources", "Removed " . ($resource['projectsResources_title'] ?: $resource['resourceTypes_name']), $AUTH->data['users_userid'], null, $resource['projects_id'], $resource['projectsResources_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/resources/delete.php",
 *     summary="Delete Project Resource",
 *     description="Remove a resource from a project.
Requires Instance Permission PROJECTS:RESOURCES:EDIT
",
 *     operationId="deleteProjectResource",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projectsResources_id", in="query", description="Resource ID", required="true", @OA\Schema(type="number")),
 * )
 */
