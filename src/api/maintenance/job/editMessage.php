<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/comments.php';

/* A message's author changes what it says (fork); the text before stays in the audit log. */
if (!$AUTH->instancePermissionCheck("MAINTENANCE_JOBS:EDIT:ADD_MESSAGE_TO_JOB") or !isset($_POST['message_id']) or !is_string($_POST['text'] ?? null)) die("404");

$message = Comments::jobMessage($_POST['message_id']);
if (!$message) finish(false, ["code" => "NOT-FOUND", "message" => "Message not found"]);
if ($message['users_userid'] != $AUTH->data['users_userid']) finish(false, ["code" => "AUTH-ERROR", "message" => "Only its author can edit a message"]);
if ((string) $message['maintenanceJobsMessages_text'] === "") finish(false, ["code" => "PARAM-ERROR", "message" => "A file has no text to edit"]);

$text = $_POST['text'];
if (trim($text) === "") finish(false, ["code" => "PARAM-ERROR", "message" => "A message can't be empty - delete it instead"]);
if ($text !== $message['maintenanceJobsMessages_text']) {
    $bCMS->auditLog("EDIT-COMMENT", Comments::JOB_HISTORY, $message['maintenanceJobsMessages_text'], $AUTH->data['users_userid'], null, null, $message['maintenanceJobsMessages_id']);
    $DBLIB->where("maintenanceJobsMessages_id", $message['maintenanceJobsMessages_id']);
    if (!$DBLIB->update("maintenanceJobsMessages", ["maintenanceJobsMessages_text" => $text], 1)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the message"]);
}
finish(true, null, ["text" => $text, "edited" => Comments::edited(Comments::JOB_HISTORY, [$message['maintenanceJobsMessages_id']])[$message['maintenanceJobsMessages_id']] ?? null]);

/** @OA\Post(
 *     path="/maintenance/job/editMessage.php",
 *     summary="Edit Message",
 *     description="Change your own message on a maintenance job. The previous text is kept in the audit log.
Requires Instance Permission MAINTENANCE_JOBS:EDIT:ADD_MESSAGE_TO_JOB",
 *     operationId="editMessage",
 *     tags={"maintenanceJobs"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="message_id", in="query", description="The message", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="text", in="query", description="New text", required="true", @OA\Schema(type="string")),
 * )
 */
