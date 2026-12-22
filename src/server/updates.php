<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Backup/Backups.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Updates", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) die($TWIG->render('404.twig', $PAGEDATA));

// The releases are asked for by the page itself (api/server/updates.php), so a slow GitHub doesn't hold it up
$PAGEDATA['version'] = Backups::version();

echo $TWIG->render('server/updates.twig', $PAGEDATA);
