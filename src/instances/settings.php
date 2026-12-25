<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/bCMS/jobNumbers.php';
require_once __DIR__ . '/../common/libs/Booking/JobMaterialEditor.php';
require_once __DIR__ . '/../common/libs/Booking/Crewmail.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Business Basic Settings", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['PROJECTSSORT'] = ["current" => $bCMS->projectsSortKey($AUTH->data['instance']), "options" => $bCMS->projectsSorts()];

$PAGEDATA['JOBNUMBERS'] = ["resets" => JobNumbers::RESETS, "subJobs" => JobNumbers::SUBJOBS, "presets" => JobNumbers::PRESETS, "next" => JobNumbers::counter($AUTH->data['instance']['instances_id'], $AUTH->data['instance']['instances_jobNumberReset'])];

$PAGEDATA['DEFAULTSECTIONS'] = JobMaterialEditor::defaultSections($AUTH->data['instance']);
$PAGEDATA['DEFAULTPERIODS'] = Crewmail::defaultPeriods($AUTH->data['instance']);

echo $TWIG->render('instances/instances_settings.twig', $PAGEDATA);
?>
