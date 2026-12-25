<?php
require_once __DIR__ . '/../../common/headSecure.php';
require_once __DIR__ . '/../../common/libs/ServerSettings.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Analytics", "BREADCRUMB" => false];
if (!$AUTH->serverPermissionCheck("VIEW-ANALYTICS") and !$AUTH->serverPermissionCheck("CONFIG:SET")) die($TWIG->render('404.twig', $PAGEDATA));

// What is recorded, and for how long (v2), for whoever may change the server's settings
if ($AUTH->serverPermissionCheck("CONFIG:SET")) $PAGEDATA['SETTINGSFORM'] = ServerSettings::form($CONFIGCLASS, "analytics", $CONFIG['ROOTURL'], "server/analytics/");
if (!$AUTH->serverPermissionCheck("VIEW-ANALYTICS")) die($TWIG->render('server/analytics/analytics_index.twig', $PAGEDATA));

$bCMS->pruneAnalyticsEvents(); // Clear out a batch of events older than the retention period (this also happens now and then on ordinary requests)

$PAGEDATA['analyticsEventsCount'] = $DBLIB->getValue ("analyticsEvents", "count(analyticsEvents_id)");

echo $TWIG->render('server/analytics/analytics_index.twig', $PAGEDATA);
?>




