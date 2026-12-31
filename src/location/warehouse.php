<?php
require_once __DIR__ . '/../common/headSecure.php';

// What a storage location holds, shelf by shelf, and which of it is out on a project right now
if (!$AUTH->instancePermissionCheck("LOCATIONS:VIEW") or !isset($_GET['id'])) die($TWIG->render('404.twig', $PAGEDATA));
$instanceId = $AUTH->data['instance']['instances_id'];
$now = date("Y-m-d H:i:s");

$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("locations_deleted", 0);
$allLocations = [];
$children = [];
foreach ($DBLIB->get("locations", null, ["locations_id", "locations_name", "locations_subOf", "locations_isWarehouse", "locations_archived"]) as $location) {
    $allLocations[(int) $location['locations_id']] = $location;
    $children[(int) ($location['locations_subOf'] ?? 0)][] = (int) $location['locations_id'];
}
$locationId = (int) $_GET['id'];
if (!isset($allLocations[$locationId])) die($TWIG->render('404.twig', $PAGEDATA));
$PAGEDATA['location'] = $allLocations[$locationId];

// The path above it, for the heading, and whether it's storage itself or inside a warehouse
$path = [];
for ($id = $allLocations[$locationId]['locations_subOf']; $id and isset($allLocations[$id]) and count($path) < 50; $id = $allLocations[$id]['locations_subOf']) array_unshift($path, $allLocations[$id]);
$PAGEDATA['path'] = $path;
$PAGEDATA['isStorage'] = in_array($locationId, $bCMS->warehouseLocationIds($instanceId));

// This location and everything below it, in tree order, each with its path relative to this one
$shelves = [];
$addShelf = function ($id, $label, $depth) use (&$addShelf, &$shelves, $children, $allLocations) {
    if (isset($shelves[$id]) or $depth > 50) return;
    $shelves[$id] = ["locations_id" => $id, "label" => $label, "depth" => $depth, "archived" => $allLocations[$id]['locations_archived'], "assets" => []];
    foreach ($children[$id] ?? [] as $child) $addShelf($child, ($depth === 0 ? '' : $label . ' › ') . $allLocations[$child]['locations_name'], $depth + 1);
};
$addShelf($locationId, $allLocations[$locationId]['locations_name'], 0);

$DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
$DBLIB->join("assetCategories", SharedLists::on("assetCategories", "assetTypes.assetCategories_id", (int) $AUTH->data['instance']['instances_id']), "LEFT");
$DBLIB->where("assets.instances_id", $instanceId);
$DBLIB->where("assets.assets_deleted", 0);
$DBLIB->where("(assets.assets_endDate IS NULL OR assets.assets_endDate >= ?)", [$now]);
$DBLIB->where("assets.assets_storageLocation", array_keys($shelves), "IN");
$DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
$DBLIB->orderBy("assets.assets_tag", "ASC");
$assets = $DBLIB->get("assets", null, ["assets.assets_id", "assets.assets_tag", "assets.assets_storageLocation", "assets.assetTypes_id", "assetTypes.assetTypes_name", "assetCategories.assetCategories_fontAwesome"]);

// Which of them are on a project right now (chosen for a line of a job between its delivery dates, stock not released)
$outNow = [];
if ($assets) {
    $DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "INNER");
    $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
    $DBLIB->join("assetsAssignmentsStatus", "assetsAssignments.assetsAssignmentsStatus_id=assetsAssignmentsStatus.assetsAssignmentsStatus_id", "LEFT");
    $DBLIB->where("assetsAssignments.assets_id", array_column($assets, 'assets_id'), "IN");
    $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
    $DBLIB->where("assetsAssignments.projectsLines_id IS NOT NULL");
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projects.instances_id", $instanceId);
    $DBLIB->where("projectsStatuses.projectsStatuses_stockEffect", "release", "<>");
    $DBLIB->where("projects.projects_dates_deliver_start", $now, "<=");
    $DBLIB->where("projects.projects_dates_deliver_end", $now, ">=");
    foreach ($DBLIB->get("assetsAssignments", null, ["assetsAssignments.assets_id", "projects.projects_id", "projects.projects_name", "projects.projects_dates_deliver_end", "assetsAssignmentsStatus.assetsAssignmentsStatus_name"]) as $row) $outNow[$row['assets_id']] = $row;
}

$projectsOut = [];
foreach ($assets as $asset) {
    $asset['out'] = $outNow[$asset['assets_id']] ?? null;
    $shelves[(int) $asset['assets_storageLocation']]['assets'][] = $asset;
    if ($asset['out']) {
        $projectId = $asset['out']['projects_id'];
        if (!isset($projectsOut[$projectId])) $projectsOut[$projectId] = ["project" => $asset['out'], "assets" => []];
        $projectsOut[$projectId]['assets'][] = $asset;
    }
}
$PAGEDATA['shelves'] = array_values($shelves);
$PAGEDATA['projectsOut'] = array_values($projectsOut);
$PAGEDATA['storedCount'] = count($assets);
$PAGEDATA['outCount'] = count($outNow);

$PAGEDATA['pageConfig'] = ["TITLE" => $allLocations[$locationId]['locations_name'] . " - Storage", "BREADCRUMB" => false];
echo $TWIG->render('location/location_warehouse.twig', $PAGEDATA);
