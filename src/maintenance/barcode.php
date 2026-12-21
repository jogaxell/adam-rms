<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Booking/Warehouse.php';

if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Barcode Scanner", "BREADCRUMB" => false];
if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN")) $PAGEDATA['checkInStatuses'] = Warehouse::statuses((int) $AUTH->data['instance']['instances_id']);

echo $TWIG->render('maintenance/barcode.twig', $PAGEDATA);
