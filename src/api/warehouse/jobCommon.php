<?php
// What the scanner page's job list, item list and pen share (jobs.php, job.php, penUnits.php, pen.php, penUndo.php)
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
    if ($step === 'back') return $list;
    foreach (pickCandidates($project, $line) as $unit) if ($unit['assetsAssignments_id'] !== null or $line['projectsLines_perCase'] === null) $list[] = // The contents of a case are chosen with it
        ["assets_id" => (int) $unit['assets_id'], "tag" => $unit['assets_tag'], "location" => $unit['location'],
        "chosen" => $unit['assetsAssignments_id'] !== null, "reason" => $unit['reason'], "warning" => $unit['warning']];
    return $list;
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
