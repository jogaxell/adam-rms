<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Modules", "BREADCRUMB" => false];
if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['modules'] = Modules::MODULES;
echo $TWIG->render('instances/modules.twig', $PAGEDATA);
