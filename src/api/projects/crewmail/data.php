<?php
require_once __DIR__ . '/common.php';

/* Everything the job's Crewmail shows: settings, job details, text fields, schedule tables, recipients. No prices */
if (!$AUTH->instancePermissionCheck("PROJECTS:RESOURCES:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$project = crewmailProject();
try {
    $data = Crewmail::data((int) $project['projects_id'], $AUTH->data['instance'], ($_POST['showOpen'] ?? '1') == '1', Crewmail::chosenSubJobs($_POST['subJobs'] ?? null));
} catch (BookingException $e) {
    crewmailFail($e->getMessage());
}
$data['periods'] = Crewmail::periods((int) $project['projects_id']);
$data['logo'] = Crewmail::logoDataUri($AUTH->data['instance']);
$data['canEdit'] = $AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT");
if (!$data['canEdit']) $data['recipients'] = [];
finish(true, null, $data);

/** @OA\Post(
 *     path="/projects/crewmail/data.php",
 *     summary="Crewmail contents",
 *     description="Requires Instance Permission PROJECTS:RESOURCES:VIEW",
 *     operationId="crewmailData",
 *     tags={"crewmail"},
 *     @OA\Response(response="200", description="settings, job, fields, tables, periods, recipients, versions, changedSinceLast, logo"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="showOpen", in="query", description="1 (default) to list unfilled places as open", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="subJobs", in="query", description="1 (default) to include the sub-jobs' schedules and crew; or a list of their ids (12,15); 0 none", required="false", @OA\Schema(type="string")),
 * )
 */
