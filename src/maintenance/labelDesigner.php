<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Booking/LabelTemplates.php';

/* The layout of a label template */
if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:VIEW") or !$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:LABEL_TEMPLATES:EDIT")) die($TWIG->render('404.twig', $PAGEDATA));
$instance = $AUTH->data['instance'];
$template = is_numeric($_GET['id'] ?? null) ? LabelTemplates::one((int) $_GET['id'], (int) $instance['instances_id']) : null;
if (!$template) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => $template['name'], "BREADCRUMB" => false];
$PAGEDATA['breadcrumbs'] = [["Barcode scanner", "maintenance/barcode.php"], ["Labels", "maintenance/barcodeGenerator.php"], [$template['name']]];

// A real asset to show it with: the one being printed, or the newest
$sample = is_numeric($_GET['asset'] ?? null) ? (int) $_GET['asset'] : null;
if (!$sample) $sample = $DBLIB->rawQueryOne("SELECT assets_id FROM assets WHERE instances_id = ? AND assets_deleted = 0 AND (assets_endDate IS NULL OR assets_endDate >= CURRENT_TIMESTAMP()) AND assets_tag IS NOT NULL ORDER BY assets_id DESC LIMIT 1", [$instance['instances_id']])['assets_id'] ?? null;
$values = $sample ? LabelTemplates::values([$sample], LabelTemplates::CODES, false, $instance, (int) $AUTH->data['users_userid']) : [];
$PAGEDATA['LABEL'] = [
    "template" => $template, "canUpload" => LabelTemplates::noImages($instance) === null, "dpi" => LabelTemplates::DPI,
    "logo" => $instance['instances_logo'] ? ($bCMS->s3DataUri($instance['instances_logo']) ?: null) : null,
    "sample" => $values[0] ?? ["id" => null, "Code" => "LX-SPOT-004", "codes" => ["EAN_13" => "2000000000046", "EAN_8" => "20000042", "UPC_A" => "400000000046"], "Asset ID" => "LX-SPOT-004", "Asset type" => "Moving head spot 300 W", "Manufacturer" => "Example", "Category" => "Moving lights",
        "Storage location" => "Shelf 3", "Storage path" => "Warehouse › Shelf 3", "Weight" => "12.5 kg", "Length" => "5 m", "Field 1" => "5", "Business" => $instance['instances_name'], "colour" => "#ffc107", "ink" => "#000000"],
];
echo $TWIG->render('maintenance/labelDesigner.twig', $PAGEDATA);
