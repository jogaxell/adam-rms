<?php
// What setStatusByTag.php and setStatusBarcode.php share
require_once __DIR__ . '/../../../common/libs/Booking/JobMaterialEditor.php';
require_once __DIR__ . '/../../../common/libs/Booking/Warehouse.php';

/**
 * Limits the asset query of a scan to the user's businesses, plus what is on this job of the current business, so
 * someone without rights at the owner is told so rather than that the code is unknown
 */
function scanWhereAssets(int $projectId): void
{
    global $DBLIB, $AUTH;
    $DBLIB->where("(assets.instances_id IN (" . implode(",", array_map('intval', $AUTH->data['instance_ids'])) . ") OR assets.assets_id IN (
        SELECT onThis.assets_id FROM assetsAssignments AS onThis INNER JOIN projects AS theJob ON theJob.projects_id = onThis.projects_id
        WHERE onThis.projects_id = " . $projectId . " AND theJob.instances_id = " . (int) $AUTH->data['instance']['instances_id'] . " AND onThis.assetsAssignments_deleted = 0 AND onThis.projectsLines_id IS NOT NULL))");
}

/** Finishes with NOPERMISSION if the asset is another business's and the user may not change statuses there too */
function scanMayHandle(array $asset): void
{
    global $bCMS;
    if (Warehouse::mayHandle((int) $asset['instances_id'])) return;
    finish(false, ["message" => $bCMS->sanitizeString(Warehouse::refusal((int) $asset['instances_id'])), "code" => "NOPERMISSION", "assets_id" => (int) $asset['assets_id'], "assets_tag" => $asset['assets_tag']]);
}

/** The asset's place on the job, if it was chosen for a line */
/**
 * Orders the asset query of a scan: two of the user's businesses can each have an asset with the same tag or code, so
 * one that is on the job wins, then one of the current business
 */
function scanPreferAsset(int $projectId): void
{
    global $DBLIB, $AUTH;
    $DBLIB->orderBy("(SELECT COUNT(*) FROM assetsAssignments AS onJob WHERE onJob.assets_id = assets.assets_id AND onJob.projects_id = " . $projectId . " AND onJob.assetsAssignments_deleted = 0)", "DESC");
    $DBLIB->orderBy("(assets.instances_id = " . (int) $AUTH->data['instance']['instances_id'] . ")", "DESC");
}

function scanUnit(int $projectId, int $assetId): ?array
{
    global $DBLIB, $AUTH;
    $DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "INNER");
    $DBLIB->where("assetsAssignments.assets_id", $assetId);
    $DBLIB->where("assetsAssignments.projects_id", $projectId);
    $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
    $DBLIB->where("assetsAssignments.projectsLines_id IS NOT NULL");
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    return $DBLIB->getOne("assetsAssignments", ["assetsAssignments.assetsAssignments_id", "assetsAssignments.assetsAssignmentsStatus_id", "assetsAssignments.assetsAssignments_missing", "projects.projects_name", "projects.locations_id"]);
}

/**
 * Chooses the asset for an open line of its type if it isn't on the job yet. For one inside a case, "inCase" says "book"
 * (the case) or "takeout"; without it the job's lines decide, or it finishes with INCASE. $assetId and $asset become the
 * case where that was booked. Finishes with CONFLICT if it can't be saved
 * @param int $short Set to how many of what came with the unit are not free
 * @return bool Whether this scan chose it */
function scanClaim(int $projectId, int &$assetId, array &$asset, ?int &$short = null): bool
{
    global $bCMS, $DBLIB;
    if (scanUnit($projectId, $assetId)) return false;
    $inCase = in_array($_POST['inCase'] ?? null, ['book', 'takeout'], true) ? $_POST['inCase'] : null;
    try {
        $done = JobMaterialEditor::run($projectId, fn($job) => $job->claim($assetId, $inCase));
    } catch (CaseQuestion $question) {
        finish(false, ["message" => $bCMS->sanitizeString($question->getMessage()), "code" => "INCASE"] + $asset);
    } catch (BookingException $error) {
        finish(false, ["message" => $bCMS->sanitizeString($error->getMessage()), "code" => "CONFLICT"] + $asset);
    }
    $short = array_sum($done['short']);
    if ($done['result'] === null) return false;
    if ($done['result'] !== $assetId) {
        $case = $DBLIB->rawQueryOne("SELECT assets.assets_id, assets.assets_tag, assetTypes.assetTypes_name FROM assets INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id WHERE assets.assets_id = ?", [$done['result']]);
        $assetId = (int) $case['assets_id'];
        $asset = array_merge($asset, $case, ["assets_id" => $assetId]);
    }
    return true;
}

/**
 * A status of the asset's business, or finishes with STATUSNOTFOUND. "next" is the business's first status of the step
 * after the one the asset has on the job (picked, out, back); a unit that is back keeps its status
 */
function scanStatus($statusId, int $instanceId, int $projectId = 0, int $assetId = 0): array
{
    global $DBLIB;
    if ($statusId === "next") $statusId = scanNextStatus($instanceId, $projectId, $assetId);
    $DBLIB->where("assetsAssignmentsStatus_id", $statusId);
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("assetsAssignmentsStatus_deleted", 0);
    return $DBLIB->getOne("assetsAssignmentsStatus", ["assetsAssignmentsStatus_id", "assetsAssignmentsStatus_name", "assetsAssignmentsStatus_step"]) ?: finish(false, ["message" => "Status not found", "code" => "STATUSNOTFOUND"]);
}

function scanNextStatus(int $instanceId, int $projectId, int $assetId): int
{
    require_once __DIR__ . '/../../../common/libs/Booking/Warehouse.php';
    require_once __DIR__ . '/../../../common/libs/Booking/DispatchList.php';
    $statuses = Warehouse::statuses($instanceId)['all'];
    $unit = scanUnit($projectId, $assetId);
    $current = $unit['assetsAssignmentsStatus_id'] ?? null;
    $step = null;
    if ($current !== null) {
        global $DBLIB;
        $step = $DBLIB->rawQueryOne("SELECT assetsAssignmentsStatus_step FROM assetsAssignmentsStatus WHERE assetsAssignmentsStatus_id = ?", [$current])['assetsAssignmentsStatus_step'] ?? null;
    }
    $rank = DispatchList::RANKS[$step ?? "pick"];
    if ($rank === DispatchList::RANKS["back"]) return (int) $current;
    foreach (["prepared", "out", "back"] as $next) {
        if (DispatchList::RANKS[$next] <= $rank) continue;
        foreach ($statuses as $status) if ($status['assetsAssignmentsStatus_step'] === $next) return (int) $status['assetsAssignmentsStatus_id'];
    }
    finish(false, ["message" => "No asset status says what comes next. An administrator can give the statuses a warehouse step in the settings.", "code" => "STATUSNOTFOUND"]);
}

/** What a scan is about to change, for undoStatus.php: the unit and, for a case, what is in it */
function scanUndo(array $unit, int $projectId, int $assetId, array $status): array
{
    global $DBLIB;
    $state = fn($row) => ["assetsAssignments_id" => (int) $row['assetsAssignments_id'], "from" => $row['assetsAssignmentsStatus_id'] === null ? null : (int) $row['assetsAssignmentsStatus_id'], "missing" => $row['assetsAssignments_missing']];
    $inside = [];
    $isCase = $DBLIB->rawQueryOne("SELECT assets_isCase FROM assets WHERE assets_id = ?", [$assetId]);
    if ($isCase and $isCase['assets_isCase']) {
        require_once __DIR__ . '/../../../common/libs/Booking/Cases.php';
        $inside = array_map($state, Cases::onJob($projectId, $assetId));
    }
    return $state($unit) + ["to" => (int) $status['assetsAssignmentsStatus_id'], "inside" => $inside];
}

/** The asset, when this business could still register the code as its barcode: it was only found by its tag. Otherwise null */
function scanUnregistered(int $assetId, int $ownerInstance, string $code): ?int
{
    global $AUTH, $DBLIB;
    if ($ownerInstance !== (int) $AUTH->data['instance']['instances_id']) return null;
    return $DBLIB->rawQueryOne("SELECT assetsBarcodes_id FROM assetsBarcodes WHERE assets_id = ? AND assetsBarcodes_value = ? AND assetsBarcodes_deleted = 0", [$assetId, $code]) ? null : $assetId;
}

/**
 * After the undo of a scan that chose the unit: takes it off the job again, so a wrong one doesn't stay on it. The line
 * keeps its quantity. The unit stays if that can't be done, as when it was sent out again meanwhile
 */
function scanRelease(array $undo, int $projectId): void
{
    global $AUTH;
    if (empty($undo['chosen']) or !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN")) return;
    try {
        JobMaterialEditor::run($projectId, fn($job) => $job->releaseUnits([(int) $undo['assetsAssignments_id']]));
    } catch (BookingException) {
    }
}

/** Finishes with OTHERJOB if the asset is prepared for, out on or missing from another job of this business, as it can't be on two at once */
function scanOtherJob(int $projectId, int $assetId, array $asset): void
{
    global $DBLIB, $AUTH, $bCMS;
    $other = $DBLIB->rawQueryOne("SELECT projects.projects_id, projects.projects_name, assetsAssignmentsStatus.assetsAssignmentsStatus_step, assetsAssignments.assetsAssignments_missing
        FROM assetsAssignments INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id
        LEFT JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
        WHERE assetsAssignments.assets_id = ? AND assetsAssignments.projects_id != ? AND assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NOT NULL
        AND (projects.instances_id = ? OR projects.instances_id = (SELECT instances_id FROM assets WHERE assets_id = assetsAssignments.assets_id)) AND projects_deleted = 0 AND projects_archived = 0
        AND (assetsAssignmentsStatus.assetsAssignmentsStatus_step IN ('prepared', 'out') OR assetsAssignments.assetsAssignments_missing IS NOT NULL)
        ORDER BY assetsAssignments.assetsAssignments_missing IS NULL, projects.projects_dates_deliver_start DESC LIMIT 1", [$assetId, $projectId, $AUTH->data['instance']['instances_id']]);
    if (!$other) return;
    $where = $other['assetsAssignments_missing'] !== null ? "missing from" : ($other['assetsAssignmentsStatus_step'] === 'out' ? "out on" : "prepared for");
    finish(false, ["message" => $bCMS->sanitizeString("It is " . $where . " " . $other['projects_name'] . ". Check it in or take it off there first."), "code" => "OTHERJOB",
        "project" => ["projects_id" => (int) $other['projects_id'], "projects_name" => $bCMS->sanitizeString($other['projects_name'])]] + $asset);
}

/** Finishes with NOTASSIGNED, saying which type it is so the job can be given a line for it */
function scanNotOnJob(array $asset): never
{
    global $DBLIB, $AUTH;
    $type = $DBLIB->rawQueryOne("SELECT assetTypes_id FROM assets WHERE assets_id = ?", [$asset['assets_id']]);
    finish(false, ["message" => "Asset not assigned to project", "code" => "NOTASSIGNED", "assetTypes_id" => $type ? (int) $type['assetTypes_id'] : null,
        "canAdd" => $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN")] + $asset);
}

/** Sets the status, naming the asset and job in the update so a concurrent change can't hit another row. False if it isn't on the job any more.
 * A status whose step is back also clears a missing mark */
function scanSetStatus(array $unit, int $assetId, int $projectId, int $statusId, bool $back = false): bool
{
    global $DBLIB;
    $where = function () use ($DBLIB, $unit, $assetId, $projectId) {
        $DBLIB->where("assetsAssignments_id", $unit['assetsAssignments_id']);
        $DBLIB->where("assets_id", $assetId);
        $DBLIB->where("projects_id", $projectId);
        $DBLIB->where("assetsAssignments_deleted", 0);
    };
    $where();
    if (!$DBLIB->update("assetsAssignments", ["assetsAssignmentsStatus_id" => $statusId] + ($back ? ["assetsAssignments_missing" => null] : []), 1)) return false;
    if ($DBLIB->count === 1) return true;
    // 0 rows changed: either a concurrent scan wrote the same status, or the row is gone
    $where();
    $DBLIB->where("assetsAssignmentsStatus_id", $statusId);
    return (bool) $DBLIB->getOne("assetsAssignments", ["assetsAssignments_id"]);
}

/** A package's code adds the package to the job, as the code doesn't say which units were taken. Finishes with PACKAGEADDED if it was one */
function scanPackage(int $projectId, string $code): void
{
    global $DBLIB, $AUTH, $bCMS;
    $package = $DBLIB->rawQueryOne("SELECT packages_id, packages_name FROM packages WHERE instances_id = ? AND packages_deleted = 0 AND packages_barcode = ? AND (users_userid IS NULL OR users_userid = ?)",
        [$AUTH->data['instance']['instances_id'], $code, $AUTH->data['users_userid']]);
    if (!$package) return;
    if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN")) finish(false, ["message" => "This is the code of the package " . $bCMS->sanitizeString($package['packages_name']) . ", and you can't add material to jobs", "code" => "ISPACKAGE"]);
    require_once __DIR__ . '/../../../common/libs/Booking/JobMaterialEditor.php';
    try {
        $result = JobMaterialEditor::run($projectId, fn($job) => $job->addPackage((int) $package['packages_id'], 1));
    } catch (BookingException $error) {
        finish(false, ["message" => $bCMS->sanitizeString($error->getMessage()), "code" => "CONFLICT"]);
    }
    finish(false, ["message" => "Added the package " . $bCMS->sanitizeString($package['packages_name']) . ". Now scan what goes out with it.", "code" => "PACKAGEADDED",
        "package" => ["packages_id" => (int) $package['packages_id'], "packages_name" => $bCMS->sanitizeString($package['packages_name'])], "short" => $result['short']]);
}

/**
 * Packs a unit into a case on the same job, when "case" (the case's assets_id) is posted. Finishes with INVALIDCASE if it can't be
 * @return string|null The case's tag
 */
function scanPackInto(int $projectId, array $unit, int $assetId): ?string
{
    global $DBLIB, $AUTH;
    if (!isset($_POST['case']) or $_POST['case'] === '') return null;
    $caseId = (int) $_POST['case'];
    $case = $DBLIB->rawQueryOne("SELECT assets.assets_id, assets.assets_tag FROM assets INNER JOIN assetsAssignments ON assetsAssignments.assets_id = assets.assets_id
        WHERE assets.assets_id = ? AND assets.assets_isCase = 1 AND assets.assets_deleted = 0 AND assets.instances_id IN (" . implode(",", array_map('intval', $AUTH->data['instance_ids'])) . ")
        AND assetsAssignments.projects_id = ? AND assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NOT NULL", [$caseId, $projectId]);
    if (!$case) finish(false, ["message" => "That case isn't on this job", "code" => "INVALIDCASE"]);
    if ($caseId === $assetId) return null; // Scanning the case itself
    $scanned = $DBLIB->rawQueryOne("SELECT assets_isCase FROM assets WHERE assets_id = ?", [$assetId]);
    if ($scanned and $scanned['assets_isCase']) return null; // Another case starts being packed instead of going inside
    require_once __DIR__ . '/../../../common/libs/Booking/Cases.php';
    if (isset(Cases::contents([$assetId])[$caseId])) finish(false, ["message" => "A case can't go inside what it holds", "code" => "INVALIDCASE"]);
    $DBLIB->where("assetsAssignments_id", $unit['assetsAssignments_id']);
    $DBLIB->update("assetsAssignments", ["assetsAssignments_case" => $caseId]);
    return $case['assets_tag'];
}

/**
 * A case takes what is in it along: the same status for its contents and what was packed into it on this job
 * @return int|null How many units inside got the status, null if it isn't a case
 */
function scanInside(int $projectId, int $assetId, array $status): ?int
{
    global $DBLIB;
    $isCase = $DBLIB->rawQueryOne("SELECT assets_isCase FROM assets WHERE assets_id = ?", [$assetId]);
    if (!$isCase or !$isCase['assets_isCase']) return null;
    require_once __DIR__ . '/../../../common/libs/Booking/Cases.php';
    $inside = Cases::onJob($projectId, $assetId);
    if (!$inside) return 0;
    $values = ["assetsAssignmentsStatus_id" => $status['assetsAssignmentsStatus_id']];
    if ($status['assetsAssignmentsStatus_step'] === 'back') $values["assetsAssignments_missing"] = null;
    $DBLIB->where("assetsAssignments_id", array_column($inside, 'assetsAssignments_id'), "IN");
    $DBLIB->update("assetsAssignments", $values);
    return count($inside);
}

/**
 * What a scanned case still says once it is on the job and has its status: that something is missing from a fixed one, or
 * that the contents of another are still to be chosen
 * @param string|null $warning The scan's warning, added to
 * @return int|null The case (assets_id) to choose contents for, see warehouse/caseUnits.php
 */
function scanCase(int $projectId, int $assetId, array $status, ?string &$warning): ?int
{
    global $DBLIB, $bCMS;
    if (!in_array($status['assetsAssignmentsStatus_step'], ['prepared', 'out'], true)) return null;
    require_once __DIR__ . '/../../../common/libs/Booking/Cases.php';
    $project = $DBLIB->rawQueryOne("SELECT projects_id, projects_dates_deliver_start, projects_dates_deliver_end FROM projects WHERE projects_id = ?", [$projectId]);
    if ($lacking = Cases::lacking([$assetId], $project)[$assetId] ?? null) $warning = trim($warning . " " . $bCMS->sanitizeString(Cases::lackingText($lacking)) . ".");
    return Cases::toPack($projectId, $assetId, $status['assetsAssignmentsStatus_step']) ? $assetId : null;
}

/** Records the scan of a case on everything in it on the job */
function scanRecordInside(int $projectId, int $assetId, array $scan): void
{
    global $DBLIB;
    $case = $DBLIB->rawQueryOne("SELECT assets_isCase FROM assets WHERE assets_id = ?", [$assetId]);
    if (!$case or !$case['assets_isCase']) return;
    require_once __DIR__ . '/../../../common/libs/Booking/Cases.php';
    Cases::recordScan(array_column(Cases::onJob($projectId, $assetId), 'assets_id'), $scan);
}

/**
 * A unit going out that failed an inspection, or whose inspection is due before the job ends: refused with INSPECTIONDUE
 * when the template blocks, otherwise a warning to show
 */
function scanInspection(int $projectId, int $assetId, array $status, array $asset): ?string
{
    if (!in_array($status['assetsAssignmentsStatus_step'], ['prepared', 'out'], true)) return null;
    $maintenance = scanMaintenance($assetId, $asset);
    $inspection = scanInspectionDue($projectId, $assetId, $asset);
    return trim($maintenance . " " . $inspection) ?: null;
}

/** An asset that an open maintenance job blocks doesn't go out: finishes with BLOCKED. A flag, or something blocked in a case, is a warning */
function scanMaintenance(int $assetId, array $asset): ?string
{
    global $bCMS;
    require_once __DIR__ . '/../../../common/libs/Booking/AssetInfo.php';
    require_once __DIR__ . '/../../../common/libs/Booking/Cases.php';
    $marks = AssetInfo::marks([$assetId])[$assetId];
    // Failed inspections are marks too, but have their own message
    $jobs = fn($kind) => array_values(array_filter($marks[$kind], fn($job) => !isset($job['inspection'])));
    if ($blocking = $jobs("BLOCK")) finish(false, ["message" => $bCMS->sanitizeString("Blocked by maintenance: " . $blocking[0]['maintenanceJobs_title']), "code" => "BLOCKED"] + $asset);
    $warnings = [];
    if ($flags = $jobs("FLAG")) $warnings[] = "Flagged by maintenance: " . $flags[0]['maintenanceJobs_title'] . ".";
    if ($inside = Cases::warnings([$assetId])[$assetId]['blocked'] ?? 0) $warnings[] = $inside . " inside " . ($inside === 1 ? "is" : "are") . " blocked.";
    return $warnings ? $bCMS->sanitizeString(implode(" ", $warnings)) : null;
}

function scanInspectionDue(int $projectId, int $assetId, array $asset): ?string
{
    global $DBLIB, $bCMS;
    require_once __DIR__ . '/../../../common/libs/Booking/Inspections.php';
    $failures = Inspections::failures([$assetId])[$assetId] ?? [];
    $blocking = array_values(array_filter($failures, fn($failure) => $failure['effect'] === 'block'));
    if ($blocking) finish(false, ["message" => $bCMS->sanitizeString("It failed its " . $blocking[0]['name'] . " inspection and has to pass again."), "code" => "INSPECTIONDUE"] + $asset);
    if ($failures) return $bCMS->sanitizeString("It failed its " . reset($failures)['name'] . " inspection.");
    $project = $DBLIB->rawQueryOne("SELECT projects_dates_deliver_end FROM projects WHERE projects_id = ?", [$projectId]);
    $due = Inspections::dueBefore([$assetId], $project['projects_dates_deliver_end'] ?? null)[$assetId] ?? null;
    if (!$due) return null;
    $message = "Its " . $due['name'] . " inspection is due " . DateFormat::date($due['nextDue']) . ", before the job ends.";
    if ($due['dueEffect'] === 'block') finish(false, ["message" => $bCMS->sanitizeString($message), "code" => "INSPECTIONDUE"] + $asset);
    return $bCMS->sanitizeString($message);
}
