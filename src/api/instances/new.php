<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Auth/instanceActions.php';
require_once __DIR__ . '/../../common/libs/Auth/DefaultRoles.php';
require_once __DIR__ . '/../../common/libs/Instances/Defaults.php';
require_once __DIR__ . '/../../common/libs/Booking/JobMaterialEditor.php';
require_once __DIR__ . '/../../common/libs/Booking/Crewmail.php';
if (($CONFIG["NEW_INSTANCE_ENABLED"] !== "Enabled" and !$AUTH->serverPermissionCheck("INSTANCES:CREATE")) or !isset($_POST['instances_name'])) die("404");
$currency = !empty($_POST['instances_config_currency']) ? $_POST['instances_config_currency'] : 'GBP';
//Every amount the business shows is formatted in this currency, so an unknown one would break its pages (and the server's list of businesses)
if (!is_string($currency) or !(new \Money\Currencies\ISOCurrencies())->contains(new \Money\Currency($currency))) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown currency"]);

$instance = $DBLIB->insert("instances", [
    "instances_name" => $_POST['instances_name'],
    "instances_address" => $_POST['instances_name'],
    "instances_website" => $_POST['instances_website'],
    "instances_email" => $_POST['instances_email'],
    "instances_phone" => $_POST['instances_phone'],
    "instances_config_currency" => $currency,
    "instances_storageLimit" => 0,
    "instances_storageEnabled" => 1,
    "instances_suspended" => ($CONFIGCLASS->get('NEW_INSTANCE_SUSPENDED') == "Suspended") ? 1 : 0,
    "instances_suspendedReason" => $CONFIGCLASS->get('NEW_INSTANCE_SUSPENDED_REASON'),
    "instances_calendarConfig" => '{"showProjectStatus":true,"showSubProjects":true,"useCustomWeekNumbers":true,"defaultView":"dayGridMonth"}',
    "instances_modules" => Modules::forNewBusiness(),
    "instances_defaultPeriods" => json_encode(Crewmail::DEFAULT_PERIODS),
]);
if (!$instance) finish(false, ["code" => "CREATE-INSTANCE-FAIL", "message" => "Could not create new business"]);

$position = $DBLIB->insert("instancePositions", [
    "instances_id" => $instance,
    "instancePositions_displayName" => "Administrator",
    "instancePositions_rank" => 1,
    "instancePositions_actions" => implode(",", array_keys($instanceActions))
]);
if (!$position) finish(false, ["code" => "CREATE-POSITION-FAIL", "message" => "Could not create new business"]);

$userPosition = $DBLIB->insert("userInstances", [
    "users_userid" => $PAGEDATA['USERDATA']['users_userid'],
    "instancePositions_id" => $position,
    "userInstances_label" => $_POST['role'],
]);
if (!$userPosition) finish(false, ["code" => "ADD-USER-TO-INSTANCE-FAIL", "message" => "Could not create new business"]);
// The other roles the server gives new businesses (v2): Project manager, Warehouse, Technician, Finance, Viewer ...
// The creator's Administrator role above always has every permission, whatever the server's templates say
try {
    DefaultRoles::addTo((int) $instance, $instanceActions);
} catch (Exception $e) {
    finish(false, ["code" => "CREATE-POSITION-FAIL", "message" => $e->getMessage()]);
}

// New jobs start with one section (v2); Business settings can change the list
$DBLIB->where("instances_id", $instance);
if (!$DBLIB->update("instances", ["instances_defaultSections" => json_encode(["Artikel"])], 1)) finish(false, ["code" => "ADD-DEFAULTS-FAIL", "message" => "Could not create new business"]);

// The standard project types, project statuses, asset statuses and crew roles (v2)
try {
    Defaults::addProjectTypes((int) $instance);
    Defaults::addProjectStatuses((int) $instance);
    Defaults::addAssetStatuses((int) $instance);
    Defaults::addCrewRoles((int) $instance);
} catch (Exception $e) {
    finish(false, ["code" => "ADD-DEFAULTS-FAIL", "message" => $e->getMessage()]);
}

$bCMS->resourceTypes($instance); // The default resource types (fork)
require_once __DIR__ . '/../../common/libs/Booking/Inspections.php';
Inspections::addSample((int) $instance); // An example template to complete

finish(true, null, ["instanceid" => $instance]);

/** @OA\Post(
 *     path="/instances/new.php", 
 *     summary="Create Instance", 
 *     description="Create a new instance  
Requires server permission INSTANCES:CREATE or NEW_INSTANCE_ENABLED to be set to enabled in the server config
", 
 *     operationId="createInstance", 
 *     tags={"instances"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *                 @OA\Property(
 *                     property="instanceid", 
 *                     type="number", 
 *                     description="The instance id",
 *                 ),
 *         ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="404", 
 *         description="Auth Fail",
 *     ), 
 *     @OA\Response(
 *         response="default", 
 *         description="Error",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="instances_name",
 *         in="query",
 *         description="The instance name",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="instances_website",
 *         in="query",
 *         description="The instance website",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="instances_email",
 *         in="query",
 *         description="The instance email",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="instances_phone",
 *         in="query",
 *         description="The instance phone number",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="role",
 *         in="query",
 *         description="The user's role id",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */
