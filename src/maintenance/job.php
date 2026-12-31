<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/maintenanceAssets.php';
require_once __DIR__ . '/../common/libs/Booking/Inspections.php';
require_once __DIR__ . '/../common/libs/bCMS/comments.php';

if (!$AUTH->instancePermissionCheck("MAINTENANCE_JOBS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

// The business's current members, for the "Assigned to" pickers
function maintenanceJobPotentialAssignees()
{
    global $DBLIB, $AUTH;
    $DBLIB->orderBy("users.users_name1", "ASC");
    $DBLIB->orderBy("users.users_name2", "ASC");
    $DBLIB->orderBy("users.users_created", "ASC");
    $DBLIB->where("users_deleted", 0);
    $DBLIB->join("userInstances", "users.users_userid=userInstances.users_userid", "LEFT");
    $DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "LEFT");
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("userInstances.userInstances_deleted", 0);
    $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= ?)", [date('Y-m-d H:i:s')]);
    return $DBLIB->get('users', null, ["users.users_name1", "users.users_name2", "users.users_userid", "users.users_thumbnail", "userInstances.userInstances_label", "instancePositions.instancePositions_displayName"]);
}

if (!isset($_GET['id'])) {
    $PAGEDATA['pageConfig'] = ["TITLE" => "New Maintenance Job", "BREADCRUMB" => false];
    // Opened from an asset (?asset=ID or ?assets=ID,ID): start with those assets picked
    $PAGEDATA['presetAssets'] = [];
    $presetIds = array_filter(array_map('intval', explode(",", ($_GET['assets'] ?? ($_GET['asset'] ?? '')))));
    if (count($presetIds) > 0) {
        $DBLIB->where("assets.assets_id", array_values($presetIds), "IN");
        $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("assets.assets_deleted", 0);
        $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
        $DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", (int) $AUTH->data['instance']['instances_id']), "LEFT");
        $PAGEDATA['presetAssets'] = $DBLIB->get("assets", null, ["assets.assets_id", "assets.assets_tag", "assetTypes.assetTypes_name", "manufacturers.manufacturers_name"]);
    }
    if ($AUTH->instancePermissionCheck("MAINTENANCE_JOBS:EDIT:USER_ASSIGNED_TO_JOB")) $PAGEDATA['potentialManagers'] = maintenanceJobPotentialAssignees();
    die($TWIG->render('maintenance/maintenance_newJob.twig', $PAGEDATA));
}

$DBLIB->where("maintenanceJobs.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
$DBLIB->where("maintenanceJobs.maintenanceJobs_id", $_GET['id']);
$DBLIB->join("users AS userCreator", "userCreator.users_userid=maintenanceJobs.maintenanceJobs_user_creator", "LEFT");
$DBLIB->join("users AS userAssigned", "userAssigned.users_userid=maintenanceJobs.maintenanceJobs_user_assignedTo", "LEFT");
$PAGEDATA['job'] = $DBLIB->getone("maintenanceJobs", ["maintenanceJobs.*", "userCreator.users_thumbnail AS userCreatorUserThumb", "userCreator.users_userid AS userCreatorUserID", "userCreator.users_name1 AS userCreatorUserName1", "userCreator.users_name2 AS userCreatorUserName2", "userCreator.users_email AS userCreatorUserEMail","userAssigned.users_name1 AS userAssignedUserName1","userAssigned.users_userid AS userAssignedUserID", "userAssigned.users_name2 AS userAssignedUserName2", "userAssigned.users_email AS userAssignedUserEMail"]);
if (!$PAGEDATA['job']) die($TWIG->render('404.twig', $PAGEDATA));

// Statuses
$DBLIB->where("maintenanceJobsStatuses_deleted", 0);
$DBLIB->where("(instances_id IS NULL OR instances_id = ?)", [$AUTH->data['instance']["instances_id"]]);
$DBLIB->orderBy("maintenanceJobsStatuses_order", "ASC");
$DBLIB->orderBy("maintenanceJobsStatuses_name", "ASC");
$PAGEDATA['jobStatuses'] = $DBLIB->get("maintenanceJobsStatuses", null, ["maintenanceJobsStatuses.maintenanceJobsStatuses_id", "maintenanceJobsStatuses.maintenanceJobsStatuses_name", "maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList"]);
$PAGEDATA['job']['status'] = [];
foreach ($PAGEDATA['jobStatuses'] as $status) {
    if ($status['maintenanceJobsStatuses_id'] == $PAGEDATA['job']['maintenanceJobsStatuses_id']) {
        $PAGEDATA['job']['status'] = $status;
        break;
    }
}


//Potentially assigned to job
if ($AUTH->instancePermissionCheck("MAINTENANCE_JOBS:EDIT:USER_ASSIGNED_TO_JOB")) $PAGEDATA['potentialManagers'] = maintenanceJobPotentialAssignees();

// Users tagged
$PAGEDATA['job']['tagged'] = [];
if ($PAGEDATA['job']['maintenanceJobs_user_tagged'] != "") {
    $DBLIB->where("users.users_userid", array_map('intval', explode(",", $PAGEDATA['job']['maintenanceJobs_user_tagged'])), "IN");
    $DBLIB->orderBy("users.users_name1", "ASC");
    $DBLIB->orderBy("users.users_name2", "ASC");
    $DBLIB->orderBy("users.users_created", "ASC");
    $DBLIB->where("users_deleted", 0);
    $DBLIB->join("userInstances", "users.users_userid=userInstances.users_userid","LEFT");
    $DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id","LEFT");
    $DBLIB->where("instances_id",  $AUTH->data['instance']['instances_id']);
    $DBLIB->where("userInstances.userInstances_deleted",  0);
    $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
    $PAGEDATA['job']['tagged'] = $DBLIB->get('users', null, ["users.users_name1", "users.users_name2", "users.users_userid"]);
}


//AuditLog
$DBLIB->where("auditLog.auditLog_deleted", 0);
$DBLIB->where("auditLog.auditLog_actionTable", "maintenanceJobs");
$DBLIB->where("auditLog.auditLog_targetID", $PAGEDATA['job']['maintenanceJobs_id']);
$DBLIB->join("users", "auditLog.users_userid=users.users_userid", "LEFT");
$DBLIB->orderBy("auditLog.auditLog_timestamp", "DESC");
$DBLIB->orderBy("auditLog.auditLog_id", "DESC");
$PAGEDATA['job']['auditLog'] = $DBLIB->get("auditLog",null, ["auditLog.*", "users.users_name1", "users.users_name2", "users.users_email"]);

// Assets
if ($PAGEDATA['job']['maintenanceJobs_assets'] != null) $PAGEDATA['job']['maintenanceJobs_assets'] = explode(",", $PAGEDATA['job']['maintenanceJobs_assets']);
else $PAGEDATA['job']['maintenanceJobs_assets'] = [];
// Assets, with when each is next booked on a project
// Assets, which of them are fixed already, and when each is next booked on a project
$PAGEDATA['job']['assets'] = array_values(maintenanceAssetDetails($PAGEDATA['job']['maintenanceJobs_assets']));
$resolvedIds = array_filter(array_map('intval', explode(",", (string)$PAGEDATA['job']['maintenanceJobs_assetsResolved'])));
$bookings = maintenanceNextBookings(array_column($PAGEDATA['job']['assets'], 'assets_id'));
$unresolvedIds = [];
foreach ($PAGEDATA['job']['assets'] as &$asset) {
    $asset['resolved'] = in_array(intval($asset['assets_id']), $resolvedIds);
    $asset['nextBooking'] = $bookings[$asset['assets_id']] ?? null;
    if (!$asset['resolved']) $unresolvedIds[] = $asset['assets_id'];
}
unset($asset);
// Inspections these units failed on this job: whether each has been passed again since
$reinspections = Inspections::jobReinspections((int) $PAGEDATA['job']['maintenanceJobs_id'], array_column($PAGEDATA['job']['assets'], 'assets_id'), (int) $AUTH->data['instance']['instances_id']);
$PAGEDATA['job']['needs'] = []; // Units still to re-inspect, which keep the job from being closed
foreach ($PAGEDATA['job']['assets'] as &$asset) {
    $asset['inspections'] = array_values($reinspections[(int) $asset['assets_id']] ?? []);
    $asset['needs'] = $asset['resolved'] ? [] : array_values(array_filter($asset['inspections'], fn($template) => $template['required']));
    if ($asset['needs']) $PAGEDATA['job']['needs'][] = $asset;
}
unset($asset);
usort($PAGEDATA['job']['assets'], fn($a, $b) => $a['resolved'] <=> $b['resolved']); // Still to fix first, keeping their order
$PAGEDATA['job']['resolvedCount'] = count($PAGEDATA['job']['assets']) - count($unresolvedIds);
$PAGEDATA['job']['assetGroups'] = maintenanceGroupByType($PAGEDATA['job']['assets']);
// Fixed assets can go out, so only the others' bookings are a concern
$PAGEDATA['job']['nextBooking'] = maintenanceSoonestBooking($bookings, $unresolvedIds);
if ($PAGEDATA['job']['nextBooking']) {
    foreach ($PAGEDATA['job']['assets'] as $asset) {
        if ($asset['assets_id'] == $PAGEDATA['job']['nextBooking']['assets_id']) $PAGEDATA['job']['nextBooking']['asset'] = $asset;
    }
    $PAGEDATA['job']['nextBooking']['assetCount'] = count(array_filter($unresolvedIds, fn($id) => isset($bookings[$id]) and $bookings[$id]['start'] == $PAGEDATA['job']['nextBooking']['start'] and $bookings[$id]['projects_id'] == $PAGEDATA['job']['nextBooking']['projects_id']));
}

// The activity log names assets: older entries stored only ids or tags, so add the type name ("A-0002 Par Can")
$assetNames = []; // id => "tag name"
$assetNamesByTag = []; // tag => "tag name"
$nameAssets = function (array $where) use (&$assetNames, &$assetNamesByTag, $DBLIB, $AUTH, $bCMS) {
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
    foreach ($where as $column => $values) $DBLIB->where($column, $values, "IN");
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
    foreach ($DBLIB->get("assets", null, ["assets.assets_id", "assets.assets_tag", "assetTypes.assetTypes_name"]) as $row) {
        $label = $bCMS->aTag($row['assets_tag']) . ($row['assetTypes_name'] ? " " . $row['assetTypes_name'] : "");
        $assetNames[$row['assets_id']] = $label;
        $assetNamesByTag[$row['assets_tag']] = $label;
    }
};
$assetEvents = [];
$idsWanted = [];
$tagsWanted = [];
foreach ($PAGEDATA['job']['auditLog'] as $key => $event) {
    if (!in_array($event['auditLog_actionType'], ["ADD-ASSETS", "REMOVE-ASSET"])) continue;
    $text = (string)$event['auditLog_actionData'];
    if (preg_match('/^[0-9,]+$/', $text)) {
        $assetEvents[$key] = ["ids" => array_filter(array_map('intval', explode(",", $text)))];
        $idsWanted = array_merge($idsWanted, $assetEvents[$key]['ids']);
    } elseif (preg_match('/^(Added|Removed) (.+)$/', $text, $match)) {
        $assetEvents[$key] = ["verb" => $match[1], "tags" => explode(", ", $match[2])];
        $tagsWanted = array_merge($tagsWanted, $assetEvents[$key]['tags']);
    }
}
if (count($idsWanted) > 0) $nameAssets(["assets.assets_id" => array_values(array_unique($idsWanted))]);
if (count($tagsWanted) > 0) $nameAssets(["assets.assets_tag" => array_values(array_unique($tagsWanted))]);
foreach ($assetEvents as $key => $parsed) {
    $event = &$PAGEDATA['job']['auditLog'][$key];
    if (isset($parsed['ids'])) {
        $labels = array_map(fn($id) => $assetNames[$id] ?? ("asset #" . $id), $parsed['ids']);
        $event['auditLog_actionData'] = ($event['auditLog_actionType'] == "ADD-ASSETS" ? "Assets on the job: " : "Removed ") . implode(", ", $labels);
    } else {
        // Entries that already carry names ("A-0002 (Par Can)") don't match a bare tag and are left as they are
        $event['auditLog_actionData'] = $parsed['verb'] . " " . implode(", ", array_map(fn($tag) => $assetNamesByTag[$tag] ?? $tag, $parsed['tags']));
    }
    unset($event);
}
foreach ($PAGEDATA['job']['auditLog'] as &$event) {
    if ($event['auditLog_actionType'] == "CHANGE-PRIORITY" and preg_match('/^Change priority to ([0-9]+)$/', (string)$event['auditLog_actionData'], $match)) {
        $event['auditLog_actionData'] = "Set the priority to " . ($GLOBALS['MAINTENANCEJOBPRIORITIES'][intval($match[1])]['text'] ?? $match[1]);
    }
}
unset($event);

$PAGEDATA['job']['overdue'] = ($PAGEDATA['job']['maintenanceJobs_timestamp_due'] and strtotime($PAGEDATA['job']['maintenanceJobs_timestamp_due']) < time() and (!$PAGEDATA['job']['status'] or $PAGEDATA['job']['status']['maintenanceJobsStatuses_showJobInMainList'] == 1));
$PAGEDATA['job']['watching'] = false;
foreach ($PAGEDATA['job']['tagged'] as $user) {
    if ($user['users_userid'] == $AUTH->data['users_userid']) $PAGEDATA['job']['watching'] = true;
}

//Messages
$DBLIB->where("maintenanceJobsMessages.maintenanceJobsMessages_deleted", 0);
$DBLIB->where("maintenanceJobsMessages.maintenanceJobs_id", $PAGEDATA['job']['maintenanceJobs_id']);
$DBLIB->join("users", "maintenanceJobsMessages.users_userid=users.users_userid", "LEFT");
$DBLIB->join("s3files", "s3files.s3files_id=maintenanceJobsMessages.maintenanceJobsMessages_file AND s3files.instances_id=" . intval($AUTH->data['instance']['instances_id']), "LEFT");
$DBLIB->orderBy("maintenanceJobsMessages.maintenanceJobsMessages_timestamp", "ASC");
$DBLIB->orderBy("maintenanceJobsMessages.maintenanceJobsMessages_id", "ASC");
$PAGEDATA['job']['messages'] = $DBLIB->get("maintenanceJobsMessages",null, ["maintenanceJobsMessages.maintenanceJobsMessages_id", "s3files.s3files_extension", "s3files.s3files_name", "maintenanceJobsMessages.maintenanceJobsMessages_text", "maintenanceJobsMessages.maintenanceJobsMessages_file", "maintenanceJobsMessages.maintenanceJobsMessages_timestamp","users.users_name1", "users.users_name2", "users.users_email", "users.users_userid","users.users_thumbnail"]);
$PAGEDATA['commentsEdited'] = Comments::edited(Comments::JOB_HISTORY, array_column($PAGEDATA['job']['messages'], 'maintenanceJobsMessages_id'));
$PAGEDATA['canDeleteComments'] = $AUTH->instancePermissionCheck(Comments::MANAGE_JOB);


$PAGEDATA['pageConfig'] = ["TITLE" => $PAGEDATA['job']['maintenanceJobs_title'], "BREADCRUMB" => false];

echo $TWIG->render('maintenance/job.twig', $PAGEDATA);
