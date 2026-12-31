<?php
// What pickList.php and pickUnits.php share
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/scan.php';
require_once __DIR__ . '/../../../common/libs/Booking/Inspections.php';
require_once __DIR__ . '/../../../common/libs/Booking/Cases.php';

function pickFail(string $message): never
{
    global $bCMS;
    finish(false, ["code" => "PARAM-ERROR", "message" => $bCMS->sanitizeString($message)]);
}

/** @return array{0: array, 1: array} The job (of the current business) and the posted line of it, checked for permission */
function pickLine(): array
{
    global $AUTH, $DBLIB, $bCMS;
    if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS") or !is_numeric($_POST['projects_id'] ?? null) or !is_numeric($_POST['projectsLines_id'] ?? null)) die("404");
    $project = $DBLIB->rawQueryOne("SELECT * FROM projects WHERE projects_id = ? AND instances_id = ? AND projects_deleted = 0", [(int) $_POST['projects_id'], $AUTH->data['instance']['instances_id']]);
    $line = $project ? $DBLIB->rawQueryOne("SELECT * FROM projectsLines WHERE projectsLines_id = ? AND projects_id = ? AND projectsLines_deleted = 0 AND projectsLines_kind = 'type'", [(int) $_POST['projectsLines_id'], $project['projects_id']]) : null;
    if (!$line) pickFail("Line not found");
    $owner = (int) $line['projectsLines_stockInstance'];
    if (!Warehouse::mayHandle($owner)) finish(false, ["code" => "NOPERMISSION", "message" => $bCMS->sanitizeString(Warehouse::refusal($owner))]);
    return [$project, $line];
}

/** How many of the line's units are still to be chosen */
function pickOpen(array $line): int
{
    global $DBLIB;
    $taken = $DBLIB->rawQueryOne("SELECT (SELECT COUNT(*) FROM assetsAssignments WHERE projectsLines_id = ? AND assetsAssignments_deleted = 0)
        + (SELECT COALESCE(SUM(projectsSubHires_quantity), 0) FROM projectsSubHires WHERE projectsLines_id = ? AND projectsSubHires_deleted = 0) AS taken", [$line['projectsLines_id'], $line['projectsLines_id']]);
    return max(0, (int) $line['projectsLines_quantity'] - (int) $taken['taken']);
}

/** Why maintenance keeps a unit from going out, null if it doesn't. A failed inspection has its own reason */
function pickBlocked(array $marks): ?string
{
    foreach ($marks['BLOCK'] as $job) if (!isset($job['inspection'])) return "blocked by maintenance (" . $job['maintenanceJobs_title'] . ")";
    return null;
}

/**
 * The assets of the line's type and business that aren't picked already (chosen for the line, or free to be), with why
 * one can't be ticked. Chosen ones come first
 */
function pickCandidates(array $project, array $line): array
{
    global $DBLIB, $AUTH;
    $projectId = (int) $project['projects_id'];
    $assets = $DBLIB->rawQuery("SELECT assets.assets_id, assets.assets_tag, assets.assets_notes, assets.assets_endDate, locations.locations_name AS storage,
            mine.assetsAssignments_id, mine.assetsAssignments_missing, mine.projectsLines_id, status.assetsAssignmentsStatus_step AS step
        FROM assets
        LEFT JOIN locations ON locations.locations_id = assets.assets_storageLocation AND locations.locations_deleted = 0
        LEFT JOIN assetsAssignments AS mine ON mine.assets_id = assets.assets_id AND mine.projects_id = ? AND mine.assetsAssignments_deleted = 0 AND mine.projectsLines_id IS NOT NULL
        LEFT JOIN assetsAssignmentsStatus AS status ON status.assetsAssignmentsStatus_id = mine.assetsAssignmentsStatus_id
        WHERE assets.assetTypes_id = ? AND assets.instances_id = ? AND assets.assets_deleted = 0 ORDER BY assets.assets_tag", [$projectId, $line['assetTypes_id'], $line['projectsLines_stockInstance']]);
    // What is picked here already, or on another line of the job, isn't to be picked
    $assets = array_values(array_filter($assets, fn($asset) => $asset['assetsAssignments_id'] === null
        ? ($asset['assets_endDate'] === null or strtotime($asset['assets_endDate']) > time())
        : ($asset['projectsLines_id'] == $line['projectsLines_id'] and ($asset['step'] === null or $asset['step'] === 'pick') and $asset['assetsAssignments_missing'] === null)));
    if (!$assets) return [];
    $ids = array_map('intval', array_column($assets, 'assets_id'));
    $in = implode(",", $ids);

    $locations = [];
    foreach ($DBLIB->rawQuery("SELECT assetsBarcodes.assets_id, COALESCE(locations.locations_name, scan.assetsBarcodes_customLocation, CONCAT('Inside ', holder.assets_tag)) AS name
        FROM assetsBarcodesScans AS scan INNER JOIN assetsBarcodes ON assetsBarcodes.assetsBarcodes_id = scan.assetsBarcodes_id
        LEFT JOIN locationsBarcodes ON locationsBarcodes.locationsBarcodes_id = scan.locationsBarcodes_id
        LEFT JOIN locations ON locations.locations_id = locationsBarcodes.locations_id
        LEFT JOIN assets AS holder ON holder.assets_id = scan.location_assets_id
        WHERE assetsBarcodes.assets_id IN ($in) AND assetsBarcodes_deleted = 0
        ORDER BY scan.assetsBarcodesScans_timestamp, scan.assetsBarcodesScans_id") as $scan) $locations[$scan['assets_id']] = $scan['name'];

    $refused = JobMaterialEditor::unavailable($ids, $project);
    $marks = AssetInfo::marks($ids);
    $failures = Inspections::failures($ids);
    $due = Inspections::dueBefore($ids, $project['projects_dates_deliver_end']);
    $lacking = Cases::lacking($ids, $project);
    $elsewhere = [];
    foreach ($DBLIB->rawQuery("SELECT assetsAssignments.assets_id, projects.projects_name FROM assetsAssignments
        INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id
        LEFT JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
        WHERE assetsAssignments.assets_id IN ($in) AND assetsAssignments.projects_id != ? AND assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NOT NULL
        AND (projects.instances_id = ? OR projects.instances_id = assets.instances_id) AND projects_deleted = 0 AND projects_archived = 0
        AND (assetsAssignmentsStatus_step IN ('prepared', 'out') OR assetsAssignments_missing IS NOT NULL)", [$projectId, $AUTH->data['instance']['instances_id']]) as $use) $elsewhere[$use['assets_id']] = $use['projects_name'];

    $units = [];
    foreach ($assets as $asset) {
        $id = (int) $asset['assets_id'];
        $chosen = $asset['assetsAssignments_id'] !== null;
        $reason = isset($elsewhere[$id]) ? "still out or picked on " . $elsewhere[$id] : ($chosen ? null : ($refused[$id] ?? null));
        $blocking = array_values(array_filter($failures[$id] ?? [], fn($failure) => $failure['effect'] === 'block'));
        // One chosen before maintenance blocked it
        if ($chosen) $reason ??= pickBlocked($marks[$id]);
        $flags = array_values(array_filter($marks[$id]['FLAG'], fn($job) => !isset($job['inspection'])));
        $warning = $flags ? "flagged by maintenance (" . $flags[0]['maintenanceJobs_title'] . ")" : null;
        if ($blocking) $reason = "failed its " . $blocking[0]['name'] . " inspection";
        elseif (!empty($failures[$id])) $warning = "failed its " . reset($failures[$id])['name'] . " inspection";
        elseif (isset($due[$id])) {
            $message = $due[$id]['name'] . " inspection due " . DateFormat::date($due[$id]['nextDue']) . ", before the job ends";
            if ($due[$id]['dueEffect'] === 'block') $reason ??= $message;
            else $warning = $message;
        }
        if (isset($lacking[$id])) $warning ??= Cases::lackingText($lacking[$id]);
        if (!$chosen and $case = Cases::fixedIn($id)) {
            if (!$DBLIB->rawQueryOne("SELECT assetsAssignments_id FROM assetsAssignments WHERE projects_id = ? AND assets_id = ? AND assetsAssignments_deleted = 0 AND projectsLines_id IS NOT NULL", [$projectId, $case['assets_id']])) $warning ??= "In case " . $case['assets_tag'];
        }
        $units[] = ["assets_id" => $id, "assets_tag" => $asset['assets_tag'], "assets_notes" => $asset['assets_notes'],
            "assetsAssignments_id" => $chosen ? (int) $asset['assetsAssignments_id'] : null,
            "location" => $locations[$id] ?? $asset['storage'], "reason" => $reason, "warning" => $warning];
    }
    usort($units, fn($a, $b) => [$a['reason'] !== null, $a['assetsAssignments_id'] === null] <=> [$b['reason'] !== null, $b['assetsAssignments_id'] === null]);
    return $units;
}
