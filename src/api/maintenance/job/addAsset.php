<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("MAINTENANCE_JOBS:EDIT:ADD_ASSETS") or !isset($_POST['maintenanceJobs_id'])) die("404");

$DBLIB->where("maintenanceJobs.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
$DBLIB->where("maintenanceJobs_id", $_POST['maintenanceJobs_id']);
$job = $DBLIB->getOne("maintenanceJobs", ["maintenanceJobs_assets", "maintenanceJobs_id"]);
if (!$job) die("404");
if ($job["maintenanceJobs_assets"] != "") $job["maintenanceJobs_assets"] = explode(",", $job["maintenanceJobs_assets"]);
else $job["maintenanceJobs_assets"] = [];
if (!isset($_POST['maintenanceJobs_assets']) or !is_array($_POST['maintenanceJobs_assets'])) finish(false, ["code" => "PARAM-ERROR", "message"=> "No assets chosen"]);
$addedTags = [];
foreach ($_POST['maintenanceJobs_assets'] as $asset) {
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']); //Only this business's assets can be added
    $DBLIB->where("assets.assets_deleted", 0);
    $DBLIB->where("assets.assets_id", $asset);
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
    $found = $DBLIB->getOne("assets", ["assets.assets_id", "assets.assets_tag", "assetTypes.assetTypes_name"]);
    if (!$found) finish(false, ["code" => "PARAM-ERROR", "message"=> "Asset not found"]);
    if (in_array($found['assets_id'], $job["maintenanceJobs_assets"])) continue; //Already on the job
    array_push($job["maintenanceJobs_assets"], intval($found['assets_id']));
    $addedTags[] = trim($bCMS->aTag($found['assets_tag']) . " " . $found['assetTypes_name']); // Logged with its name, e.g. "A-0002 Par Can"
}
if (count($addedTags) < 1) finish(true); //Nothing new to add
$job["maintenanceJobs_assets"] = implode(",", $job["maintenanceJobs_assets"]);

$DBLIB->where("maintenanceJobs_id", $job['maintenanceJobs_id']);
$update = $DBLIB->update("maintenanceJobs", ["maintenanceJobs_assets" => $job["maintenanceJobs_assets"]]);
if (!$update) finish(false);

$bCMS->auditLog("ADD-ASSETS", "maintenanceJobs", "Added " . implode(", ", $addedTags), $AUTH->data['users_userid'],null,null, $_POST['maintenanceJobs_id']);

finish(true);

/** @OA\Post(
 *     path="/maintenance/job/addAsset.php", 
 *     summary="Add Asset", 
 *     description="Add an asset to a maintenance job  
Requires Instance Permission MAINTENANCE_JOBS:EDIT:ADD_ASSETS
", 
 *     operationId="addAsset", 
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
 *         name="maintenanceJobs_assets",
 *         in="query",
 *         description="Maintenance Job Assets",
 *         required="true", 
 *         @OA\Schema(
 *             type="array"), 
 *         ), 
 * )
 */