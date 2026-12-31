<?php
require_once __DIR__ . '/common/headSecure.php';
require_once __DIR__ . '/common/libs/Booking/AssetInfo.php';

// Assets can be from another instance
if (isset($_GET['instance']) and in_array($_GET['instance'], $AUTH->data['instance_ids']) and $_GET['instance'] != $AUTH->data['instance']['instances_id']) {
    $DBLIB->where("instances_id", $_GET['instance']);
    $DBLIB->where("instances_deleted", 0);
    $PAGEDATA['ASSET_INSTANCE'] = $DBLIB->getone("instances", ["instances_id", "instances_name", "instances_hideWeekRates"]);
} else $PAGEDATA['ASSET_INSTANCE'] = $AUTH->data['instance'];

$DBLIB->orderBy("assetCategories.assetCategories_id", "ASC");
$DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
$DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", (int) $PAGEDATA['ASSET_INSTANCE']['instances_id']), "LEFT");
$DBLIB->where("assetTypes.assetTypes_id", $_GET['id']);
$DBLIB->join("assetCategories", SharedLists::on("assetCategories", "assetTypes.assetCategories_id", (int) $PAGEDATA['ASSET_INSTANCE']['instances_id']), "LEFT");
$DBLIB->join("assetCategoriesGroups", SharedLists::on("assetCategoriesGroups", "assetCategories.assetCategoriesGroups_id", (int) $PAGEDATA['ASSET_INSTANCE']['instances_id']), "LEFT");
$PAGEDATA['asset'] = $DBLIB->getone('assetTypes', ["*", "assetTypes.instances_id as assetInstances_id"]); //have to double download it as otherwise manufacturer instance id is returned instead
if (!$PAGEDATA['asset']) die($TWIG->render('404.twig', $PAGEDATA));
$PAGEDATA['asset']['thumbnail'] = $bCMS->s3List(2, $PAGEDATA['asset']['assetTypes_id']);
$PAGEDATA['asset']['files'] = $bCMS->s3List(3, $PAGEDATA['asset']['assetTypes_id']);
$PAGEDATA['asset']['fields'] = explode(",", $PAGEDATA['asset']['assetTypes_definableFields']);

$instanceId = $PAGEDATA['ASSET_INSTANCE']['instances_id'];
$typeId = $PAGEDATA['asset']['assetTypes_id'];

$DBLIB->where("assets.instances_id", $instanceId);
$DBLIB->where("assets.assetTypes_id", $typeId);
if (isset($_GET['asset'])) {
    $PAGEDATA['asset']['oneasset'] = true;
    $DBLIB->where("assets.assets_id", $_GET['asset']);
} else {
    $PAGEDATA['asset']['oneasset'] = false;
    if (!isset($_GET['showArchived'])) $DBLIB->where("(assets.assets_endDate IS NULL OR assets.assets_endDate >= CURRENT_TIMESTAMP())");  //show only active assets by default
}
$DBLIB->orderby("assets.asset_definableFields_1", "ASC");
$DBLIB->orderby("assets.asset_definableFields_2", "ASC");
$DBLIB->orderby("assets.asset_definableFields_3", "ASC");
$DBLIB->orderby("assets.asset_definableFields_4", "ASC");
$DBLIB->orderby("assets.asset_definableFields_5", "ASC");
$DBLIB->orderby("assets.asset_definableFields_6", "ASC");
$DBLIB->orderby("assets.asset_definableFields_7", "ASC");
$DBLIB->orderby("assets.asset_definableFields_8", "ASC");
$DBLIB->orderby("assets.asset_definableFields_9", "ASC");
$DBLIB->orderby("assets.asset_definableFields_10", "ASC");
$DBLIB->where("assets.assets_deleted", 0);
$DBLIB->orderBy("assets.assets_tag", "ASC");
$assets = $DBLIB->get("assets");
// A type of this business, or a shared one, has a page even without units: jobs may still be waiting for them
$ownType = ($PAGEDATA['asset']['assetInstances_id'] === null or $PAGEDATA['asset']['assetInstances_id'] == $instanceId);
if (!$assets and ($PAGEDATA['asset']['oneasset'] or !$ownType)) {
    unset($PAGEDATA['asset']); // The path at the top of the page would name another business's type
    die($TWIG->render('404.twig', $PAGEDATA));
}
$assetIds = array_map('intval', array_column($assets, 'assets_id'));
$anyAsset = $assetIds ?: [0]; // An "IN ()" would be a syntax error
$single = $PAGEDATA['asset']['oneasset']; // A type's page is the same however many units it has

// Everything the list needs, read once for all the assets
$marks = AssetInfo::marks($assetIds);

$DBLIB->where("assetsAssignments.assets_id", $anyAsset, "IN");
$DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "INNER");
$DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
$assignments = [];
foreach ($DBLIB->get("assetsAssignments", null, ["assetsAssignments.assets_id", "assetsAssignments.projects_id", "projects.projects_name", "projects.projects_dates_deliver_start", "projects.projects_dates_deliver_end", "projectsStatuses.projectsStatuses_name", "projectsStatuses.projectsStatuses_foregroundColour", "projectsStatuses.projectsStatuses_backgroundColour"]) as $row) $assignments[$row['assets_id']][] = $row;

$DBLIB->where("s3files_meta_type", 4);
$DBLIB->where("s3files_meta_subType", $anyAsset, "IN");
$DBLIB->where("(s3files_meta_deleteOn >= ? OR s3files_meta_deleteOn IS NULL)", [date("Y-m-d H:i:s")]);
$DBLIB->where("s3files_meta_physicallyStored", 1);
$DBLIB->groupBy("s3files_meta_subType");
$fileCounts = array_column($DBLIB->get("s3files", null, ["s3files_meta_subType", "COUNT(*) AS files"]), 'files', 's3files_meta_subType');

$storageIds = array_values(array_unique(array_filter(array_column($assets, 'assets_storageLocation'))));
$storage = [];
if ($storageIds) {
    $DBLIB->where('locations_id', $storageIds, "IN");
    $DBLIB->where('instances_id', $AUTH->data['instance']['instances_id']);
    $DBLIB->where('locations_deleted', 0);
    $DBLIB->where('locations_archived', 0);
    $storage = array_column($DBLIB->get('locations', null, ['locations_id', 'locations_name']), null, 'locations_id');
}

// Where each unit is now, for the type's list: the job it is out on, else where it was last scanned or set to be
$outOn = $lastSeen = [];
if (!$single and $assetIds and (int) $instanceId === (int) $AUTH->data['instance']['instances_id']) {
    foreach ($DBLIB->rawQuery("SELECT assetsAssignments.assets_id, assetsAssignments.assetsAssignments_missing, projects.projects_id, projects.projects_name, projects.instances_id FROM assetsAssignments
        INNER JOIN projects ON projects.projects_id = assetsAssignments.projects_id
        LEFT JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
        WHERE assetsAssignments.assets_id IN (" . implode(",", $anyAsset) . ") AND assetsAssignments_deleted = 0 AND (assetsAssignmentsStatus_step = 'out' OR assetsAssignments_missing IS NOT NULL) AND projects_deleted = 0 AND projects_archived = 0
        ORDER BY projects.projects_dates_deliver_start, projects.projects_id") as $row) $outOn[$row['assets_id']] = $row;
    $lastSeen = AssetInfo::latestScans($assetIds);
}

$PAGEDATA['assets'] = [];
$PAGEDATA['calendarEvents'] = [];
$showStatus = !empty($AUTH->data['instance']['calendarSettings']['showProjectStatus']);
$event = fn($title, $row) => [
    "title" => $title . ($showStatus ? " [" . $row['projectsStatuses_name'] . "]" : "") . " " . $row['projects_name'],
    "start" => date("Y-m-d\\TH:i:s", strtotime($row['projects_dates_deliver_start'])),
    "end" => date("Y-m-d\\TH:i:s", strtotime($row['projects_dates_deliver_end'])),
    "url" => $CONFIG['ROOTURL'] . "/project/?id=" . $row['projects_id'],
    "display" => "block",
] + (in_array(strtolower((string) $row['projectsStatuses_backgroundColour']), ["", "#ffffff"]) ? [] : [ // none or white: the accent colour
    "backgroundColor" => $row['projectsStatuses_backgroundColour'],
    "textColor" => $row['projectsStatuses_foregroundColour'],
]);
foreach ($assets as $asset) {
    $id = (int) $asset['assets_id'];
    $asset['flagsblocks'] = $marks[$id];
    $asset['fileCount'] = $fileCounts[$id] ?? 0;
    $asset['storage_location'] = isset($storage[$asset['assets_storageLocation']]) ? [$storage[$asset['assets_storageLocation']]] : [];
    $asset['outOn'] = $outOn[$id] ?? null;
    $asset['lastSeen'] = $lastSeen[$id] ?? null;
    if ($single) foreach ($assignments[$id] ?? [] as $row) if ($row['projects_dates_deliver_start'] and $row['projects_dates_deliver_end']) $PAGEDATA['calendarEvents'][] = $event($bCMS->aTag($asset['assets_tag']), $row);
    $PAGEDATA['assets'][] = $asset;
}

// Who has the type when, on the type's page and on each unit's
require_once __DIR__ . '/common/libs/Booking/TypeAvailability.php';
$PAGEDATA['AVAILABILITY'] = TypeAvailability::forType((int) $typeId, (int) $instanceId, $_GET);
// One unit's calendar: besides the jobs it was chosen for, those that booked its type and haven't chosen every unit yet
if ($single) {
    foreach (TypeAvailability::openJobs((int) $typeId, (int) $instanceId, array_column($assignments[$assetIds[0]] ?? [], 'projects_id')) as $job) $PAGEDATA['calendarEvents'][] = [
        "title" => $job['open'] . "× not chosen yet: " . $job['name'], "start" => date("Y-m-d\\TH:i:s", strtotime($job['from'])), "end" => date("Y-m-d\\TH:i:s", strtotime($job['to'])),
        "display" => "block", "classNames" => ["calendarOpen"],
    ] + ($job['link'] ? ["url" => $CONFIG['ROOTURL'] . "/project/?id=" . $job['projects_id']] : []);
}

// The business's inspections, and which of them this type needs
require_once __DIR__ . '/common/libs/Booking/Inspections.php';
$PAGEDATA['inspectionTemplatesAll'] = $AUTH->data['instance']['modules']['inspections'] ? Inspections::templates((int) $AUTH->data['instance']['instances_id']) : [];
$PAGEDATA['typeInspections'] = array_map('intval', array_column($DBLIB->rawQuery("SELECT inspectionTemplates_id FROM inspectionTemplatesTypes WHERE assetTypes_id = ?", [$typeId]), 'inspectionTemplates_id'));

// Whether the type is a case of the business, what it holds, and how full each of its units is
require_once __DIR__ . '/common/libs/Booking/Cases.php';
$case = Cases::type((int) $typeId, (int) $instanceId);
$PAGEDATA['caseType'] = $case ? ["fixed" => $case['fixed'], "priceIncludes" => $case['priceIncludes'], "contents" => array_map(fn($id) => ["id" => $id, "name" => $case['names'][$id], "quantity" => $case['contents'][$id]], array_keys($case['contents'])),
    "units" => Cases::filling($assetIds)] : null;

// What each asset type comes with, and what it is added with
$DBLIB->where("assetTypesLinkedTypes.assetTypes_id", $typeId);
$DBLIB->where("assetTypesLinkedTypes.instances_id", $instanceId);
$DBLIB->where("assetTypesLinkedTypes.assetTypesLinkedTypes_deleted", 0);
$DBLIB->where("assetTypes.assetTypes_deleted", 0);
$DBLIB->join("assetTypes", "assetTypes.assetTypes_id=assetTypesLinkedTypes.linkedAssetTypes_id", "INNER");
$DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
$PAGEDATA['typeLinks'] = $DBLIB->get("assetTypesLinkedTypes", null, ["assetTypesLinkedTypes.assetTypesLinkedTypes_quantity", "assetTypesLinkedTypes.assetTypesLinkedTypes_preTicked", "assetTypes.assetTypes_id", "assetTypes.assetTypes_name"]);

$DBLIB->where("assetTypesAlternatives.assetTypes_id", $typeId);
$DBLIB->where("assetTypesAlternatives.instances_id", $instanceId);
$DBLIB->where("assetTypesAlternatives.assetTypesAlternatives_deleted", 0);
$DBLIB->where("assetTypes.assetTypes_deleted", 0);
$DBLIB->join("assetTypes", "assetTypes.assetTypes_id=assetTypesAlternatives.alternativeAssetTypes_id", "INNER");
$DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
$PAGEDATA['typeAlternatives'] = $DBLIB->get("assetTypesAlternatives", null, ["assetTypes.assetTypes_id", "assetTypes.assetTypes_name"]);

$DBLIB->where("assetTypesLinkedTypes.linkedAssetTypes_id", $typeId);
$DBLIB->where("assetTypesLinkedTypes.instances_id", $instanceId);
$DBLIB->where("assetTypesLinkedTypes.assetTypesLinkedTypes_deleted", 0);
$DBLIB->where("assetTypes.assetTypes_deleted", 0);
$DBLIB->join("assetTypes", "assetTypes.assetTypes_id=assetTypesLinkedTypes.assetTypes_id", "INNER");
$DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
$PAGEDATA['typeLinkedFrom'] = $DBLIB->get("assetTypesLinkedTypes", null, ["assetTypesLinkedTypes.assetTypesLinkedTypes_quantity", "assetTypes.assetTypes_id", "assetTypes.assetTypes_name"]);

$DBLIB->where("assetsLinkedTypes.assetTypes_id", $typeId);
$DBLIB->where("assetsLinkedTypes.instances_id", $instanceId);
$DBLIB->where("assetsLinkedTypes.assetsLinkedTypes_deleted", 0);
$DBLIB->where("assets.assets_deleted", 0);
$DBLIB->join("assets", "assets.assets_id=assetsLinkedTypes.assets_id", "INNER");
$DBLIB->join("assetTypes", "assetTypes.assetTypes_id=assets.assetTypes_id", "LEFT");
$DBLIB->orderBy("assets.assets_tag", "ASC");
$PAGEDATA['typeLinkedTo'] = $DBLIB->get("assetsLinkedTypes", null, ["assetsLinkedTypes.assetsLinkedTypes_quantity", "assets.assets_id", "assets.assets_tag", "assets.assetTypes_id", "assetTypes.assetTypes_name"]);

$PAGEDATA['pageConfig'] = ["TITLE" => $PAGEDATA['asset']['assetTypes_name'], "BREADCRUMB" => false];

// For asset type editing
$DBLIB->where(SharedLists::visible("manufacturers", (int) $instanceId));
$DBLIB->orderBy("manufacturers_name", "ASC");
$PAGEDATA['manufacturers'] = $DBLIB->get('manufacturers', null, ["manufacturers.manufacturers_id", "manufacturers.manufacturers_name"]);

$DBLIB->orderBy("assetCategories_rank", "ASC");
SharedLists::categories((int) $instanceId);
$PAGEDATA['categories'] = $DBLIB->get('assetCategories');

// What the type has now is always offered, so saving doesn't change it unnoticed (e.g. a deleted category)
foreach (["manufacturers" => "manufacturers_id", "categories" => "assetCategories_id"] as $list => $column) {
    if ($PAGEDATA['asset'][$column] and !in_array($PAGEDATA['asset'][$column], array_column($PAGEDATA[$list], $column))) $PAGEDATA[$list][] = $PAGEDATA['asset'];
}


if ($single) {
    $thisAsset = &$PAGEDATA['assets'][0];
    $thisAssetId = $assetIds[0];
    //Jobs
    $DBLIB->where("maintenanceJobs.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
    $DBLIB->where("(FIND_IN_SET(?, maintenanceJobs.maintenanceJobs_assets) > 0)", [$thisAssetId]);
    $DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
    $DBLIB->join("users AS userCreator", "userCreator.users_userid=maintenanceJobs.maintenanceJobs_user_creator", "LEFT");
    $DBLIB->join("users AS userAssigned", "userAssigned.users_userid=maintenanceJobs.maintenanceJobs_user_assignedTo", "LEFT");
    $DBLIB->orderBy("maintenanceJobsStatuses.maintenanceJobsStatuses_order", "ASC");
    $DBLIB->orderBy("maintenanceJobs.maintenanceJobs_priority", "ASC");
    $DBLIB->orderBy("maintenanceJobs.maintenanceJobs_timestamp_due", "ASC");
    $DBLIB->orderBy("maintenanceJobs.maintenanceJobs_timestamp_added", "DESC");
    $thisAsset['jobs'] = $DBLIB->get('maintenanceJobs', null, ["maintenanceJobs.*", "maintenanceJobsStatuses.maintenanceJobsStatuses_name", "maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList", "(SELECT COUNT(*) FROM maintenanceJobsMessages WHERE maintenanceJobsMessages.maintenanceJobs_id = maintenanceJobs.maintenanceJobs_id AND maintenanceJobsMessages.maintenanceJobsMessages_deleted = 0) AS messageCount", "userCreator.users_userid AS userCreatorUserID", "userCreator.users_name1 AS userCreatorUserName1", "userCreator.users_name2 AS userCreatorUserName2", "userCreator.users_email AS userCreatorUserEMail", "userCreator.users_thumbnail AS userCreatorUserThumb", "userAssigned.users_name1 AS userAssignedUserName1", "userAssigned.users_userid AS userAssignedUserID", "userAssigned.users_name2 AS userAssignedUserName2", "userAssigned.users_email AS userAssignedUserEMail", "userAssigned.users_thumbnail AS userAssignedUserThumb"]);
    // Open jobs (a status shown in the main list, or none yet) and closed ones, most recent first
    $thisAsset['openJobs'] = [];
    $thisAsset['closedJobs'] = [];
    foreach ($thisAsset['jobs'] as $job) {
        // A job still open for other assets, but fixed on this one, is history here
        $job['resolvedHere'] = in_array(intval($thisAssetId), array_map('intval', explode(",", (string)$job['maintenanceJobs_assetsResolved'])));
        $job['open'] = (($job['maintenanceJobsStatuses_id'] === null or $job['maintenanceJobsStatuses_showJobInMainList'] == 1) and !$job['resolvedHere']);
        $job['overdue'] = ($job['open'] and $job['maintenanceJobs_timestamp_due'] and strtotime($job['maintenanceJobs_timestamp_due']) < time());
        if ($job['open']) $thisAsset['openJobs'][] = $job;
        else $thisAsset['closedJobs'][] = $job;
    }
    usort($thisAsset['closedJobs'], fn($a, $b) => strcmp($b['maintenanceJobs_timestamp_added'], $a['maintenanceJobs_timestamp_added']));

    //Links: the asset it is added with, the assets added with it (any depth), the types it comes with
    $thisAsset['link'] = false;
    if ($thisAsset['assets_linkedTo']) {
        $DBLIB->where("assets.assets_id", $thisAsset['assets_linkedTo']);
        $DBLIB->where("assets.assets_deleted", 0);
        $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
        $thisAsset['link'] = $DBLIB->getOne("assets", ["assets_tag", "assets_id", "assetTypes_name", "assets.assetTypes_id"]);
    }
    // The path keeps the order depth-first and stops loops
    $thisAsset['linkedToThis'] = $DBLIB->rawQuery("WITH RECURSIVE below_asset AS (
            SELECT assets_id, assets_tag, assetTypes_id, assets_caseFixed, 1 AS tier, CONCAT('/', LPAD(assets_id, 10, '0')) AS path FROM assets WHERE assets_linkedTo = ? AND assets_deleted = 0 AND assets_id != ?
            UNION ALL
            SELECT child.assets_id, child.assets_tag, child.assetTypes_id, child.assets_caseFixed, below_asset.tier + 1, CONCAT(below_asset.path, '/', LPAD(child.assets_id, 10, '0'))
            FROM assets AS child INNER JOIN below_asset ON child.assets_linkedTo = below_asset.assets_id
            WHERE child.assets_deleted = 0 AND child.assets_id != ? AND below_asset.tier < 20 AND LOCATE(LPAD(child.assets_id, 10, '0'), below_asset.path) = 0)
        SELECT below_asset.assets_id, below_asset.assets_tag, below_asset.assetTypes_id, below_asset.assets_caseFixed, below_asset.tier, assetTypes.assetTypes_name
        FROM below_asset LEFT JOIN assetTypes ON assetTypes.assetTypes_id = below_asset.assetTypes_id ORDER BY below_asset.path", [$thisAssetId, $thisAssetId, $thisAssetId]);

    require_once __DIR__ . '/common/libs/Booking/Cases.php';
    $thisAsset['caseWarning'] = $thisAsset['assets_isCase'] ? (Cases::warnings([$thisAssetId])[$thisAssetId] ?? null) : null;

    // A unit of a case type: what is in it and when something was taken out
    $thisAsset['filling'] = Cases::filling([$thisAssetId])[$thisAssetId] ?? null;
    if ($thisAsset['filling']) {
        require_once __DIR__ . '/common/libs/Booking/TypeAvailability.php';
        $out = array_values(array_filter(Cases::takenOut([$thisAssetId]), fn($row) => $row['end'] >= date("Y-m-d H:i:s")));
        $thisAsset['takenOut'] = TypeAvailability::takenOutLines($out);
        foreach ($thisAsset['takenOut'] as $line) $PAGEDATA['calendarEvents'][] = [
            "title" => $line['case'] . " incomplete: " . $line['unit'] . " on " . $line['job'], "start" => date("Y-m-d\\TH:i:s", strtotime($line['from'])), "end" => date("Y-m-d\\TH:i:s", strtotime($line['to'])),
            "display" => "block", "backgroundColor" => "#dc3545", "textColor" => "#ffffff",
        ] + ($line['projects_id'] ? ["url" => $CONFIG['ROOTURL'] . "/project/?id=" . $line['projects_id']] : []);
    }

    // Inspections: where it stands with each template of its type, and its latest records
    if ($AUTH->instancePermissionCheck("INSPECTIONS:VIEW")) {
        require_once __DIR__ . '/common/libs/Booking/Inspections.php';
        $thisAsset['inspections'] = array_values(Inspections::status([$thisAssetId])[$thisAssetId] ?? []);
        $thisAsset['inspectionRecords'] = $thisAsset['inspections'] ? $DBLIB->rawQuery("SELECT inspectionRecords.inspectionRecords_id, inspectionRecords_timestamp, inspectionRecords_passed, inspectionRecords_corrects,
                inspectionTemplates.inspectionTemplates_name, users.users_name1, users.users_name2
            FROM inspectionRecords INNER JOIN inspectionTemplates ON inspectionTemplates.inspectionTemplates_id = inspectionRecords.inspectionTemplates_id
            LEFT JOIN users ON users.users_userid = inspectionRecords.users_userid
            WHERE inspectionRecords.assets_id = ? AND inspectionRecords.instances_id = ? ORDER BY inspectionRecords_timestamp DESC, inspectionRecords_id DESC LIMIT 20", [$thisAssetId, $instanceId]) : [];
        $thisAsset['inspectionFailures'] = Inspections::failures([$thisAssetId])[$thisAssetId] ?? [];
        $thisAsset['inspectionIntervals'] = array_column($DBLIB->rawQuery("SELECT inspectionTemplates_id, inspectionIntervals_months FROM inspectionIntervals WHERE assets_id = ?", [$thisAssetId]), 'inspectionIntervals_months', 'inspectionTemplates_id');
    }

    $DBLIB->where("assetsLinkedTypes.assets_id", $thisAssetId);
    $DBLIB->where("assetsLinkedTypes.instances_id", $instanceId);
    $DBLIB->where("assetsLinkedTypes.assetsLinkedTypes_deleted", 0);
    $DBLIB->where("assetTypes.assetTypes_deleted", 0);
    $DBLIB->join("assetTypes", "assetTypes.assetTypes_id=assetsLinkedTypes.assetTypes_id", "INNER");
    $DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
    $thisAsset['linkedTypes'] = $DBLIB->get("assetsLinkedTypes", null, ["assetsLinkedTypes.assetsLinkedTypes_quantity", "assetTypes.assetTypes_id", "assetTypes.assetTypes_name"]);

    // Barcodes, the latest scan of each, and the 50 latest scans of all of them
    $DBLIB->where("assets_id", $thisAssetId);
    $DBLIB->where("assetsBarcodes_deleted", 0);
    $DBLIB->orderBy("assetsBarcodes_main", "DESC"); // the main code first
    $DBLIB->orderBy("assetsBarcodes_added", "ASC");
    $DBLIB->orderBy("assetsBarcodes_id", "ASC");
    $DBLIB->join("users", "assetsBarcodes.users_userid=users.users_userid", "LEFT");
    $thisAsset['barcodes'] = $DBLIB->get("assetsBarcodes", null, ["assetsBarcodes.*", "users.users_name1", "users.users_name2"]);
    $thisAsset['locationScans'] = [];
    if ($thisAsset['barcodes']) {
        $barcodeIds = implode(",", array_map('intval', array_column($thisAsset['barcodes'], 'assetsBarcodes_id')));
        $scanFrom = "FROM assetsBarcodesScans
            LEFT JOIN locationsBarcodes ON locationsBarcodes.locationsBarcodes_id = assetsBarcodesScans.locationsBarcodes_id
            LEFT JOIN assets ON assets.assets_id = assetsBarcodesScans.location_assets_id
            LEFT JOIN assetTypes ON assets.assetTypes_id = assetTypes.assetTypes_id
            LEFT JOIN locations ON locations.locations_id = locationsBarcodes.locations_id
            INNER JOIN users ON users.users_userid = assetsBarcodesScans.users_userid";
        $scanFields = "assetsBarcodesScans.*, users.users_name1, users.users_name2, locations.locations_name, locations.locations_id, assets.assetTypes_id, assetTypes.assetTypes_name, assets.assets_tag";
        $thisAsset['locationScans'] = $DBLIB->rawQuery("SELECT $scanFields $scanFrom WHERE assetsBarcodesScans.assetsBarcodes_id IN ($barcodeIds) ORDER BY assetsBarcodesScans.assetsBarcodesScans_timestamp DESC LIMIT 50");
        $latest = $DBLIB->rawQuery("SELECT * FROM (SELECT $scanFields, ROW_NUMBER() OVER (PARTITION BY assetsBarcodesScans.assetsBarcodes_id ORDER BY assetsBarcodesScans.assetsBarcodesScans_timestamp DESC, assetsBarcodesScans.assetsBarcodesScans_id DESC) AS position
            $scanFrom WHERE assetsBarcodesScans.assetsBarcodes_id IN ($barcodeIds) AND assetsBarcodesScans.assetsBarcodesScans_barcodeWasScanned = 1) AS ranked WHERE position = 1");
        $latest = array_column($latest, null, 'assetsBarcodes_id');
        foreach ($thisAsset['barcodes'] as &$barcode) $barcode['latestScan'] = $latest[$barcode['assetsBarcodes_id']] ?? null;
        unset($barcode);
    }

    // Locations to set the asset's location by hand: the ones with a barcode (the picker puts them in tree order)
    $DBLIB->where("locations.locations_deleted", 0);
    $DBLIB->where("locations.locations_archived", 0);
    $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->join('locationsBarcodes', 'locationsBarcodes.locations_id=locations.locations_id');
    $DBLIB->groupBy("locations.locations_id");
    $DBLIB->orderBy("locations.locations_name", "ASC");
    $PAGEDATA['locations'] = $DBLIB->get("locations", null, ['locations.locations_id', 'locations.locations_name', 'locations.locations_subOf', 'locations.locations_address']);

    // Storage locations: all of them, and the one the asset has even if it is archived, so saving doesn't move it
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("(locations_archived = 0 OR locations_id = ?)", [$thisAsset['assets_storageLocation'] ?? 0]);
    $DBLIB->orderBy("locations_name", "ASC");
    $PAGEDATA['storageLocations'] = $DBLIB->get("locations", null, ["locations_id", "locations_name", "locations_subOf", "locations_address", "locations_archived"]);
    unset($thisAsset);
}

$DBLIB->orderBy("assetsAssignmentsStatus_order", "ASC");
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$DBLIB->where("assetsAssignmentsStatus.instances_id", $PAGEDATA['ASSET_INSTANCE']['instances_id']);
$PAGEDATA['assetsAssignmentsStatus'] = $DBLIB->get("assetsAssignmentsStatus");

echo $TWIG->render('asset.twig', $PAGEDATA);
