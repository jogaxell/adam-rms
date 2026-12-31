<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/*
 * Deletes a resource type (fork). Resources already booked with it keep it; it just can't be chosen any more.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:RESOURCE_TYPES:EDIT") or !isset($_POST['resourceTypes_id'])) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("resourceTypes_deleted", 0);
$DBLIB->where("resourceTypes_id", $_POST['resourceTypes_id']);
$type = $DBLIB->getOne("resourceTypes", ["resourceTypes_id"]);
if (!$type) finish(false, ["code" => "NOT-FOUND", "message" => "Resource type not found"]);

$DBLIB->where("resourceTypes_id", $type['resourceTypes_id']);
if (!$DBLIB->update("resourceTypes", ["resourceTypes_deleted" => 1])) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not delete the resource type"]);
$bCMS->auditLog("DELETE", "resourceTypes", null, $AUTH->data['users_userid'], null, null, $type['resourceTypes_id']);
finish(true);

/** @OA\Post(
 *     path="/resourceTypes/delete.php",
 *     summary="Delete Resource Type",
 *     description="Delete a resource type. Resources booked with it keep it.
Requires Instance Permission BUSINESS:RESOURCE_TYPES:EDIT
",
 *     operationId="deleteResourceType",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="resourceTypes_id", in="query", description="Resource type ID", required="true", @OA\Schema(type="number")),
 * )
 */
