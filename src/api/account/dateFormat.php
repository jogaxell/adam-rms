<?php
require_once __DIR__ . '/../apiHeadSecure.php';

$date = $_POST['date'] ?? null;
$time = $_POST['time'] ?? null;
if (!is_string($date) or !isset(DateFormat::DATES[$date]) or !in_array($time, DateFormat::TIMES, true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose a date and a time format"]);
$DBLIB->where("users_userid", $AUTH->data['users_userid']);
if ($DBLIB->update("users", ["users_dateFormat" => $date, "users_timeFormat" => $time], 1)) finish(true);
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
 * )
 */
