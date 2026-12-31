<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/*
 * Removes a person from the business's external crew (fork). Bookings they already fill keep them; they just can't
 * be chosen any more.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:EXTERNAL_CREW:EDIT") or !isset($_POST['crewExternal_id'])) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("crewExternal_deleted", 0);
$DBLIB->where("crewExternal_id", $_POST['crewExternal_id']);
$person = $DBLIB->getOne("crewExternal", ["crewExternal_id"]);
if (!$person) finish(false, ["code" => "NOT-FOUND", "message" => "Person not found"]);

$DBLIB->where("crewExternal_id", $person['crewExternal_id']);
if (!$DBLIB->update("crewExternal", ["crewExternal_deleted" => 1])) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not remove the person"]);
$bCMS->auditLog("DELETE", "crewExternal", null, $AUTH->data['users_userid'], null, null, $person['crewExternal_id']);
finish(true);

/** @OA\Post(
 *     path="/crewExternal/delete.php",
 *     summary="Delete External Crew Member",
 *     description="Remove a person from the business's external crew. Bookings they fill keep them.
Requires Instance Permission BUSINESS:EXTERNAL_CREW:EDIT
",
 *     operationId="deleteExternalCrew",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="crewExternal_id", in="query", description="Person ID", required="true", @OA\Schema(type="number")),
 * )
 */
