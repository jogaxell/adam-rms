<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/JobPlan.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:EDIT:STATUS") or !isset($_POST['projects_id'])) die("404");

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsStatuses_id", $_POST['projectsStatuses_id'] ?? 0);
$DBLIB->where("projectsStatuses_deleted", 0);
$status = $DBLIB->getOne("projectsStatuses", ["projectsStatuses_id", "projectsStatuses_name"]);
if (!$status) finish(false, ["code" => "UNKNOWN", "message" => "Status not found"]);

// The job, and the sub-jobs that follow its status
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
$DBLIB->where("(projects_id = ? OR (projects_parent_project_id = ? AND projects_status_follow_parent = 1))", [$_POST['projects_id'], $_POST['projects_id']]);
$jobs = array_map('intval', array_column($DBLIB->get("projects", null, ["projects_id"]), 'projects_id'));
if (!in_array((int) $_POST['projects_id'], $jobs)) finish(false);

$result = JobPlan::change(array_fill_keys($jobs, ["projectsStatuses_id" => $status['projectsStatuses_id']]), ($_POST['confirmed'] ?? 0) == 1);
if ($result['changed']) foreach ($jobs as $job) $bCMS->auditLog("UPDATE-STATUS", "projects", "Set the status to " . $status['projectsStatuses_name'], $AUTH->data['users_userid'], null, $job);
finish(true, null, $result);

/** @OA\Post(
 *     path="/projects/changeStatus.php", 
 *     summary="Change Status", 
 *     description="Change the status of a project  
Requires Instance Permission PROJECTS:EDIT:STATUS
", 
 *     operationId="changeStatus", 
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
 *     @OA\Parameter(
 *         name="projects_id",
 *         in="query",
 *         description="Project ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projectsStatuses_id",
 *         in="query",
 *         description="Project Status",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */