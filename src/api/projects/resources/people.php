<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/people.common.php';
require_once __DIR__ . '/../../../common/libs/Booking/Crewmail.php';
require_once __DIR__ . '/../../../common/libs/Booking/Vacancies.php';
require_once __DIR__ . '/../../../common/libs/Booking/ResourcePeriods.php';

/*
 * Sets who fills a crew booking (fork): people[] are this business's people, up to the booking's number. Doesn't
 * change the price. Anyone booked elsewhere at an overlapping time comes back in "conflicts".
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT") or !isset($_POST['projectsResources_id'])) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$instanceId = $AUTH->data['instance']['instances_id'];

$DBLIB->where("projectsResources.instances_id", $instanceId);
$DBLIB->where("projectsResources.projectsResources_deleted", 0);
$DBLIB->where("projectsResources.projectsResources_id", $_POST['projectsResources_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->join("projects", "projectsResources.projects_id=projects.projects_id", "LEFT");
$DBLIB->join("resourceTypes", "projectsResources.resourceTypes_id=resourceTypes.resourceTypes_id", "LEFT");
$resource = $DBLIB->getOne("projectsResources", ["projectsResources.*", "resourceTypes.resourceTypes_kind", "resourceTypes.resourceTypes_name"]);
if (!$resource) finish(false, ["code" => "NOT-FOUND", "message" => "Resource not found"]);
if ($resource['resourceTypes_kind'] !== 'crew') finish(false, ["code" => "PARAM-ERROR", "message" => "Only crew can have people assigned"]);

$checked = resourcePeopleInput($_POST['people'] ?? [], (int) $resource['projectsResources_quantity'], $instanceId);
if (isset($checked['error'])) finish(false, ["code" => "PARAM-ERROR", "message" => $checked['error']]);

$DBLIB->startTransaction();
if (!resourcePeopleSave($resource['projectsResources_id'], $checked['people'])) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the people"]);
}
Vacancies::release((int) $resource['projects_id']);
$DBLIB->commit();
Crewmail::changed((int) $resource['projects_id']);
$bCMS->auditLog("EDIT-RESOURCE", "projectsResources", "People of " . ($resource['projectsResources_title'] ?: $resource['resourceTypes_name']) . ": " . json_encode($checked['people']), $AUTH->data['users_userid'], null, $resource['projects_id'], $resource['projectsResources_id']);

$conflicts = $resource['projectsResources_status'] === 'cancelled' ? [] : $bCMS->resourceConflicts($instanceId, $checked['people'], null, ResourcePeriods::times($resource), $resource['projectsResources_id']);
finish(true, null, ["people" => $checked['people'], "conflicts" => $conflicts]);

/** @OA\Post(
 *     path="/projects/resources/people.php",
 *     summary="Set Crew Booking People",
 *     description="Set who fills a crew booking, up to its number of people.
Requires Instance Permission PROJECTS:RESOURCES:EDIT
",
 *     operationId="setProjectResourcePeople",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projectsResources_id", in="query", description="Crew booking", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="people", in="query", description="users_userid of the people, up to the booking's number; empty clears", required="false", @OA\Schema(type="array", @OA\Items(type="number"))),
 * )
 */
