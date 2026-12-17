<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("MAINTENANCE_JOBS:EDIT") or !isset($_POST['maintenanceJobs_id'])) die("404");

$DBLIB->where("maintenanceJobs.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
$DBLIB->where("maintenanceJobs_id", $_POST['maintenanceJobs_id']);
$job = $DBLIB->getOne("maintenanceJobs", ["maintenanceJobs_assets", "maintenanceJobs_assetsResolved", "maintenanceJobs_id"]);
if (!$job) die("404");

if ($job["maintenanceJobs_assets"] != "") {
    $job["maintenanceJobs_assets"] = explode(",", $job["maintenanceJobs_assets"]);
    $job["maintenanceJobs_assets"] = array_diff($job["maintenanceJobs_assets"], [$_POST['assets_id']]);
    $job["maintenanceJobs_assets"] = implode(",", $job["maintenanceJobs_assets"]);
} else finish(true); //The array was already empty so might as well give up

$DBLIB->where("maintenanceJobs_id", $job['maintenanceJobs_id']);
$stillResolved = array_diff(array_filter(explode(",", (string)$job["maintenanceJobs_assetsResolved"])), [$_POST['assets_id']]); // A removed asset isn't "fixed on this job" either
$update = $DBLIB->update("maintenanceJobs", ["maintenanceJobs_assets" => $job["maintenanceJobs_assets"], "maintenanceJobs_assetsResolved" => (count($stillResolved) > 0 ? implode(",", $stillResolved) : null)]);
if (!$update) finish(false);

$DBLIB->where("assets.assets_id", $_POST['assets_id']);
$DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
$removedAsset = $DBLIB->getOne("assets", ["assets.assets_tag", "assetTypes.assetTypes_name"]);
$bCMS->auditLog("REMOVE-ASSET", "maintenanceJobs", "Removed " . ($removedAsset ? trim($bCMS->aTag($removedAsset['assets_tag']) . " " . $removedAsset['assetTypes_name']) : "asset #" . intval($_POST['assets_id'])), $AUTH->data['users_userid'],null,null, $_POST['maintenanceJobs_id']);
finish(true);

/** @OA\Post(
 *     path="/maintenance/job/removeAsset.php", 
 *     summary="Remove Asset", 
 *     description="Remove an asset from a maintenance job  
Requires Instance Permission MAINTENANCE_JOBS:EDIT
", 
 *     operationId="removeAsset", 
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
 *         name="assets_id",
 *         in="query",
 *         description="Asset ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */