<?php
// What setLocation.php and setStatus.php share
require_once __DIR__ . '/../../../common/libs/Booking/Warehouse.php';
require_once __DIR__ . '/../../../common/libs/Booking/AssetBarcodes.php';

/**
 * Records where units of a job are, without a scan
 * @param array $project projects_id, projects_name and locations_id (the venue)
 * @param string $strategy project (the venue), storage (each asset's own storage location) or other ($locationId)
 * @param bool $withContents What is in a case on the job too
 * @return array{0: array[], 1: array[]}|string what was recorded and what was left out and why, or why nothing could be
 */
function recordLocations(array $project, array $assignmentIds, string $strategy, int $locationId = 0, bool $withContents = false): array|string
{
    global $DBLIB, $AUTH;
    $assignmentIds = array_values(array_unique(array_map('intval', $assignmentIds)));
    $userId = (string) $AUTH->data['users_userid'];
    $load = function (array $ids) use ($DBLIB, $project): array {
        if (!$ids) return [];
        // Only units chosen on this job
        $DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "INNER");
        $DBLIB->where("assetsAssignments.assetsAssignments_id", $ids, "IN");
        $DBLIB->where("assetsAssignments.projects_id", $project['projects_id']);
        $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
        $DBLIB->where("assetsAssignments.projectsLines_id IS NOT NULL");
        $DBLIB->where("assets.assets_deleted", 0);
        return $DBLIB->get("assetsAssignments", null, ["assetsAssignments.assetsAssignments_id", "assets.assets_id", "assets.assets_tag", "assets.assets_storageLocation", "assets.assets_isCase", "assets.instances_id"]);
    };
    $units = $load($assignmentIds);
    if ($withContents) {
        $inside = [];
        foreach ($units as $unit) if ($unit['assets_isCase']) $inside = array_merge($inside, array_map('intval', array_column(Cases::onJob((int) $project['projects_id'], (int) $unit['assets_id']), 'assetsAssignments_id')));
        $inside = array_values(array_diff(array_unique($inside), $assignmentIds));
        $units = array_merge($units, $load($inside));
        $assignmentIds = array_merge($assignmentIds, $inside);
    }

    // Another business's assets only move for those who may change statuses there too
    $denied = array_column(array_filter($units, fn($unit) => !Warehouse::mayHandle((int) $unit['instances_id'])), 'assets_tag', 'assetsAssignments_id');
    $units = array_values(array_filter($units, fn($unit) => !isset($denied[$unit['assetsAssignments_id']])));

    // The other location must belong to the job's business or one whose asset is selected
    if ($strategy === 'other') {
        $DBLIB->where("locations_id", $locationId);
        $DBLIB->where("instances_id", array_unique([(int) $AUTH->data['instance']['instances_id'], ...array_column($units, 'instances_id')]), "IN");
        $DBLIB->where("locations_deleted", 0);
        $DBLIB->where("locations_archived", 0);
        if (!$DBLIB->getOne("locations", ["locations_id"])) return "Location not found";
    }
    $target = fn($unit) => match ($strategy) {'project' => (int) $project['locations_id'], 'storage' => (int) $unit['assets_storageLocation'], 'other' => $locationId};

    // A code of each asset, and the first of each target location
    $assetBarcodes = AssetBarcodes::toRecord($units, $userId);
    $DBLIB->where("locations_id", array_map($target, $units) ?: [0], "IN");
    $DBLIB->where("locationsBarcodes_deleted", 0);
    $DBLIB->groupBy("locations_id");
    $locationBarcodes = array_column($DBLIB->get("locationsBarcodes", null, ["locations_id", "MIN(locationsBarcodes_id) AS barcode"]), 'barcode', 'locations_id');

    $succeeded = [];
    $skipped = [];
    $scans = [];
    $found = array_column($units, null, 'assetsAssignments_id');
    foreach ($assignmentIds as $id) {
        $unit = $found[$id] ?? null;
        if (isset($denied[$id])) {
            $skipped[] = ["assetsAssignments_id" => $id, "assets_tag" => $denied[$id], "reason" => "No permission in the business that owns it"];
            continue;
        }
        $reason = !$unit ? "Asset not found" : ($strategy === 'storage' && !$unit['assets_storageLocation'] ? "No storage location set" : (!isset($assetBarcodes[$unit['assets_id']]) ? "No barcode registered for asset" : (!isset($locationBarcodes[$target($unit)]) ? "Target location has no barcode" : null)));
        if ($reason) {
            $skipped[] = ["assetsAssignments_id" => $id, "assets_tag" => $unit['assets_tag'] ?? null, "reason" => $reason];
            continue;
        }
        // Not a physical scan, so recorded like a manually set location; the validation text says where it came from
        $scans[] = ["assetsBarcodes_id" => $assetBarcodes[$unit['assets_id']], "users_userid" => $userId, "assetsBarcodesScans_timestamp" => date('Y-m-d H:i:s'), "locationsBarcodes_id" => $locationBarcodes[$target($unit)],
            "assetsBarcodesScans_barcodeWasScanned" => 0, "assetsBarcodesScans_validation" => "Dispatched from Project " . $project['projects_name']];
        $succeeded[] = ["assetsAssignments_id" => $id, "assets_tag" => $unit['assets_tag']];
    }
    if ($scans) $DBLIB->insertMulti("assetsBarcodesScans", $scans);
    return [$succeeded, $skipped];
}
