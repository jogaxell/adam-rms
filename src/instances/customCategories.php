<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Categories", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_CATEGORIES:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$instance = $AUTH->data['instance']['instances_id'];
$DBLIB->where("(instances_id IS NULL OR instances_id = ?)", [$instance]);
$DBLIB->where("assetCategoriesGroups_deleted", 0);
$DBLIB->orderBy("assetCategoriesGroups_order", "ASC");
$DBLIB->orderBy("assetCategoriesGroups_name", "ASC");
$PAGEDATA['categoryGroups'] = $DBLIB->get("assetCategoriesGroups");

// used = asset types of any business, which is what stops a shared category being deleted
$categories = $DBLIB->rawQuery("SELECT c.*, COUNT(t.assetTypes_id) AS used FROM assetCategories c
    LEFT JOIN assetTypes t ON t.assetCategories_id = c.assetCategories_id AND t.assetTypes_deleted = 0
    WHERE (c.instances_id IS NULL OR c.instances_id = ?) AND c.assetCategories_deleted = 0
    GROUP BY c.assetCategories_id ORDER BY c.assetCategories_rank, c.assetCategories_name", [$instance]);
foreach ($PAGEDATA['categoryGroups'] as &$group) {
    $group['categories'] = array_values(array_filter($categories, fn($category) => $category['assetCategoriesGroups_id'] == $group['assetCategoriesGroups_id']));
}
unset($group);

echo $TWIG->render('instances/customCategories.twig', $PAGEDATA);
