<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/*
 * Switches the business's modules on or off (v2): modules[key] = 1 or 0 for each key of Modules::MODULES. Keys left
 * out keep their state. Nothing is deleted when a module goes off; its permissions just stop working.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$submitted = $_POST['modules'] ?? [];
if (!is_array($submitted)) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid modules"]);
$modules = Modules::enabled($AUTH->data['instance']);
foreach ($submitted as $key => $on) {
    if (!array_key_exists($key, Modules::MODULES)) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown module"]);
    $modules[$key] = in_array((string) $on, ["1", "true", "on"], true);
}
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("instances", ["instances_modules" => json_encode($modules)])) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the modules"]);
$bCMS->auditLog("EDIT-INSTANCE", "instances", json_encode(["instances_modules" => $modules]), $AUTH->data['users_userid'], null, $AUTH->data['instance']['instances_id']);
finish(true, null, ["modules" => $modules]);

/** @OA\Post(
 *     path="/instances/modules.php",
 *     summary="Switch modules on or off",
 *     description="Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT",
 *     operationId="saveModules",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="modules"),
 *     @OA\Parameter(name="modules", in="query", description="key => 1 or 0", required="true", @OA\Schema(type="array")),
 * )
 */
