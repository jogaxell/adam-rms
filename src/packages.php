<?php
require_once __DIR__ . '/common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Packages", "BREADCRUMB" => false];
$instanceId = (int) $AUTH->data['instance']['instances_id'];

// Business packages and the user's own personal ones
$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("packages_deleted", 0);
$DBLIB->where("(users_userid IS NULL OR users_userid = ?)", [$AUTH->data['users_userid']]);
$DBLIB->orderBy("packages_name", "ASC");
$packages = $DBLIB->get("packages");

// All contents in one query
$items = [];
if ($packages) {
    $DBLIB->where("packagesItems.packages_id", array_column($packages, 'packages_id'), "IN");
    $DBLIB->where("packagesItems_deleted", 0);
    $DBLIB->join("assetTypes", "assetTypes.assetTypes_id=packagesItems.assetTypes_id");
    $DBLIB->orderBy("packagesItems_rank", "ASC");
    foreach ($DBLIB->get("packagesItems", null, ["packagesItems.packages_id", "packagesItems_quantity", "assetTypes.assetTypes_id", "assetTypes_name", "assetTypes_dayRate"]) as $item) $items[$item['packages_id']][] = $item;
}
foreach ($packages as &$package) {
    $package['items'] = $items[$package['packages_id']] ?? [];
    $package['contentsDayRate'] = 0;
    foreach ($package['items'] as $item) $package['contentsDayRate'] += $item['assetTypes_dayRate'] * $item['packagesItems_quantity'];
    $package['editData'] = json_encode([
        "packages_id" => $package['packages_id'], "name" => $package['packages_name'], "description" => $package['packages_description'],
        "personal" => $package['users_userid'] !== null, "barcode" => $package['packages_barcode'],
        "items" => array_map(fn($item) => ["id" => $item['assetTypes_id'], "name" => $item['assetTypes_name'], "quantity" => $item['packagesItems_quantity']], $package['items']),
    ]);
}
unset($package);
$PAGEDATA['packages'] = $packages;

echo $TWIG->render('packages.twig', $PAGEDATA);
