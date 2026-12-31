<?php
require_once __DIR__ . '/common.php';

if (!$AUTH->instancePermissionCheck("INSPECTIONS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));
$PAGEDATA['pageConfig'] = ["TITLE" => "Inspection templates", "BREADCRUMB" => false];
$templates = Inspections::templates((int) $AUTH->data['instance']['instances_id']);

// What the editor starts from
$edit = [];
foreach ($templates as $template) {
    $edit[$template['inspectionTemplates_id']] = ["id" => (int) $template['inspectionTemplates_id'], "name" => $template['inspectionTemplates_name'], "description" => $template['inspectionTemplates_description'],
        "interval" => $template['inspectionTemplates_intervalMonths'], "effect" => $template['inspectionTemplates_dueEffect'],
        "checks" => array_map(fn($check) => ["label" => $check['inspectionChecks_label'], "kind" => $check['inspectionChecks_kind'], "choices" => $check['choices'], "allowNa" => (bool) $check['inspectionChecks_allowNa'], "unit" => $check['inspectionChecks_unit'],
            "min" => $check['inspectionChecks_min'] === null ? "" : rtrim(rtrim($check['inspectionChecks_min'], '0'), '.'), "max" => $check['inspectionChecks_max'] === null ? "" : rtrim(rtrim($check['inspectionChecks_max'], '0'), '.')], $template['checks']),
        "types" => array_map(fn($type) => ["id" => (int) $type['assetTypes_id'], "name" => $type['assetTypes_name']], $template['types'])];
}
$PAGEDATA['templates'] = $templates;
$PAGEDATA['editJson'] = json_encode((object) $edit, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
echo $TWIG->render('inspections/templates.twig', $PAGEDATA);
