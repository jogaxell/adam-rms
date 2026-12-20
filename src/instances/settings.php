<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Business Basic Settings", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['PROJECTSSORT'] = ["current" => $bCMS->projectsSortKey($AUTH->data['instance']), "options" => $bCMS->projectsSorts()];


echo $TWIG->render('instances/instances_settings.twig', $PAGEDATA);
?>
