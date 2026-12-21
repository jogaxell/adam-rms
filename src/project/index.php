<?php
require_once __DIR__ . '/../common/headSecure.php';
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_GET['id'])) die($TWIG->render('404.twig', $PAGEDATA));
$PAGEDATA['USE_TWIG_404'] = true;
require_once __DIR__ . '/../api/projects/data.php'; //Where most of the data comes from
// With the Finance module off a job shows no money, whatever its type says
if (!$AUTH->data['instance']['modules']['finance']) $PAGEDATA['project']['projectsTypes_config_finance'] = 0;
// Suppliers to sub-hire from: clients with the supplier mark
$PAGEDATA['SUPPLIERS'] = $DBLIB->rawQuery("SELECT clients_id, clients_name FROM clients WHERE instances_id = ? AND clients_deleted = 0 AND clients_supplier = 1 ORDER BY clients_name", [$AUTH->data['instance']['instances_id']]);

if (($_GET['part'] ?? '') === 'material') { // The material list on its own, fetched again after each change to it
    if ($PAGEDATA['project']['projectsTypes_config_assets'] == 1) echo $TWIG->render('project/material/material.twig', $PAGEDATA);
    exit;
}

//AuditLog
$DBLIB->where("auditLog.auditLog_deleted", 0);
$DBLIB->where("auditLog.projects_id", $PAGEDATA['project']['projects_id']);
$DBLIB->where("auditLog.auditLog_actionTable", "projects"); //TODO show more in the log but for now only project stuff
$DBLIB->join("users", "auditLog.users_userid=users.users_userid", "LEFT");
$DBLIB->orderBy("auditLog.auditLog_timestamp", "DESC");
$DBLIB->orderBy("auditLog.auditLog_id", "DESC");
$PAGEDATA['project']['auditLog'] = $DBLIB->get("auditLog",null, ["auditLog.*", "users.users_name1", "users.users_name2", "users.users_email"]);

$PAGEDATA['pageConfig'] = ["TITLE" => $PAGEDATA["project"]['projects_name'], "BREADCRUMB" => false];

//Edit Options - Client List
// Vehicles to pick for a transport line on the Finance tab (fork): this business's, not archived
$PAGEDATA['VEHICLES'] = [];
if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE")) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("vehicles_deleted", 0);
    $DBLIB->where("vehicles_archived", 0);
    $DBLIB->orderBy("vehicles_name", "ASC");
    $PAGEDATA['VEHICLES'] = $DBLIB->get("vehicles", null, ["vehicles_id", "vehicles_name", "vehicles_licensePlate", "vehicles_pricePerKm", "vehicles_payloadKg"]);
}
// Resources (fork): this project's bookings, each with its own time, with any clash of the same person or vehicle
$PAGEDATA['RESOURCES'] = [];
if ($AUTH->instancePermissionCheck("PROJECTS:RESOURCES:VIEW")) {
    $DBLIB->where("projectsResources.projects_id", $PAGEDATA['project']['projects_id']);
    $DBLIB->where("projectsResources.projectsResources_deleted", 0);
    $DBLIB->join("resourceTypes", "projectsResources.resourceTypes_id=resourceTypes.resourceTypes_id", "LEFT");
    $DBLIB->join("crewRoles", "projectsResources.crewRoles_id=crewRoles.crewRoles_id", "LEFT");
    $DBLIB->join("vehicles", "projectsResources.vehicles_id=vehicles.vehicles_id", "LEFT");
    $DBLIB->join("locations", "projectsResources.locations_id=locations.locations_id", "LEFT");
    $DBLIB->orderBy("projectsResources.projectsResources_start", "ASC");
    $DBLIB->orderBy("projectsResources.projectsResources_id", "ASC");
    $PAGEDATA['RESOURCES'] = $DBLIB->get("projectsResources", null, ["projectsResources.*", "resourceTypes.resourceTypes_name", "resourceTypes.resourceTypes_kind", "resourceTypes.resourceTypes_icon", "resourceTypes.resourceTypes_colour", "crewRoles.crewRoles_name", "crewRoles.crewRoles_deleted", "vehicles.vehicles_name", "vehicles.vehicles_licensePlate", "locations.locations_name"]);
    // Crew (fork): who fills each booking, and what it costs
    $resourcePeople = $bCMS->resourcePeople(array_column($PAGEDATA['RESOURCES'], 'projectsResources_id'));
    foreach ($PAGEDATA['RESOURCES'] as $index => $resource) {
        $people = $resourcePeople[$resource['projectsResources_id']] ?? [];
        $PAGEDATA['RESOURCES'][$index]['people'] = $people;
        $PAGEDATA['RESOURCES'][$index]['days'] = projectFinance::resourceDays($resource['projectsResources_start'], $resource['projectsResources_end']);
        $PAGEDATA['RESOURCES'][$index]['price'] = projectFinance::crewResourcePrice($resource, $AUTH->data['instance']['instances_config_currency']);
        $PAGEDATA['RESOURCES'][$index]['conflicts'] = $resource['projectsResources_status'] === 'cancelled' ? [] : $bCMS->resourceConflicts($AUTH->data['instance']['instances_id'], array_column($people, 'key'), $resource['vehicles_id'], $resource['projectsResources_start'], $resource['projectsResources_end'], $resource['projectsResources_id']);
    }
    $PAGEDATA['CREWBOOKINGS'] = array_values(array_filter($PAGEDATA['RESOURCES'], fn($resource) => $resource['resourceTypes_kind'] === 'crew'));
    if ($AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT")) {
        $PAGEDATA['CREWROLES'] = $bCMS->crewRoles($AUTH->data['instance']['instances_id']);
        $PAGEDATA['CREWCANDIDATES'] = $bCMS->crewCandidates($AUTH->data['instance']['instances_id']); // Users and external crew, with their company
        $PAGEDATA['RESOURCETYPES'] = $bCMS->resourceTypes($AUTH->data['instance']['instances_id']);
        $DBLIB->where("vehicles.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("vehicles.vehicles_deleted", 0);
        $DBLIB->where("vehicles.vehicles_archived", 0);
        $DBLIB->join("crewRoles", "vehicles.crewRoles_id=crewRoles.crewRoles_id AND crewRoles.crewRoles_deleted=0", "LEFT"); // Its driver role (fork)
        $DBLIB->orderBy("vehicles.vehicles_name", "ASC");
        $PAGEDATA['RESOURCEVEHICLES'] = $DBLIB->get("vehicles", null, ["vehicles.vehicles_id", "vehicles.vehicles_name", "vehicles.vehicles_licensePlate", "crewRoles.crewRoles_name AS driverRole"]);
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("locations_deleted", 0);
        $DBLIB->where("(locations_archived IS NULL OR locations_archived = 0)");
        $DBLIB->orderBy("locations_name", "ASC");
        $PAGEDATA['RESOURCELOCATIONS'] = $DBLIB->get("locations", null, ["locations_id", "locations_name"]);
    }
}
if ($AUTH->instancePermissionCheck("PROJECTS:EDIT:CLIENT")) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $PAGEDATA['clients'] = $DBLIB->get("clients", null, ["clients_id", "clients_name", "clients_archived"]);
}

//Edit Options - Locations list
if ($AUTH->instancePermissionCheck("PROJECTS:EDIT:ADDRESS")) {
    $thisProjectLocationFound = false;
    $PAGEDATA['locations'] = [];
    $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("locations.locations_deleted", 0);
    $DBLIB->where("locations.locations_archived", 0);
    $DBLIB->where("(locations_subOf IS NULL)");
    $DBLIB->orderBy("locations.locations_isWarehouse", "ASC"); // Venues first - warehouses (with their shelves) at the end
    $DBLIB->orderBy("locations.locations_name", "ASC");
    $locations = $DBLIB->get('locations',null,["locations.*"]);
    function linkedLocations($locationId, $tier, $locationKey)
    {
        global $DBLIB, $PAGEDATA, $AUTH, $bCMS, $thisProjectLocationFound;
        $DBLIB->where("locations_subOf", $locationId);
        $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->orderBy("locations.locations_name", "ASC");
        $DBLIB->where("locations.locations_archived", 0);
        $DBLIB->where("locations.locations_deleted", 0);
        $locations = $DBLIB->get("locations", null, ["locations.*"]);
        $tier += 1;
        foreach ($locations as $location) {
            $location['tier'] = $tier;
            if ($location['locations_id'] == $PAGEDATA['project']['locations_id']) $thisProjectLocationFound = true;
            $PAGEDATA['locations'][$locationKey]['linkedToThis'][] = $location;
            linkedLocations($location['locations_id'], $tier, $locationKey);
        }
    }
    foreach ($locations as $index => $location) {
        if ($location['locations_id'] == $PAGEDATA['project']['locations_id']) $thisProjectLocationFound = true;
        $PAGEDATA['locations'][] = $location;
        $PAGEDATA['locations'][$index]['linkedToThis'] = [];
        linkedLocations($location['locations_id'], 0, $index);
    }

    if (!$thisProjectLocationFound) {
        // The current location is presumably archived as we can't find it
        $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("locations.locations_id", $PAGEDATA['project']['locations_id']);
        $DBLIB->where("locations.locations_deleted", 0);
        $thisProjectLocation = $DBLIB->getOne('locations');
        if ($thisProjectLocation) $PAGEDATA['locations'][] = $thisProjectLocation;
    }
}

//Crew Recruitment
if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES")) {
    $DBLIB->where("projectsVacantRoles.projectsVacantRoles_deleted",0);
    $DBLIB->where("projectsVacantRoles.projectsVacantRoles_open",1);
    $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_deadline IS NULL OR projectsVacantRoles.projectsVacantRoles_deadline >= '" . date("Y-m-d H:i:s") . "')");
    $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_slots > projectsVacantRoles.projectsVacantRoles_slotsFilled)");
    $DBLIB->where("projectsVacantRoles.projects_id", $PAGEDATA['project']['projects_id']);
    if ($AUTH->data['instance']["instancePositions_id"]) $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_visibleToGroups IS NULL OR (FIND_IN_SET(" . $AUTH->data['instance']["instancePositions_id"] . ", projectsVacantRoles.projectsVacantRoles_visibleToGroups) > 0))"); //If the user doesn't have a position - they're server admins
    $PAGEDATA['crewRecruitment'] = $DBLIB->get("projectsVacantRoles");
}

// What the warehouse still has to do for this job
require_once __DIR__ . '/../common/libs/Booking/Warehouse.php';
$PAGEDATA['ATTENTION'] = $PAGEDATA['project']['projectsTypes_config_assets'] == 1 ? Warehouse::attention((int) $PAGEDATA['project']['projects_id'], $PAGEDATA['project']['projects_dates_deliver_end']) : null;
$PAGEDATA['ATTENTION_SOON'] = ($PAGEDATA['project']['projects_dates_deliver_start'] and strtotime($PAGEDATA['project']['projects_dates_deliver_start']) < strtotime("+7 days")
    and (!$PAGEDATA['project']['projects_dates_deliver_end'] or strtotime($PAGEDATA['project']['projects_dates_deliver_end']) > time()));

/**
 * Variables for the board view (asset dispatch)
 */
$PAGEDATA['BOARDASSETS'] = [];
$PAGEDATA['BOARDSTATUSES'] = []; //A slimmer version of the above for loading into Javascript!
$otherOwners = $PAGEDATA['MATERIAL']->otherOwners();
$PAGEDATA['OTHEROWNERS'] = $otherOwners; // Businesses whose stock is on this job too: id => name
$unitsByOwner = [];
foreach ($PAGEDATA['MATERIAL']->units() as $unit) $unitsByOwner[$unit['instances_id']][] = $unit;
foreach ([$AUTH->data['instance']['instances_id'], ...array_keys($otherOwners)] as $owner) {
    $PAGEDATA['BOARDASSETS'][$owner] = buildAssetsAssignmentsBoard($owner, $unitsByOwner[$owner] ?? []);
    $PAGEDATA['BOARDSTATUSES'][$owner] = stripBoardAssets($PAGEDATA['BOARDASSETS'][$owner]);
}

// Locations for Location Dispatch modal "Other Location" dropdown (current instance)
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("locations_deleted", 0);
$DBLIB->where("locations_archived", 0);
$DBLIB->orderBy("locations_name", "ASC");
$PAGEDATA['locationDispatchLocations'] = $DBLIB->get("locations", null, ["locations_id", "locations_name"]);

// Locations for the Barcode Dispatch location picker: with their barcode (what a scan records) and in tree order,
// so sub-locations sit indented under their parent
$PAGEDATA['barcodeDispatchLocations'] = [];
if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS")) {
    $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("locations.locations_deleted", 0);
    $DBLIB->where("locations.locations_archived", 0);
    $DBLIB->where("locationsBarcodes.locationsBarcodes_deleted", 0);
    $DBLIB->join("locationsBarcodes", "locationsBarcodes.locations_id=locations.locations_id", "INNER");
    $DBLIB->orderBy("locations.locations_name", "ASC");
    $DBLIB->orderBy("locationsBarcodes.locationsBarcodes_id", "ASC");
    $barcodeDispatchLocations = [];
    foreach ($DBLIB->get("locations", null, ["locations.locations_id", "locations.locations_name", "locations.locations_subOf", "locationsBarcodes.locationsBarcodes_id"]) as $location) {
        if (!isset($barcodeDispatchLocations[$location['locations_id']])) $barcodeDispatchLocations[$location['locations_id']] = $location; // one barcode per location is enough
    }
    $locationsBySubOf = [];
    foreach ($barcodeDispatchLocations as $location) {
        // A sub-location whose parent is archived is listed at the top level rather than lost
        $parent = ($location['locations_subOf'] and isset($barcodeDispatchLocations[$location['locations_subOf']])) ? $location['locations_subOf'] : 0;
        $locationsBySubOf[$parent][] = $location;
    }
    $addBarcodeDispatchLocations = function ($subOf, $tier) use (&$addBarcodeDispatchLocations, &$locationsBySubOf, &$PAGEDATA) {
        foreach ($locationsBySubOf[$subOf] ?? [] as $location) {
            $location['label'] = str_repeat("\u{00A0}\u{00A0}\u{00A0}", $tier) . ($tier > 0 ? "↳ " : "") . $location['locations_name'];
            $PAGEDATA['barcodeDispatchLocations'][] = $location;
            $addBarcodeDispatchLocations($location['locations_id'], $tier + 1);
        }
    };
    $addBarcodeDispatchLocations(0, 0);
}

// Locations for each sub-instance present in this project
$PAGEDATA['locationDispatchSubLocations'] = [];
foreach ($otherOwners as $subInstanceId => $name) {
    $DBLIB->where("instances_id", $subInstanceId);
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("locations_archived", 0);
    $DBLIB->orderBy("locations_name", "ASC");
    $PAGEDATA['locationDispatchSubLocations'][$subInstanceId] = $DBLIB->get("locations", null, ["locations_id", "locations_name"]);
}

//Edit Options - Project Statuses list
if ($AUTH->instancePermissionCheck("PROJECTS:EDIT:STATUS")) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsStatuses_deleted", 0);
    $DBLIB->orderBy("projectsStatuses_rank", "ASC");
    $PAGEDATA['POSSIBLEPROJECTSTATUSES'] = $DBLIB->get("projectsStatuses", null, ["projectsStatuses_id", "projectsStatuses_name", "projectsStatuses_description", "projectsStatuses_stockEffect"]);
}

//Edit options - Potential project types for changing project type
$DBLIB->where("projectsTypes_deleted", 0);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->orderBy("projectsTypes_name", "ASC");
$PAGEDATA['potentialProjectTypes'] = $DBLIB->get("projectsTypes");

//Edit options - Potential project managers for changing manager
$DBLIB->orderBy("users.users_name1", "ASC");
$DBLIB->orderBy("users.users_name2", "ASC");
$DBLIB->orderBy("users.users_created", "ASC");
$DBLIB->where("users_deleted", 0);
$DBLIB->join("userInstances", "users.users_userid=userInstances.users_userid", "LEFT");
$DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "LEFT");
$DBLIB->where("instances_id",  $AUTH->data['instance']['instances_id']);
$DBLIB->where("userInstances.userInstances_deleted",  0);
$DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
$PAGEDATA['potentialProjectManagers'] = $DBLIB->get('users', null, ["users.users_name1", "users.users_name2", "users.users_userid"]);


//Edit Options - can create sub projects?
$PAGEDATA['canCreateSubProjects'] = $bCMS->instanceHasProjectCapacity($AUTH->data['instance']['instances_id']);

$PAGEDATA['DOCUMENTDEFAULTS'] = $bCMS->projectDocumentDefaults($AUTH->data['instance']); //Ticks preselected in the invoice/quote/delivery note dialog

echo $TWIG->render(isset($_GET['list']) && $PAGEDATA['project']['projectsTypes_config_assets'] == 1 ? 'project/project_assetsPage.twig' : 'project/project_index.twig', $PAGEDATA);
?>
