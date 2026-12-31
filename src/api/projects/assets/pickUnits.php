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
$tags = array_column($units, 'assets_tag', 'assets_id');
$warned = array_intersect_key($units, array_flip($ids));
$status = scanStatus("next", (int) $line['projectsLines_stockInstance'], $projectId, $ids[0]);
if ($new) {
    $inCase = in_array($_POST['inCase'] ?? null, ['book', 'takeout'], true) ? $_POST['inCase'] : null;
    try {
        $chosen = JobMaterialEditor::run($projectId, fn($job) => $job->chooseUnits((int) $line['projectsLines_id'], $new, $inCase))['result'];
        // Where a case was booked instead of what is in it, the case is what was picked
        $ids = array_values(array_unique(array_merge(array_diff($ids, $new), $chosen)));
        foreach ($DBLIB->rawQuery("SELECT assets_id, assets_tag FROM assets WHERE assets_id IN (" . implode(",", array_map('intval', $ids)) . ")") as $row) $tags[$row['assets_id']] = $row['assets_tag'];
    } catch (CaseQuestion $question) {
        finish(false, ["code" => "INCASE", "message" => $bCMS->sanitizeString($question->getMessage())]);
    } catch (BookingException $error) {
        pickFail($error->getMessage());
    }
}
$assignments = $open = [];
foreach ($ids as $id) {
    $unit = scanUnit($projectId, $id);
    if (!$unit or !scanSetStatus($unit, $id, $projectId, (int) $status['assetsAssignmentsStatus_id'])) pickFail("It changed meanwhile. Please reload the page.");
    scanInside($projectId, $id, $status);
    $ignored = null;
    if ($case = scanCase($projectId, $id, $status, $ignored)) $open[] = $case;
    $assignments[] = (int) $unit['assetsAssignments_id'];
    $bCMS->auditLog("EDIT-STATUS", "assetsAssignments", $unit['assetsAssignments_id'] . " set to " . $status['assetsAssignmentsStatus_id'] . " picked from list", $AUTH->data['users_userid'], null, $projectId);
}
$warnings = [];
foreach ($warned as $unit) if ($unit['warning'] !== null and !str_starts_with($unit['warning'], "In case ")) $warnings[] = $bCMS->sanitizeString($unit['assets_tag'] . ": " . $unit['warning']);
finish(true, null, ["assetsAssignments_id" => $assignments, "tags" => array_map(fn($id) => $tags[$id], $ids),
    "assetsAssignmentsStatus_name" => $status['assetsAssignmentsStatus_name'], "warnings" => $warnings, "caseContents" => $open]);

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
