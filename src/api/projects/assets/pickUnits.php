<?php
require_once __DIR__ . '/pickCommon.php';

/**
 * Picks units ticked in a list, without a scanner: chooses those not on the line yet and sets them all to the first
 * status of the pick step, with what a case holds. The same records as a scan, logged as picked from the list
 */
[$project, $line] = pickLine();
$projectId = (int) $project['projects_id'];
$ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['assets_id'] ?? [])))));
if (!$ids or count($ids) > 1000) pickFail("Tick the units to pick");
$units = array_column(pickCandidates($project, $line), null, 'assets_id');
$new = [];
foreach ($ids as $id) {
    $unit = $units[$id] ?? pickFail("That asset doesn't fit this line");
    if ($unit['reason'] !== null) pickFail($unit['assets_tag'] . ": " . $unit['reason']);
    if ($unit['assetsAssignments_id'] === null) $new[] = $id;
}
if ($new) {
    if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN")) pickFail("You can't choose assets for jobs");
    if (count($new) > pickOpen($line)) pickFail("Only " . pickOpen($line) . " more can be chosen for this line");
}
$status = scanStatus("next", (int) $line['projectsLines_stockInstance'], $projectId, $ids[0]);
if ($new) {
    try {
        JobMaterialEditor::run($projectId, fn($job) => $job->chooseUnits((int) $line['projectsLines_id'], $new));
    } catch (BookingException $error) {
        pickFail($error->getMessage());
    }
}
$assignments = [];
foreach ($ids as $id) {
    $unit = scanUnit($projectId, $id);
    if (!$unit or !scanSetStatus($unit, $id, $projectId, (int) $status['assetsAssignmentsStatus_id'])) pickFail("It changed meanwhile. Please reload the page.");
    scanInside($projectId, $id, $status);
    $assignments[] = (int) $unit['assetsAssignments_id'];
    $bCMS->auditLog("EDIT-STATUS", "assetsAssignments", $unit['assetsAssignments_id'] . " set to " . $status['assetsAssignmentsStatus_id'] . " picked from list", $AUTH->data['users_userid'], null, $projectId);
}
$warnings = [];
foreach ($ids as $id) if ($units[$id]['warning'] !== null) $warnings[] = $bCMS->sanitizeString($units[$id]['assets_tag'] . ": " . $units[$id]['warning']);
finish(true, null, ["assetsAssignments_id" => $assignments, "tags" => array_map(fn($id) => $units[$id]['assets_tag'], $ids),
    "assetsAssignmentsStatus_name" => $status['assetsAssignmentsStatus_name'], "warnings" => $warnings]);

/** @OA\Post(
 *     path="/projects/assets/pickUnits.php",
 *     summary="Pick units from a list",
 *     description="Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS (also in the business that owns the stock), and PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN for units not on the job yet",
 *     operationId="pickUnits",
 *     tags={"project_assets"},
 *     @OA\Response(response="200", description="assetsAssignments_id, tags, assetsAssignmentsStatus_name and warnings"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsLines_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="assets_id", in="query", required="true", description="The assets to pick", @OA\Schema(type="array", @OA\Items(type="number"))),
 * )
 */
