<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/*
 * Archives or restores a vehicle (fork), or deletes it with delete=1. Transport lines that used it keep its name.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:VEHICLES:EDIT") or !isset($_POST['vehicles_id'])) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("vehicles_deleted", 0);
$DBLIB->where("vehicles_id", $_POST['vehicles_id']);
$vehicle = $DBLIB->getOne("vehicles", ["vehicles_id"]);
if (!$vehicle) finish(false, ["code" => "NOT-FOUND", "message" => "Vehicle not found"]);

if (($_POST['delete'] ?? '') == '1') $change = ["vehicles_deleted" => 1];
else $change = ["vehicles_archived" => (($_POST['archived'] ?? '1') == '1') ? 1 : 0];

$DBLIB->where("vehicles_id", $vehicle['vehicles_id']);
if (!$DBLIB->update("vehicles", $change)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not change the vehicle"]);
$bCMS->auditLog(isset($change['vehicles_deleted']) ? "DELETE" : "UPDATE", "vehicles", json_encode($change), $AUTH->data['users_userid'], null, null, $vehicle['vehicles_id']);
finish(true);

/** @OA\Post(
 *     path="/vehicles/archive.php",
 *     summary="Archive, Restore or Delete Vehicle",
 *     description="Archive (archived=1), restore (archived=0) or delete (delete=1) a vehicle.
Requires Instance Permission BUSINESS:VEHICLES:EDIT
",
 *     operationId="archiveVehicle",
 *     tags={"vehicles"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="vehicles_id", in="query", description="Vehicle ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="archived", in="query", description="1 to archive, 0 to restore", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="delete", in="query", description="1 to delete", required="false", @OA\Schema(type="number")),
 * )
 */
