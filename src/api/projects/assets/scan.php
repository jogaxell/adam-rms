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
    return $DBLIB->getOne("assetsAssignmentsStatus", ["assetsAssignmentsStatus_id", "assetsAssignmentsStatus_name"]) ?: finish(false, ["message" => "Status not found", "code" => "STATUSNOTFOUND"]);
}

/** Sets the status, naming the asset and job in the update so a concurrent change can't hit another row. False if it isn't on the job any more */
function scanSetStatus(array $unit, int $assetId, int $projectId, int $statusId): bool
{
    global $DBLIB;
    $where = function () use ($DBLIB, $unit, $assetId, $projectId) {
        $DBLIB->where("assetsAssignments_id", $unit['assetsAssignments_id']);
        $DBLIB->where("assets_id", $assetId);
        $DBLIB->where("projects_id", $projectId);
        $DBLIB->where("assetsAssignments_deleted", 0);
    };
    $where();
    if (!$DBLIB->update("assetsAssignments", ["assetsAssignmentsStatus_id" => $statusId], 1)) return false;
    if ($DBLIB->count === 1) return true;
    // 0 rows changed: either a concurrent scan wrote the same status, or the row is gone
    $where();
    $DBLIB->where("assetsAssignmentsStatus_id", $statusId);
    return (bool) $DBLIB->getOne("assetsAssignments", ["assetsAssignments_id"]);
}
