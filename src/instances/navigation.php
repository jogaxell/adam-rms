<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Business settings", "BREADCRUMB" => false];
echo $TWIG->render('instances/instances_navigation.twig', $PAGEDATA);
