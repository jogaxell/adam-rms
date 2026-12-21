<?php
require_once __DIR__ . '/common.php';

if (!$AUTH->instancePermissionCheck("INSPECTIONS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));
$PAGEDATA['pageConfig'] = ["TITLE" => "Inspection record", "BREADCRUMB" => false];
$record = Inspections::get((int) ($_GET['id'] ?? 0), (int) $AUTH->data['instance']['instances_id']);
if (!$record) die($TWIG->render('404.twig', $PAGEDATA));

// What the PDF is made from
if (isset($_GET['json'])) {
    header("Content-Type: application/json");
    die(json_encode(inspectionRecordData($record)));
}

$PAGEDATA['record'] = $record;
$PAGEDATA['tester'] = trim($record['users_name1'] . " " . $record['users_name2']);
$PAGEDATA['filesOn'] = ($CONFIG['FILES_ENABLED'] == "Enabled" and $AUTH->data['instance']['instances_storageEnabled'] == 1);
$PAGEDATA['files'] = $PAGEDATA['filesOn'] ? array_merge($bCMS->s3List(26, $record['inspectionRecords_id']), $bCMS->s3List(25, $record['inspectionRecords_id'])) : [];
echo $TWIG->render('inspections/record.twig', $PAGEDATA);
