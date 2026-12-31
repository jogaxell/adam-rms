<?php
require_once __DIR__ . '/../apiHeadSecure.php';

use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;

/*
 * Creates a vehicle, or changes one when vehicles_id is given (fork). Vehicles are kept apart from assets: a
 * licence plate (unique in the business), make, model, payload and a price per km for transport costs, and the
 * crew role its driver is booked in (crewRoles_id, one of the business's crew roles; empty for none).
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:VEHICLES:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$text = function ($key, $limit, $required = false) use ($bCMS) {
    $value = isset($_POST[$key]) ? trim((string) $_POST[$key]) : '';
    if ($value === '') {
        if ($required) finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the vehicle a name"]);
        return null;
    }
    if (mb_strlen($value) > $limit) finish(false, ["code" => "PARAM-ERROR", "message" => "Too long: " . $bCMS->sanitizeString($key)]);
    return $value;
};
$data = [
    "vehicles_name" => $text('vehicles_name', 200, true),
    "vehicles_licensePlate" => $text('vehicles_licensePlate', 20),
    "vehicles_brand" => $text('vehicles_brand', 100),
    "vehicles_model" => $text('vehicles_model', 100),
    "vehicles_notes" => $text('vehicles_notes', 5000),
];
if ($data['vehicles_licensePlate'] !== null) $data['vehicles_licensePlate'] = mb_strtoupper(preg_replace('/\s+/', ' ', $data['vehicles_licensePlate']));

$payload = isset($_POST['vehicles_payloadKg']) ? trim(str_replace(',', '.', (string) $_POST['vehicles_payloadKg'])) : '';
if ($payload === '') $data['vehicles_payloadKg'] = null;
elseif (preg_match('/^\d{1,8}(\.\d)?$/', $payload)) $data['vehicles_payloadKg'] = $payload;
else finish(false, ["code" => "PARAM-ERROR", "message" => "Payload must be a number of kg, e.g. 1200 or 850.5"]);

$price = isset($_POST['vehicles_pricePerKm']) ? trim(str_replace(',', '.', (string) $_POST['vehicles_pricePerKm'])) : '';
if ($price === '') $price = '0';
if (!preg_match('/^\d{1,9}(\.\d{1,4})?$/', $price)) finish(false, ["code" => "PARAM-ERROR", "message" => "Price per km must be an amount, e.g. 0.85"]);
try {
    $data['vehicles_pricePerKm'] = (new DecimalMoneyParser(new ISOCurrencies()))->parse($price, $AUTH->data['instance']['instances_config_currency'])->getAmount();
} catch (Exception $e) {
    finish(false, ["code" => "PARAM-ERROR", "message" => "Price per km must be an amount, e.g. 0.85"]);
}

$vehicleId = isset($_POST['vehicles_id']) && $_POST['vehicles_id'] !== '' ? $_POST['vehicles_id'] : null;
if ($vehicleId !== null) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("vehicles_deleted", 0);
    $DBLIB->where("vehicles_id", $vehicleId);
    if (!$DBLIB->getOne("vehicles", ["vehicles_id"])) finish(false, ["code" => "NOT-FOUND", "message" => "Vehicle not found"]);
}
if ($data['vehicles_licensePlate'] !== null) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("vehicles_deleted", 0);
    $DBLIB->where("vehicles_licensePlate", $data['vehicles_licensePlate']);
    if ($vehicleId !== null) $DBLIB->where("vehicles_id", $vehicleId, "!=");
    $other = $DBLIB->getOne("vehicles", ["vehicles_name"]);
    if ($other) finish(false, ["code" => "PARAM-ERROR", "message" => "Licence plate " . $bCMS->sanitizeString($data['vehicles_licensePlate']) . " is already on " . $bCMS->sanitizeString($other['vehicles_name'])]);
}

// The driver role: one of this business's crew roles, or empty for none; left as it is when not sent. One since
// deleted can stay on a vehicle that already has it
if (array_key_exists('crewRoles_id', $_POST)) $data['crewRoles_id'] = null;
if (isset($_POST['crewRoles_id']) and $_POST['crewRoles_id'] !== '') {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("crewRoles_id", $_POST['crewRoles_id']);
    $role = $DBLIB->getOne("crewRoles", ["crewRoles_id", "crewRoles_deleted"]);
    $keeps = false;
    if ($role and $role['crewRoles_deleted'] and $vehicleId !== null) {
        $DBLIB->where("vehicles_id", $vehicleId);
        $keeps = $DBLIB->getValue("vehicles", "crewRoles_id") == $role['crewRoles_id'];
    }
    if (!$role or ($role['crewRoles_deleted'] and !$keeps)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose one of this business's crew roles as the driver role"]);
    $data['crewRoles_id'] = (int) $role['crewRoles_id'];
}

if ($vehicleId === null) {
    $data['instances_id'] = $AUTH->data['instance']['instances_id'];
    $vehicleId = $DBLIB->insert("vehicles", $data);
    if (!$vehicleId) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not add the vehicle"]);
    $bCMS->auditLog("INSERT", "vehicles", json_encode($data), $AUTH->data['users_userid'], null, null, $vehicleId);
} else {
    $DBLIB->where("vehicles_id", $vehicleId);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    if (!$DBLIB->update("vehicles", $data)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the vehicle"]);
    $bCMS->auditLog("UPDATE", "vehicles", json_encode($data), $AUTH->data['users_userid'], null, null, $vehicleId);
}
finish(true, null, ["vehicles_id" => (int) $vehicleId]);

/** @OA\Post(
 *     path="/vehicles/save.php",
 *     summary="Save Vehicle",
 *     description="Create a vehicle, or change one when vehicles_id is given.
Requires Instance Permission BUSINESS:VEHICLES:EDIT
",
 *     operationId="saveVehicle",
 *     tags={"vehicles"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object",
 *         @OA\Property(property="result", type="boolean", description="Whether the request was successful"),
 *         @OA\Property(property="response", type="object", @OA\Property(property="vehicles_id", type="number", description="The vehicle's ID")),
 *     ))),
 *     @OA\Parameter(name="vehicles_id", in="query", description="Vehicle to change (empty to create one)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="vehicles_name", in="query", description="Name", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewRoles_id", in="query", description="The crew role its driver is booked in (empty for none; left as it is when not sent)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="vehicles_licensePlate", in="query", description="Licence plate, unique in the business", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="vehicles_brand", in="query", description="Make", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="vehicles_model", in="query", description="Model", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="vehicles_payloadKg", in="query", description="Carrying capacity in kg", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="vehicles_pricePerKm", in="query", description="Price per km (decimal, business currency)", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="vehicles_notes", in="query", description="Notes", required="false", @OA\Schema(type="string")),
 * )
 */
