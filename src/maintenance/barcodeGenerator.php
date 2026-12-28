<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Booking/LabelTemplates.php';

/* Labels: choose assets and a template, get a PDF */
if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Labels", "BREADCRUMB" => false];
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$numbers = fn($value) => array_values(array_filter(is_array($value) ? $value : explode(",", (string) $value), 'is_numeric'));

// The assets to start with: some, or all of a type, category or manufacturer, or all
$chosen = [];
$where = function () use ($DBLIB, $instanceId) {
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
    $DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", $instanceId), "LEFT");
    $DBLIB->where("assets.assets_deleted", 0);
    $DBLIB->where("assets.instances_id", $instanceId);
    $DBLIB->where("(assets.assets_endDate IS NULL OR assets.assets_endDate >= CURRENT_TIMESTAMP())");
};
$filters = [];
if (isset($_GET['all'])) $filters[] = null;
else {
    if (isset($_GET['category'])) $filters[] = ["assetTypes.assetCategories_id", SharedLists::expand("assetCategories", $instanceId, $numbers($_GET['category']))];
    if (isset($_GET['manufacturer'])) $filters[] = ["assetTypes.manufacturers_id", SharedLists::expand("manufacturers", $instanceId, $numbers($_GET['manufacturer']))];
    if (isset($_GET['type'])) $filters[] = ["assetTypes.assetTypes_id", $numbers($_GET['type'])];
    foreach (["id", "ids"] as $key) if (isset($_GET[$key])) $filters[] = ["assets.assets_id", $numbers($_GET[$key])];
}
foreach ($filters as $filter) {
    if ($filter and !$filter[1]) continue;
    $where();
    if ($filter) $DBLIB->where($filter[0], $filter[1], "IN");
    foreach ($DBLIB->get("assets", null, ["assets.assets_id", "assetTypes.assetTypes_name", "assets.assets_tag", "manufacturers.manufacturers_name"]) as $asset) $chosen[$asset['assets_id']] = $asset;
}
uasort($chosen, fn($a, $b) => strnatcasecmp((string) $a['assets_tag'], (string) $b['assets_tag'])); // LX-9 before LX-10
$PAGEDATA['preFetch'] = $chosen;
$PAGEDATA['LABELS'] = [
    "templates" => LabelTemplates::all($instanceId),
    "layouts" => LabelTemplates::LAYOUTS, "rolls" => LabelTemplates::ROLLS, "sheets" => array_column(LabelTemplates::SHEETS, 0),
    "canEdit" => $AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:EDIT:ASSOCIATE_UNNASOCIATED_BARCODES_WITH_ASSETS"),
    "logo" => $AUTH->data['instance']['instances_logo'] ? ($bCMS->s3DataUri($AUTH->data['instance']['instances_logo']) ?: null) : null,
];
echo $TWIG->render('maintenance/barcodeGenerator.twig', $PAGEDATA);
