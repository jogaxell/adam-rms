<?php
require_once __DIR__ . '/../common/headSecure.php';

/*
 * Crew roles (fork): the roles crew is booked in on a project, each with its day rate.
 */
$PAGEDATA['pageConfig'] = ["TITLE" => "Crew Roles", "BREADCRUMB" => false];
if (!$AUTH->instancePermissionCheck("BUSINESS:CREW_ROLES:EDIT")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['roles'] = $bCMS->crewRoles($AUTH->data['instance']['instances_id']);
foreach ($PAGEDATA['roles'] as $index => $role) {
    $DBLIB->where("projectsResources.crewRoles_id", $role['crewRoles_id']);
    $DBLIB->where("projectsResources.projectsResources_deleted", 0);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->join("projects", "projectsResources.projects_id=projects.projects_id", "LEFT");
    $PAGEDATA['roles'][$index]['uses'] = (int) $DBLIB->getValue("projectsResources", "COUNT(*)");
}

echo $TWIG->render('instances/crewRoles.twig', $PAGEDATA);
