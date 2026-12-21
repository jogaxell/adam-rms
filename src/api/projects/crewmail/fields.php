<?php
require_once __DIR__ . '/common.php';

/*
 * Sets the job's Crewmail text fields: fields[] of {id (empty for new), title, body}, in order. Fields left out are
 * removed. The body is plain text with light formatting: paragraphs, **bold**, lines starting "# " (a heading) and
 * "- " (a list item).
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$project = crewmailProject();
$fields = $_POST['fields'] ?? [];
if (!is_array($fields) or count($fields) > 30) crewmailFail("The Crewmail can have up to 30 text fields");
$existing = array_column($DBLIB->rawQuery("SELECT projectsCrewmailFields_id FROM projectsCrewmailFields WHERE projects_id = ? AND projectsCrewmailFields_deleted = 0", [$project['projects_id']]), null, 'projectsCrewmailFields_id');
$clean = [];
foreach (array_values($fields) as $rank => $field) {
    if (!is_array($field)) crewmailFail("Fields are not in the right form");
    $title = trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) ($field['title'] ?? '')));
    if ($title === '' or mb_strlen($title) > 200) crewmailFail("Every text field needs a title of up to 200 characters");
    $body = str_replace(["\r\n", "\r"], "\n", (string) ($field['body'] ?? ''));
    $body = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $body);
    if (mb_strlen($body) > 50000) crewmailFail("\"" . $title . "\" is longer than 50000 characters");
    $id = (string) ($field['id'] ?? '');
    if ($id !== '' and !isset($existing[$id])) crewmailFail("That text field isn't on this job");
    $clean[] = ["id" => $id, "row" => ["projectsCrewmailFields_title" => $title, "projectsCrewmailFields_body" => $body, "projectsCrewmailFields_rank" => $rank]];
}
$DBLIB->startTransaction();
$kept = [];
foreach ($clean as $field) {
    if ($field['id'] !== '') {
        $DBLIB->where("projectsCrewmailFields_id", $field['id']);
        $ok = $DBLIB->update("projectsCrewmailFields", $field['row']);
        $kept[] = (int) $field['id'];
    } else $ok = $kept[] = $DBLIB->insert("projectsCrewmailFields", $field['row'] + ["projects_id" => $project['projects_id']]);
    if (!$ok) {
        $DBLIB->rollback();
        crewmailFail("Could not save the text fields");
    }
}
$gone = array_diff(array_map('intval', array_keys($existing)), $kept);
if ($gone) $DBLIB->rawQuery("UPDATE projectsCrewmailFields SET projectsCrewmailFields_deleted = 1 WHERE projectsCrewmailFields_id IN (" . implode(",", $gone) . ")");
Crewmail::changed((int) $project['projects_id']);
$DBLIB->commit();
finish(true, null, ["fields" => $DBLIB->rawQuery("SELECT projectsCrewmailFields_id, projectsCrewmailFields_title, projectsCrewmailFields_body FROM projectsCrewmailFields WHERE projects_id = ? AND projectsCrewmailFields_deleted = 0 ORDER BY projectsCrewmailFields_rank, projectsCrewmailFields_id", [$project['projects_id']])]);

/** @OA\Post(
 *     path="/projects/crewmail/fields.php",
 *     summary="Set a job's Crewmail text fields",
 *     description="Requires Instance Permission PROJECTS:RESOURCES:EDIT",
 *     operationId="crewmailFields",
 *     tags={"crewmail"},
 *     @OA\Response(response="200", description="fields"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="fields", in="query", description="Array of {id, title, body}, in order", required="false", @OA\Schema(type="array")),
 * )
 */
