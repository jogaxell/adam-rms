<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Backup/Backups.php';
require_once __DIR__ . '/../common/libs/ServerSettings.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Backups", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['SETTINGSFORM'] = ServerSettings::form($CONFIGCLASS, "backups", $CONFIG['ROOTURL'], "server/backups.php");

$hours = (int) $CONFIGCLASS->get('BACKUPS_INTERVAL_HOURS');
$PAGEDATA['intervalHours'] = $hours;
$PAGEDATA['keep'] = (int) $CONFIGCLASS->get('BACKUPS_KEEP');
$PAGEDATA['reasons'] = Backups::REASONS;
$PAGEDATA['backups'] = [];
try {
    $PAGEDATA['storage'] = FileStorage::configured()->name();
    $PAGEDATA['backups'] = Backups::list();
    $PAGEDATA['overdue'] = $hours > 0 && ($PAGEDATA['backups'][0]['made'] ?? 0) < time() - 2 * 3600 * $hours;
} catch (Throwable $e) {
    $PAGEDATA['storageError'] = $e->getMessage();
}

echo $TWIG->render('server/backups.twig', $PAGEDATA);
