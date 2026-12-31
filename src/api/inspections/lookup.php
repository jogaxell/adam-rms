<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../common/libs/Booking/Warehouse.php';

/* Finds a unit of this business by barcode or tag, with where it stands for each template of its type */
if (!$AUTH->instancePermissionCheck("INSPECTIONS:VIEW")) die("404");
$asset = Warehouse::asset((string) ($_POST['text'] ?? ''), [(int) $AUTH->data['instance']['instances_id']]);
if (!$asset) inspectionFail("Unknown code");
$status = Inspections::status([(int) $asset['assets_id']])[$asset['assets_id']] ?? [];
finish(true, null, ["assets_id" => (int) $asset['assets_id'], "assets_tag" => $bCMS->sanitizeString($asset['assets_tag']), "assetTypes_name" => $bCMS->sanitizeString($asset['assetTypes_name']),
    "templates" => array_values(array_map(fn($template) => ["inspectionTemplates_id" => $template['inspectionTemplates_id'], "name" => $bCMS->sanitizeString($template['name']),
        "nextDue" => $template['nextDue'], "overdue" => $template['overdue'], "failed" => $template['failed']], $status))]);
