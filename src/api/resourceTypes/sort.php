<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/*
 * Puts a business's resource types in a new order (fork): order is a list of resourceTypes_id, first first.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:RESOURCE_TYPES:EDIT") or !isset($_POST['order']) or !is_array($_POST['order'])) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

foreach (array_values($_POST['order']) as $rank => $id) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("resourceTypes_id", $id);
    $DBLIB->update("resourceTypes", ["resourceTypes_rank" => $rank]);
}
finish(true);

/** @OA\Post(
 *     path="/resourceTypes/sort.php",
 *     summary="Sort Resource Types",
 *     description="Set the order of a business's resource types.
Requires Instance Permission BUSINESS:RESOURCE_TYPES:EDIT
",
 *     operationId="sortResourceTypes",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="order", in="query", description="Resource type IDs in order", required="true", @OA\Schema(type="array", @OA\Items(type="number"))),
 * )
 */
