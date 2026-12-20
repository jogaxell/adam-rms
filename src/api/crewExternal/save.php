<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/*
 * Adds a person without an account to the business's external crew (fork), or changes one when crewExternal_id is
 * given: a name, their company and, optionally, a phone number, email address and notes. External crew can be
 * assigned to crew bookings like the business's users.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:EXTERNAL_CREW:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$instanceId = $AUTH->data['instance']['instances_id'];

$existing = null;
if (isset($_POST['crewExternal_id']) and $_POST['crewExternal_id'] !== '') {
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("crewExternal_deleted", 0);
    $DBLIB->where("crewExternal_id", $_POST['crewExternal_id']);
    $existing = $DBLIB->getOne("crewExternal", ["crewExternal_id"]);
    if (!$existing) finish(false, ["code" => "NOT-FOUND", "message" => "Person not found"]);
}

$text = function ($key, $max, $label) {
    $value = trim((string) ($_POST[$key] ?? ''));
    if (mb_strlen($value) > $max) finish(false, ["code" => "PARAM-ERROR", "message" => $label . " can be up to " . $max . " characters"]);
    return $value === '' ? null : $value;
};
$data = [
    "crewExternal_name1" => $text('crewExternal_name1', 100, "The first name"),
    "crewExternal_name2" => $text('crewExternal_name2', 100, "The last name"),
    "crewExternal_company" => $text('crewExternal_company', 100, "The company"),
    "crewExternal_email" => $text('crewExternal_email', 200, "The email address"),
    "crewExternal_phone" => $text('crewExternal_phone', 50, "The phone number"),
    "crewExternal_notes" => $text('crewExternal_notes', 2000, "The notes"),
];
if ($data['crewExternal_name1'] === null) finish(false, ["code" => "PARAM-ERROR", "message" => "Please give a first name"]);
if ($data['crewExternal_email'] !== null and !filter_var($data['crewExternal_email'], FILTER_VALIDATE_EMAIL)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please give a valid email address, or none"]);
if ($data['crewExternal_phone'] !== null and !preg_match('/^[0-9+()\/. -]{3,50}$/', $data['crewExternal_phone'])) finish(false, ["code" => "PARAM-ERROR", "message" => "Please give a phone number with digits, spaces and + ( ) / . - only"]);

if ($existing) {
    $DBLIB->where("crewExternal_id", $existing['crewExternal_id']);
    if (!$DBLIB->update("crewExternal", $data)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the person"]);
    $id = $existing['crewExternal_id'];
} else {
    $data['instances_id'] = $instanceId;
    $id = $DBLIB->insert("crewExternal", $data);
    if (!$id) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the person"]);
}
$bCMS->auditLog($existing ? "UPDATE" : "INSERT", "crewExternal", json_encode($data), $AUTH->data['users_userid'], null, null, $id);
finish(true, null, ["crewExternal_id" => (int) $id]);

/** @OA\Post(
 *     path="/crewExternal/save.php",
 *     summary="Save External Crew Member",
 *     description="Add a person without an account to the business's external crew, or change one when crewExternal_id is given.
Requires Instance Permission BUSINESS:EXTERNAL_CREW:EDIT
",
 *     operationId="saveExternalCrew",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="crewExternal_id", in="query", description="Person to change", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="crewExternal_name1", in="query", description="First name", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewExternal_name2", in="query", description="Last name", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewExternal_company", in="query", description="Company", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewExternal_email", in="query", description="Email", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewExternal_phone", in="query", description="Phone", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewExternal_notes", in="query", description="Notes", required="false", @OA\Schema(type="string")),
 * )
 */
