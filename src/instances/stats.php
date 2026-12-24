<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/bCMS/dashboard.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Business Stats", "BREADCRUMB" => true];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_STATS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['WIDGETS'] = new statsWidgets((new Dashboard($AUTH))->removedWidgets(),true);

echo $TWIG->render('instances/instances_stats.twig', $PAGEDATA);
?>
