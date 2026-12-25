<?php
require_once __DIR__ . '/common.php';

/* Saves an inspection of a unit. Records can't be changed: a correction is a new record with "corrects" */
if (!$AUTH->instancePermissionCheck("INSPECTIONS:INSPECT")) die("404");
$answers = json_decode((string) ($_POST['answers'] ?? ''), true);
if (!is_array($answers)) inspectionFail("No answers");
// Which maintenance job a failure goes on; only those who see maintenance jobs choose one
$mayChooseJob = $AUTH->instancePermissionCheck("MAINTENANCE_JOBS:VIEW");
$job = (string) ($_POST['job'] ?? '');
$job = $job === 'new' ? 'new' : ($mayChooseJob && ctype_digit($job) ? (int) $job : null);
$assetId = (int) ($_POST['assets_id'] ?? 0);
$templateId = (int) ($_POST['inspectionTemplates_id'] ?? 0);
try {
    $record = Inspections::record($assetId, $templateId, $answers, isset($_POST['comment']) ? (string) $_POST['comment'] : null,
        is_numeric($_POST['corrects'] ?? null) ? (int) $_POST['corrects'] : null, $AUTH->data['instance'], (int) $AUTH->data['users_userid'], $job, $mayChooseJob && !empty($_POST['ask']));
} catch (BookingException $error) {
    inspectionFail($error->getMessage());
}
if (isset($record['needsJob'])) {
    finish(true, null, ["needsJob" => true, "jobs" => array_map(fn($open) => ["id" => $open['id'], "title" => $bCMS->sanitizeString($open['title']),
        "status" => $bCMS->sanitizeString($open['status']), "match" => $open['match']], $record['jobs'])]);
}
$sameType = Inspections::sameType($assetId, $templateId, (int) $AUTH->data['instance']['instances_id']);
finish(true, null, ["inspectionRecords_id" => (int) $record['inspectionRecords_id'], "passed" => (bool) $record['inspectionRecords_passed'], "nextDue" => $record['inspectionRecords_nextDue'],
    "maintenanceJobs_id" => $record['maintenanceJobs_id'] === null ? null : (int) $record['maintenanceJobs_id'], "completedJob" => $record['completedJob'],
    "sameType" => array_map(fn($unit) => ["assets_tag" => $bCMS->sanitizeString($unit['assets_tag'])] + $unit, array_slice($sameType, 0, 100)), "sameTypeTotal" => count($sameType)]);

/** @OA\Post(
 *     path="/inspections/record.php",
 *     summary="Record an inspection",
 *     description="Checks the answers against the template. A failed inspection goes on a maintenance job; until a later one passes the unit is blocked, or only shows a warning, as the template says. Requires Instance Permission INSPECTIONS:INSPECT",
 *     operationId="recordInspection",
 *     tags={"inspections"},
 *     @OA\Response(response="200", description="inspectionRecords_id, passed, nextDue, maintenanceJobs_id, completedJob, sameType (other units of the type to inspect next), sameTypeTotal; or needsJob and jobs, with nothing saved"),
 *     @OA\Parameter(name="assets_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="inspectionTemplates_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="answers", in="query", description="JSON {check id: answer}: yes/no (na where allowed), a choice's or dropdown option's index, a text or a number", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="job", in="query", description="For a failure: new, or an open maintenance job to add the unit to. For a pass: the job whose re-inspection this is", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="ask", in="query", description="With a failure and no job: hand back the open jobs to choose from instead of saving", required="false", @OA\Schema(type="boolean")),
 *     @OA\Parameter(name="comment", in="query", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="corrects", in="query", description="The record this one corrects", required="false", @OA\Schema(type="number")),
 * )
 */
