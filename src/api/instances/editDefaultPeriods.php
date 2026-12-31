<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/*
 * Sets the periods every new job of the business starts with (v2): periods is their names, one per line, in order.
 * Jobs that exist aren't changed.
 */
if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$names = [];
foreach (explode("\n", is_string($_POST['periods'] ?? null) ? $_POST['periods'] : '') as $name) {
    $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));
    if ($name === '') continue;
    if (mb_strlen($name) > 100) finish(false, ["code" => "PARAM-ERROR", "message" => "A period's name can be up to 100 characters"]);
    $names[] = $name;
}
if (count($names) > 20) finish(false, ["code" => "PARAM-ERROR", "message" => "Up to 20 default periods"]);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("instances", ["instances_defaultPeriods" => $names ? json_encode($names, JSON_UNESCAPED_UNICODE) : null])) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not save the periods"]);
$bCMS->auditLog("EDIT-INSTANCE", "instances", json_encode(["instances_defaultPeriods" => $names]), $AUTH->data['users_userid'], null, $AUTH->data['instance']['instances_id']);
finish(true, null, ["periods" => $names]);

/** @OA\Post(
 *     path="/instances/editDefaultPeriods.php",
 *     summary="Set the periods new jobs start with",
 *     description="Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT",
 *     operationId="editDefaultPeriods",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="periods (names)"),
 *     @OA\Parameter(name="periods", in="query", description="One name per line; empty for none", required="false", @OA\Schema(type="string")),
 * )
 */
