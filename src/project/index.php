<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/bCMS/comments.php';
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_GET['id'])) die($TWIG->render('404.twig', $PAGEDATA));
$PAGEDATA['USE_TWIG_404'] = true;
require_once __DIR__ . '/../api/projects/data.php'; //Where most of the data comes from
// With the Finance module off a job shows no money, whatever its type says
if (!$AUTH->data['instance']['modules']['finance']) $PAGEDATA['project']['projectsTypes_config_finance'] = 0;
// Suppliers to sub-hire from: clients with the supplier mark
$PAGEDATA['SUPPLIERS'] = $DBLIB->rawQuery("SELECT clients_id, clients_name, clients_email FROM clients WHERE instances_id = ? AND clients_deleted = 0 AND clients_supplier = 1 ORDER BY clients_name", [$AUTH->data['instance']['instances_id']]);

// What the warehouse still has to do for this job
require_once __DIR__ . '/../common/libs/Booking/Warehouse.php';
$PAGEDATA['ATTENTION'] = $PAGEDATA['project']['projectsTypes_config_assets'] == 1 ? Warehouse::attention((int) $PAGEDATA['project']['projects_id'], $PAGEDATA['project']['projects_dates_deliver_end']) : null;
$PAGEDATA['ATTENTION_SOON'] = ($PAGEDATA['project']['projects_dates_deliver_start'] and strtotime($PAGEDATA['project']['projects_dates_deliver_start']) < strtotime("+7 days")
    and (!$PAGEDATA['project']['projects_dates_deliver_end'] or strtotime($PAGEDATA['project']['projects_dates_deliver_end']) > time()));

if (($_GET['part'] ?? '') === 'material') { // The material list on its own, fetched again after each change to it
    $PAGEDATA['MATERIAL_PART'] = true;
    if ($PAGEDATA['project']['projectsTypes_config_assets'] == 1) echo $TWIG->render('project/material/material.twig', $PAGEDATA);
    exit;
}

// Asset Dispatch: the lines with where their units are in the warehouse
$PAGEDATA['OTHEROWNERS'] = $PAGEDATA['MATERIAL']->otherOwners(); // Businesses whose stock is on this job too: id => name
$PAGEDATA['DISPATCH'] = null;
if ($PAGEDATA['project']['projectsTypes_config_assets'] == 1) {
    require_once __DIR__ . '/../common/libs/Booking/DispatchList.php';
    $PAGEDATA['DISPATCH'] = DispatchList::build($PAGEDATA['MATERIAL'], $PAGEDATA['project'], $PAGEDATA['ATTENTION'], $AUTH->data['instance']['modules']);
}
if (($_GET['part'] ?? '') === 'dispatch') { // Fetched again after each scan or change
    if ($PAGEDATA['DISPATCH']) echo $TWIG->render('project/dispatch/list.twig', $PAGEDATA);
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
$PAGEDATA['commentsEdited'] = Comments::edited(Comments::PROJECT_HISTORY, array_column(array_filter($PAGEDATA['project']['auditLog'], fn($event) => $event['auditLog_actionType'] === "QUICKCOMMENT"), 'auditLog_id'));
$PAGEDATA['canDeleteComments'] = $AUTH->instancePermissionCheck(Comments::MANAGE_PROJECT);

require_once __DIR__ . '/../common/libs/bCMS/projectStatusHistory.php';
$PAGEDATA['STATUSHISTORY'] = array_reverse(ProjectStatusHistory::changes([$PAGEDATA['project']['projects_id']], (int) $AUTH->data['instance']['instances_id'])); // Newest first

$PAGEDATA['pageConfig'] = ["TITLE" => $PAGEDATA["project"]['projects_name'], "BREADCRUMB" => false];

//Edit Options - Client List
// Vehicles to pick for a transport line on the Finance tab (fork): this business's, not archived
$PAGEDATA['VEHICLES'] = [];
if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE") and $AUTH->data['instance']['modules']['vehicles']) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("vehicles_deleted", 0);
    $DBLIB->where("vehicles_archived", 0);
    $DBLIB->orderBy("vehicles_name", "ASC");
    $PAGEDATA['VEHICLES'] = $DBLIB->get("vehicles", null, ["vehicles_id", "vehicles_name", "vehicles_licensePlate", "vehicles_pricePerKm", "vehicles_payloadKg"]);
}
// Resources (fork): this project's bookings, each with its own time, with any clash of the same person or vehicle
$PAGEDATA['RESOURCES'] = [];
require_once __DIR__ . '/../common/libs/Booking/JobMaterialEditor.php';
require_once __DIR__ . '/../common/libs/Booking/Crewmail.php';
require_once __DIR__ . '/../common/libs/Booking/Vacancies.php';
require_once __DIR__ . '/../common/libs/Booking/ResourcePeriods.php';
if ($AUTH->instancePermissionCheck("PROJECTS:RESOURCES:VIEW")) {
    $DBLIB->where("projectsResources.projects_id", $PAGEDATA['project']['projects_id']);
    $DBLIB->where("projectsResources.projectsResources_deleted", 0);
    $DBLIB->join("resourceTypes", "projectsResources.resourceTypes_id=resourceTypes.resourceTypes_id", "LEFT");
    $DBLIB->join("crewRoles", "projectsResources.crewRoles_id=crewRoles.crewRoles_id", "LEFT");
    $DBLIB->join("vehicles", "projectsResources.vehicles_id=vehicles.vehicles_id", "LEFT");
    $DBLIB->join("locations", "projectsResources.locations_id=locations.locations_id", "LEFT");
    // Vehicle bookings stay stored, but aren't shown while the Vehicles module is off
    $vehiclesOn = $AUTH->data['instance']['modules']['vehicles'];
    if (!$vehiclesOn) $DBLIB->where("(resourceTypes.resourceTypes_kind IS NULL OR resourceTypes.resourceTypes_kind != 'vehicle')");
    $DBLIB->orderBy("projectsResources.projectsResources_start", "ASC");
    $DBLIB->orderBy("projectsResources.projectsResources_id", "ASC");
    $PAGEDATA['RESOURCES'] = $DBLIB->get("projectsResources", null, ["projectsResources.*", "resourceTypes.resourceTypes_name", "resourceTypes.resourceTypes_kind", "resourceTypes.resourceTypes_icon", "resourceTypes.resourceTypes_colour", "crewRoles.crewRoles_name", "crewRoles.crewRoles_deleted", "vehicles.vehicles_name", "vehicles.vehicles_licensePlate", "locations.locations_name"]);
    // Crew (fork): who fills each booking, and what it costs
    $resourcePeople = $bCMS->resourcePeople(array_column($PAGEDATA['RESOURCES'], 'projectsResources_id'));
    $resourceSlots = ResourcePeriods::slots(array_column($PAGEDATA['RESOURCES'], 'projectsResources_id'));
    foreach ($PAGEDATA['RESOURCES'] as $index => $resource) {
        $people = $resourcePeople[$resource['projectsResources_id']] ?? [];
        $PAGEDATA['RESOURCES'][$index]['people'] = $people;
        $PAGEDATA['RESOURCES'][$index]['slots'] = $resource['slots'] = $resourceSlots[$resource['projectsResources_id']] ?? [];
        $PAGEDATA['RESOURCES'][$index]['coveredDays'] = projectFinance::coveredDays(ResourcePeriods::times($resource));
        $PAGEDATA['RESOURCES'][$index]['days'] = count($PAGEDATA['RESOURCES'][$index]['coveredDays']);
        $PAGEDATA['RESOURCES'][$index]['units'] = $resource['crewRoles_id'] ? null : projectFinance::resourceUnits($resource);
        $PAGEDATA['RESOURCES'][$index]['price'] = projectFinance::resourcePrice($resource, $AUTH->data['instance']['instances_config_currency']);
        $PAGEDATA['RESOURCES'][$index]['conflicts'] = $resource['projectsResources_status'] === 'cancelled' ? [] : $bCMS->resourceConflicts($AUTH->data['instance']['instances_id'], array_column($people, 'key'), $resource['vehicles_id'], ResourcePeriods::times($resource), $resource['projectsResources_id']);
    }
    $PAGEDATA['PERIODS'] = Crewmail::periods((int) $PAGEDATA['project']['projects_id']);
    // The main job's bookings for this sub-job's periods, and who is on them
    $PAGEDATA['MAINBOOKINGS'] = $PAGEDATA['project']['projects_parent_project_id']
        ? array_values(array_filter(ResourcePeriods::fromMainJob((int) $PAGEDATA['project']['projects_id']), fn($booking) => $booking['resourceTypes_kind'] === 'crew')) : [];
    $mainPeople = $bCMS->resourcePeople(array_column($PAGEDATA['MAINBOOKINGS'], 'projectsResources_id'));
    foreach ($PAGEDATA['MAINBOOKINGS'] as $index => $booking) $PAGEDATA['MAINBOOKINGS'][$index]['people'] = $mainPeople[$booking['projectsResources_id']] ?? [];
    // Periods of other jobs a booking here can be for: the main job's, or the sub-jobs'
    $PAGEDATA['PERIODGROUPS'] = array_values(array_filter(ResourcePeriods::groups((int) $PAGEDATA['project']['projects_id']), fn($group) => !$group['own']));
    $PAGEDATA['KINDHELP'] = bCMS::RESOURCE_KIND_HELP;
    $PAGEDATA['CREWBOOKINGS'] = array_values(array_filter($PAGEDATA['RESOURCES'], fn($resource) => $resource['resourceTypes_kind'] === 'crew'));
    if ($AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT")) {
        $PAGEDATA['CREWROLES'] = $bCMS->crewRoles($AUTH->data['instance']['instances_id']);
        $PAGEDATA['CREWCANDIDATES'] = $bCMS->crewCandidates($AUTH->data['instance']['instances_id']); // Users and external crew, with their company
        $PAGEDATA['RESOURCETYPES'] = array_values(array_filter($bCMS->resourceTypes($AUTH->data['instance']['instances_id']), fn($type) => $vehiclesOn or $type['resourceTypes_kind'] !== 'vehicle'));
        $PAGEDATA['RESOURCEVEHICLES'] = [];
        if ($vehiclesOn) {
            $DBLIB->where("vehicles.instances_id", $AUTH->data['instance']['instances_id']);
            $DBLIB->where("vehicles.vehicles_deleted", 0);
            $DBLIB->where("vehicles.vehicles_archived", 0);
            $DBLIB->join("crewRoles", "vehicles.crewRoles_id=crewRoles.crewRoles_id AND crewRoles.crewRoles_deleted=0", "LEFT"); // Its driver role (fork)
            $DBLIB->orderBy("vehicles.vehicles_name", "ASC");
            $PAGEDATA['RESOURCEVEHICLES'] = $DBLIB->get("vehicles", null, ["vehicles.vehicles_id", "vehicles.vehicles_name", "vehicles.vehicles_licensePlate", "vehicles.vehicles_pricePerKm", "crewRoles.crewRoles_name AS driverRole"]);
        }
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("locations_deleted", 0);
        $DBLIB->where("(locations_archived IS NULL OR locations_archived = 0)");
        $DBLIB->orderBy("locations_name", "ASC");
        $PAGEDATA['RESOURCELOCATIONS'] = $DBLIB->get("locations", null, ["locations_id", "locations_name", "locations_subOf", "locations_address"]);
    }
}
if ($AUTH->instancePermissionCheck("PROJECTS:EDIT:CLIENT")) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("(clients_deleted = 0 OR clients_id = ?)", [$PAGEDATA['project']['clients_id'] ?? 0]);
    $DBLIB->orderBy("clients_name", "ASC");
    $PAGEDATA['clients'] = $DBLIB->get("clients", null, ["clients_id", "clients_name", "clients_archived", "clients_email", "clients_phone"]);
}

//Edit Options - Locations list (the picker puts them in tree order)
if ($AUTH->instancePermissionCheck("PROJECTS:EDIT:ADDRESS")) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("locations_archived", 0);
    $DBLIB->orderBy("locations_isWarehouse", "ASC"); // Venues first - warehouses at the end
    $DBLIB->orderBy("locations_name", "ASC");
    $PAGEDATA['locations'] = $DBLIB->get("locations", null, ["locations_id", "locations_name", "locations_subOf", "locations_address", "locations_archived"]);
    $PAGEDATA['allLocations'] = $PAGEDATA['locations']; // For the "new location" dialog
    // The current location is presumably archived if it isn't in the list
    if ($PAGEDATA['project']['locations_id'] and !in_array($PAGEDATA['project']['locations_id'], array_column($PAGEDATA['locations'], 'locations_id'))) {
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("locations_id", $PAGEDATA['project']['locations_id']);
        $DBLIB->where("locations_deleted", 0);
        $thisProjectLocation = $DBLIB->getOne('locations');
        if ($thisProjectLocation) $PAGEDATA['locations'][] = $thisProjectLocation;
    }
}

//Crew Recruitment: the visible vacancies, closed ones saying why, and per crew booking the one looking to fill it
$PAGEDATA['VACANCYBOOKINGS'] = [];
if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES") or $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT:CREW_RECRUITMENT")) {
    $DBLIB->where("projectsVacantRoles.projectsVacantRoles_deleted",0);
    $DBLIB->where("projectsVacantRoles.projects_id", $PAGEDATA['project']['projects_id']);
    foreach ($DBLIB->get("projectsVacantRoles") as $vacancy) {
        $vacancy['state'] = Vacancies::describe($vacancy);
        if ($vacancy['projectsResources_id']) $PAGEDATA['VACANCYBOOKINGS'][$vacancy['projectsResources_id']] = $vacancy;
        $visible = (!$AUTH->data['instance']["instancePositions_id"] or $vacancy['projectsVacantRoles_visibleToGroups'] === null or in_array($AUTH->data['instance']["instancePositions_id"], explode(",", $vacancy['projectsVacantRoles_visibleToGroups'])));
        if ($vacancy['projectsVacantRoles_open'] and $visible and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES")) $PAGEDATA['crewRecruitment'][] = $vacancy;
    }
}

// The overview's Schedule (v2), with the main job of a sub-job above it
require_once __DIR__ . '/../common/libs/bCMS/jobDates.php';
$PAGEDATA['PARENTJOB'] = null;
if ($PAGEDATA['project']['projects_parent_project_id']) {
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projects.projects_id", $PAGEDATA['project']['projects_parent_project_id']);
    $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
    $PAGEDATA['PARENTJOB'] = $DBLIB->getOne("projects", ["projects.projects_id", "projects.projects_name", "projects_dates_use_start", "projects_dates_use_end", "projects_dates_deliver_start", "projects_dates_deliver_end",
        "projectsStatuses_name", "projectsStatuses_backgroundColour", "projectsStatuses_foregroundColour"]);
}
// The periods the overview's Schedule lists: the job's own, and the main job's where a sub-job uses them
$listedPeriods = array_column($PAGEDATA['PERIODS'] ?? [], 'projectsPeriods_id');
if ($PAGEDATA['project']['projects_parent_project_id']) {
    foreach ($PAGEDATA['PERIODGROUPS'] ?? [] as $group) $listedPeriods = array_merge($listedPeriods, array_column($group['periods'], 'projectsPeriods_id'));
}
$PAGEDATA['PERIODBOOKINGS'] = JobDates::periodSummaries($PAGEDATA['RESOURCES']);
$PAGEDATA['OTHERBOOKINGS'] = JobDates::otherBookings($PAGEDATA['RESOURCES'], array_map('intval', $listedPeriods),
    $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW") and $PAGEDATA['project']['projectsTypes_config_crew'] == 1);
if (($_GET['part'] ?? '') === 'dates') { // The list on its own, after periods change on the page
    echo $TWIG->render('project/twigIncludes/dates.twig', $PAGEDATA);
    exit;
}

// Locations for Location Dispatch modal "Other Location" dropdown (current instance)
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("locations_deleted", 0);
$DBLIB->where("locations_archived", 0);
$DBLIB->orderBy("locations_name", "ASC");
$PAGEDATA['locationDispatchLocations'] = $bCMS->locationTree($DBLIB->get("locations", null, ["locations_id", "locations_name", "locations_subOf"]));

// Locations for the Barcode Dispatch location picker, with their barcode (what a scan records)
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
    $PAGEDATA['barcodeDispatchLocations'] = array_values($barcodeDispatchLocations);
}

// Locations of the other businesses whose assets are on the job, for Location Dispatch
$PAGEDATA['locationDispatchSubLocations'] = [];
foreach (array_keys($PAGEDATA['OTHEROWNERS']) as $subInstanceId) {
    if (!Warehouse::mayHandle((int) $subInstanceId)) continue;
    $DBLIB->where("instances_id", $subInstanceId);
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("locations_archived", 0);
    $DBLIB->orderBy("locations_name", "ASC");
    $PAGEDATA['locationDispatchSubLocations'][$subInstanceId] = $bCMS->locationTree($DBLIB->get("locations", null, ["locations_id", "locations_name", "locations_subOf"]));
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
$PAGEDATA['potentialProjectManagers'] = $DBLIB->get('users', null, ["users.users_name1", "users.users_name2", "users.users_userid", "userInstances.userInstances_label", "instancePositions.instancePositions_displayName"]);


// The sub-jobs' table on the overview: what's on each, and its money for those who may see it
require_once __DIR__ . '/../common/libs/Booking/SubJobOverview.php';
$PAGEDATA['SUBJOBS'] = SubJobOverview::rows($PAGEDATA['project']['subProjects']);

//Edit Options - can create sub projects?
$PAGEDATA['canCreateSubProjects'] = $bCMS->instanceHasProjectCapacity($AUTH->data['instance']['instances_id']);

$PAGEDATA['DOCUMENTDEFAULTS'] = $bCMS->projectDocumentDefaults($AUTH->data['instance']); //Ticks preselected in the invoice/quote/delivery note dialog

echo $TWIG->render(isset($_GET['list']) && $PAGEDATA['project']['projectsTypes_config_assets'] == 1 ? 'project/project_assetsPage.twig' : 'project/project_index.twig', $PAGEDATA);
?>
