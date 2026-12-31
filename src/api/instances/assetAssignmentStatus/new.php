<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT") or !isset($_POST['statusName'])) finish(false);
$name = trim((string) $_POST['statusName']);
if ($name === '') finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the status a name"]);
$step = $_POST['statusStep'] ?? '';
if (!in_array($step, ['', 'pick', 'prepared', 'out', 'back'], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown warehouse step"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$order = (int) $DBLIB->getValue("assetsAssignmentsStatus", "COALESCE(MAX(assetsAssignmentsStatus_order) + 1, 0)");
if (!$DBLIB->insert("assetsAssignmentsStatus", [
    "instances_id" => $AUTH->data['instance']['instances_id'],
    "assetsAssignmentsStatus_name" => $name,
    "assetsAssignmentsStatus_step" => $step ?: null,
    "assetsAssignmentsStatus_order" => $order,
])) finish(false, ["code" => "ADD-STATUS-FAIL", "message" => "Could not create new assignment status"]);
finish(true);

/** @OA\Post(
 *     path="/instances/assetAssignmentStatus/new.php", 
 *     summary="Create Asset Assignment Status", 
 *     description="Create an asset assignment status  
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
", 
 *     operationId="createAssetAssignmentStatus", 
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
 *         name="statusName",
 *         in="query",
 *         description="The status name",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="statusStep",
 *         in="query",
 *         description="Warehouse step: pick, prepared, out, back or empty for none",
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 * )
 */