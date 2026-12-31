<?php
require_once __DIR__ . '/../common/headSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:IMPORT")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Import Assets", "BREADCRUMB" => false];

$DBLIB->orderBy("assetCategories.assetCategories_rank", "ASC");
SharedLists::categories((int) $AUTH->data['instance']['instances_id']);
$PAGEDATA['categories'] = $DBLIB->get('assetCategories', null, ["assetCategoriesGroups.assetCategoriesGroups_name", "assetCategories.assetCategories_name", "assetCategories.assetCategories_id"]);

echo $TWIG->render('instances/instances_importAssets.twig', $PAGEDATA);
