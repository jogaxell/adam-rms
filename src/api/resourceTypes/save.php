<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/projectFinance.php';
use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;

/*
 * Creates a resource type (fork), or changes one when resourceTypes_id is given: the presets a project's resources
 * are booked from. The kind says what a resource of the type is linked to (a person, a vehicle or a place).
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:RESOURCE_TYPES:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$instanceId = $AUTH->data['instance']['instances_id'];

$existing = null;
if (isset($_POST['resourceTypes_id']) and $_POST['resourceTypes_id'] !== '') {
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("resourceTypes_deleted", 0);
    $DBLIB->where("resourceTypes_id", $_POST['resourceTypes_id']);
    $existing = $DBLIB->getOne("resourceTypes", ["resourceTypes_id", "resourceTypes_priceMethod", "resourceTypes_rate"]);
    if (!$existing) finish(false, ["code" => "NOT-FOUND", "message" => "Resource type not found"]);
}

$name = trim((string) ($_POST['resourceTypes_name'] ?? ''));
if ($name === '' or mb_strlen($name) > 100) finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the type a name (up to 100 characters)"]);
$kind = (string) ($_POST['resourceTypes_kind'] ?? 'other');
if (!array_key_exists($kind, bCMS::RESOURCE_KINDS)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose what the type is linked to"]);
if ($kind === 'vehicle' and !$AUTH->data['instance']['modules']['vehicles']) finish(false, ["code" => "MODULE-OFF", "message" => "Vehicles are switched off"]);
$icon = trim((string) ($_POST['resourceTypes_icon'] ?? ''));
if ($icon === '') $icon = 'fas fa-circle';
if (!preg_match('/^fa[srlb]? fa-[a-z0-9-]{1,40}$/', $icon)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose an icon from the list"]);
$colour = strtolower(trim((string) ($_POST['resourceTypes_colour'] ?? '#6c757d')));
if (!preg_match('/^#[0-9a-f]{6}$/', $colour)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose a colour"]);
$minutes = trim((string) ($_POST['resourceTypes_defaultMinutes'] ?? '60'));
if (!preg_match('/^\d{1,5}$/', $minutes) or (int) $minutes < 5 or (int) $minutes > 44640) finish(false, ["code" => "PARAM-ERROR", "message" => "The default length must be between 5 minutes and 31 days"]);

$data = ["resourceTypes_name" => $name, "resourceTypes_kind" => $kind, "resourceTypes_icon" => $icon, "resourceTypes_colour" => $colour, "resourceTypes_defaultMinutes" => (int) $minutes];
// Price (v2): what a new booking of the type starts with. Not for crew, which is priced by its role's day rate. Not sent: kept
if (array_key_exists('resourceTypes_priceMethod', $_POST) and $AUTH->data['instance']['modules']['finance']) {
    $method = $kind === 'crew' ? 'none' : (string) $_POST['resourceTypes_priceMethod'];
    if (!array_key_exists($method, projectFinance::PRICE_METHODS)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose how it is priced"]);
    if ($method === 'km' and $kind !== 'vehicle') finish(false, ["code" => "PARAM-ERROR", "message" => "Only vehicles are priced per km"]);
    $rate = trim(str_replace(',', '.', (string) ($_POST['resourceTypes_rate'] ?? '')));
    if ($method === 'none') $rate = '';
    if ($rate !== '' and !preg_match('/^\d{1,7}(\.\d{1,2})?$/', $rate)) finish(false, ["code" => "PARAM-ERROR", "message" => "The rate must be an amount, e.g. 40 or 0.85"]);
    $data['resourceTypes_priceMethod'] = $method;
    $data['resourceTypes_rate'] = $rate === '' ? null : (int) (new DecimalMoneyParser(new ISOCurrencies()))->parse($rate, $AUTH->data['instance']['instances_config_currency'])->getAmount();
} elseif ($existing and ($kind === 'crew' or ($existing['resourceTypes_priceMethod'] === 'km' and $kind !== 'vehicle'))) $data += ["resourceTypes_priceMethod" => "none", "resourceTypes_rate" => null];
if ($existing) {
    $DBLIB->where("resourceTypes_id", $existing['resourceTypes_id']);
    if (!$DBLIB->update("resourceTypes", $data)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the resource type"]);
    $id = $existing['resourceTypes_id'];
} else {
    $bCMS->resourceTypes($instanceId); // A business without types gets the defaults first, so this one isn't alone
    $DBLIB->where("instances_id", $instanceId);
    $data['resourceTypes_rank'] = (int) $DBLIB->getValue("resourceTypes", "COALESCE(MAX(resourceTypes_rank), -1)") + 1;
    $data['instances_id'] = $instanceId;
    $id = $DBLIB->insert("resourceTypes", $data);
    if (!$id) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the resource type"]);
}
$bCMS->auditLog($existing ? "UPDATE" : "INSERT", "resourceTypes", json_encode($data), $AUTH->data['users_userid'], null, null, $id);
finish(true, null, ["resourceTypes_id" => $id]);

/** @OA\Post(
 *     path="/resourceTypes/save.php",
 *     summary="Save Resource Type",
 *     description="Create a resource type, or change one when resourceTypes_id is given.
Requires Instance Permission BUSINESS:RESOURCE_TYPES:EDIT
",
 *     operationId="saveResourceType",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="resourceTypes_id", in="query", description="Resource type to change", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="resourceTypes_name", in="query", description="Name", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="resourceTypes_kind", in="query", description="crew, vehicle, appointment, delivery or other", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="resourceTypes_icon", in="query", description="Font Awesome icon class, e.g. fas fa-user", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="resourceTypes_colour", in="query", description="Colour, #rrggbb", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="resourceTypes_priceMethod", in="query", description="none, flat, hour, day or km (vehicles)", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="resourceTypes_rate", in="query", description="Amount for the price method; optional", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="resourceTypes_defaultMinutes", in="query", description="Default length in minutes", required="false", @OA\Schema(type="number")),
 * )
 */
