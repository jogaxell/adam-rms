<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/comments.php';

/* Its author, or whoever edits maintenance jobs, takes a message off (fork). The row stays, hidden. */
if (!$AUTH->instancePermissionCheck("MAINTENANCE_JOBS:VIEW") or !isset($_POST['message_id'])) die("404");

$message = Comments::jobMessage($_POST['message_id']);
if (!$message) finish(false, ["code" => "NOT-FOUND", "message" => "Message not found"]);
$own = ($message['users_userid'] == $AUTH->data['users_userid'] and $AUTH->instancePermissionCheck("MAINTENANCE_JOBS:EDIT:ADD_MESSAGE_TO_JOB"));
if (!$own and !$AUTH->instancePermissionCheck(Comments::MANAGE_JOB)) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't delete this message"]);

$DBLIB->where("maintenanceJobsMessages_id", $message['maintenanceJobsMessages_id']);
if (!$DBLIB->update("maintenanceJobsMessages", ["maintenanceJobsMessages_deleted" => 1], 1)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not delete the message"]);
$bCMS->auditLog("DELETE-COMMENT", Comments::JOB_HISTORY, $message['maintenanceJobsMessages_text'], $AUTH->data['users_userid'], $message['users_userid'], null, $message['maintenanceJobsMessages_id']);
finish(true);

/** @OA\Post(
 *     path="/maintenance/job/deleteMessage.php",
 *     summary="Delete Message",
 *     description="Delete a maintenance job message: your own, or with MAINTENANCE_JOBS:EDIT anyone's.
Requires Instance Permission MAINTENANCE_JOBS:VIEW",
 *     operationId="deleteMessage",
 *     tags={"maintenanceJobs"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="message_id", in="query", description="The message", required="true", @OA\Schema(type="string")),
 * )
 */
