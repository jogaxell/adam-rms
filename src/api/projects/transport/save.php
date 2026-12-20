<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectFinance.php';

use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;

/*
 * Adds a transport line to a project's finances, or changes one when payments_id is given (fork): a vehicle, the
 * km driven and the price per km (the vehicle's, unless one is given), kept on the line so a later price change on
 * the vehicle doesn't change it. Stored as a payments row of type 5; the total is price per km x km.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$currencyCode = $AUTH->data['instance']['instances_config_currency'];

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id'] ?? 0);
$project = $DBLIB->getOne("projects", ["projects_id"]);
if (!$project) finish(false, ["code" => "NOT-FOUND", "message" => "Project not found"]);

$existing = null;
if (isset($_POST['payments_id']) and $_POST['payments_id'] !== '') {
    $DBLIB->where("payments_id", $_POST['payments_id']);
    $DBLIB->where("projects_id", $project['projects_id']);
    $DBLIB->where("payments_type", 5);
    $DBLIB->where("payments_deleted", 0);
    $existing = $DBLIB->getOne("payments", ["payments_id", "payments_type", "payments_amount", "payments_quantity", "payments_distanceKm", "payments_vehicles_id", "payments_comment"]);
    if (!$existing) finish(false, ["code" => "NOT-FOUND", "message" => "Transport line not found"]);
}

// The vehicle: one of this business's. An archived one can stay on a line it's already on, but not be chosen anew
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("vehicles_deleted", 0);
$DBLIB->where("vehicles_id", $_POST['vehicles_id'] ?? 0);
$vehicle = $DBLIB->getOne("vehicles", ["vehicles_id", "vehicles_name", "vehicles_pricePerKm", "vehicles_archived"]);
if (!$vehicle) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose a vehicle"]);
if ($vehicle['vehicles_archived'] and (!$existing or $existing['payments_vehicles_id'] != $vehicle['vehicles_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "That vehicle is archived"]);

$km = trim(str_replace(',', '.', (string) ($_POST['distanceKm'] ?? '')));
if (!preg_match('/^\d{1,7}(\.\d)?$/', $km) or (float) $km <= 0) finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter the distance in km, e.g. 120 or 85.5"]);

$price = isset($_POST['pricePerKm']) ? trim(str_replace(',', '.', (string) $_POST['pricePerKm'])) : '';
if ($price === '') $pricePerKm = (int) $vehicle['vehicles_pricePerKm'];
else {
    if (!preg_match('/^\d{1,9}(\.\d{1,4})?$/', $price)) finish(false, ["code" => "PARAM-ERROR", "message" => "Price per km must be an amount, e.g. 0.85"]);
    try {
        $pricePerKm = (int) (new DecimalMoneyParser(new ISOCurrencies()))->parse($price, $currencyCode)->getAmount();
    } catch (Exception $e) {
        finish(false, ["code" => "PARAM-ERROR", "message" => "Price per km must be an amount, e.g. 0.85"]);
    }
}
$comment = trim((string) ($_POST['payments_comment'] ?? ''));
if (mb_strlen($comment) > 500) finish(false, ["code" => "PARAM-ERROR", "message" => "The note is too long"]);

$row = [
    "payments_type" => 5,
    "payments_amount" => $pricePerKm,
    "payments_quantity" => 1,
    "payments_distanceKm" => number_format((float) $km, 1, '.', ''),
    "payments_vehicles_id" => $vehicle['vehicles_id'],
    "payments_supplier" => $vehicle['vehicles_name'],
    "payments_comment" => ($comment === '' ? null : $comment),
];

$projectFinanceCacher = new projectFinanceCacher($project['projects_id']);
$DBLIB->startTransaction();
if ($existing) {
    $DBLIB->where("payments_id", $existing['payments_id']);
    if (!$DBLIB->update("payments", $row)) {
        $DBLIB->rollback();
        finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the transport line"]);
    }
    $projectFinanceCacher->adjustPayment(5, projectFinance::paymentTotal($existing, $currencyCode), true);
    $paymentId = $existing['payments_id'];
    $bCMS->auditLog("UPDATE", "payments", ["payments_id" => $paymentId, "from" => array_intersect_key($existing, $row), "to" => $row], $AUTH->data['users_userid'], null, $project['projects_id'], $paymentId);
} else {
    $row['projects_id'] = $project['projects_id'];
    $row['payments_date'] = date("Y-m-d H:i:s");
    $paymentId = $DBLIB->insert("payments", $row);
    if (!$paymentId) {
        $DBLIB->rollback();
        finish(false, ["code" => "SAVE-ERROR", "message" => "Could not add the transport line"]);
    }
    $bCMS->auditLog("INSERT", "payments", $paymentId, $AUTH->data['users_userid'], null, $project['projects_id'], $paymentId);
}
$total = projectFinance::paymentTotal($row, $currencyCode);
$projectFinanceCacher->adjustPayment(5, $total, false);
if (!$projectFinanceCacher->save()) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-ERROR", "message" => "Could not update the project's totals"]);
}
$DBLIB->commit();
finish(true, null, ["payments_id" => (int) $paymentId, "total" => $total->getAmount()]);

/** @OA\Post(
 *     path="/projects/transport/save.php",
 *     summary="Save Transport Line",
 *     description="Add a transport cost to a project (a vehicle, km driven and price per km), or change one when payments_id is given. The total, price per km x km, is added to the project's finances. Delete it with projects/deletePayment.php.
Requires Instance Permission PROJECTS:PROJECT_PAYMENTS:CREATE
",
 *     operationId="saveTransport",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object",
 *         @OA\Property(property="result", type="boolean", description="Whether the request was successful"),
 *         @OA\Property(property="response", type="object", @OA\Property(property="payments_id", type="number"), @OA\Property(property="total", type="string", description="Total in minor units")),
 *     ))),
 *     @OA\Parameter(name="projects_id", in="query", description="Project ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="payments_id", in="query", description="Transport line to change (empty to add one)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="vehicles_id", in="query", description="Vehicle", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="distanceKm", in="query", description="Km driven, up to one decimal place", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="pricePerKm", in="query", description="Price per km (decimal); empty for the vehicle's", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="payments_comment", in="query", description="Note, e.g. the route", required="false", @OA\Schema(type="string")),
 * )
 */
