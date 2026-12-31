<?php
require_once __DIR__ . '/common/headSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:CREATE")) die($TWIG->render('404.twig', $PAGEDATA));
$PAGEDATA['pageConfig'] = ["TITLE" => "Add Asset", "BREADCRUMB" => false];


$DBLIB->where(SharedLists::visible("manufacturers", (int) $AUTH->data['instance']['instances_id']));
$DBLIB->orderBy("manufacturers_name", "ASC");
$PAGEDATA['manufacturers'] = $DBLIB->get('manufacturers', null, ["manufacturers.manufacturers_id", "manufacturers.manufacturers_name"]);
// "Unknown/Generic" (1) is preselected, or the business's copy of it
$PAGEDATA['genericManufacturer'] = SharedLists::current("manufacturers", (int) $AUTH->data['instance']['instances_id'], [1])[0];

$DBLIB->orderBy("assetCategoriesGroups.assetCategoriesGroups_order", "ASC");
$DBLIB->orderBy("assetCategories.assetCategories_rank", "ASC");
SharedLists::categories((int) $AUTH->data['instance']['instances_id']);
$PAGEDATA['categories'] = $DBLIB->get('assetCategories');
// The inspections a new type can need
require_once __DIR__ . '/common/libs/Booking/Inspections.php';
$PAGEDATA['inspectionTemplates'] = Inspections::templates((int) $AUTH->data['instance']['instances_id']);

//Storage locations (the picker puts them in tree order)
$PAGEDATA['locations'] = [];
if ($AUTH->instancePermissionCheck("LOCATIONS:VIEW")) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("locations_archived", 0);
    $DBLIB->orderBy("locations_name", "ASC");
    $PAGEDATA['locations'] = $DBLIB->get("locations", null, ["locations_id", "locations_name", "locations_subOf", "locations_address"]);
}

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$assetCapacity = $DBLIB->getvalue("instances", "instances_assetLimit");
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assets_deleted", 0);
$assetUsed = $DBLIB->getValue("assets", "COUNT(assets_id)");
if ($assetCapacity > 0 and $assetUsed >= $assetCapacity) {
    $PAGEDATA['NOASSETCAPACITY'] = [
        "CAPACITY" => $assetCapacity,
        "USED" => $assetUsed
    ];
}

echo $TWIG->render('newAsset.twig', $PAGEDATA);
?>
