<?php
require_once __DIR__ . '/common/headSecure.php';

// Asset types of this business (and shared ones it has assets of), with how many assets each has - so types
// nobody uses any more can be found and deleted (#821). A type with no assets has no page of its own and
// never shows in the asset search, so this is the only place it can be seen outside the New Asset picker.
if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_TYPES:EDIT")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Asset Types", "BREADCRUMB" => false];
$instanceId = $AUTH->data['instance']['instances_id'];

$DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", (int) $AUTH->data['instance']['instances_id']), "LEFT");
$DBLIB->join("assetCategories", SharedLists::on("assetCategories", "assetTypes.assetCategories_id", (int) $AUTH->data['instance']['instances_id']), "LEFT");
$DBLIB->where("assetTypes.assetTypes_deleted", 0);
$DBLIB->where("(assetTypes.instances_id = ? OR (assetTypes.instances_id IS NULL AND EXISTS (SELECT 1 FROM assets a WHERE a.assetTypes_id = assetTypes.assetTypes_id AND a.instances_id = ? AND a.assets_deleted = 0)))", [$instanceId, $instanceId]);
$DBLIB->orderBy("assetCategories.assetCategories_name", "ASC");
$DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
$types = $DBLIB->get("assetTypes", null, [
    "assetTypes.assetTypes_id", "assetTypes.assetTypes_name", "assetTypes.instances_id AS typeInstances_id",
    "manufacturers.manufacturers_id", "manufacturers.manufacturers_name",
    "assetCategories.assetCategories_name", "assetCategories.assetCategories_fontAwesome",
]);
// How many (not deleted) assets each type has, here and in all businesses - a type can only be deleted when nobody has any
$counts = [];
if (count($types) > 0) {
    $DBLIB->where("assets.assets_deleted", 0);
    $DBLIB->where("assets.assetTypes_id", array_column($types, "assetTypes_id"), "IN");
    $DBLIB->groupBy("assets.assetTypes_id, assets.instances_id");
    foreach ($DBLIB->get("assets", null, ["assets.assetTypes_id", "assets.instances_id", "COUNT(*) AS total"]) as $row) {
        $counts[$row['assetTypes_id']]['here'] = ($counts[$row['assetTypes_id']]['here'] ?? 0) + ($row['instances_id'] == $instanceId ? $row['total'] : 0);
        $counts[$row['assetTypes_id']]['all'] = ($counts[$row['assetTypes_id']]['all'] ?? 0) + $row['total'];
    }
}
foreach ($types as &$type) {
    $type['assetCount'] = $counts[$type['assetTypes_id']]['here'] ?? 0;
    $type['assetCountAllBusinesses'] = $counts[$type['assetTypes_id']]['all'] ?? 0;
}
unset($type);
$PAGEDATA['types'] = $types;
$PAGEDATA['unusedCount'] = count(array_filter($types, function ($type) { return $type['assetCountAllBusinesses'] == 0; }));
$PAGEDATA['showUnusedOnly'] = (isset($_GET['unused']) and $_GET['unused'] == 1);

echo $TWIG->render('assetTypes.twig', $PAGEDATA);
