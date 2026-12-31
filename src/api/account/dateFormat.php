<?php
require_once __DIR__ . '/../apiHeadSecure.php';

$date = $_POST['date'] ?? null;
$time = $_POST['time'] ?? null;
$weekdays = $_POST['weekdays'] ?? null; // Left as it is when not given. An empty choice: as the business writes them
if (!is_string($date) or ($date !== '' and !isset(DateFormat::DATES[$date])) or ($time !== '' and !in_array($time, DateFormat::TIMES, true))) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose a date and a time format"]);
$update = ["users_dateFormat" => $date, "users_timeFormat" => $time];
if ($weekdays !== null) {
    if (!is_string($weekdays) or ($weekdays !== '' and !isset(DateFormat::WEEKDAYS[$weekdays]))) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose English or German weekday names"]);
    $update["users_weekdayNames"] = $weekdays;
}
$DBLIB->where("users_userid", $AUTH->data['users_userid']);
if ($DBLIB->update("users", $update, 1)) finish(true);
else finish(false, ["code" => null, "message" => "Update error"]);

/** @OA\Post(
 *     path="/account/dateFormat.php",
 *     summary="Date and time format",
 *     description="Set how dates and times are shown to the current user",
 *     operationId="setDateFormat",
 *     tags={"account"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="date", in="query", description="DD.MM.YYYY, DD/MM/YYYY, MM/DD/YYYY or YYYY-MM-DD", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="time", in="query", description="24 or 12", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="weekdays", in="query", description="Weekday names: en or de", required="false", @OA\Schema(type="string")),
 * )
 */
