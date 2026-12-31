<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/scan.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS") or !isset($_POST['projects_id']) or !isset($_POST['assetsAssignments_status']) or !isset($_POST['text']) or strlen($_POST['text']) < 1) finish(false, ["message" => "Missing required fields", "code" => "MISSINGFIELDS"]);
$projectId = (int) $_POST['projects_id'];

$DBLIB->where("assets.assets_deleted", 0);
$DBLIB->where("assets.assets_tag", $_POST['text']);
scanWhereAssets($projectId);
scanPreferAsset($projectId);
$DBLIB->join("assetTypes", "assetTypes.assetTypes_id = assets.assetTypes_id", "LEFT");
$asset = $DBLIB->getOne("assets", ["assets.assets_id", "assets.assets_tag", "assets.instances_id", "assetTypes.assetTypes_name"]);
if (!$asset) finish(false, ["message" => "Asset not found", "code" => "NOTFOUND"]);
scanMayHandle($asset);
$status = scanStatus($_POST['assetsAssignments_status'], $asset['instances_id'], $projectId, (int) $asset['assets_id']);

$assetId = (int) $asset['assets_id'];
$assetInfo = ["assets_id" => $assetId, "assets_tag" => $asset['assets_tag'], "assetTypes_name" => $asset['assetTypes_name']] + Warehouse::scanOwner((string) $_POST['text'], (int) $asset['instances_id'])
    + ["unregistered" => scanUnregistered($assetId, (int) $asset['instances_id'], (string) $_POST['text'])];
scanOtherJob($projectId, $assetId, $assetInfo);
$inspection = scanInspection($projectId, $assetId, $status, $assetInfo);
$scanned = $assetId;
$bound = scanClaim($projectId, $assetId, $assetInfo, $short);
// The scanner pages show this field as the scan's warning
if ($short) $inspection = trim($inspection . " " . $short . " of what comes with it " . ($short == 1 ? "is" : "are") . " not free.");
$unit = scanUnit($projectId, $assetId);
if (!$unit) scanNotOnJob($assetInfo);
$packedInto = scanPackInto($projectId, $unit, $assetId);
$already = ($unit['assetsAssignmentsStatus_id'] == $status['assetsAssignmentsStatus_id'] and !$bound);
// Undo takes a unit this scan chose off the job again, unless its case was booked instead
$undo = $already ? null : scanUndo($unit, $projectId, $assetId, $status) + ["chosen" => ($bound and $assetId === $scanned)];
if ($unit['assetsAssignmentsStatus_id'] != $status['assetsAssignmentsStatus_id']) {
    if (!scanSetStatus($unit, $assetId, $projectId, $status['assetsAssignmentsStatus_id'], $status['assetsAssignmentsStatus_step'] === 'back')) finish(false, ["message" => "Asset not assigned to project", "code" => "NOTASSIGNED"]);
    $bCMS->auditLog("EDIT-STATUS", "assetsAssignments", $unit['assetsAssignments_id'] . " set from " . $unit['assetsAssignmentsStatus_id'] . " to " . $status['assetsAssignmentsStatus_id'] . " by direct tag entry", $AUTH->data['users_userid'], null, $projectId);
}
$inside = scanInside($projectId, $assetId, $status);
$caseContents = scanCase($projectId, $assetId, $status, $inspection);
finish(true, null, ["bound" => $bound, "already" => $already, "inside" => $inside, "packedInto" => $packedInto, "inspection" => $inspection, "caseContents" => $caseContents, "undo" => $undo, "assetsAssignmentsStatus_name" => $status['assetsAssignmentsStatus_name']] + $assetInfo);

/**
 *  @OA\Post(
 *      path="/projects/assets/setStatusByTag.php",
 *      summary="Set Asset Status by Tag",
 *      description="Set asset status for a project by the asset's tag. An asset that isn't on the job yet is chosen for an open line of its type first, as in setStatusBarcode.php (error CONFLICT if that can't be saved, NOTASSIGNED if the job has no open line for it). The response has assets_id and bound (whether this scan chose it)",
 *      operationId="setStatusByTag",
 *      tags={"project_assets"},
 *      @OA\Response(
 *          response="200",
 *          description="As setStatusBarcode.php, and unregistered: the id of the scanned asset when the text is only its tag, so it could be registered as its barcode, or null. Errors about an asset have it too",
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