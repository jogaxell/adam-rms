<?php
require_once __DIR__ . '/common.php';

if (!$AUTH->instancePermissionCheck("INSPECTIONS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));
$PAGEDATA['pageConfig'] = ["TITLE" => "Inspections", "BREADCRUMB" => false];
$instanceId = (int) $AUTH->data['instance']['instances_id'];

// Every unit whose type has a template, one row for each template
$rows = $DBLIB->rawQuery("SELECT assets.assets_id, assets.assets_tag, assets.assetTypes_id, assetTypes.assetTypes_name, inspectionTemplatesTypes.inspectionTemplates_id
    FROM assets INNER JOIN assetTypes ON assetTypes.assetTypes_id = assets.assetTypes_id
    INNER JOIN inspectionTemplatesTypes ON inspectionTemplatesTypes.assetTypes_id = assets.assetTypes_id
    INNER JOIN inspectionTemplates ON inspectionTemplates.inspectionTemplates_id = inspectionTemplatesTypes.inspectionTemplates_id AND inspectionTemplates.instances_id = assets.instances_id AND inspectionTemplates_deleted = 0
    WHERE assets.instances_id = ? AND assets.assets_deleted = 0 ORDER BY assets.assets_tag LIMIT 3001", [$instanceId]);
$PAGEDATA['capped'] = count($rows) > 3000;
$rows = array_slice($rows, 0, 3000);
$status = Inspections::status(array_column($rows, 'assets_id'));

$testers = [];
foreach ($status as $templates) foreach ($templates as $template) if ($template['last']) $testers[] = (int) $template['last']['inspectionRecords_id'];
$names = [];
if ($testers) {
    foreach ($DBLIB->rawQuery("SELECT inspectionRecords_id, users_name1, users_name2 FROM inspectionRecords LEFT JOIN users ON users.users_userid = inspectionRecords.users_userid WHERE inspectionRecords_id IN (" . implode(",", $testers) . ")") as $tester) {
        $names[$tester['inspectionRecords_id']] = trim($tester['users_name1'] . " " . $tester['users_name2']);
    }
}

$soon = strtotime("+30 days");
$units = [];
$counts = ["overdue" => 0, "soon" => 0, "failed" => 0, "all" => 0];
foreach ($rows as $row) {
    $state = $status[$row['assets_id']][$row['inspectionTemplates_id']] ?? null;
    if (!$state) continue;
    $unit = $row + ["template" => $state['name'], "last" => $state['last'], "tester" => $state['last'] ? ($names[$state['last']['inspectionRecords_id']] ?? "") : null,
        "nextDue" => $state['nextDue'], "interval" => $state['interval'], "failed" => $state['failed'], "overdue" => $state['overdue']];
    $unit['soon'] = !$state['overdue'] && $state['nextDue'] !== null && strtotime($state['nextDue']) <= $soon;
    foreach (["overdue", "soon", "failed"] as $key) if ($unit[$key]) $counts[$key]++;
    $counts['all']++;
    $units[] = $unit;
}
// Most pressing first: the earliest due date, then units without one
usort($units, fn($a, $b) => ($a['nextDue'] === null) <=> ($b['nextDue'] === null) ?: strcmp((string) $a['nextDue'], (string) $b['nextDue']));
$PAGEDATA['units'] = $units;
$PAGEDATA['counts'] = $counts;
$PAGEDATA['templates'] = array_map(fn($template) => ["id" => $template['inspectionTemplates_id'], "name" => $template['inspectionTemplates_name']], Inspections::templates($instanceId));

echo $TWIG->render('inspections/index.twig', $PAGEDATA);
