<?php
require_once __DIR__ . '/../apiHead.php';
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="cal.ics"');
error_reporting(0);
ini_set('display_errors', 0);

$dtz = new \DateTimeZone($CONFIG['TIMEZONE']); 
date_default_timezone_set($CONFIG['TIMEZONE']);

$DBLIB->where("users.users_deleted", 0);
$DBLIB->where("users.users_suspended", 0);
$DBLIB->where("users.users_userid", $_POST['uid']);
$DBLIB->where("users_calendarHash", $_POST['key']);
$DBLIB->where("users_calendarHash", NULL, 'IS NOT');
$PAGEDATA['user'] = $DBLIB->getone("users", ["users.users_userid", "users.users_name1", "users.users_name2", "users.users_email"]);
if (!$PAGEDATA['user']) die("404");

$DBLIB->where("crewAssignments.users_userid", $PAGEDATA['user']['users_userid']);
$DBLIB->where("crewAssignments.crewAssignments_deleted", 0);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->join("projects", "crewAssignments.projects_id=projects.projects_id", "LEFT");
$DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
$DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
$DBLIB->join("locations","projects.locations_id=locations.locations_id","LEFT");
$DBLIB->join("users AS pmusers", "projects.projects_manager=pmusers.users_userid", "LEFT");
$DBLIB->where("projectsStatuses.projectsStatuses_assetsReleased", 0);
$DBLIB->orderBy("projects.projects_id", "ASC");
$DBLIB->orderBy("crewAssignments.crewAssignments_rank", "ASC");
$assignments = $DBLIB->get("crewAssignments", null, ["pmusers.users_name1 AS pm_name1", "pmusers.users_name2 AS pm_name2","projects.projects_id","crewAssignments.crewAssignments_role", "projects.projects_description", "projects.projects_dates_use_start", "projects.projects_dates_use_end", "projects.projects_name", "clients.clients_name", "projectsStatuses.projectsStatuses_name", "locations.locations_name","locations.locations_address"]);

$thisProject = null;
$iCalAssignments = [];
foreach ($assignments as $assignment) {
    if ($thisProject != $assignment['projects_id']) $iCalAssignments[$assignment['projects_id']] = $assignment;
    else $iCalAssignments[$assignment['projects_id']]['crewAssignments_role'] .= " & " . $assignment['crewAssignments_role'];
    $thisProject = $assignment['projects_id'];
}

$vCalendar = new \Eluceo\iCal\Component\Calendar($CONFIG['ROOTURL']);
foreach ($iCalAssignments as $event) {
    // Skip projects without both start and end dates to avoid defaulting to current date
    if (!$event['projects_dates_use_start'] || !$event['projects_dates_use_end']) continue;
    $dtStart = new \DateTime($event['projects_dates_use_start'], $dtz);
    $dtEnd = new \DateTime($event['projects_dates_use_end'], $dtz);
    $isMultiDay = $dtStart->format('Y-m-d') !== $dtEnd->format('Y-m-d');
    $vEvent = new \Eluceo\iCal\Component\Event();
    $vEvent->setUseTimezone(!$isMultiDay);
    $vEvent
        ->setDtStart($dtStart)
        ->setDtEnd($dtEnd)
        ->setNoTime($isMultiDay)
        ->setSummary($event['projects_name'] . ($event['clients_name'] ? " (" . $event['clients_name'] . ")" : ""))
        ->setCategories(['events', 'AdamRMS'])
        ->setLocation($event['locations_name'] . "\n" . $event['locations_address'], $event['locations_name'] . "\n" . $event['locations_address'])
        ->setDescription('Role: ' . $event['crewAssignments_role'] . "\n" . "Event Status: " . $event['projectsStatuses_name'] . "\n" . "Description: ". $event['projects_description'] . "\n" . "Project Manager: " . $event['pm_name1'] . " " . $event['pm_name2'])
        ->setMsBusyStatus("FREE")
    ;
    $vCalendar->addComponent($vEvent);
}

// Resources this person is booked as (fork), at their own times - not cancelled, on live projects of businesses
// they're still in
$DBLIB->join("projectsResourcesPeople", "projectsResourcesPeople.projectsResources_id=projectsResources.projectsResources_id", "INNER");
$DBLIB->where("projectsResourcesPeople.users_userid", $PAGEDATA['user']['users_userid']);
$DBLIB->where("projectsResources.projectsResources_deleted", 0);
$DBLIB->where("projectsResources.projectsResources_status", "cancelled", "!=");
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projectsStatuses.projectsStatuses_assetsReleased", 0);
$DBLIB->join("projects", "projectsResources.projects_id=projects.projects_id", "LEFT");
$DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
$DBLIB->join("resourceTypes", "projectsResources.resourceTypes_id=resourceTypes.resourceTypes_id", "LEFT");
$DBLIB->join("crewRoles", "projectsResources.crewRoles_id=crewRoles.crewRoles_id", "LEFT");
$DBLIB->join("locations", "COALESCE(projectsResources.locations_id, projects.locations_id)=locations.locations_id", "LEFT");
$DBLIB->orderBy("projectsResources.projectsResources_start", "ASC");
$booked = $DBLIB->get("projectsResources", null, ["projectsResources.projectsResources_id", "projectsResources.instances_id", "projectsResources.projectsResources_title", "projectsResources.projectsResources_start", "projectsResources.projectsResources_end", "projectsResources.projectsResources_notes", "projectsResources.projectsResources_status", "resourceTypes.resourceTypes_name", "crewRoles.crewRoles_name", "projects.projects_name", "locations.locations_name", "locations.locations_address"]);
require_once __DIR__ . '/../../common/libs/Booking/ResourcePeriods.php';
$bookedSlots = ResourcePeriods::slots(array_column($booked, 'projectsResources_id'));
// One booked for several periods (v2) is an event in each, not one over the gaps
$events = [];
foreach ($booked as $resource) {
    $times = ResourcePeriods::times($resource + ["slots" => $bookedSlots[$resource['projectsResources_id']] ?? []]);
    foreach ($times as $index => $time) $events[] = ["projectsResources_start" => $time['start'], "projectsResources_end" => $time['end'], "uid" => $resource['projectsResources_id'] . ($index ? "-" . $index : "")] + $resource;
}
foreach ($events as $resource) {
    if ($resource['crewRoles_name']) $resource['resourceTypes_name'] = $resource['crewRoles_name']; // Crew (fork): the role they're booked in
    if (!$bCMS->userIsInInstance($PAGEDATA['user']['users_userid'], $resource['instances_id'])) continue;
    $vEvent = new \Eluceo\iCal\Component\Event("adamrms-resource-" . $resource['uid']);
    $vEvent->setUseTimezone(true);
    $vEvent
        ->setDtStart(new \DateTime($resource['projectsResources_start'], $dtz))
        ->setDtEnd(new \DateTime($resource['projectsResources_end'], $dtz))
        ->setSummary(($resource['projectsResources_title'] ?: $resource['resourceTypes_name']) . " - " . $resource['projects_name'])
        ->setCategories(['events', 'AdamRMS'])
        ->setLocation(trim($resource['locations_name'] . "\n" . $resource['locations_address']), trim($resource['locations_name'] . "\n" . $resource['locations_address']))
        ->setDescription($resource['resourceTypes_name'] . " (" . ucfirst($resource['projectsResources_status']) . ")" . ($resource['projectsResources_notes'] ? "\n" . $resource['projectsResources_notes'] : ""))
    ;
    $vCalendar->addComponent($vEvent);
}

echo $vCalendar->render();

/** @OA\Get(
 *     path="/account/calendar-export.php", 
 *     summary="Calendar Export", 
 *     description="Get calendar information for integrating with web calendars", 
 *     operationId="getCalendarExport", 
 *     tags={"account"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="OK",
 *         @OA\MediaType(
 *             mediaType="text/calendar", 
 *             @OA\Schema( 
 *                 type="string", 
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="404", 
 *         description="Error",
 *     ), 
 *     @OA\Parameter(
 *         name="uid",
 *         in="query",
 *         description="undefined",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="key",
 *         in="query",
 *         description="undefined",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 * )
 */