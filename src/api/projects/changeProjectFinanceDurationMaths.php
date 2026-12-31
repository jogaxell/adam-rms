<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/JobTotals.php';

if (
    !$AUTH->instancePermissionCheck("PROJECTS:EDIT:DATES") or !isset($_POST['projects_id']) or
    !isset($_POST['projects_dates_finances_days']) or !isset($_POST['projects_dates_finances_weeks'])
) die("404");

$DAYS = intval($_POST['projects_dates_finances_days']);
$WEEKS = intval($_POST['projects_dates_finances_weeks']);
$REMOVECUSTOM = ($DAYS == -1 and $WEEKS == -1); //-1 for both goes back to working out the days from the project's dates
if (!$REMOVECUSTOM and ($DAYS < 0 or $WEEKS < 0)) finish(false, ["code" => "PARAM-ERROR", "message" => "Days and weeks can't be negative"]);

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id']);
$project = $DBLIB->getone("projects", ["projects_id", "projects_dates_deliver_start", "projects_dates_deliver_end", "projects_dates_finances_days", "projects_dates_finances_weeks"]);
if (!$project) finish(false);

$DBLIB->where("projects.projects_id", $project['projects_id']);
$projectUpdate = $DBLIB->update("projects", [
    "projects_dates_finances_days" => $REMOVECUSTOM ? null : $DAYS,
    "projects_dates_finances_weeks" => $REMOVECUSTOM ? null : $WEEKS
]);
if (!$projectUpdate) finish(false);
JobTotals::refresh((int) $project['projects_id']);
if ($REMOVECUSTOM) $bCMS->auditLog("CHANGE-DATE-FINANCE", "projects", "Removed custom days & weeks for asset cost calculation", $AUTH->data['users_userid'], null, $_POST['projects_id']);
else $bCMS->auditLog("CHANGE-DATE-FINANCE", "projects", "Set custom days & weeks for asset cost calculation to " . $DAYS . " day(s) & " . $WEEKS . " week(s)", $AUTH->data['users_userid'], null, $_POST['projects_id']);
finish(true, null, ["changed" => true]);

/** @OA\Post(
 *     path="/projects/changeProjectFinanceDateMaths.php", 
 *     summary="Change Project Number of Days & Weeks for Finance", 
 *     description="Change the number of days and weeks for a project  
Requires Instance Permission PROJECTS:EDIT:DATES
", 
 *     operationId="changeProjectFinanceDateMaths", 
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
 *         name="projects_dates_finances_days",
 *         in="query",
 *         description="Number of days (set both this and weeks to -1 to remove custom)",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projects_dates_finances_weeks",
 *         in="query",
 *         description="Number of weeks (set both this and weeks to -1 to remove custom)",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 * )
 */
