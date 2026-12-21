<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/scan.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS") or !isset($_POST['projects_id']) or !isset($_POST['assetsAssignments_status']) or !isset($_POST['text']) or strlen($_POST['text']) < 1) finish(false, ["message" => "Missing required fields", "code" => "MISSINGFIELDS"]);
$projectId = (int) $_POST['projects_id'];

$DBLIB->where("assets_deleted", 0);
$DBLIB->where("assets_tag", $_POST['text']);
$DBLIB->where("instances_id", $AUTH->data['instance_ids'], "IN");
$asset = $DBLIB->getOne("assets", ["assets_id", "assets_tag", "instances_id"]);
if (!$asset) finish(false, ["message" => "Asset not found", "code" => "NOTFOUND"]);
$status = scanStatus($_POST['assetsAssignments_status'], $asset['instances_id']);

$assetInfo = ["assets_id" => $asset['assets_id'], "assets_tag" => $asset['assets_tag']];
scanOtherJob($projectId, (int) $asset['assets_id'], $assetInfo);
$bound = scanClaim($projectId, $asset['assets_id'], $assetInfo);
$unit = scanUnit($projectId, $asset['assets_id']);
if (!$unit) scanNotOnJob($assetInfo);
if ($unit['assetsAssignmentsStatus_id'] != $status['assetsAssignmentsStatus_id']) {
    if (!scanSetStatus($unit, $asset['assets_id'], $projectId, $status['assetsAssignmentsStatus_id'], $status['assetsAssignmentsStatus_step'] === 'back')) finish(false, ["message" => "Asset not assigned to project", "code" => "NOTASSIGNED"]);
    $bCMS->auditLog("EDIT-STATUS", "assetsAssignments", $unit['assetsAssignments_id'] . " set from " . $unit['assetsAssignmentsStatus_id'] . " to " . $status['assetsAssignmentsStatus_id'] . " by direct tag entry", $AUTH->data['users_userid'], null, $projectId);
}
finish(true, null, ["assets_id" => $asset['assets_id'], "bound" => $bound]);

/**
 *  @OA\Post(
 *      path="/projects/assets/setStatusByTag.php",
 *      summary="Set Asset Status by Tag",
 *      description="Set asset status for a project by the asset's tag. An asset that isn't on the job yet is chosen for an open line of its type first, as in setStatusBarcode.php (error CONFLICT if that can't be saved, NOTASSIGNED if the job has no open line for it). The response has assets_id and bound (whether this scan chose it)",
 *      operationId="setStatusByTag",
 *      tags={"project_assets"},
 *      @OA\Response(
 *          response="200",
 *          description="Success",
 *          @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *      @OA\Parameter(
 *          name="text",
 *          in="query",
 *          description="Value of the asset tag",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="assetsAssignments_status",
 *          in="query",
 *          description="Status Id to set asset to",
 *          required="true",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *  )
 */