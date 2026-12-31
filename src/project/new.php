<?php
require_once __DIR__ . '/../common/headSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:CREATE")) die($TWIG->render('404.twig', $PAGEDATA));
$PAGEDATA['pageConfig'] = ["TITLE" => "New Project", "BREADCRUMB" => false];

$PAGEDATA['NOCAPACITY'] = $bCMS->instanceHasProjectCapacity($AUTH->data['instance']['instances_id']) ? false : $bCMS->instanceLimitReachedMessage($AUTH->data['instance']['instances_id'], "project");

//Potential project types
$DBLIB->where("projectsTypes_deleted", 0);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->orderBy("projectsTypes_name", "ASC");
$PAGEDATA['potentialProjectTypes'] = $DBLIB->get("projectsTypes");

//Potential project managers for new project
$DBLIB->orderBy("users.users_name1", "ASC");
$DBLIB->orderBy("users.users_name2", "ASC");
$DBLIB->orderBy("users.users_created", "ASC");
$DBLIB->where("users_deleted", 0);
$DBLIB->join("userInstances", "users.users_userid=userInstances.users_userid", "LEFT");
$DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "LEFT");
$DBLIB->where("instances_id",  $AUTH->data['instance']['instances_id']);
$DBLIB->where("userInstances.userInstances_deleted",  0);
$DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
$PAGEDATA['potentialProjectManagers'] = $DBLIB->get('users', null, ["users.users_name1", "users.users_name2", "users.users_userid", "userInstances.userInstances_label", "instancePositions.instancePositions_displayName"]);

// Clients and venues to pick from - new ones can be made on the spot (#715)
if ($AUTH->instancePermissionCheck("PROJECTS:EDIT:CLIENT")) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("clients_deleted", 0);
    $DBLIB->where("clients_archived", 0);
    $DBLIB->orderBy("clients_name", "ASC");
    $PAGEDATA['clients'] = $DBLIB->get("clients", null, ["clients_id", "clients_name", "clients_email", "clients_phone", "clients_archived"]);
}
if ($AUTH->instancePermissionCheck("PROJECTS:EDIT:ADDRESS")) {
    $DBLIB->join("locations parentLocation", "locations.locations_subOf=parentLocation.locations_id", "LEFT");
    $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("locations.locations_deleted", 0);
    $DBLIB->where("locations.locations_archived", 0);
    $DBLIB->orderBy("locations.locations_isWarehouse", "ASC"); // Venues first, warehouses last
    $DBLIB->orderBy("locations.locations_name", "ASC");
    $PAGEDATA['locations'] = $DBLIB->get("locations", null, ["locations.locations_id", "locations.locations_name", "locations.locations_subOf", "locations.locations_address", "parentLocation.locations_name AS parentLocation_name"]);
}

echo $TWIG->render('project/project_new.twig', $PAGEDATA);
