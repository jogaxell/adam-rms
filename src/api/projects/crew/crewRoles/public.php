<?php
require_once __DIR__ . '/../../../apiHeadSecure.php';
require_once __DIR__ . '/../../../../common/libs/Booking/Vacancies.php';

// Shows open crew places on the public site, or hides them there: a crew booking's (projectsResources_id) or a vacancy's (projectsVacantRoles_id)
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT:CREW_RECRUITMENT")) die("404");
$public = (int) (is_scalar($_POST['public'] ?? null) ? $_POST['public'] : 0) === 1;
$resourceId = (int) (is_scalar($_POST['projectsResources_id'] ?? null) ? $_POST['projectsResources_id'] : 0);
$vacancyId = (int) (is_scalar($_POST['projectsVacantRoles_id'] ?? null) ? $_POST['projectsVacantRoles_id'] : 0);
if (!$resourceId and !$vacancyId) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
if ($public and !Vacancies::publicSiteOn($AUTH->data['instance'])) finish(false, ["code" => "PUBLIC-SITE-OFF", "message" => "The public site does not show crew places"]);

$instanceId = $AUTH->data['instance']['instances_id'];
if ($resourceId) {
    $found = $DBLIB->rawQueryOne("SELECT projects.projects_id FROM projectsResources INNER JOIN projects ON projects.projects_id = projectsResources.projects_id
        WHERE projectsResources_id = ? AND projects.instances_id = ? AND projects_deleted = 0", [$resourceId, $instanceId]);
    if (!$found) finish(false, ["code" => "PARAM-ERROR", "message" => "Crew booking not found"]);
    $error = Vacancies::setPublic((int) $found['projects_id'], $resourceId, $public);
    if ($error) finish(false, ["message" => $error]);
} else {
    $found = $DBLIB->rawQueryOne("SELECT projects.projects_id, projectsVacantRoles_visibleToGroups FROM projectsVacantRoles INNER JOIN projects ON projects.projects_id = projectsVacantRoles.projects_id
        WHERE projectsVacantRoles_id = ? AND projectsVacantRoles_deleted = 0 AND projects.instances_id = ? AND projects_deleted = 0", [$vacancyId, $instanceId]);
    if (!$found) finish(false, ["code" => "PARAM-ERROR", "message" => "Vacancy not found"]);
    if ($public and $found['projectsVacantRoles_visibleToGroups'] !== null) finish(false, ["message" => "The vacancy is limited to some roles"]);
    $DBLIB->where("projectsVacantRoles_id", $vacancyId);
    if (!$DBLIB->update("projectsVacantRoles", ["projectsVacantRoles_showPublic" => $public ? 1 : 0])) finish(false);
}
$bCMS->auditLog("UPDATE", "projectsVacantRoles", json_encode(["public" => $public, "projectsResources_id" => $resourceId ?: null, "projectsVacantRoles_id" => $vacancyId ?: null]), $AUTH->data['users_userid'], null, $found['projects_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/crew/crewRoles/public.php", 
 *     summary="Show Open Crew Places On The Public Site", 
 *     description="Shows a crew booking's open places or a vacancy on the public site, or hides them there  
Requires Instance Permission PROJECTS:PROJECT_CREW:EDIT:CREW_RECRUITMENT
", 
 *     operationId="publicVacantRole", 
 *     tags={"recruitment"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="404", 
 *         description="Permission Error",
 *     ), 
 *     @OA\Parameter(
 *         name="projectsResources_id",
 *         in="query",
 *         description="Crew booking ID",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projectsVacantRoles_id",
 *         in="query",
 *         description="Vacant Role ID, instead of a crew booking",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="public",
 *         in="query",
 *         description="1 to show it, 0 to hide it",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */
