<?php
require_once __DIR__ . '/../apiHeadSecure.php';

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
    $existing = $DBLIB->getOne("resourceTypes", ["resourceTypes_id"]);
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
 *     @OA\Parameter(name="resourceTypes_defaultMinutes", in="query", description="Default length in minutes", required="false", @OA\Schema(type="number")),
 * )
 */
