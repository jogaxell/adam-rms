<?php
// What the scanner page's job list, item list and pen share (jobs.php, job.php, penUnits.php, pen.php, penUndo.php, caseUnits.php, casePack.php)
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../projects/assets/scan.php';
require_once __DIR__ . '/../../common/libs/Booking/Packing.php';

/** Checking out and checking in are separate rights */
function jobPermission(bool $back): string
{
    return $back ? "PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN" : "PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS";
}

function jobFail(string $message, string $code = "PARAM-ERROR"): never
{
    global $bCMS;
    finish(false, ["code" => $code, "message" => $bCMS->sanitizeString($message)]);
}

/** The posted job, of the current business */
function jobProject(): array
{
    global $AUTH, $DBLIB;
    if (!is_numeric($_POST['projects_id'] ?? null)) die("404");
    return $DBLIB->rawQueryOne("SELECT * FROM projects WHERE projects_id = ? AND instances_id = ? AND projects_deleted = 0", [(int) $_POST['projects_id'], $AUTH->data['instance']['instances_id']])
        ?: jobFail("Job not found", "NOTFOUND");
}

/**
 * The posted line of the job and the status to set, checked for permission. A line of another business's stock gets that
 * business's first status of the same step
 * @return array{0: array, 1: array, 2: array} job, line, status
 */
function jobLine(): array
{
    global $AUTH, $DBLIB;
    $instanceId = (int) $AUTH->data['instance']['instances_id'];
    $status = is_numeric($_POST['status'] ?? null) ? Warehouse::status((int) $_POST['status'], $instanceId) : null;
    $back = ($status and $status['assetsAssignmentsStatus_step'] === 'back');
    if (!$AUTH->instancePermissionCheck(jobPermission($back))) die("404");
    if (!$status) jobFail("Status not found", "STATUSNOTFOUND");
    if (!in_array($status['assetsAssignmentsStatus_step'], ['prepared', 'out', 'back'], true)) jobFail("Choose a status whose step is prepared, out or back", "NOSTEP");
    $project = jobProject();
    $line = is_numeric($_POST['projectsLines_id'] ?? null) ? $DBLIB->rawQueryOne("SELECT * FROM projectsLines WHERE projectsLines_id = ? AND projects_id = ? AND projectsLines_deleted = 0 AND projectsLines_kind IN ('type', 'text')",
        [(int) $_POST['projectsLines_id'], $project['projects_id']]) : null;
    if (!$line or ($line['projectsLines_kind'] === 'text' and !DispatchList::textCount($line))) jobFail("Line not found", "NOTFOUND");
    if ($line['projectsLines_kind'] === 'text') return [$project, $line, $status];
    $owner = (int) $line['projectsLines_stockInstance'];
    if (!Warehouse::mayHandle($owner, jobPermission($back))) jobFail(Warehouse::refusal($owner), "NOPERMISSION");
    if ($owner !== $instanceId) {
        $same = array_values(array_filter(Warehouse::statuses($owner)['all'], fn($other) => $other['assetsAssignmentsStatus_step'] === $status['assetsAssignmentsStatus_step']));
        $status = $same[0] ?? jobFail("The business that owns it has no status for this step", "STATUSNOTFOUND");
    }
    return [$project, $line, $status];
}

/**
 * The line's units the pen can still move to the status, the furthest along first, with why one can't go
 * @return array<int, array{assets_id: int, tag: string, location: ?string, reason: ?string, warning: ?string, chosen: bool}>
 */
function penCandidates(array $project, array $line, array $status): array
{
    global $DBLIB;
    if ($line['projectsLines_kind'] === 'text') return [];
    $step = $status['assetsAssignmentsStatus_step'];
    // Chosen units beyond "to pick" that aren't there yet
    $units = $DBLIB->rawQuery("SELECT assets.assets_id, assets.assets_tag, locations.locations_name FROM assetsAssignments
        INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id AND assets_deleted = 0
        INNER JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
        LEFT JOIN locations ON locations.locations_id = assets.assets_storageLocation AND locations_deleted = 0
        WHERE projectsLines_id = ? AND assetsAssignments_deleted = 0 AND assetsAssignments_missing IS NULL AND assetsAssignmentsStatus_step = ? ORDER BY assets_tag",
        [$line['projectsLines_id'], ["prepared" => "", "out" => "prepared", "back" => "out"][$step]]);
    $failures = $step === 'out' ? Inspections::failures(array_map('intval', array_column($units, 'assets_id'))) : [];
    $marks = $step === 'out' ? AssetInfo::marks(array_map('intval', array_column($units, 'assets_id'))) : [];
    $list = array_map(function ($unit) use ($failures, $marks) {
        $blocking = array_values(array_filter($failures[$unit['assets_id']] ?? [], fn($failure) => $failure['effect'] === 'block'));
        return ["assets_id" => (int) $unit['assets_id'], "tag" => $unit['assets_tag'], "location" => $unit['locations_name'], "chosen" => true, "warning" => null,
            "reason" => $blocking ? "failed its " . $blocking[0]['name'] . " inspection" : (isset($marks[$unit['assets_id']]) ? pickBlocked($marks[$unit['assets_id']]) : null)];
    }, $units);
    if ($step === 'back') return penCodes($list);
    foreach (pickCandidates($project, $line) as $unit) if ($unit['assetsAssignments_id'] !== null or $line['projectsLines_perCase'] === null) $list[] = // The contents of a case are chosen with it
        ["assets_id" => (int) $unit['assets_id'], "tag" => $unit['assets_tag'], "location" => $unit['location'],
        "chosen" => $unit['assetsAssignments_id'] !== null, "reason" => $unit['reason'], "warning" => $unit['warning']];
    return penCodes($list);
}

/** Adds the units' barcodes, so a scan finds them in the list too */
function penCodes(array $units): array
{
    global $DBLIB;
    if (!$units) return [];
    $codes = [];
    foreach ($DBLIB->rawQuery("SELECT assets_id, assetsBarcodes_value FROM assetsBarcodes WHERE assetsBarcodes_deleted = 0 AND assets_id IN (" . implode(",", array_column($units, 'assets_id')) . ")") as $row) $codes[$row['assets_id']][] = $row['assetsBarcodes_value'];
    return array_map(fn($unit) => $unit + ["codes" => $codes[$unit['assets_id']] ?? []], $units);
}

/**
 * Sets units the user ticked, of one or more lines, to their status. Those not chosen for their line yet are chosen first
 * @param array[] $lines line, status, candidates (penCandidates() by assets_id), chosen and free (assets_id)
 * @param int|null $caseId The case they go into for this job
 * @return array{undo: array, inside: int, tags: string[], warnings: string[], cases: int[]} undo: for penUndo.php; cases: whose contents are still to be chosen
 */
function penSet(int $projectId, array $lines, ?int $caseId = null): array
{
    global $DBLIB, $AUTH, $bCMS;
    $short = 0;
    $choose = array_filter($lines, fn($set) => $set['free']);
    if ($choose) {
        $inCase = in_array($_POST['inCase'] ?? null, ['book', 'takeout'], true) ? $_POST['inCase'] : null;
        try {
            $done = JobMaterialEditor::run($projectId, fn($job) => array_map(fn($set) => $job->chooseUnits((int) $set['line']['projectsLines_id'], $set['free'], $inCase), $choose));
        } catch (CaseQuestion $question) {
            jobFail($question->getMessage(), "INCASE");
        } catch (BookingException $error) {
            jobFail($error->getMessage(), "CONFLICT");
        }
        foreach ($done['result'] as $key => $units) $lines[$key]['chosen'] = array_values(array_unique(array_merge($lines[$key]['chosen'], $units))); // Where a case was booked instead, the case
        $short = (int) array_sum($done['short']);
    }
    $result = ["undo" => [], "inside" => 0, "tags" => [], "warnings" => [], "cases" => []];
    foreach ($lines as $set) {
        $status = $set['status'];
        foreach ($set['chosen'] as $id) {
            $unit = scanUnit($projectId, $id);
            if (!$unit) continue;
            $before = scanUndo($unit, $projectId, $id, $status);
            if (!scanSetStatus($unit, $id, $projectId, (int) $status['assetsAssignmentsStatus_id'], $status['assetsAssignmentsStatus_step'] === 'back')) continue;
            if ($caseId !== null) $DBLIB->rawQuery("UPDATE assetsAssignments SET assetsAssignments_case = ? WHERE assetsAssignments_id = ?", [$caseId, $unit['assetsAssignments_id']]);
            $result['inside'] += (int) scanInside($projectId, $id, $status);
            $result['undo'][] = $before + ["chosen" => in_array($id, $set['free'])] + ($caseId === null ? [] : ["packed" => 1]); // Undo takes it off the job again
            $tag = $set['candidates'][$id]['tag'] ?? $DBLIB->rawQueryOne("SELECT assets_tag FROM assets WHERE assets_id = ?", [$id])['assets_tag'];
            $result['tags'][] = $tag;
            $bCMS->auditLog("EDIT-STATUS", "assetsAssignments", $unit['assetsAssignments_id'] . " set to " . $status['assetsAssignmentsStatus_id'] . ($caseId === null ? " by hand on the scanner page" : " as contents of a case"), $AUTH->data['users_userid'], null, $projectId);
            $warning = $set['candidates'][$id]['warning'] ?? null;
            if ($warning !== null and !str_starts_with($warning, "In case ")) $result['warnings'][] = $tag . " " . $warning;
            $ignored = null;
            if ($open = scanCase($projectId, $id, $status, $ignored)) $result['cases'][] = $open;
        }
    }
    if ($short) $result['warnings'][] = $short . " of what comes with it " . ($short === 1 ? "is" : "are") . " not free";
    return $result;
}

/**
 * The posted case on the posted job, and what can go into it: for each line of its contents how many more, and which units
 * @return array{0: array, 1: array, 2: array[]} job; case (assets_id, assets_tag); lines, each with line, status, open and candidates
 */
function caseLines(): array
{
    global $DBLIB, $AUTH;
    if (!$AUTH->instancePermissionCheck(jobPermission(false)) or !is_numeric($_POST['case'] ?? null)) die("404");
    $project = jobProject();
    $case = $DBLIB->rawQueryOne("SELECT assets.assets_id, assets.assets_tag, assets.instances_id, status.assetsAssignmentsStatus_id, status.assetsAssignmentsStatus_name, status.assetsAssignmentsStatus_step
        FROM assetsAssignments INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id AND assets_deleted = 0
        INNER JOIN assetsAssignmentsStatus AS status ON status.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
        WHERE assetsAssignments.projects_id = ? AND assetsAssignments.assets_id = ? AND assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NOT NULL", [$project['projects_id'], (int) $_POST['case']]);
    if (!$case or !in_array($case['assetsAssignmentsStatus_step'], ['prepared', 'out'], true)) jobFail("Case not found", "NOTFOUND");
    if (!Warehouse::mayHandle((int) $case['instances_id'], jobPermission(false))) jobFail(Warehouse::refusal((int) $case['instances_id']), "NOPERMISSION");
    $elsewhere = array_column($DBLIB->rawQuery("SELECT assets_id FROM assetsAssignments WHERE projects_id = ? AND assetsAssignments_deleted = 0 AND assetsAssignments_case IS NOT NULL", [$project['projects_id']]), 'assets_id', 'assets_id');
    $mayChoose = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
    $lines = [];
    foreach (Cases::toPack((int) $project['projects_id'], (int) $case['assets_id'], $case['assetsAssignmentsStatus_step']) as $line) {
        // The same business owns the case and its contents, so the status of the case is one for them too
        $units = array_filter(penCandidates($project, $line, $case), fn($unit) => !isset($elsewhere[$unit['assets_id']]));
        $lines[] = ["line" => $line, "status" => $case, "open" => $mayChoose ? pickOpen($line) : 0, "candidates" => array_column($units, null, 'assets_id')];
    }
    return [$project, $case, $lines];
}

/**
 * The line's sub-hired units that can still go to the step. They have no asset here, so they are counted
 * @return array<int, array{id: int, supplier: ?string, left: int, prepared: int, out: int, back: int}> by id
 */
function penSubHires(array $line, string $step): array
{
    global $DBLIB;
    $list = [];
    if ($line['projectsLines_kind'] === 'text') {
        $counts = array_map('intval', ["prepared" => $line['projectsLines_prepared'], "out" => $line['projectsLines_out'], "back" => $line['projectsLines_back']]);
        $left = ($step === 'back' ? $counts['out'] : DispatchList::textCount($line)) - $counts[$step];
        return $left > 0 ? [-$line['projectsLines_id'] => ["id" => -$line['projectsLines_id'], "supplier" => null, "text" => true, "left" => $left] + $counts] : [];
    }
    foreach ($DBLIB->rawQuery("SELECT projectsSubHires.*, clients_name FROM projectsSubHires LEFT JOIN clients ON clients.clients_id = projectsSubHires.clients_id
        WHERE projectsLines_id = ? AND projectsSubHires.projects_id = ? AND projectsSubHires_deleted = 0 ORDER BY projectsSubHires_id", [$line['projectsLines_id'], $line['projects_id']]) as $row) {
        $left = ($step === 'back' ? (int) $row['projectsSubHires_out'] : (int) $row['projectsSubHires_quantity']) - (int) $row['projectsSubHires_' . $step];
        if ($left > 0) $list[(int) $row['projectsSubHires_id']] = ["id" => (int) $row['projectsSubHires_id'], "supplier" => $row['clients_name'], "left" => $left,
            "prepared" => (int) $row['projectsSubHires_prepared'], "out" => (int) $row['projectsSubHires_out'], "back" => (int) $row['projectsSubHires_back']];
    }
    return $list;
}

/** What pen.php counts: a sub-hire, or a free text line by its id with a minus. Table and id */
function penCounted(int $id): array
{
    return $id < 0 ? ["projectsLines", -$id] : ["projectsSubHires", $id];
}

/** How many of it there are on the job, or null if it isn't on it */
function penQuantity(int $projectId, int $id): ?int
{
    global $DBLIB;
    [$table, $key] = penCounted($id);
    $row = $DBLIB->rawQueryOne("SELECT * FROM $table WHERE {$table}_id = ? AND projects_id = ? AND {$table}_deleted = 0", [$key, $projectId]);
    return !$row ? null : ($id < 0 ? DispatchList::textCount($row) : (int) $row['projectsSubHires_quantity']);
}

/** Sets how many are prepared, out and back, only as they were read, so two people counting at once don't overwrite each other */
function penCount(int $projectId, int $id, array $from, array $to): bool
{
    global $AUTH, $DBLIB, $bCMS;
    [$table, $key] = penCounted($id);
    $DBLIB->where($table . "_id", $key);
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where($table . "_deleted", 0);
    foreach ($from as $field => $count) $DBLIB->where($table . "_" . $field, $count);
    $values = [];
    foreach ($to as $field => $count) $values[$table . "_" . $field] = $count;
    if (!$DBLIB->update($table, $values, 1) or $DBLIB->count !== 1) return false;
    $bCMS->auditLog($id < 0 ? "LINE-STEPS" : "SUB-HIRE-STEPS", $table, json_encode($values), $AUTH->data['users_userid'], null, $projectId, $key);
    return true;
}
