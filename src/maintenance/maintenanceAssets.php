<?php
// Shared by the maintenance pages: what the assets on jobs are, and when they're next needed

/**
 * The assets with these ids (this business's, not deleted), keyed by id, with their type, manufacturer,
 * category and storage location.
 */
function maintenanceAssetDetails(array $assetIds): array
{
    global $DBLIB, $AUTH;
    $assetIds = array_values(array_unique(array_filter(array_map('intval', $assetIds))));
    if (count($assetIds) < 1) return [];
    $DBLIB->where("assets.assets_id", $assetIds, "IN");
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("assets.assets_deleted", 0);
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
    $DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", (int) $AUTH->data['instance']['instances_id']), "LEFT");
    $DBLIB->join("assetCategories", SharedLists::on("assetCategories", "assetTypes.assetCategories_id", (int) $AUTH->data['instance']['instances_id']), "LEFT");
    $DBLIB->join("locations", "locations.locations_id=assets.assets_storageLocation AND locations.locations_deleted=0", "LEFT");
    $DBLIB->orderBy("assetCategories.assetCategories_rank", "ASC");
    $DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
    $DBLIB->orderBy("assets.assets_tag", "ASC");
    $assets = [];
    foreach ($DBLIB->get("assets", null, ["assets.assets_id", "assets.assets_tag", "assets.assetTypes_id", "assetTypes.assetTypes_name", "manufacturers.manufacturers_id", "manufacturers.manufacturers_name", "assetCategories.assetCategories_name", "assetCategories.assetCategories_fontAwesome", "locations.locations_id AS storage_id", "locations.locations_name AS storage_name"]) as $asset) {
        $assets[$asset['assets_id']] = $asset;
    }
    return $assets;
}

/**
 * The next project each of these assets is booked on (one that hasn't ended and whose status doesn't release
 * stock), keyed by asset id. Project names are left out for people who can't view projects.
 */
function maintenanceNextBookings(array $assetIds): array
{
    global $DBLIB, $AUTH;
    $assetIds = array_values(array_unique(array_filter(array_map('intval', $assetIds))));
    if (count($assetIds) < 1) return [];
    $DBLIB->where("assetsAssignments.assets_id", $assetIds, "IN");
    $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projects.projects_archived", 0);
    $DBLIB->where("projects.projects_dates_deliver_start IS NOT NULL");
    $DBLIB->where("projects.projects_dates_deliver_end", date("Y-m-d H:i:s"), ">=");
    $DBLIB->where("(projectsStatuses.projectsStatuses_stockEffect IS NULL OR projectsStatuses.projectsStatuses_stockEffect != 'release')");
    $DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "LEFT");
    $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
    $DBLIB->orderBy("projects.projects_dates_deliver_start", "ASC");
    $canViewProjects = $AUTH->instancePermissionCheck("PROJECTS:VIEW");
    $bookings = [];
    foreach ($DBLIB->get("assetsAssignments", null, ["assetsAssignments.assets_id", "projects.projects_id", "projects.projects_name", "projects.projects_dates_deliver_start", "projects.projects_dates_deliver_end"]) as $row) {
        if (isset($bookings[$row['assets_id']])) continue; // Ordered by start, so the first one is the next
        $start = strtotime($row['projects_dates_deliver_start']);
        $bookings[$row['assets_id']] = [
            "projects_id" => $canViewProjects ? $row['projects_id'] : null,
            "projects_name" => $canViewProjects ? $row['projects_name'] : null,
            "start" => $row['projects_dates_deliver_start'],
            "end" => $row['projects_dates_deliver_end'],
            "out" => $start <= time(), // Already out on it
            "days" => max(0, (int)floor(($start - time()) / 86400)),
        ];
    }
    return $bookings;
}

/**
 * The soonest of these bookings, with the asset it is for - or null.
 */
function maintenanceSoonestBooking(array $bookings, array $assetIds): ?array
{
    $soonest = null;
    foreach ($assetIds as $assetId) {
        if (!isset($bookings[$assetId])) continue;
        if ($soonest === null or strtotime($bookings[$assetId]['start']) < strtotime($soonest['start'])) $soonest = array_merge($bookings[$assetId], ["assets_id" => $assetId]);
    }
    return $soonest;
}

/**
 * The assets grouped by type, for a short "Par Can · A-0001, A-0002" summary.
 */
function maintenanceGroupByType(array $assets): array
{
    global $bCMS;
    $groups = [];
    foreach ($assets as $asset) {
        $key = $asset['assetTypes_id'];
        if (!isset($groups[$key])) $groups[$key] = ["assetTypes_name" => $asset['assetTypes_name'], "tags" => []];
        $groups[$key]['tags'][] = $bCMS->aTag($asset['assets_tag']);
    }
    return array_values($groups);
}

/**
 * A short summary of a job for notification emails: title, status, priority, due date and its assets by name.
 */
function maintenanceJobEmailSummary($jobId): ?array
{
    global $DBLIB, $AUTH, $bCMS;
    $DBLIB->where("maintenanceJobs.maintenanceJobs_id", intval($jobId));
    $DBLIB->where("maintenanceJobs.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
    $job = $DBLIB->getOne("maintenanceJobs", ["maintenanceJobs.maintenanceJobs_id", "maintenanceJobs.maintenanceJobs_title", "maintenanceJobs.maintenanceJobs_faultDescription", "maintenanceJobs.maintenanceJobs_assets", "maintenanceJobs.maintenanceJobs_assetsResolved", "maintenanceJobs.maintenanceJobs_priority", "maintenanceJobs.maintenanceJobs_timestamp_due", "maintenanceJobs.maintenanceJobs_flagAssets", "maintenanceJobs.maintenanceJobs_blockAssets", "maintenanceJobsStatuses.maintenanceJobsStatuses_name"]);
    if (!$job) return null;
    $resolvedIds = array_map('intval', explode(",", (string)$job['maintenanceJobs_assetsResolved']));
    $assets = array_map(fn($asset) => trim($bCMS->aTag($asset['assets_tag']) . " " . $asset['assetTypes_name']) . (in_array(intval($asset['assets_id']), $resolvedIds) ? " (fixed)" : ""), maintenanceAssetDetails(explode(",", (string)$job['maintenanceJobs_assets'])));
    return [
        "id" => $job['maintenanceJobs_id'],
        "title" => $job['maintenanceJobs_title'],
        "description" => $job['maintenanceJobs_faultDescription'],
        "status" => $job['maintenanceJobsStatuses_name'] ?: "Awaiting sorting",
        "priority" => $GLOBALS['MAINTENANCEJOBPRIORITIES'][$job['maintenanceJobs_priority']]['text'] ?? null,
        "due" => $job['maintenanceJobs_timestamp_due'],
        "flagged" => $job['maintenanceJobs_flagAssets'] == 1,
        "blocked" => $job['maintenanceJobs_blockAssets'] == 1,
        "assets" => array_values($assets),
    ];
}
