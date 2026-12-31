<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Backup/Backups.php';
require_once __DIR__ . '/../common/libs/ServerSettings.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Updates", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) die($TWIG->render('404.twig', $PAGEDATA));

// The releases are asked for by the page itself (api/server/updates.php), so a slow GitHub doesn't hold it up
$PAGEDATA['version'] = Backups::version();

$PAGEDATA['SETTINGSFORM'] = ServerSettings::form($CONFIGCLASS, "updates", $CONFIG['ROOTURL'], "server/updates.php");

echo $TWIG->render('server/updates.twig', $PAGEDATA);
