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
    $subHire = $subHires[$id] ?? jobFail("Sub-hire not found", "CONFLICT");
    if ($count > $subHire['left']) jobFail("Only " . $subHire['left'] . " sub-hired ones are left", "CONFLICT");
    $from = $to = array_intersect_key($subHire, array_flip($fields));
    $to[$step] += $count;
    if ($step === 'out') $to['prepared'] = max($to['prepared'], $to['out']); // What goes out was picked
    $hired[] = ["projectsSubHires_id" => $id, "from" => $from, "to" => $to, "count" => $count];
}
if ($free) {
    if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN")) jobFail("You can't choose assets for jobs", "NOPERMISSION");
    if (count($free) > pickOpen($line)) jobFail("Only " . pickOpen($line) . " more can be chosen for this line");
}

$short = 0;
if ($free) {
    $inCase = in_array($_POST['inCase'] ?? null, ['book', 'takeout'], true) ? $_POST['inCase'] : null;
    try {
        $done = JobMaterialEditor::run($projectId, fn($job) => $job->chooseUnits((int) $line['projectsLines_id'], $free, $inCase));
        $chosen = array_values(array_unique(array_merge($chosen, $done['result']))); // Where a case was booked instead, the case
        $short = (int) array_sum($done['short']);
    } catch (CaseQuestion $question) {
        jobFail($question->getMessage(), "INCASE");
    } catch (BookingException $error) {
        jobFail($error->getMessage(), "CONFLICT");
    }
}
$undo = ["projects_id" => $projectId, "units" => [], "subHires" => []];
$inside = 0;
$tags = [];
foreach ($chosen as $id) {
    $unit = scanUnit($projectId, $id);
    if (!$unit) continue;
    $before = scanUndo($unit, $projectId, $id, $status);
    if (!scanSetStatus($unit, $id, $projectId, (int) $status['assetsAssignmentsStatus_id'], $step === 'back')) continue;
    $inside += (int) scanInside($projectId, $id, $status);
    $undo['units'][] = $before + ["chosen" => in_array($id, $free)]; // Undo takes it off the job again
    $tags[] = $candidates[$id]['tag'] ?? $DBLIB->rawQueryOne("SELECT assets_tag FROM assets WHERE assets_id = ?", [$id])['assets_tag'];
    $bCMS->auditLog("EDIT-STATUS", "assetsAssignments", $unit['assetsAssignments_id'] . " set to " . $status['assetsAssignmentsStatus_id'] . " by hand on the scanner page", $AUTH->data['users_userid'], null, $projectId);
}
foreach ($hired as $subHire) {
    // Only as it was read, so two people counting at once don't overwrite each other
    $DBLIB->where("projectsSubHires_id", $subHire['projectsSubHires_id']);
    foreach ($fields as $field) $DBLIB->where("projectsSubHires_" . $field, $subHire['from'][$field]);
    $values = array_combine(array_map(fn($field) => "projectsSubHires_" . $field, $fields), array_values($subHire['to']));
    if (!$DBLIB->update("projectsSubHires", $values, 1) or $DBLIB->count !== 1) continue;
    $undo['subHires'][] = $subHire;
    $bCMS->auditLog("SUB-HIRE-STEPS", "projectsSubHires", json_encode($values), $AUTH->data['users_userid'], null, $projectId, $subHire['projectsSubHires_id']);
}
$count = count($undo['units']) + (int) array_sum(array_column($undo['subHires'], 'count'));
if (!$count) jobFail("It changed meanwhile. Try again", "CONFLICT");
$warnings = array_values(array_filter(array_map(fn($id) => ($candidates[$id]['warning'] ?? null) === null ? null : $candidates[$id]['tag'] . " " . $candidates[$id]['warning'], $chosen), fn($warning) => $warning !== null and !str_contains($warning, " In case ")));
if ($short) $warnings[] = $short . " of what comes with it " . ($short === 1 ? "is" : "are") . " not free";
finish(true, null, ["count" => $count, "subHired" => (int) array_sum(array_column($undo['subHires'], 'count')), "inside" => $inside, "tags" => $tags,
    "assetsAssignmentsStatus_name" => $status['assetsAssignmentsStatus_name'], "warnings" => $warnings, "undo" => $undo]);

/** @OA\Post(
 *     path="/warehouse/pen.php",
 *     summary="Set some of a line's units to a status without scanning",
 *     description="Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS, or PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN for a status whose step is back, and PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN for units that aren't chosen for the job yet",
 *     operationId="warehousePen",
 *     tags={"warehouse"},
 *     @OA\Response(response="200", description="count, tags, subHired, inside, assetsAssignmentsStatus_name, warnings and undo (post it to penUndo.php)"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsLines_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="status", in="query", description="An asset status whose step is prepared, out or back", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="assets_id", in="query", description="The units", required="false", @OA\Schema(type="array", @OA\Items(type="number"))),
 *     @OA\Parameter(name="subHires", in="query", description="How many of each sub-hire, by projectsSubHires_id", required="false", @OA\Schema(type="object")),
 * )
 */
