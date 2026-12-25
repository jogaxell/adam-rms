<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/BookingAvailability.php';
require_once __DIR__ . '/../../common/libs/bCMS/jobNumbers.php';
require_once __DIR__ . '/../../common/libs/Booking/JobMaterialEditor.php';
require_once __DIR__ . '/../../common/libs/Booking/Crewmail.php';
require_once __DIR__ . '/../../common/libs/bCMS/projectStatusHistory.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:CREATE") or !isset($_POST['projects_name'])) die("404");
if (!$bCMS->instanceHasProjectCapacity($AUTH->data['instance']['instances_id'])) finish(false, ["code" => "PROJECT-LIMIT-REACHED", "message" => $bCMS->instanceLimitReachedMessage($AUTH->data['instance']['instances_id'], "project")]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsStatuses_deleted", 0);
$DBLIB->orderBy("projectsStatuses_rank", "ASC");
$firstStatus = $DBLIB->getOne("projectsStatuses", ["projectsStatuses_id", "projectsStatuses_stockEffect"]);

//The project type, parent project and manager must all be in this business
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsTypes_deleted", 0);
$DBLIB->where("projectsTypes_id", $_POST['projectsType_id']);
if (!$DBLIB->getOne("projectsTypes", ["projectsTypes_id"])) finish(false, ["code" => "PARAM-ERROR", "message" => "Project type not found"]);
if (isset($_POST['projects_parent_project_id']) and $_POST['projects_parent_project_id'] !== "") {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_deleted", 0);
    $DBLIB->where("projects_id", $_POST['projects_parent_project_id']);
    $parentProject = $DBLIB->getOne("projects", ["projects_id", "projects_manager", "projects_number"]);
    if (!$parentProject) finish(false, ["code" => "PARAM-ERROR", "message" => "Parent project not found"]);
}
if (!$bCMS->userIsInInstance($_POST['projects_manager'], $AUTH->data['instance']['instances_id'])) {
    // Sub-projects created from the project page take the parent's manager, who may since have left the business: they're managed by whoever creates them instead
    if (isset($parentProject) and $parentProject['projects_manager'] == $_POST['projects_manager']) $_POST['projects_manager'] = $AUTH->data['users_userid'];
    else finish(false, ["code" => "PARAM-ERROR", "message" => "Project manager not found"]);
}
// Optional client and venue, e.g. created on the spot from the New Project form (#715)
$clientId = null;
if (isset($_POST['clients_id']) and $_POST['clients_id'] !== "" and $AUTH->instancePermissionCheck("PROJECTS:EDIT:CLIENT")) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("clients_deleted", 0);
    $DBLIB->where("clients_id", $_POST['clients_id']);
    $clientId = $DBLIB->getValue("clients", "clients_id");
    if (!$clientId) finish(false, ["code" => "PARAM-ERROR", "message" => "Client not found"]);
}
$locationId = null;
if (isset($_POST['locations_id']) and $_POST['locations_id'] !== "" and $AUTH->instancePermissionCheck("PROJECTS:EDIT:ADDRESS")) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("locations_id", $_POST['locations_id']);
    $locationId = $DBLIB->getValue("locations", "locations_id");
    if (!$locationId) finish(false, ["code" => "PARAM-ERROR", "message" => "Venue not found"]);
}
$hasProjectDates = isset($_POST['projects_dates_use_start']) && isset($_POST['projects_dates_use_end']);
// Custom job number (fork): optional, needs its own permission; empty takes the automatic number
$jobNumber = ["number" => null];
if (isset($_POST['projects_number']) and trim((string) $_POST['projects_number']) !== '') {
    if (!$AUTH->instancePermissionCheck("PROJECTS:EDIT:JOB_NUMBER")) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't set job numbers"]);
    $jobNumber = $bCMS->validateJobNumber($_POST['projects_number'], $AUTH->data['instance']['instances_id']);
    if (isset($jobNumber['error'])) finish(false, ["code" => "PARAM-ERROR", "message" => $jobNumber['error']]);
}

// The automatic number (fork) is taken now, not when the form showed it, so two people creating at once don't clash
$DBLIB->startTransaction(); // Rolled back by MysqliDb's shutdown handler if anything below finishes early
$automaticNumber = $jobNumber['number'] === null ? JobNumbers::reserve($AUTH->data['instance'], $parentProject ?? null) : null;
$project = $DBLIB->insert("projects", [
    "projects_number" => $automaticNumber,
    "projects_name" => $_POST['projects_name'],
    "instances_id" => $AUTH->data['instance']['instances_id'],
    "projects_description" => $_POST['projects_description'] ?? null,
    "projects_created" => date('Y-m-d H:i:s'),
    "projects_manager" => $_POST['projects_manager'],
    "projectsTypes_id" => $_POST['projectsType_id'],
    "projectsStatuses_id" => $firstStatus['projectsStatuses_id'],
    "projects_booked" => BookingAvailability::bookedSince(null, null, $firstStatus['projectsStatuses_stockEffect']),
    "clients_id" => $clientId,
    "locations_id" => $locationId,
    "projects_parent_project_id" => ($_POST['projects_parent_project_id'] ?? null),
    "projects_useParentPeriods" => isset($parentProject) ? 1 : 0,
    "projects_dates_use_start" => $hasProjectDates ? date("Y-m-d H:i:s", strtotime($_POST['projects_dates_use_start'])) : null,
    "projects_dates_use_end" => $hasProjectDates ? date("Y-m-d H:i:s", strtotime($_POST['projects_dates_use_end'])) : null
]);
if (!$project) finish(false, ["code" => "CREATE-PROJECT-FAIL", "message"=> "Could not create new project"]);
ProjectStatusHistory::record($project, $AUTH->data['instance']['instances_id'], null, $firstStatus['projectsStatuses_id'] ?? null, $AUTH->data['users_userid'], true);

// Its running totals start at zero (fork), so changes made before it's first opened - and, for a sub-job, its
// parent's "Jobs" - add up from the start
$cacheZeroes = ["projects_id" => $project, "projectsFinanceCache_timestamp" => date("Y-m-d H:i:s"), "projectsFinanceCache_timestampUpdated" => date("Y-m-d H:i:s"), "projectsFinanceCache_mass" => 0];
foreach (["equipmentSubTotal", "equiptmentDiscounts", "equiptmentTotal", "salesTotal", "staffTotal", "externalHiresTotal", "transportTotal", "subJobsTotal", "paymentsReceived", "grandTotal", "value"] as $cacheField) $cacheZeroes["projectsFinanceCache_" . $cacheField] = 0;
if (!$DBLIB->insert("projectsFinanceCache", $cacheZeroes)) finish(false, ["code" => "CREATE-PROJECT-FAIL", "message" => "Could not set up the new project's finances"]);
// The sections the business's jobs start with (v2)
foreach (JobMaterialEditor::defaultSections($AUTH->data['instance']) as $rank => $section) {
    if (!$DBLIB->insert("projectsSections", ["projects_id" => $project, "projectsSections_name" => $section, "projectsSections_rank" => $rank])) finish(false, ["code" => "CREATE-PROJECT-FAIL", "message" => "Could not set up the new project's sections"]);
}
// The periods every new job of the business starts with (v2), with times as far as its dates give them. A sub-job
// starts with its main job's periods instead
if (!isset($parentProject)) Crewmail::addDefaultPeriods((int) $project, $AUTH->data['instance']);
Crewmail::prefillPeriods((int) $project);
$DBLIB->commit();
$bCMS->auditLog("INSERT", "projects",null, $AUTH->data['users_userid'],null, $project);
$bCMS->auditLog("UPDATE-NAME", "projects", "Set the name to ". $_POST['projects_name'], $AUTH->data['users_userid'],null, $project);
if ($jobNumber['number'] !== null) {
    $bCMS->saveJobNumber($project, $jobNumber);
    $bCMS->auditLog("UPDATE-JOB-NUMBER", "projects", "Set the job number to " . $jobNumber['number'], $AUTH->data['users_userid'], null, $project);
}
if ($automaticNumber !== null) $bCMS->auditLog("UPDATE-JOB-NUMBER", "projects", "Set the job number to " . $automaticNumber, $AUTH->data['users_userid'], null, $project);
// numberChanged: the form showed another number, which has been taken since
$shown = isset($_POST['projects_number_shown']) ? (string) $_POST['projects_number_shown'] : "";
finish(true, null, ["projects_id" => $project, "projects_number" => $automaticNumber ?? $jobNumber['number'], "numberChanged" => $automaticNumber !== null and $shown !== "" and $shown !== $automaticNumber]);

/** @OA\Post(
 *     path="/projects/new.php", 
 *     summary="New", 
 *     description="Create a new project  
Requires Instance Permission PROJECTS:CREATE
", 
 *     operationId="new", 
 *     tags={"projects"}, 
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
 *     @OA\Parameter(name="projects_number", in="query", description="Custom job number (optional, needs PROJECTS:EDIT:JOB_NUMBER); empty takes the next one of the business's format, or the project ID without one", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projects_number_shown", in="query", description="The automatic number the form showed: the answer's numberChanged says if another was used", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(
 *         name="projects_name",
 *         in="query",
 *         description="Project Name",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projects_manager",
 *         in="query",
 *         description="Project Manager User ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projectsType_id",
 *         in="query",
 *         description="Project Type ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projects_parent_project_id",
 *         in="query",
 *         description="Parent Project ID",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projects_dates_use_start",
 *         in="query",
 *         description="Project Start date/time, both this and projects_dates_use_end required to set this property",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projects_dates_use_end",
 *         in="query",
 *         description="Project End date/time, both this and projects_dates_use_start required to set this property",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */