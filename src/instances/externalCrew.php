<?php
require_once __DIR__ . '/../common/headSecure.php';

/*
 * External crew (fork): the business's people without an account - freelancers, hired-in crew - with their company
 * and contact details, who can be assigned to crew bookings like its users.
 */
$PAGEDATA['pageConfig'] = ["TITLE" => "External Crew", "BREADCRUMB" => false];
if (!$AUTH->instancePermissionCheck("BUSINESS:EXTERNAL_CREW:EDIT")) die($TWIG->render('404.twig', $PAGEDATA));

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("crewExternal_deleted", 0);
$DBLIB->orderBy("crewExternal_name1", "ASC");
$DBLIB->orderBy("crewExternal_name2", "ASC");
$PAGEDATA['people'] = $DBLIB->get("crewExternal");
foreach ($PAGEDATA['people'] as $index => $person) {
    $DBLIB->where("projectsResourcesPeople.crewExternal_id", $person['crewExternal_id']);
    $DBLIB->where("projectsResources.projectsResources_deleted", 0);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->join("projectsResources", "projectsResourcesPeople.projectsResources_id=projectsResources.projectsResources_id", "LEFT");
    $DBLIB->join("projects", "projectsResources.projects_id=projects.projects_id", "LEFT");
    $PAGEDATA['people'][$index]['uses'] = (int) $DBLIB->getValue("projectsResourcesPeople", "COUNT(*)");
}

echo $TWIG->render('instances/externalCrew.twig', $PAGEDATA);
