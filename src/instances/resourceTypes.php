<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/bCMS/projectFinance.php';

/*
 * Resource types (fork): the presets a project's resources are booked from - crew, vehicles, appointments,
 * delivery slots, or whatever else the business adds.
 */
$PAGEDATA['pageConfig'] = ["TITLE" => "Resource Types", "BREADCRUMB" => false];
if (!$AUTH->instancePermissionCheck("BUSINESS:RESOURCE_TYPES:EDIT")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['types'] = $bCMS->resourceTypes($AUTH->data['instance']['instances_id']);
foreach ($PAGEDATA['types'] as $index => $type) {
    $DBLIB->where("projectsResources.resourceTypes_id", $type['resourceTypes_id']);
    $DBLIB->where("projectsResources.projectsResources_deleted", 0);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->join("projects", "projectsResources.projects_id=projects.projects_id", "LEFT");
    $PAGEDATA['types'][$index]['uses'] = (int) $DBLIB->getValue("projectsResources", "COUNT(*)");
}
$PAGEDATA['kinds'] = bCMS::RESOURCE_KINDS;
$PAGEDATA['priceMethods'] = projectFinance::PRICE_METHODS;
$PAGEDATA['kindHelp'] = bCMS::RESOURCE_KIND_HELP;
$PAGEDATA['icons'] = ["fas fa-user", "fas fa-users", "fas fa-user-tie", "fas fa-hard-hat", "fas fa-truck", "fas fa-shuttle-van", "fas fa-car", "fas fa-trailer", "fas fa-dolly", "fas fa-truck-loading", "fas fa-box", "far fa-calendar-check", "fas fa-handshake", "fas fa-clipboard-check", "fas fa-tools", "fas fa-bolt", "fas fa-volume-up", "fas fa-lightbulb", "fas fa-video", "fas fa-utensils", "fas fa-bed", "fas fa-key", "fas fa-map-marker-alt", "fas fa-circle"];

echo $TWIG->render('instances/resourceTypes.twig', $PAGEDATA);
