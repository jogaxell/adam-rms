<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../notifications/email/email.php';

/*
 * Emails a stored Crewmail version (file id) to the people chosen from those booked (recipients[] of keys like "u12"
 * or "e5", from data.php), with a text of the sender's. The PDF is attached. Sent one email per person.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$project = crewmailProject();
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$file = $DBLIB->rawQueryOne("SELECT * FROM s3files WHERE s3files_id = ? AND s3files_meta_type = 27 AND s3files_meta_subType = ? AND instances_id = ? AND s3files_meta_deleteOn IS NULL", [$_POST['file'] ?? 0, $project['projects_id'], $instanceId]);
if (!$file) crewmailFail("Create the Crewmail first");
$keys = $_POST['recipients'] ?? [];
if (!is_array($keys) or !$keys) crewmailFail("Choose who gets the Crewmail");
$text = trim(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['text'] ?? '')));
if (mb_strlen($text) > 10000) crewmailFail("The text is longer than 10000 characters");

$data = Crewmail::data((int) $project['projects_id'], $AUTH->data['instance']);
$booked = array_column($data['recipients'], null, 'key');
$unknown = array_diff($keys, array_keys($booked));
if ($unknown) crewmailFail("Only people booked on the job can get its Crewmail");

$temp = tempnam(sys_get_temp_dir(), "crewmail");
if (!FileStorage::forFile($file)->download(FileStorage::key($file), $temp)) {
    unlink($temp);
    crewmailFail("Could not read the stored Crewmail");
}
$subject = str_replace("{job}", $data['job']['heading'], $data['settings']['texts']['emailSubject']);
$html = nl2br(htmlspecialchars($text, ENT_QUOTES)) . ($text !== '' ? "<br><br>" : "") . "<i>" . htmlspecialchars($file['s3files_original_name'], ENT_QUOTES) . "</i>";
$sent = [];
$failed = [];
foreach (array_unique($keys) as $key) {
    $person = $booked[$key];
    // External crew have no account: the email is logged against the sender
    $user = ["userData" => ["users_userid" => $person['users_userid'] ?? $AUTH->data['users_userid'], "users_email" => $person['email'], "users_name1" => $person['name'], "users_name2" => ""]];
    if (sendEmail($user, $instanceId, $subject, $html, false, false, [["name" => $file['s3files_original_name'], "path" => $temp, "mime" => "application/pdf"]])) $sent[] = $person['name'];
    else $failed[] = $person['name'];
}
unlink($temp);
$bCMS->auditLog("CREWMAIL", "projects", "Crewmail " . $file['s3files_name'] . " sent to " . implode(", ", $sent), $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true, null, ["sent" => $sent, "failed" => $failed]);

/** @OA\Post(
 *     path="/projects/crewmail/send.php",
 *     summary="Email a Crewmail to the crew",
 *     description="Requires Instance Permission PROJECTS:RESOURCES:EDIT",
 *     operationId="crewmailSend",
 *     tags={"crewmail"},
 *     @OA\Response(response="200", description="sent, failed (names)"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="file", in="query", description="The stored version's file id", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="recipients", in="query", description="Keys from data.php's recipients", required="true", @OA\Schema(type="array")),
 *     @OA\Parameter(name="text", in="query", description="The email's text", required="false", @OA\Schema(type="string")),
 * )
 */
