<?php
require_once __DIR__ . '/../apiHeadSecure.php';

$style = $_POST['style'] ?? null;
if (!in_array($style, ["timeline", "classic"], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose the timeline or the classic calendar"]);
$DBLIB->where("users_userid", $AUTH->data['users_userid']);
if ($DBLIB->update("users", ["users_calendarStyle" => $style], 1)) finish(true);
else finish(false, ["code" => null, "message" => "Update error"]);

/** @OA\Post(
 *     path="/account/calendarStyle.php",
 *     summary="Calendar style",
 *     description="Set how the current user's calendars look",
 *     operationId="setCalendarStyle",
 *     tags={"account"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="style", in="query", description="timeline or classic", required="true", @OA\Schema(type="string")),
 * )
 */
