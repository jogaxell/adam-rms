<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/*
 * Deletes a crew role (fork). Crew already booked in it keeps it, and its price; it just can't be chosen any more.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:CREW_ROLES:EDIT") or !isset($_POST['crewRoles_id'])) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("crewRoles_deleted", 0);
$DBLIB->where("crewRoles_id", $_POST['crewRoles_id']);
$role = $DBLIB->getOne("crewRoles", ["crewRoles_id"]);
if (!$role) finish(false, ["code" => "NOT-FOUND", "message" => "Crew role not found"]);

$DBLIB->where("crewRoles_id", $role['crewRoles_id']);
if (!$DBLIB->update("crewRoles", ["crewRoles_deleted" => 1])) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not delete the crew role"]);
$bCMS->auditLog("DELETE", "crewRoles", null, $AUTH->data['users_userid'], null, null, $role['crewRoles_id']);
finish(true);

/** @OA\Post(
 *     path="/crewRoles/delete.php",
 *     summary="Delete Crew Role",
 *     description="Delete a crew role. Crew booked in it keeps it.
Requires Instance Permission BUSINESS:CREW_ROLES:EDIT
",
 *     operationId="deleteCrewRole",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="crewRoles_id", in="query", description="Crew role ID", required="true", @OA\Schema(type="number")),
 * )
 */
