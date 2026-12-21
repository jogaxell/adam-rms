<?php
// What setStatusByTag.php and setStatusBarcode.php share
require_once __DIR__ . '/../../../common/libs/Booking/JobMaterialEditor.php';

/** The asset's place on the job, if it was chosen for a line */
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
    return $DBLIB->getOne("assetsAssignments", ["assetsAssignments.assetsAssignments_id", "assetsAssignments.assetsAssignmentsStatus_id", "projects.projects_name", "projects.locations_id"]);
}

/** Chooses the asset for an open line of its type if it isn't on the job yet. Finishes with CONFLICT if that can't be saved
 * @return bool Whether this scan chose it */
function scanClaim(int $projectId, int $assetId, array $asset): bool
{
    global $bCMS;
    if (scanUnit($projectId, $assetId)) return false;
    try {
        return JobMaterialEditor::run($projectId, fn($job) => $job->claim($assetId))['result'];
    } catch (BookingException $error) {
        finish(false, ["message" => $bCMS->sanitizeString($error->getMessage()), "code" => "CONFLICT"] + $asset);
    }
}

/** A status of the asset's business, or finishes with STATUSNOTFOUND */
function scanStatus($statusId, int $instanceId): array
{
    global $DBLIB;
    $DBLIB->where("assetsAssignmentsStatus_id", $statusId);
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("assetsAssignmentsStatus_deleted", 0);
    return $DBLIB->getOne("assetsAssignmentsStatus", ["assetsAssignmentsStatus_id", "assetsAssignmentsStatus_name", "assetsAssignmentsStatus_step"]) ?: finish(false, ["message" => "Status not found", "code" => "STATUSNOTFOUND"]);
}

/** Finishes with OTHERJOB if the asset is prepared for, out on or missing from another job of this business, as it can't be on two at once */
function scanOtherJob(int $projectId, int $assetId, array $asset): void
{
    global $DBLIB, $AUTH, $bCMS;
    $other = $DBLIB->rawQueryOne("SELECT projects.projects_id, projects.projects_name, assetsAssignmentsStatus.assetsAssignmentsStatus_step, assetsAssignments.assetsAssignments_missing
        FROM assetsAssignments INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id
        LEFT JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
        WHERE assetsAssignments.assets_id = ? AND assetsAssignments.projects_id != ? AND assetsAssignments_deleted = 0 AND assetsAssignments.projectsLines_id IS NOT NULL
        AND projects.instances_id = ? AND projects_deleted = 0 AND projects_archived = 0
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
