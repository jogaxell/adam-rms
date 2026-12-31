<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../maintenance/maintenanceAssets.php'; // Job summaries for the notification emails
require_once __DIR__ . '/../../../common/libs/Booking/Inspections.php';

if (!$AUTH->instancePermissionCheck("MAINTENANCE_JOBS:EDIT:STATUS") or !isset($_POST['maintenanceJobs_id'])) die("404");

$DBLIB->where("maintenanceJobsStatuses_deleted", 0);
$DBLIB->where("(instances_id IS NULL OR instances_id = '" . $AUTH->data['instance']["instances_id"] . "')");
$DBLIB->where("maintenanceJobsStatuses_id",$_POST['maintenanceJobsStatuses_id']);
$status = $DBLIB->getone("maintenanceJobsStatuses", ["maintenanceJobsStatuses.maintenanceJobsStatuses_id", "maintenanceJobsStatuses.maintenanceJobsStatuses_name", "maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList"]);
if (!$status) finish(false);

$DBLIB->where("maintenanceJobs.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
$DBLIB->where("maintenanceJobs_id", $_POST['maintenanceJobs_id']);
$job = $DBLIB->getOne("maintenanceJobs", ["maintenanceJobs_user_tagged", "maintenanceJobs_title",  "maintenanceJobs_id", "maintenanceJobs_assets", "maintenanceJobs_assetsResolved"]);
if (!$job) die("404");

$updateData = ["maintenanceJobsStatuses_id" => $status['maintenanceJobsStatuses_id']];
if ($status['maintenanceJobsStatuses_id'] == "2") {
    //Job being closed so remove flags and blocks
    $updateData['maintenanceJobs_flagAssets'] = 0;
    $updateData['maintenanceJobs_blockAssets'] = 0;
}
// Closing (a status that takes the job off the main list) can say how it ended, add a note, and mark which assets
// are fixed - all optional. Moving it back to an open status clears the outcome.
$closing = ($status['maintenanceJobsStatuses_showJobInMainList'] == 0);
// Units that failed an inspection have to pass it again before the job can be finished
if ($closing) {
    $unfixed = array_diff(array_filter(array_map('intval', explode(",", (string)$job['maintenanceJobs_assets']))), array_map('intval', explode(",", (string)$job['maintenanceJobs_assetsResolved'])));
    $needs = Inspections::jobNeeds((int) $job['maintenanceJobs_id'], $unfixed, (int) $AUTH->data['instance']['instances_id']);
    if ($needs) finish(false, ["code" => "REINSPECT", "message" => $bCMS->sanitizeString("Re-inspection needed before this job can be closed: " . implode(", ", array_unique(array_merge(...array_map(fn($templates) => array_column($templates, 'name'), array_values($needs))))))]);
}
$outcome = $closing ? mb_substr(trim((string)($_POST['maintenanceJobs_outcome'] ?? '')), 0, 200) : '';
$closingNote = $closing ? trim((string)($_POST['closingNote'] ?? '')) : '';
$updateData['maintenanceJobs_outcome'] = ($outcome !== '' ? $outcome : null);
$fixedLabels = [];
if ($closing and isset($_POST['resolveAssets']) and is_array($_POST['resolveAssets'])) {
    $onJob = array_filter(array_map('intval', explode(",", (string)$job['maintenanceJobs_assets'])));
    $resolved = array_values(array_intersect(array_filter(array_map('intval', explode(",", (string)$job['maintenanceJobs_assetsResolved']))), $onJob));
    $newlyFixed = array_values(array_diff(array_intersect(array_map('intval', $_POST['resolveAssets']), $onJob), $resolved));
    if (count($newlyFixed) > 0) {
        $updateData['maintenanceJobs_assetsResolved'] = implode(",", array_merge($resolved, $newlyFixed));
        $DBLIB->where("assets.assets_id", $newlyFixed, "IN");
        $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
        $fixedLabels = array_map(fn($asset) => trim($bCMS->aTag($asset['assets_tag']) . " " . $asset['assetTypes_name']), $DBLIB->get("assets", null, ["assets.assets_tag", "assetTypes.assetTypes_name"]));
    }
}

$DBLIB->where("maintenanceJobs_id", $job['maintenanceJobs_id']);
$update = $DBLIB->update("maintenanceJobs", $updateData);
if (!$update) finish(false);

if (count($fixedLabels) > 0) $bCMS->auditLog("RESOLVE-ASSETS", "maintenanceJobs", "Fixed " . implode(", ", $fixedLabels), $AUTH->data['users_userid'], null, null, $job['maintenanceJobs_id']);
$bCMS->auditLog("CHANGE-STATUS", "maintenanceJobs", "Change status to " . $status['maintenanceJobsStatuses_name'] . ($outcome !== '' ? " - " . $outcome : ""), $AUTH->data['users_userid'],null,null, $_POST['maintenanceJobs_id']);
// The reason goes into the discussion too, so it's read alongside the rest of the job's story
if ($outcome !== '' or $closingNote !== '') {
    $DBLIB->insert("maintenanceJobsMessages", [
        "maintenanceJobsMessages_timestamp" => date('Y-m-d H:i:s'),
        "maintenanceJobs_id" => $job['maintenanceJobs_id'],
        "users_userid" => $AUTH->data['users_userid'],
        "maintenanceJobsMessages_text" => trim("Closed the job" . ($outcome !== '' ? ": " . $outcome : "") . ($closingNote !== '' ? "\n" . $closingNote : "")),
    ]);
}

$job['tagged'] = [];
if ($job['maintenanceJobs_user_tagged'] != "") {
    $DBLIB->where("(users.users_userid IN (" . $job['maintenanceJobs_user_tagged'] . "))");
    $DBLIB->orderBy("users.users_name1", "ASC");
    $DBLIB->orderBy("users.users_name2", "ASC");
    $DBLIB->orderBy("users.users_created", "ASC");
    $DBLIB->where("users_deleted", 0);
    $DBLIB->join("userInstances", "users.users_userid=userInstances.users_userid","LEFT");
    $DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id","LEFT");
    $DBLIB->where("instances_id",  $AUTH->data['instance']['instances_id']);
    $DBLIB->where("userInstances.userInstances_deleted",  0);
    $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
    $job['tagged'] = $DBLIB->get('users', null, ["users.users_name1", "users.users_name2", "users.users_userid"]);
}
if (count($job['tagged']) > 0) {
    $summary = maintenanceJobEmailSummary($job['maintenanceJobs_id']);
    foreach ($job['tagged'] as $user) {
        if ($user['users_userid'] == $AUTH->data['users_userid']) continue;
            notify(14,$user['users_userid'], $AUTH->data['instance']['instances_id'], "Status of job: " . $job['maintenanceJobs_title'] . " has been set to " . $status['maintenanceJobsStatuses_name'], false, "api/maintenance/job/changeJobStatus-EmailTemplate.twig", ["users_name1" => $AUTH->data['users_name1'], "users_name2"=> $AUTH->data['users_name2'], "job" => $job, "status" => $status['maintenanceJobsStatuses_name'], "summary" => $summary, "outcome" => $outcome, "note" => $closingNote]);
    }
}


finish(true);

/** @OA\Post(
 *     path="/maintenance/job/changeJobStatus.php", 
 *     summary="Change Job Status", 
 *     description="Change the status of a maintenance job  
Requires Instance Permission MAINTENANCE_JOBS:EDIT:STATUS
", 
 *     operationId="changeJobStatus", 
 *     tags={"maintenanceJobs"}, 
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
 *         response="default", 
 *         description="Error",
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
 *     @OA\Parameter(
 *         name="maintenanceJobs_id",
 *         in="query",
 *         description="Maintenance Job ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="maintenanceJobsStatuses_id",
 *         in="query",
 *         description="Maintenance Job Status id",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(name="maintenanceJobs_outcome", in="query", description="When closing: how the job ended, e.g. Fixed or Beyond repair (optional)", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="closingNote", in="query", description="When closing: a note, posted to the job's discussion (optional)", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="resolveAssets", in="query", description="When closing: ids of the job's assets to mark fixed (optional)", required="false", @OA\Schema(type="array")),
 * )
 */