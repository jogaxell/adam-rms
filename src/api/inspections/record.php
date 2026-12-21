<?php
require_once __DIR__ . '/common.php';

/* Saves an inspection of a unit. Records can't be changed: a correction is a new record with "corrects" */
if (!$AUTH->instancePermissionCheck("INSPECTIONS:INSPECT")) die("404");
$answers = json_decode((string) ($_POST['answers'] ?? ''), true);
if (!is_array($answers)) inspectionFail("No answers");
try {
    $record = Inspections::record((int) ($_POST['assets_id'] ?? 0), (int) ($_POST['inspectionTemplates_id'] ?? 0), $answers, isset($_POST['comment']) ? (string) $_POST['comment'] : null,
        is_numeric($_POST['corrects'] ?? null) ? (int) $_POST['corrects'] : null, $AUTH->data['instance'], (int) $AUTH->data['users_userid']);
} catch (BookingException $error) {
    inspectionFail($error->getMessage());
}
finish(true, null, ["inspectionRecords_id" => (int) $record['inspectionRecords_id'], "passed" => (bool) $record['inspectionRecords_passed'], "nextDue" => $record['inspectionRecords_nextDue'],
    "maintenanceJobs_id" => $record['maintenanceJobs_id'] === null ? null : (int) $record['maintenanceJobs_id']]);

/** @OA\Post(
 *     path="/inspections/record.php",
 *     summary="Record an inspection",
 *     description="Checks the answers against the template. A failed inspection blocks the unit with a maintenance job. Requires Instance Permission INSPECTIONS:INSPECT",
 *     operationId="recordInspection",
 *     tags={"inspections"},
 *     @OA\Response(response="200", description="inspectionRecords_id, passed, nextDue, maintenanceJobs_id"),
 *     @OA\Parameter(name="assets_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="inspectionTemplates_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="answers", in="query", description="JSON {check id: answer}: yes/no, a choice's index, a text or a number", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="comment", in="query", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="corrects", in="query", description="The record this one corrects", required="false", @OA\Schema(type="number")),
 * )
 */
