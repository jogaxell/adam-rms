<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/JobPlan.php';
require_once __DIR__ . '/../../common/libs/Booking/Crewmail.php';

/*
 * Gives sub-jobs what was just changed on their main job: its status (kind=status), its dates (kind=useDates) or the
 * dates its assets are in use (kind=dates). Each sub-job is changed on its own, the way it would be by hand, so one that
 * is refused (short of stock) doesn't hold back the others.
 * Dates: mode=shift moves each sub-job by as much as the main job's start moved from from_start; mode=same gives them
 * the main job's dates.
 */
$kinds = ["status" => "PROJECTS:EDIT:STATUS", "dates" => "PROJECTS:EDIT:DATES", "useDates" => "PROJECTS:EDIT:DATES"];
$kind = $_POST['kind'] ?? '';
if (!isset($kinds[$kind]) or !$AUTH->instancePermissionCheck($kinds[$kind]) or !isset($_POST['projects_id'])) die("404");
$instanceId = $AUTH->data['instance']['instances_id'];

$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("projects_deleted", 0);
$DBLIB->where("projects_id", $_POST['projects_id']);
$parent = $DBLIB->getOne("projects");
if (!$parent) finish(false, ["code" => "NOT-FOUND", "message" => "Job not found"]);

$ids = array_values(array_filter(array_map('intval', (array) ($_POST['subJobs'] ?? []))));
if (!$ids) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose at least one sub-job"]);
$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("projects_deleted", 0);
$DBLIB->where("projects_parent_project_id", $parent['projects_id']);
$DBLIB->where("projects_id", $ids, "IN");
$DBLIB->orderBy("projects_dates_deliver_start", "ASC");
$DBLIB->orderBy("projects_id", "ASC");
$subJobs = $DBLIB->get("projects");
if (count($subJobs) !== count(array_unique($ids))) finish(false, ["code" => "PARAM-ERROR", "message" => "Those aren't all sub-jobs of this job"]);

$fields = $kind === "useDates" ? ["projects_dates_use_start", "projects_dates_use_end"] : ["projects_dates_deliver_start", "projects_dates_deliver_end"];
$shift = null;
if ($kind !== "status") {
    if (!$parent[$fields[0]] or !$parent[$fields[1]]) finish(false, ["code" => "PARAM-ERROR", "message" => "The job has no dates"]);
    if (($_POST['mode'] ?? '') === "shift") {
        $from = strtotime((string) ($_POST['from_start'] ?? ''));
        if (!$from) finish(false, ["code" => "PARAM-ERROR", "message" => "The old start is missing"]);
        // Whole days and the time of day, so clocks stay where they are across a change to summer time
        $moved = (new DateTime(date("Y-m-d H:i:s", $from)))->diff(new DateTime($parent[$fields[0]]));
        $shift = ($moved->invert ? "-" : "+") . $moved->days . " days " . ($moved->invert ? "-" : "+") . $moved->h . " hours " . ($moved->invert ? "-" : "+") . $moved->i . " minutes";
    }
}

$results = [];
foreach ($subJobs as $job) {
    $id = (int) $job['projects_id'];
    $result = ["changed" => false, "blocked" => true, "problems" => []];
    if ($kind === "status") {
        $result = JobPlan::change([$id => ["projectsStatuses_id" => $parent['projectsStatuses_id']]], ($_POST['confirmed'] ?? 0) == 1);
        if ($result['changed']) {
            $DBLIB->where("projectsStatuses_id", $parent['projectsStatuses_id']);
            $bCMS->auditLog("UPDATE-STATUS", "projects", "Set the status to " . $DBLIB->getValue("projectsStatuses", "projectsStatuses_name") . " with the main job", $AUTH->data['users_userid'], null, $id);
        }
    } else {
        $values = [];
        if ($shift === null) $values = [$fields[0] => $parent[$fields[0]], $fields[1] => $parent[$fields[1]]];
        elseif ($job[$fields[0]] and $job[$fields[1]]) {
            foreach ($fields as $field) $values[$field] = (new DateTime($job[$field]))->modify($shift)->format("Y-m-d H:i:s");
        }
        if (!$values) $result['problems'] = ["It has no dates to move"];
        elseif ($kind === "dates") {
            $result = JobPlan::change([$id => $values], ($_POST['confirmed'] ?? 0) == 1);
        } else {
            $DBLIB->startTransaction();
            $DBLIB->where("projects_id", $id);
            $result = ["changed" => (bool) $DBLIB->update("projects", $values), "blocked" => false, "problems" => []];
            if ($result['changed']) ResourcePeriods::followDates($job);
            $DBLIB->commit();
        }
        if ($values and $result['changed']) {
            Crewmail::prefillPeriods($id);
            $bCMS->auditLog("CHANGE-DATE", "projects", "Set the " . ($kind === "dates" ? "deliver " : "") . "dates to " . DateFormat::dateTime(strtotime($values[$fields[0]]), true, false, true) . " - " . DateFormat::dateTime(strtotime($values[$fields[1]]), true, false, true) . " with the main job", $AUTH->data['users_userid'], null, $id);
        }
    }
    $results[] = ["projects_id" => $id, "name" => $job['projects_name']] + $result;
}
finish(true, null, ["results" => $results]);

/** @OA\Post(
 *     path="/projects/cascade.php",
 *     summary="Apply a main job's status or dates to its sub-jobs",
 *     description="Requires Instance Permission PROJECTS:EDIT:STATUS or PROJECTS:EDIT:DATES",
 *     operationId="cascadeToSubJobs",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="results: for each sub-job changed, blocked and problems"),
 *     @OA\Parameter(name="projects_id", in="query", description="The main job", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="kind", in="query", description="status, dates (assets in use) or useDates", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="subJobs", in="query", description="The sub-jobs' ids", required="true", @OA\Schema(type="array", @OA\Items(type="number"))),
 *     @OA\Parameter(name="mode", in="query", description="shift or same (dates)", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="from_start", in="query", description="The main job's start before the change (mode shift)", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="confirmed", in="query", description="1: change also what is then short, if the business allows it", required="false", @OA\Schema(type="number")),
 * )
 */
