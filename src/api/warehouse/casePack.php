<?php
require_once __DIR__ . '/../projects/assets/pickCommon.php';
require_once __DIR__ . '/jobCommon.php';

/* Puts the units the user scanned or ticked into a case for this job. They get the status the case has */
[$project, $case, $lines] = caseLines();
$projectId = (int) $project['projects_id'];
$given = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['assets_id'] ?? [])))));
if (!$given) jobFail("Tick the units", "NOUNITS");
$sets = [];
foreach ($lines as $line) {
    $ids = array_values(array_intersect($given, array_keys($line['candidates'])));
    if (!$ids) continue;
    if (count($ids) > $line['line']['limit']) jobFail("Only " . $line['line']['limit'] . " × " . $line['line']['name'], "CONFLICT");
    foreach ($ids as $id) if ($line['candidates'][$id]['reason'] !== null) jobFail($line['candidates'][$id]['tag'] . ": " . $line['candidates'][$id]['reason'], "CONFLICT");
    $free = array_values(array_filter($ids, fn($id) => !$line['candidates'][$id]['chosen']));
    if (count($free) > $line['open']) jobFail("Only " . $line['open'] . " more can be chosen for this line", "CONFLICT");
    $sets[] = $line + ["chosen" => array_values(array_diff($ids, $free)), "free" => $free];
    $given = array_diff($given, $ids);
}
if ($given) jobFail("That asset can't be set. It may have changed meanwhile", "CONFLICT");
$set = penSet($projectId, $sets, (int) $case['assets_id']);
if (!$set['undo']) jobFail("It changed meanwhile. Try again", "CONFLICT");
Cases::recordScan(array_column($DBLIB->rawQuery("SELECT assets_id FROM assetsAssignments WHERE assetsAssignments_id IN (" . implode(",", array_column($set['undo'], 'assetsAssignments_id')) . ")"), 'assets_id'),
    ["users_userid" => $AUTH->data['users_userid'], "assetsBarcodesScans_timestamp" => date('Y-m-d H:i:s'), "location_assets_id" => (int) $case['assets_id'], "assetsBarcodesScans_validation" => "Packed for Project " . $project['projects_name']]);
finish(true, null, ["count" => count($set['undo']), "inside" => $set['inside'], "tags" => $set['tags'], "packedInto" => $case['assets_tag'], "assetsAssignmentsStatus_name" => $case['assetsAssignmentsStatus_name'],
    "warnings" => $set['warnings'], "caseContents" => $set['cases'], "undo" => ["projects_id" => $projectId, "units" => $set['undo'], "subHires" => []]]);

/** @OA\Post(
 *     path="/warehouse/casePack.php",
 *     summary="Pack units into a case for a job",
 *     description="Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS, and PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN for units that aren't chosen for the job yet. An asset fixed in another case fails with INCASE, as in pen.php",
 *     operationId="warehouseCasePack",
 *     tags={"warehouse"},
 *     @OA\Response(response="200", description="As pen.php, and packedInto (the case's tag)"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="case", in="query", description="assets_id of the case", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="assets_id", in="query", description="The units, from caseUnits.php", required="true", @OA\Schema(type="array", @OA\Items(type="number"))),
 * )
 */
