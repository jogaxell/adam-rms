<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/comments.php';

/* Its author, or whoever manages the project, takes a comment off (fork). The row stays, hidden. */
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_POST['comment_id'])) die("404");

$comment = Comments::projectComment($_POST['comment_id']);
if (!$comment) finish(false, ["code" => "NOT-FOUND", "message" => "Comment not found"]);
if ($comment['users_userid'] != $AUTH->data['users_userid'] and !$AUTH->instancePermissionCheck(Comments::MANAGE_PROJECT)) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't delete this comment"]);

$DBLIB->where("auditLog_id", $comment['auditLog_id']);
if (!$DBLIB->update("auditLog", ["auditLog_deleted" => 1], 1)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not delete the comment"]);
$bCMS->auditLog("DELETE-COMMENT", Comments::PROJECT_HISTORY, $comment['auditLog_actionData'], $AUTH->data['users_userid'], $comment['users_userid'], $comment['projects_id'], $comment['auditLog_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/deleteComment.php",
 *     summary="Delete Comment",
 *     description="Delete a project comment: your own, or with PROJECTS:EDIT:DESCRIPTION_AND_SUB_PROJECTS anyone's.
Requires Instance Permission PROJECTS:VIEW",
 *     operationId="deleteComment",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="comment_id", in="query", description="The comment (auditLog_id)", required="true", @OA\Schema(type="string")),
 * )
 */
