<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/Booking/Inspections.php';

// Marks some of a job's assets as fixed (or not fixed again). A fixed asset stays on the job, but the job no longer
// flags or blocks it - so it can go back out while the job carries on for the others.
if (!$AUTH->instancePermissionCheck("MAINTENANCE_JOBS:EDIT:STATUS") or !isset($_POST['maintenanceJobs_id'])) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change this job"]);

$DBLIB->where("maintenanceJobs.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
$DBLIB->where("maintenanceJobs_id", $_POST['maintenanceJobs_id']);
$job = $DBLIB->getOne("maintenanceJobs", ["maintenanceJobs_id", "maintenanceJobs_assets", "maintenanceJobs_assetsResolved"]);
if (!$job) finish(false, ["code" => "PARAM-ERROR", "message" => "Job not found"]);

$onJob = array_filter(array_map('intval', explode(",", (string)$job['maintenanceJobs_assets'])));
$resolved = array_values(array_intersect(array_filter(array_map('intval', explode(",", (string)$job['maintenanceJobs_assetsResolved']))), $onJob));
$assetIds = array_filter(array_map('intval', is_array($_POST['assets_id'] ?? null) ? $_POST['assets_id'] : [($_POST['assets_id'] ?? 0)]));
if (count($assetIds) < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No assets chosen"]);
if (count(array_diff($assetIds, $onJob)) > 0) finish(false, ["code" => "PARAM-ERROR", "message" => "That asset isn't on this job"]);
$fixed = (($_POST['resolved'] ?? 1) == 1);

$changed = $fixed ? array_diff($assetIds, $resolved) : array_intersect($assetIds, $resolved);
// A unit that failed an inspection is completed by passing it again
if ($fixed) {
    $needs = Inspections::jobNeeds((int) $job['maintenanceJobs_id'], $changed, (int) $AUTH->data['instance']['instances_id']);
    if ($needs) finish(false, ["code" => "REINSPECT", "message" => $bCMS->sanitizeString("Re-inspection needed first: " . implode(", ", array_unique(array_merge(...array_map(fn($templates) => array_column($templates, 'name'), array_values($needs))))))]);
}
if (count($changed) > 0) {
    $resolved = $fixed ? array_values(array_unique(array_merge($resolved, $changed))) : array_values(array_diff($resolved, $changed));
    $DBLIB->where("maintenanceJobs_id", $job['maintenanceJobs_id']);
    if (!$DBLIB->update("maintenanceJobs", ["maintenanceJobs_assetsResolved" => (count($resolved) > 0 ? implode(",", $resolved) : null)])) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not save"]);

    $DBLIB->where("assets.assets_id", array_values($changed), "IN");
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
    $labels = array_map(fn($asset) => trim($bCMS->aTag($asset['assets_tag']) . " " . $asset['assetTypes_name']), $DBLIB->get("assets", null, ["assets.assets_tag", "assetTypes.assetTypes_name"]));
    $bCMS->auditLog($fixed ? "RESOLVE-ASSETS" : "UNRESOLVE-ASSETS", "maintenanceJobs", ($fixed ? "Fixed " : "Not fixed after all: ") . implode(", ", $labels), $AUTH->data['users_userid'], null, null, $job['maintenanceJobs_id']);
}

finish(true, null, ["resolved" => $resolved, "remaining" => count($onJob) - count($resolved), "allResolved" => count($onJob) > 0 and count($resolved) >= count($onJob)]);

/** @OA\Post(
 *     path="/maintenance/job/resolveAsset.php",
 *     summary="Resolve Assets",
 *     description="Mark some of a maintenance job's assets as fixed, or not fixed again. The job no longer flags or blocks a fixed asset, and stays open for the others.
Requires Instance Permission MAINTENANCE_JOBS:EDIT:STATUS
",
 *     operationId="resolveAsset",
 *     tags={"maintenanceJobs"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(
 *                 type="object",
 *                 @OA\Property(property="result", type="boolean", description="Whether the request was successful"),
 *                 @OA\Property(property="response", type="object", description="resolved: ids of the job's fixed assets; remaining: how many aren't fixed; allResolved: whether every asset is fixed"),
 *             ),
 *         ),
 *     ),
 *     @OA\Parameter(name="maintenanceJobs_id", in="query", description="Maintenance Job ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="assets_id", in="query", description="Asset ID, or an array of them", required="true", @OA\Schema(type="array")),
 *     @OA\Parameter(name="resolved", in="query", description="1 (default) marks them fixed, 0 marks them not fixed", required="false", @OA\Schema(type="number")),
 * )
 */
