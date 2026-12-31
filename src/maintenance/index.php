<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/maintenanceAssets.php';
require_once __DIR__ . '/../common/libs/Booking/Inspections.php';

if (!$AUTH->instancePermissionCheck("MAINTENANCE_JOBS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Maintenance Jobs", "BREADCRUMB" => false];

// Which jobs: ?show=, or the older ?completed and ?all
$views = ["open", "overdue", "unassigned", "blocking", "completed", "all"];
$PAGEDATA['view'] = isset($_GET['all']) ? "all" : (isset($_GET['completed']) ? "completed" : (in_array($_GET['show'] ?? '', $views, true) ? $_GET['show'] : "open"));
$PAGEDATA['onlyMine'] = isset($_GET['mine']);
$PAGEDATA['search'] = isset($_GET['q']) ? trim($_GET['q']) : '';
// Jobs about one asset (from its page): shown with its name, and the filter can be removed
$PAGEDATA['filterAsset'] = null;
if (isset($_GET['asset']) and intval($_GET['asset']) > 0) {
    $PAGEDATA['filterAsset'] = maintenanceAssetDetails([intval($_GET['asset'])])[intval($_GET['asset'])] ?? null;
}
$instanceId = $AUTH->data['instance']['instances_id'];
$userId = $AUTH->data['users_userid'];
$now = date("Y-m-d H:i:s");

// The jobs of one view, with the switch, the asset and the search the page has: the list, and the counts on the filter
$jobScope = function (string $view, bool $mine) use ($DBLIB, $instanceId, $PAGEDATA, &$quickFilters) {
    $DBLIB->where("maintenanceJobs.instances_id", $instanceId);
    $DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
    $DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
    if ($view === "completed") $DBLIB->where("maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList", 0);
    elseif ($view !== "all") $DBLIB->where("(maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList = 1 OR maintenanceJobs.maintenanceJobsStatuses_id IS NULL)");
    if (isset($quickFilters[$view])) $quickFilters[$view]();
    if ($mine) $quickFilters['mine']();
    if ($PAGEDATA['filterAsset']) $DBLIB->where("FIND_IN_SET(?, maintenanceJobs.maintenanceJobs_assets) > 0", [$PAGEDATA['filterAsset']['assets_id']]);
    if ($PAGEDATA['search'] !== '') {
        $term = "%" . addcslashes($PAGEDATA['search'], "%_\\") . "%"; // Bound as a parameter, so only LIKE's wildcards need escaping
        // The job's title, description or number - or the tag or name of one of its assets
        $DBLIB->where("(maintenanceJobs.maintenanceJobs_title LIKE ? OR maintenanceJobs.maintenanceJobs_faultDescription LIKE ? OR maintenanceJobs.maintenanceJobs_id = ? OR EXISTS (
            SELECT 1 FROM assets LEFT JOIN assetTypes ON assets.assetTypes_id = assetTypes.assetTypes_id
            WHERE assets.instances_id = ? AND FIND_IN_SET(assets.assets_id, maintenanceJobs.maintenanceJobs_assets)
            AND (assets.assets_tag LIKE ? OR assetTypes.assetTypes_name LIKE ?)
        ))", [$term, $term, intval(ltrim($PAGEDATA['search'], '#')), $instanceId, $term, $term]);
    }
};
$quickFilters = [
    "overdue" => function () use ($DBLIB, $now) {
        $DBLIB->where("maintenanceJobs.maintenanceJobs_timestamp_due IS NOT NULL");
        $DBLIB->where("maintenanceJobs.maintenanceJobs_timestamp_due", $now, "<");
    },
    "unassigned" => function () use ($DBLIB) {
        $DBLIB->where("maintenanceJobs.maintenanceJobs_user_assignedTo IS NULL");
    },
    "blocking" => function () use ($DBLIB) {
        // A failed inspection blocks or flags by its record, until a later one of the unit passes
        $DBLIB->where("(maintenanceJobs.maintenanceJobs_blockAssets = 1 OR maintenanceJobs.maintenanceJobs_flagAssets = 1 OR EXISTS (SELECT 1 FROM inspectionRecords failed WHERE failed.maintenanceJobs_id = maintenanceJobs.maintenanceJobs_id
            AND failed.inspectionRecords_passed = 0 AND NOT EXISTS (SELECT 1 FROM inspectionRecords later WHERE later.assets_id = failed.assets_id AND later.inspectionTemplates_id = failed.inspectionTemplates_id AND later.inspectionRecords_id > failed.inspectionRecords_id)))");
    },
    "mine" => function () use ($DBLIB, $userId) {
        // Jobs I'm assigned to or watching
        $DBLIB->where("(maintenanceJobs.maintenanceJobs_user_assignedTo = ? OR FIND_IN_SET(?, maintenanceJobs.maintenanceJobs_user_tagged))", [$userId, $userId]);
    },
];

// How many jobs each choice would show
$PAGEDATA['counts'] = [];
foreach ($views as $view) {
    $jobScope($view, $PAGEDATA['onlyMine']);
    $PAGEDATA['counts'][$view] = $DBLIB->getValue("maintenanceJobs", "COUNT(*)");
}
$jobScope($PAGEDATA['view'], true);
$PAGEDATA['counts']['mine'] = $DBLIB->getValue("maintenanceJobs", "COUNT(*)");

$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$DBLIB->pageLimit = (isset($_GET['pageLimit']) and intval($_GET['pageLimit']) > 0) ? min(500, intval($_GET['pageLimit'])) : 60;
$jobScope($PAGEDATA['view'], $PAGEDATA['onlyMine']);
$DBLIB->join("users AS userCreator", "userCreator.users_userid=maintenanceJobs.maintenanceJobs_user_creator", "LEFT");
$DBLIB->join("users AS userAssigned", "userAssigned.users_userid=maintenanceJobs.maintenanceJobs_user_assignedTo", "LEFT");
$DBLIB->orderBy("maintenanceJobsStatuses.maintenanceJobsStatuses_order", "ASC");
$DBLIB->orderBy("maintenanceJobs.maintenanceJobs_priority", "ASC");
$DBLIB->orderBy("maintenanceJobs.maintenanceJobs_timestamp_due IS NULL", "ASC"); // Jobs with a due date first
$DBLIB->orderBy("maintenanceJobs.maintenanceJobs_timestamp_due", "ASC");
$DBLIB->orderBy("maintenanceJobs.maintenanceJobs_timestamp_added", "ASC");
$PAGEDATA['jobs'] = $DBLIB->arraybuilder()->paginate('maintenanceJobs', $page, ["maintenanceJobs.*", "maintenanceJobsStatuses.maintenanceJobsStatuses_name", "userCreator.users_userid AS userCreatorUserID", "userCreator.users_name1 AS userCreatorUserName1", "userCreator.users_name2 AS userCreatorUserName2", "userCreator.users_email AS userCreatorUserEMail", "userCreator.users_thumbnail AS userCreatorUserThumb", "userAssigned.users_name1 AS userAssignedUserName1", "userAssigned.users_userid AS userAssignedUserID", "userAssigned.users_name2 AS userAssignedUserName2", "userAssigned.users_email AS userAssignedUserEMail", "userAssigned.users_thumbnail AS userAssignedUserThumb", "(maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList = 1 OR maintenanceJobs.maintenanceJobsStatuses_id IS NULL) AS isOpen", "(SELECT COUNT(*) FROM maintenanceJobsMessages WHERE maintenanceJobsMessages.maintenanceJobs_id = maintenanceJobs.maintenanceJobs_id AND maintenanceJobsMessages.maintenanceJobsMessages_deleted = 0) AS messageCount"]);
$PAGEDATA['pagination'] = ["page" => $page, "total" => $DBLIB->totalPages];

// The assets of the jobs on this page, so each row can name what it is about and when it's next needed
$assetIds = [];
foreach ($PAGEDATA['jobs'] as $job) {
    foreach (explode(",", (string)$job['maintenanceJobs_assets']) as $assetId) {
        if (intval($assetId) > 0) $assetIds[] = intval($assetId);
    }
}
$assetsById = maintenanceAssetDetails($assetIds);
$bookings = maintenanceNextBookings($assetIds);
// Jobs that failed inspections went on, to say which of them still wait for a re-inspection
$inspected = array_column($DBLIB->rawQuery("SELECT DISTINCT maintenanceJobs_id FROM inspectionRecords WHERE instances_id = ? AND maintenanceJobs_id IS NOT NULL", [$instanceId]) ?: [], 'maintenanceJobs_id');
foreach ($PAGEDATA['jobs'] as &$job) {
    $job['assets'] = [];
    foreach (explode(",", (string)$job['maintenanceJobs_assets']) as $assetId) {
        if (isset($assetsById[intval($assetId)])) $job['assets'][] = $assetsById[intval($assetId)];
    }
    $job['assetGroups'] = maintenanceGroupByType($job['assets']);
    $resolvedIds = array_filter(array_map('intval', explode(",", (string)$job['maintenanceJobs_assetsResolved'])));
    $unresolvedIds = array_values(array_diff(array_map('intval', array_column($job['assets'], 'assets_id')), $resolvedIds));
    $job['resolvedCount'] = count($job['assets']) - count($unresolvedIds);
    $needs = ($job['isOpen'] and in_array($job['maintenanceJobs_id'], $inspected)) ? Inspections::jobNeeds((int) $job['maintenanceJobs_id'], $unresolvedIds, (int) $instanceId) : [];
    // What the failures do meanwhile: "block" if any of them blocks, else "warn"
    $job['reinspect'] = $needs ? (in_array('block', array_column(array_merge(...array_values($needs)), 'effect'), true) ? 'block' : 'warn') : null;
    $job['overdue'] = ($job['isOpen'] and $job['maintenanceJobs_timestamp_due'] and strtotime($job['maintenanceJobs_timestamp_due']) < time());
    $job['nextBooking'] = $job['isOpen'] ? maintenanceSoonestBooking($bookings, $unresolvedIds) : null;
    if ($job['nextBooking']) $job['nextBooking']['asset'] = $assetsById[$job['nextBooking']['assets_id']];
}
unset($job);

echo $TWIG->render('maintenance/maintenance_index.twig', $PAGEDATA);
