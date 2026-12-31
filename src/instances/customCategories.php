<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Categories", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_CATEGORIES:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$instance = (int) $AUTH->data['instance']['instances_id'];
$DBLIB->where(SharedLists::visible("assetCategoriesGroups", $instance));
$DBLIB->where("assetCategoriesGroups_deleted", 0);
$DBLIB->orderBy("assetCategoriesGroups_order", "ASC");
$DBLIB->orderBy("assetCategoriesGroups_name", "ASC");
$PAGEDATA['categoryGroups'] = $DBLIB->get("assetCategoriesGroups");

SharedLists::categories($instance);
$DBLIB->orderBy("assetCategories_rank", "ASC");
$DBLIB->orderBy("assetCategories_name", "ASC");
// The group column is the one the business sees the category in
$categories = $DBLIB->get("assetCategories", null, ["assetCategories.assetCategories_id", "assetCategories.assetCategories_name", "assetCategories.assetCategories_fontAwesome", "assetCategories.instances_id", "assetCategoriesGroups.assetCategoriesGroups_id"]);
foreach ($PAGEDATA['categoryGroups'] as &$group) {
    $group['categories'] = array_values(array_filter($categories, fn($category) => $category['assetCategoriesGroups_id'] == $group['assetCategoriesGroups_id']));
}
unset($group);

echo $TWIG->render('instances/customCategories.twig', $PAGEDATA);
