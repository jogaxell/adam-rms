<?php
require_once __DIR__ . '/../projects/assets/pickCommon.php';
require_once __DIR__ . '/jobCommon.php';

/*
 * Sets some of a line's units to a status without scanning them: those given, or as many as asked for. Without a choice
 * the units already chosen go first, then sub-hired ones (they have no codes), then free ones
 */
[$project, $line, $status] = jobLine();
$projectId = (int) $project['projects_id'];
$step = $status['assetsAssignmentsStatus_step'];
$candidates = penCandidates($project, $line, $status);
$given = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['assets_id'] ?? [])))));
$quantity = ($_POST['quantity'] ?? '') === 'all' ? PHP_INT_MAX : max(1, (int) ($_POST['quantity'] ?? 1));
if (count($given) > 1000) jobFail("Tick fewer units");

$refused = null;
$chosen = $free = [];
if ($given) {
    $byId = array_column($candidates, null, 'assets_id');
    foreach ($given as $id) {
        $unit = $byId[$id] ?? jobFail("That asset can't be set. It may have changed meanwhile", "CONFLICT");
        if ($unit['reason'] !== null) jobFail($unit['tag'] . ": " . $unit['reason'], "CONFLICT");
        if ($unit['chosen']) $chosen[] = $id;
        else $free[] = $id;
    }
} else {
    foreach ($candidates as $unit) {
        if ($unit['reason'] !== null) $refused ??= $unit['tag'] . " " . $unit['reason'];
        elseif ($unit['chosen']) $chosen[] = $unit['assets_id'];
        // Units in a case are only taken one by one, as that decides about the case
        elseif (!str_starts_with((string) $unit['warning'], "In case ")) $free[] = $unit['assets_id'];
    }
    $chosen = array_slice($chosen, 0, $quantity);
}

// Sub-hired units are counted, not chosen
$hired = [];
$left = $quantity - count($chosen);
$fields = ["prepared", "out", "back"];
if (!$given) foreach ($DBLIB->rawQuery("SELECT * FROM projectsSubHires WHERE projectsLines_id = ? AND projects_id = ? AND projectsSubHires_deleted = 0 ORDER BY projectsSubHires_id", [$line['projectsLines_id'], $projectId]) as $subHire) {
    if ($left < 1) break;
    $now = (int) $subHire['projectsSubHires_' . $step];
    $limit = $step === 'back' ? (int) $subHire['projectsSubHires_out'] : (int) $subHire['projectsSubHires_quantity'];
    $more = min($left, $limit - $now);
    if ($more < 1) continue;
    $from = $to = [];
    foreach ($fields as $field) $from[$field] = $to[$field] = (int) $subHire['projectsSubHires_' . $field];
    $to[$step] += $more;
    if ($step === 'out') $to['prepared'] = max($to['prepared'], $to['out']); // What goes out was picked
    $hired[] = ["projectsSubHires_id" => (int) $subHire['projectsSubHires_id'], "from" => $from, "to" => $to, "count" => $more];
    $left -= $more;
}

if (!$given) $free = array_slice($free, 0, max(0, min($left, pickOpen($line))));
if ($step === 'back') $free = [];
if ($free) {
    if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN")) {
        if ($given or (!$chosen and !$hired)) jobFail("You can't choose assets for jobs", "NOPERMISSION");
        $free = [];
    } elseif (count($free) > pickOpen($line)) jobFail("Only " . pickOpen($line) . " more can be chosen for this line");
}
if (!$chosen and !$hired and !$free) jobFail($refused ?? ($step === 'back' ? "Nothing of this is out" : (pickOpen($line) > 0 ? "None of these is free" : "Nothing left to do here")), "NOTHING");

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
foreach ($chosen as $id) {
    $unit = scanUnit($projectId, $id);
    if (!$unit) continue;
    $before = scanUndo($unit, $projectId, $id, $status);
    if (!scanSetStatus($unit, $id, $projectId, (int) $status['assetsAssignmentsStatus_id'], $step === 'back')) continue;
    $inside += (int) scanInside($projectId, $id, $status);
    $undo['units'][] = $before;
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
$used = array_column($candidates, null, 'assets_id');
$warnings = array_values(array_filter(array_map(fn($id) => ($used[$id]['warning'] ?? null) === null ? null : $used[$id]['tag'] . " " . $used[$id]['warning'], $chosen), fn($warning) => $warning !== null and !str_contains($warning, " In case ")));
if ($short) $warnings[] = $short . " of what comes with it " . ($short === 1 ? "is" : "are") . " not free";
finish(true, null, ["count" => $count, "subHired" => (int) array_sum(array_column($undo['subHires'], 'count')), "inside" => $inside,
    "assetsAssignmentsStatus_name" => $status['assetsAssignmentsStatus_name'], "warnings" => $warnings, "undo" => $undo]);

/** @OA\Post(
 *     path="/warehouse/pen.php",
 *     summary="Set some of a line's units to a status without scanning",
 *     description="Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS, or PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN for a status whose step is back, and PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN for units that aren't chosen for the job yet",
 *     operationId="warehousePen",
 *     tags={"warehouse"},
 *     @OA\Response(response="200", description="count, subHired, inside, assetsAssignmentsStatus_name, warnings and undo (post it to penUndo.php)"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsLines_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="status", in="query", description="An asset status whose step is prepared, out or back", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="quantity", in="query", description="How many, or all", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="assets_id", in="query", description="Exactly these units instead", required="false", @OA\Schema(type="array", @OA\Items(type="number"))),
 * )
 */
