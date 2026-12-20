<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/JobTotals.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['multipliers']) or !is_string($_POST['multipliers'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

// A list of {"from": days, "to": days, "multiplier": number of day rates to charge}, or an empty list to remove them all
$rules = json_decode($_POST['multipliers'], true);
if (!is_array($rules) or !array_is_list($rules)) finish(false, ["code" => "PARAM-ERROR", "message" => "Multipliers must be a list"]);
if (count($rules) > 100) finish(false, ["code" => "PARAM-ERROR", "message" => "Too many multipliers"]);
$clean = [];
foreach ($rules as $rule) {
    if (!is_array($rule) or !isset($rule['from'], $rule['to'], $rule['multiplier']) or !is_scalar($rule['multiplier'])) finish(false, ["code" => "PARAM-ERROR", "message" => "Each multiplier needs a from, to and multiplier"]);
    $from = filter_var($rule['from'], FILTER_VALIDATE_INT);
    $to = filter_var($rule['to'], FILTER_VALIDATE_INT);
    if ($from === false or $to === false or $from < 1 or $to > 9999 or $from > $to) finish(false, ["code" => "PARAM-ERROR", "message" => "Days must be whole numbers from 1, and \"from\" can't be after \"to\""]);
    $multiplier = trim((string) $rule['multiplier']);
    if (!preg_match('/^\d{1,5}(\.\d{1,2})?$/', $multiplier)) finish(false, ["code" => "PARAM-ERROR", "message" => "Multipliers must be a number of day rates with up to 2 decimal places"]);
    // Tidy it up, so "01.50" is stored as "1.5"
    $parts = explode('.', $multiplier . '.');
    $whole = ltrim($parts[0], '0') ?: '0';
    $fraction = rtrim($parts[1], '0');
    $multiplier = $fraction === '' ? $whole : $whole . '.' . $fraction;
    if ($whole === '0') finish(false, ["code" => "PARAM-ERROR", "message" => "Multipliers can't be less than 1 day rate - use a discount instead"]);
    $clean[] = ["from" => $from, "to" => $to, "multiplier" => $multiplier];
}
usort($clean, function ($a, $b) {
    return $a['from'] <=> $b['from'];
});
for ($i = 1; $i < count($clean); $i++) {
    if ($clean[$i]['from'] <= $clean[$i - 1]['to']) finish(false, ["code" => "PARAM-ERROR", "message" => "Multipliers can't cover the same number of days twice"]);
}

$projectFinanceHelper = new projectFinance();

// The multipliers and the totals of every job they reprice change together or not at all
$DBLIB->startTransaction();
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$oldRules = projectFinance::parseDayRateMultipliers($DBLIB->setQueryOption('FOR UPDATE')->getValue("instances", "instances_dayRateMultipliers")); //Locked, so a save at the same time waits for this one
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("instances", ["instances_dayRateMultipliers" => count($clean) > 0 ? json_encode($clean) : null])) {
    $DBLIB->rollback();
    finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not update multipliers"]);
}
// Only jobs with something charged by the day can change
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id IN (SELECT projects_id FROM projectsLines WHERE projectsLines_deleted = 0 AND projectsLines_kind = 'type' AND projectsLines_customPrice IS NULL)");
$repriced = [];
foreach ($DBLIB->get("projects", null, array_merge(["projects_id"], projectFinance::DURATION_FIELDS)) as $project) {
    if ((string) $projectFinanceHelper->durationMathsForProject($project, $oldRules)['days'] !== (string) $projectFinanceHelper->durationMathsForProject($project, $clean)['days']) $repriced[] = (int) $project['projects_id'];
}
JobTotals::refresh(...$repriced);
if (!$DBLIB->commit()) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not update multipliers"]);

$bCMS->auditLog("EDIT-INSTANCE", "instances", "Set day rate multipliers to " . json_encode($clean), $AUTH->data['users_userid'], null, null, $AUTH->data['instance']["instances_id"]);
finish(true, null, ["multipliers" => $clean]);

/** @OA\Post(
 *     path="/instances/editDayRateMultipliers.php",
 *     summary="Edit Day Rate Multipliers",
 *     description="Set how many day rates to charge for a hire lasting a given number of days (e.g. 1.5 day rates for 2 days). Projects are repriced.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
",
 *     operationId="editDayRateMultipliers",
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
 *             ),
 *         ),
 *     ),
 *     @OA\Parameter(
 *         name="multipliers",
 *         in="query",
 *         description="JSON list of {from: days, to: days, multiplier: day rates to charge}. An empty list removes them all.",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
