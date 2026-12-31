<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Booking/Warehouse.php';

if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Barcode Scanner", "BREADCRUMB" => false];
if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN")) $PAGEDATA['checkInStatuses'] = Warehouse::statuses((int) $AUTH->data['instance']['instances_id']);

// Check out: the statuses to set. Its jobs are fetched by the page (api/warehouse/jobs.php)
if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS")) {
    $statuses = Warehouse::statuses((int) $AUTH->data['instance']['instances_id'])['all'];
    $PAGEDATA['checkOut'] = ["statuses" => array_values(array_filter($statuses, fn($status) => $status['assetsAssignmentsStatus_step'] !== 'back'))];
}

echo $TWIG->render('maintenance/barcode.twig', $PAGEDATA);
