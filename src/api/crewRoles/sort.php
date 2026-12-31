<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/*
 * Puts a business's crew roles in a new order (fork): order is a list of crewRoles_id, first first.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:CREW_ROLES:EDIT") or !isset($_POST['order']) or !is_array($_POST['order'])) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

foreach (array_values($_POST['order']) as $rank => $id) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("crewRoles_id", $id);
    $DBLIB->update("crewRoles", ["crewRoles_rank" => $rank]);
}
finish(true);

/** @OA\Post(
 *     path="/crewRoles/sort.php",
 *     summary="Sort Crew Roles",
 *     description="Set the order of a business's crew roles.
Requires Instance Permission BUSINESS:CREW_ROLES:EDIT
",
 *     operationId="sortCrewRoles",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="order", in="query", description="Crew role IDs in order", required="true", @OA\Schema(type="array", @OA\Items(type="number"))),
 * )
 */
