<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/JobMaterialEditor.php';
if (!$AUTH->instancePermissionCheck("ASSETS:DELETE")) die("Sorry - you can't access this page");

if (!isset($_POST['assets_id'])) finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);

$DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assets.assets_id", $_POST['assets_id']);
$DBLIB->where("assets.assets_deleted", 0);
$DBLIB->where("(assets.assets_endDate IS NULL OR assets.assets_endDate >= CURRENT_TIMESTAMP())");
$asset = $DBLIB->getone("assets", ["assets_id"]);

if (!$asset) finish(false, ["code" => "DELETE-FAIL", "message"=> "Could not find asset"]);

$DBLIB->where("assets_id", $_POST['assets_id']);
$result = $DBLIB->update("assets", ["assets_deleted" => 1]);
if (!$result) finish(false, ["code" => "DELETE-FAIL", "message"=> "Could not delete asset"]);
else {
    $DBLIB->rawQuery("UPDATE assets SET assets_linkedTo = NULL, assets_caseFixed = 0 WHERE assets_linkedTo = ?", [(int) $asset['assets_id']]);
    JobMaterialEditor::assetGone((int) $asset['assets_id']);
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