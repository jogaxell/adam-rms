<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/comments.php';

/* A comment's author changes what it says (fork); the text before stays in the audit log. */
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_POST['comment_id']) or !is_string($_POST['text'] ?? null)) die("404");

$comment = Comments::projectComment($_POST['comment_id']);
if (!$comment) finish(false, ["code" => "NOT-FOUND", "message" => "Comment not found"]);
if ($comment['users_userid'] != $AUTH->data['users_userid']) finish(false, ["code" => "AUTH-ERROR", "message" => "Only its author can edit a comment"]);

$text = $bCMS->cleanString($_POST['text']);
if (trim(str_replace("\xc2\xa0", " ", html_entity_decode(strip_tags($text, "<img><hr>")))) === "") finish(false, ["code" => "PARAM-ERROR", "message" => "A comment can't be empty - delete it instead"]);
if ($text !== $comment['auditLog_actionData']) {
    $bCMS->auditLog("EDIT-COMMENT", Comments::PROJECT_HISTORY, $comment['auditLog_actionData'], $AUTH->data['users_userid'], null, $comment['projects_id'], $comment['auditLog_id']);
    $DBLIB->where("auditLog_id", $comment['auditLog_id']);
    if (!$DBLIB->update("auditLog", ["auditLog_actionData" => $text], 1)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the comment"]);
}
finish(true, null, ["text" => $text, "edited" => Comments::edited(Comments::PROJECT_HISTORY, [$comment['auditLog_id']])[$comment['auditLog_id']] ?? null]);

/** @OA\Post(
 *     path="/projects/editComment.php",
 *     summary="Edit Comment",
 *     description="Change your own project comment. The previous text is kept in the audit log.
Requires Instance Permission PROJECTS:VIEW",
 *     operationId="editComment",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="comment_id", in="query", description="The comment (auditLog_id)", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="text", in="query", description="New text (HTML)", required="true", @OA\Schema(type="string")),
 * )
 */
