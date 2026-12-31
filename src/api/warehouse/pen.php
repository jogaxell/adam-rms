<?php
require_once __DIR__ . '/../projects/assets/pickCommon.php';
require_once __DIR__ . '/jobCommon.php';

/*
 * Sets units of a line to a status without scanning them. Always exactly those the user ticked, as the job has to say which
 * assets are out: there is no "any five". Only sub-hired units, which have no asset here, are counted
 */
[$project, $line, $status] = jobLine();
$projectId = (int) $project['projects_id'];
$step = $status['assetsAssignmentsStatus_step'];
$given = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['assets_id'] ?? [])))));
$counts = array_filter(array_map('intval', (array) ($_POST['subHires'] ?? [])), fn($count) => $count > 0);
if (!$given and !$counts) jobFail("Tick the units", "NOUNITS");
if (count($given) > 1000) jobFail("Tick fewer units");

$candidates = array_column(penCandidates($project, $line, $status), null, 'assets_id');
$chosen = $free = [];
foreach ($given as $id) {
    $unit = $candidates[$id] ?? jobFail("That asset can't be set. It may have changed meanwhile", "CONFLICT");
    if ($unit['reason'] !== null) jobFail($unit['tag'] . ": " . $unit['reason'], "CONFLICT");
    if ($unit['chosen']) $chosen[] = $id;
    else $free[] = $id;
}
$fields = ["prepared", "out", "back"];
$hired = [];
$subHires = $counts ? penSubHires($line, $step) : [];
foreach ($counts as $id => $count) {
    $subHire = $subHires[$id] ?? jobFail("Nothing of it is left", "CONFLICT");
    if ($count > $subHire['left']) jobFail("Only " . $subHire['left'] . (isset($subHire['text']) ? "" : " sub-hired ones") . " are left", "CONFLICT");
    $from = $to = array_intersect_key($subHire, array_flip($fields));
    $to[$step] += $count;
    if ($step === 'out') $to['prepared'] = max($to['prepared'], $to['out']); // What goes out was picked
    $hired[] = ["projectsSubHires_id" => $id, "from" => $from, "to" => $to, "count" => $count];
}
if ($free) {
    if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN")) jobFail("You can't choose assets for jobs", "NOPERMISSION");
    if (count($free) > pickOpen($line)) jobFail("Only " . pickOpen($line) . " more can be chosen for this line");
}

$set = penSet($projectId, [["line" => $line, "status" => $status, "candidates" => $candidates, "chosen" => $chosen, "free" => $free]]);
$undo = ["projects_id" => $projectId, "units" => $set['undo'], "subHires" => []];
foreach ($hired as $subHire) {
    if (!penCount($projectId, $subHire['projectsSubHires_id'], $subHire['from'], $subHire['to'])) continue;
    $undo['subHires'][] = $subHire;
}
$count = count($undo['units']) + (int) array_sum(array_column($undo['subHires'], 'count'));
if (!$count) jobFail("It changed meanwhile. Try again", "CONFLICT");
finish(true, null, ["count" => $count, "subHired" => (int) array_sum(array_column(array_filter($undo['subHires'], fn($subHire) => $subHire['projectsSubHires_id'] > 0), 'count')), "inside" => $set['inside'], "tags" => $set['tags'],
    "assetsAssignmentsStatus_name" => $status['assetsAssignmentsStatus_name'], "warnings" => $set['warnings'], "caseContents" => $set['cases'], "undo" => $undo]);

/** @OA\Post(
 *     path="/warehouse/pen.php",
 *     summary="Set some of a line's units to a status without scanning",
 *     description="Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS, or PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN for a status whose step is back, and PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN for units that aren't chosen for the job yet",
 *     operationId="warehousePen",
 *     tags={"warehouse"},
 *     @OA\Response(response="200", description="count, tags, subHired, inside, assetsAssignmentsStatus_name, warnings, caseContents (cases among them whose contents are still to be chosen) and undo (post it to penUndo.php)"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsLines_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="status", in="query", description="An asset status whose step is prepared, out or back", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="assets_id", in="query", description="The units", required="false", @OA\Schema(type="array", @OA\Items(type="number"))),
 *     @OA\Parameter(name="subHires", in="query", description="How many of each sub-hire, by projectsSubHires_id. Of a free text line: by its projectsLines_id with a minus", required="false", @OA\Schema(type="object")),
 * )
 */
