<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT") or !isset($_POST['statusId'])) finish(false);

$update = [];
if (isset($_POST['statusName'])) {
    if (trim($_POST['statusName']) === '') finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the status a name"]);
    $update["assetsAssignmentsStatus_name"] = trim($_POST['statusName']);
}
if (isset($_POST['statusStep'])) {
    if (!in_array($_POST['statusStep'], ['', 'pick', 'prepared', 'out', 'back'], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown warehouse step"]);
    $update["assetsAssignmentsStatus_step"] = $_POST['statusStep'] ?: null;
}
if (!$update) finish(false, ["code" => "PARAM-ERROR", "message" => "Nothing to change"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$DBLIB->where("assetsAssignmentsStatus_id", $_POST['statusId']);
if (!$DBLIB->update("assetsAssignmentsStatus", $update)) finish(false, ["code" => "UPDATE-STATUS-FAIL", "message" => "Could not Update asset status"]);
finish(true);

/** @OA\Post(
 *     path="/instances/assetAssignmentStatus/edit.php", 
 *     summary="Edit Asset Assignment Status", 
 *     description="Edit an asset assignment status  
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
", 
 *     operationId="editAssetAssignmentStatus", 
 *     tags={"assetAssignmentStatus"}, 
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
 *                     property="response", 
 *                     type="array", 
 *                     description="A null Array",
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
 *         name="statusId",
 *         in="query",
 *         description="The status id",
 *         required="true", 
 *         @OA\Schema(
 *             type="integer"), 
 *         ), 
 *     @OA\Parameter(
 *         name="statusStep",
 *         in="query",
 *         description="Warehouse step: pick, prepared, out, back or empty for none",
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="statusName",
 *         in="query",
 *         description="The status name",
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 * )
 */