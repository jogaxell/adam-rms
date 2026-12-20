<?php
require_once __DIR__ . '/../../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Business Asset Status Settings", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$DBLIB->orderBy("assetsAssignmentsStatus_order", "ASC");
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$PAGEDATA['STATUSES'] = $DBLIB->get("assetsAssignmentsStatus");
$PAGEDATA['STEPS'] = ["" => "Not decided", "pick" => "To pick", "prepared" => "Prepared", "out" => "Out", "back" => "Back"];

echo $TWIG->render('instances/configuration/instances_configuration_asset_status.twig', $PAGEDATA);
?>
