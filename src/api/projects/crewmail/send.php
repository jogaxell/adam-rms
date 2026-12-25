<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../notifications/email/email.php';

/*
 * Emails a stored Crewmail version (file id) as ONE email: to the sender, with everyone else in blind copy so they don't
 * see each other's addresses. recipients[] are keys of people booked on the job ("u12" / "e5", from data.php), extra[]
 * further email addresses. subject and text default to the business's, with the job filled in. The PDF is attached.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$project = crewmailProject();
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$file = $DBLIB->rawQueryOne("SELECT * FROM s3files WHERE s3files_id = ? AND s3files_meta_type = 27 AND s3files_meta_subType = ? AND instances_id = ? AND s3files_meta_deleteOn IS NULL", [$_POST['file'] ?? 0, $project['projects_id'], $instanceId]);
if (!$file) crewmailFail("Create the Crewmail first");
$keys = $_POST['recipients'] ?? [];
$extra = $_POST['extra'] ?? [];
if (!is_array($keys) or !is_array($extra)) crewmailFail("Choose who gets the Crewmail");
if (count($extra) > 20) crewmailFail("Up to 20 more addresses can be added");

$data = Crewmail::data((int) $project['projects_id'], $AUTH->data['instance'], true, Crewmail::chosenSubJobs($_POST['subJobs'] ?? null));
$booked = array_column($data['recipients'], null, 'key');
if (array_diff($keys, array_keys($booked))) crewmailFail("Only people booked on the job can be chosen from it - add others by their email address");

$from = trim((string) $AUTH->data['users_email']);
if ($from === '') crewmailFail("Your account has no email address for the Crewmail to go to");
// Address => who it is, without repeats
$recipients = [];
foreach ($keys as $key) $recipients[mb_strtolower($booked[$key]['email'])] = ["email" => $booked[$key]['email'], "name" => $booked[$key]['name']];
foreach ($extra as $address) {
    $address = trim((string) $address);
    if ($address === '') continue;
    if (!filter_var($address, FILTER_VALIDATE_EMAIL) or mb_strlen($address) > 200) crewmailFail("\"" . mb_substr($address, 0, 200) . "\" is not an email address");
    $recipients[mb_strtolower($address)] ??= ["email" => $address, "name" => $address];
}
if (!$recipients) crewmailFail("Choose who gets the Crewmail");

$subject = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($_POST['subject'] ?? '')));
if ($subject === '') $subject = $data['email']['subject'];
if (mb_strlen($subject) > 200) crewmailFail("The subject is longer than 200 characters");
$text = trim(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['text'] ?? $data['email']['text'])));
if (mb_strlen($text) > 10000) crewmailFail("The text is longer than 10000 characters");

$bcc = array_values(array_column(array_diff_key($recipients, [mb_strtolower($from) => true]), "email"));
if (in_array($CONFIGCLASS->get('EMAILS_PROVIDER'), ["Postmark", "Cloudflare"], true) and count($bcc) > 49) crewmailFail("The email provider of this server takes up to 49 recipients in one email");

$temp = tempnam(sys_get_temp_dir(), "crewmail");
if (!FileStorage::forFile($file)->download(FileStorage::key($file), $temp)) {
    unlink($temp);
    crewmailFail("Could not read the stored Crewmail");
}
$html = nl2br(htmlspecialchars($text, ENT_QUOTES)) . ($text !== '' ? "<br><br>" : "") . "<i>" . htmlspecialchars($file['s3files_original_name'], ENT_QUOTES) . "</i>";
$user = ["userData" => ["users_userid" => $AUTH->data['users_userid'], "users_email" => $from, "users_name1" => $AUTH->data['users_name1'], "users_name2" => $AUTH->data['users_name2']]];
$sent = sendEmail($user, $instanceId, $subject, $html, false, false, [["name" => $file['s3files_original_name'], "path" => $temp, "mime" => "application/pdf"]], $bcc);
unlink($temp);
if (!$sent) crewmailFail("The email could not be sent");
$who = array_values(array_map(fn($r) => $r['name'] === $r['email'] ? $r['email'] : $r['name'] . " <" . $r['email'] . ">", $recipients));
$bCMS->auditLog("CREWMAIL", "projects", "Crewmail " . $file['s3files_name'] . " sent to " . implode(", ", $who), $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true, null, ["sent" => array_values(array_column($recipients, "name")), "to" => $from]);

/** @OA\Post(
 *     path="/projects/crewmail/send.php",
 *     summary="Email a Crewmail to the crew",
 *     description="One email to the sender with the recipients in blind copy. Requires Instance Permission PROJECTS:RESOURCES:EDIT",
 *     operationId="crewmailSend",
 *     tags={"crewmail"},
 *     @OA\Response(response="200", description="sent (names or addresses), to (the sender)"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="file", in="query", description="The stored version's file id", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="recipients", in="query", description="Keys from data.php's recipients", required="false", @OA\Schema(type="array")),
 *     @OA\Parameter(name="extra", in="query", description="Further email addresses", required="false", @OA\Schema(type="array")),
 *     @OA\Parameter(name="subject", in="query", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="text", in="query", description="The email's text", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="subJobs", in="query", description="1 (default): the sub-jobs' crew can be chosen too; or a list of their ids (12,15); 0 none", required="false", @OA\Schema(type="string")),
 * )
 */
