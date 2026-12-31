<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/JobPlan.php';
require_once __DIR__ . '/../../common/libs/Booking/Crewmail.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:EDIT:DATES") or !isset($_POST['projects_id'])) die("404");
$start = strtotime($_POST['projects_dates_deliver_start'] ?? '');
$end = strtotime($_POST['projects_dates_deliver_end'] ?? '');
if (!$start or !$end or $start >= $end) finish(false, ["code" => "PARAM-ERROR", "message" => "The start has to be before the end"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
$DBLIB->where("projects_id", $_POST['projects_id']);
$project = $DBLIB->getOne("projects", ["projects_id"]);
if (!$project) finish(false);

$result = JobPlan::change([(int) $project['projects_id'] => ["projects_dates_deliver_start" => date("Y-m-d H:i:s", $start), "projects_dates_deliver_end" => date("Y-m-d H:i:s", $end)]], ($_POST['confirmed'] ?? 0) == 1);
// Periods still without times take them from the job's dates (v2)
if ($result['changed']) Crewmail::prefillPeriods((int) $project['projects_id']);
if ($result['changed']) $bCMS->auditLog("CHANGE-DATE", "projects", "Set the deliver start date to ". DateFormat::dateTime($_POST['projects_dates_deliver_start'], true, false, true) . "\nSet the deliver end date to ". DateFormat::dateTime($_POST['projects_dates_deliver_end'], true, false, true), $AUTH->data['users_userid'],null, $_POST['projects_id']);
finish(true, null, $result);

/** @OA\Post(
 *     path="/projects/changeProjectDeliverDates.php", 
 *     summary="Change Project Deliver Dates", 
 *     description="Change the start and end deliver dates of a project  
Requires Instance Permission PROJECTS:EDIT:DATES
", 
 *     operationId="changeProjectDeliverDates", 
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
 *         name="projects_dates_deliver_start",
 *         in="query",
 *         description="Start Date/Time",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projects_dates_deliver_end",
 *         in="query",
 *         description="End Date/Time",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 * )
 */