<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/JobTotals.php';
if (!$AUTH->instancePermissionCheck("ASSETS:DELETE")) die("Sorry - you can't access this page");

if (!isset($_POST['assets_id'])) finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);

$DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assets.assets_id", $_POST['assets_id']);
$DBLIB->where("assets.assets_deleted", 0);
$DBLIB->where("(assets.assets_endDate IS NULL OR assets.assets_endDate >= CURRENT_TIMESTAMP())");
$DBLIB->join("assetTypes","assets.assetTypes_id=assetTypes.assetTypes_id","LEFT");
$asset = $DBLIB->getone("assets", ['assets_id','assets.assets_dayRate','assets.assets_weekRate','assets.assets_mass','assets.assets_value','assetTypes.assetTypes_mass','assetTypes.assetTypes_value',"assetTypes.assetTypes_dayRate","assetTypes.assetTypes_weekRate"]);

if (!$asset) finish(false, ["code" => "DELETE-FAIL", "message"=> "Could not find asset"]);

$DBLIB->where("assets_id", $_POST['assets_id']);
$result = $DBLIB->update("assets", ["assets_deleted" => 1]);
if (!$result) finish(false, ["code" => "DELETE-FAIL", "message"=> "Could not delete asset"]);
else {
    $DBLIB->where("assets_id", $asset['assets_id']);
    $DBLIB->where("assetsAssignments_deleted", 0);
    $jobs = array_map('intval', array_column($DBLIB->get("assetsAssignments", null, ["projects_id"]), 'projects_id'));
    // Its lines keep their quantity, so another asset can be chosen
    $DBLIB->where("assets_id", $asset['assets_id']);
    $DBLIB->update("assetsAssignments", ["assetsAssignments_deleted" => 1]);
    JobTotals::refresh(...$jobs);
    $bCMS->auditLog("DELETE", "assets", $asset['assets_id'], $AUTH->data['users_userid']);
    finish(true);
}

/** @OA\Post(
 *     path="/assets/delete.php", 
 *     summary="Delete an Asset", 
 *     description="Deletes an asset  
Requires Instance Permission ASSETS:DELETE
", 
 *     operationId="deleteAsset", 
 *     tags={"assets"}, 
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
 *                 @OA\Property(
 *                     property="message", 
 *                     type="null", 
 *                     description="an empty array",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="default", 
 *         description="Error",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="assets_id",
 *         in="query",
 *         description="The ID of the asset to delete",
 *         required="true", 
 *         @OA\Schema(
 *             type="integer"), 
 *         ), 
 * )
 */