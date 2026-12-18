<?php
require_once __DIR__ . '/../apiHeadSecure.php';
use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;

/*
 * Creates a crew role (fork), or changes one when crewRoles_id is given: a name and a day rate (the price per person
 * per day). A new rate applies to crew booked from then on; bookings already made keep the rate they were made at.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:CREW_ROLES:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$instanceId = $AUTH->data['instance']['instances_id'];

$existing = null;
if (isset($_POST['crewRoles_id']) and $_POST['crewRoles_id'] !== '') {
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("crewRoles_deleted", 0);
    $DBLIB->where("crewRoles_id", $_POST['crewRoles_id']);
    $existing = $DBLIB->getOne("crewRoles", ["crewRoles_id"]);
    if (!$existing) finish(false, ["code" => "NOT-FOUND", "message" => "Crew role not found"]);
}

$name = trim((string) ($_POST['crewRoles_name'] ?? ''));
if ($name === '' or mb_strlen($name) > 100) finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the role a name (up to 100 characters)"]);
$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("crewRoles_deleted", 0);
$DBLIB->where("crewRoles_name", $name);
if ($existing) $DBLIB->where("crewRoles_id", $existing['crewRoles_id'], "!=");
if ($DBLIB->getValue("crewRoles", "COUNT(*)") > 0) finish(false, ["code" => "PARAM-ERROR", "message" => "There's already a role with that name"]);
$rate = trim(str_replace(',', '.', (string) ($_POST['crewRoles_dayRate'] ?? '')));
if ($rate === '') $rate = '0';
if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $rate)) finish(false, ["code" => "PARAM-ERROR", "message" => "The day rate must be an amount, e.g. 250 or 249.50"]);
$rate = (int) (new DecimalMoneyParser(new ISOCurrencies()))->parse($rate, $AUTH->data['instance']['instances_config_currency'])->getAmount();

$data = ["crewRoles_name" => $name, "crewRoles_dayRate" => $rate];
if ($existing) {
    $DBLIB->where("crewRoles_id", $existing['crewRoles_id']);
    if (!$DBLIB->update("crewRoles", $data)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the crew role"]);
    $id = $existing['crewRoles_id'];
} else {
    $DBLIB->where("instances_id", $instanceId);
    $data['crewRoles_rank'] = (int) $DBLIB->getValue("crewRoles", "COALESCE(MAX(crewRoles_rank), -1)") + 1;
    $data['instances_id'] = $instanceId;
    $id = $DBLIB->insert("crewRoles", $data);
    if (!$id) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the crew role"]);
}
$bCMS->auditLog($existing ? "UPDATE" : "INSERT", "crewRoles", json_encode($data), $AUTH->data['users_userid'], null, null, $id);
finish(true, null, ["crewRoles_id" => (int) $id]);

/** @OA\Post(
 *     path="/crewRoles/save.php",
 *     summary="Save Crew Role",
 *     description="Create a crew role with its day rate, or change one when crewRoles_id is given.
Requires Instance Permission BUSINESS:CREW_ROLES:EDIT
",
 *     operationId="saveCrewRole",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="crewRoles_id", in="query", description="Crew role to change", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="crewRoles_name", in="query", description="Name", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewRoles_dayRate", in="query", description="Price per person per day, e.g. 250.00", required="false", @OA\Schema(type="string")),
 * )
 */
