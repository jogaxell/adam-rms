<?php
require_once __DIR__ . '/../common/headSecure.php';

if (!$AUTH->instancePermissionCheck("MAINTENANCE_JOBS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Maintenance Jobs", "BREADCRUMB" => false];

$PAGEDATA['showCompleted'] = isset($_GET['completed']);
$PAGEDATA['onlyMine'] = isset($_GET['mine']);
$PAGEDATA['search'] = isset($_GET['q']) ? trim($_GET['q']) : '';

$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$DBLIB->pageLimit = (isset($_GET['pageLimit']) and intval($_GET['pageLimit']) > 0) ? min(500, intval($_GET['pageLimit'])) : 60;
$DBLIB->where("maintenanceJobs.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
$DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
if (!$PAGEDATA['showCompleted']) $DBLIB->where("(maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList = 1 OR maintenanceJobs.maintenanceJobsStatuses_id IS NULL)");
else $DBLIB->where("maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList", 0);
if ($PAGEDATA['onlyMine']) {
    // Jobs I'm assigned to or watching
    $DBLIB->where("(maintenanceJobs.maintenanceJobs_user_assignedTo = ? OR FIND_IN_SET(?, maintenanceJobs.maintenanceJobs_user_tagged))", [$AUTH->data['users_userid'], $AUTH->data['users_userid']]);
}
if ($PAGEDATA['search'] !== '') {
    $term = "%" . addcslashes($PAGEDATA['search'], "%_\\") . "%"; // Bound as a parameter, so only LIKE's wildcards need escaping
    $DBLIB->where("(maintenanceJobs.maintenanceJobs_title LIKE ? OR maintenanceJobs.maintenanceJobs_faultDescription LIKE ? OR maintenanceJobs.maintenanceJobs_id = ?)", [$term, $term, intval(ltrim($PAGEDATA['search'], '#'))]);
}
$DBLIB->join("users AS userCreator", "userCreator.users_userid=maintenanceJobs.maintenanceJobs_user_creator", "LEFT");
$DBLIB->join("users AS userAssigned", "userAssigned.users_userid=maintenanceJobs.maintenanceJobs_user_assignedTo", "LEFT");
$DBLIB->orderBy("maintenanceJobsStatuses.maintenanceJobsStatuses_order", "ASC");
$DBLIB->orderBy("maintenanceJobs.maintenanceJobs_priority", "ASC");
$DBLIB->orderBy("maintenanceJobs.maintenanceJobs_timestamp_due IS NULL", "ASC"); // Jobs with a due date first
$DBLIB->orderBy("maintenanceJobs.maintenanceJobs_timestamp_due", "ASC");
$DBLIB->orderBy("maintenanceJobs.maintenanceJobs_timestamp_added", "ASC");
$PAGEDATA['jobs'] = $DBLIB->arraybuilder()->paginate('maintenanceJobs', $page, ["maintenanceJobs.*", "maintenanceJobsStatuses.maintenanceJobsStatuses_name", "userCreator.users_userid AS userCreatorUserID", "userCreator.users_name1 AS userCreatorUserName1", "userCreator.users_name2 AS userCreatorUserName2", "userCreator.users_email AS userCreatorUserEMail", "userCreator.users_thumbnail AS userCreatorUserThumb", "userAssigned.users_name1 AS userAssignedUserName1", "userAssigned.users_userid AS userAssignedUserID", "userAssigned.users_name2 AS userAssignedUserName2", "userAssigned.users_email AS userAssignedUserEMail", "userAssigned.users_thumbnail AS userAssignedUserThumb", "(SELECT COUNT(*) FROM maintenanceJobsMessages WHERE maintenanceJobsMessages.maintenanceJobs_id = maintenanceJobs.maintenanceJobs_id AND maintenanceJobsMessages.maintenanceJobsMessages_deleted = 0) AS messageCount"]);
$PAGEDATA['pagination'] = ["page" => $page, "total" => $DBLIB->totalPages];

// The assets of the jobs on this page, so each row can name what it is about
$assetIds = [];
foreach ($PAGEDATA['jobs'] as $job) {
    foreach (explode(",", (string)$job['maintenanceJobs_assets']) as $assetId) {
        if (intval($assetId) > 0) $assetIds[] = intval($assetId);
    }
}
$assetsById = [];
if (count($assetIds) > 0) {
    $DBLIB->where("assets.assets_id", array_unique($assetIds), "IN");
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("assets.assets_deleted", 0);
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
    foreach ($DBLIB->get("assets", null, ["assets.assets_id", "assets.assets_tag", "assets.assetTypes_id", "assetTypes.assetTypes_name"]) as $asset) $assetsById[$asset['assets_id']] = $asset;
}
$now = time();
foreach ($PAGEDATA['jobs'] as &$job) {
    $job['assets'] = [];
    foreach (explode(",", (string)$job['maintenanceJobs_assets']) as $assetId) {
        if (isset($assetsById[intval($assetId)])) $job['assets'][] = $assetsById[intval($assetId)];
    }
    $job['overdue'] = ($job['maintenanceJobs_timestamp_due'] and strtotime($job['maintenanceJobs_timestamp_due']) < $now and !$PAGEDATA['showCompleted']);
}
unset($job);

echo $TWIG->render('maintenance/maintenance_index.twig', $PAGEDATA);
