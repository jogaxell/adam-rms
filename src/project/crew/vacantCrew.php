<?php
require_once __DIR__ . '/../../common/headSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/Vacancies.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT:CREW_RECRUITMENT")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Project Crew Recruitment & Advertising", "BREADCRUMB" => false];

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_GET['id']);
$PAGEDATA['project'] = $DBLIB->getone("projects", ["projects.*"]);
if (!$PAGEDATA['project']) die($TWIG->render('404.twig', $PAGEDATA));

$DBLIB->where("projectsVacantRoles.projectsVacantRoles_deleted",0);
$DBLIB->where("projectsVacantRoles.projects_id",$PAGEDATA['project']['projects_id']);
$DBLIB->join("projects", "projectsVacantRoles.projects_id=projects.projects_id", "LEFT");
$DBLIB->orderBy("projectsVacantRoles.projectsVacantRoles_added","ASC");
$roles = $DBLIB->get("projectsVacantRoles", null, ['projectsVacantRoles.*', 'projects.projects_dates_use_end']);
$PAGEDATA['roles'] = [];
foreach($roles as $role) {
    $DBLIB->where("projectsVacantRoles_id",$role['projectsVacantRoles_id']);
    $DBLIB->where("projectsVacantRolesApplications_deleted",0);
    $DBLIB->where("projectsVacantRolesApplications_withdrawn",0);
    $role['applications'] = $DBLIB->getvalue("projectsVacantRolesApplications","count(*)");
    $role['projectsVacantRoles_questionsArray'] = json_decode($role['projectsVacantRoles_questions'],true);

    if ($role['projectsVacantRoles_privateToPM'] == 1) {
        if ($PAGEDATA['project']['projects_manager'] == $AUTH->data["users_userid"]) $role['canViewApplications'] = true;
        else $role['canViewApplications'] = false;
    } elseif ($role['projectsVacantRoles_applicationVisibleToUsers'] != null) {
        if (in_array($AUTH->data["users_userid"], explode(",",$role['projectsVacantRoles_applicationVisibleToUsers'])) or $PAGEDATA['project']['projects_manager'] == $AUTH->data["users_userid"]) $role['canViewApplications'] = true;
        else $role['canViewApplications'] = false;
    } else $role['canViewApplications'] = true;

    $role['state'] = Vacancies::describe($role);
    // Who applied, to decide right here - only for those who may see the applications
    $role['applicants'] = [];
    if ($role['canViewApplications'] and Vacancies::applicationsOn($AUTH->data['instance'])) {
        $DBLIB->where("projectsVacantRoles_id", $role['projectsVacantRoles_id']);
        $DBLIB->where("projectsVacantRolesApplications_deleted", 0);
        $DBLIB->where("projectsVacantRolesApplications_withdrawn", 0);
        $DBLIB->join("users", "projectsVacantRolesApplications.users_userid=users.users_userid", "LEFT");
        $DBLIB->orderBy("projectsVacantRolesApplications_submitted", "ASC");
        $role['applicants'] = $DBLIB->get("projectsVacantRolesApplications", null, ["projectsVacantRolesApplications_id", "projectsVacantRolesApplications_status", "users.users_name1", "users.users_name2"]);
    }
    $PAGEDATA['roles'][] = $role;
}

// Where accepted people can be booked: the job's crew bookings and periods
$PAGEDATA['bookings'] = $DBLIB->rawQuery("SELECT projectsResources_id, projectsResources_quantity, projectsResources_start, projectsResources_end, projectsResources_title, crewRoles_name,
        (SELECT GROUP_CONCAT(p.projectsPeriods_name ORDER BY s.projectsResourcesPeriods_start SEPARATOR ', ') FROM projectsResourcesPeriods AS s
                    INNER JOIN projectsPeriods AS p ON p.projectsPeriods_id = s.projectsPeriods_id AND p.projectsPeriods_deleted = 0 WHERE s.projectsResources_id = projectsResources.projectsResources_id) AS projectsPeriods_name,
        (SELECT COUNT(*) FROM projectsResourcesPeople WHERE projectsResourcesPeople.projectsResources_id = projectsResources.projectsResources_id) AS people
    FROM projectsResources INNER JOIN resourceTypes ON resourceTypes.resourceTypes_id = projectsResources.resourceTypes_id AND resourceTypes_kind = 'crew'
    LEFT JOIN crewRoles ON crewRoles.crewRoles_id = projectsResources.crewRoles_id
    WHERE projectsResources.projects_id = ? AND projectsResources_deleted = 0 AND projectsResources_status != 'cancelled' ORDER BY projectsResources_start, projectsResources_id", [$PAGEDATA['project']['projects_id']]);
$PAGEDATA['periods'] = Crewmail::periods((int) $PAGEDATA['project']['projects_id']);
// "Find crew" on a crew booking: a new vacancy filled in from it
$PAGEDATA['findCrew'] = null;
foreach ($PAGEDATA['bookings'] as $booking) {
    if ($booking['projectsResources_id'] != ($_GET['booking'] ?? 0)) continue;
    $name = $booking['crewRoles_name'] ?: ($booking['projectsResources_title'] ?: "Crew");
    $job = Vacancies::describe(["projects_id" => $PAGEDATA['project']['projects_id'], "projectsResources_id" => $booking['projectsResources_id'], "projectsPeriods_id" => null,
        "projectsVacantRoles_slots" => $booking['projectsResources_quantity'], "projectsVacantRoles_slotsFilled" => $booking['people'], "projectsVacantRoles_deadline" => null, "projectsVacantRoles_open" => 1]);
    $lines = [$name . " for " . $PAGEDATA['project']['projects_name']];
    $lines[] = ($job['period'] ? $job['period'] . ": " : "") . DateFormat::dateTime($job['start'], true, false, true) . " - " . DateFormat::dateTime($job['end'], true, false, true);
    if ($job['venue']) $lines[] = "Where: " . $job['venue'] . ($job['address'] ? ", " . preg_replace('/\s*\R\s*/', ", ", $job['address']) : "");
    $PAGEDATA['findCrew'] = ["booking" => $booking['projectsResources_id'], "name" => $name, "description" => implode("\n", $lines), "slots" => max(1, $booking['projectsResources_quantity'] - $booking['people'])];
}

// Positions for edit form
$DBLIB->orderBy("instancePositions_rank", "ASC");
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("instancePositions_deleted",0);
$PAGEDATA['positions'] = $DBLIB->get("instancePositions");

// Users for security settings
$DBLIB->join("userInstances", "users.users_userid=userInstances.users_userid","LEFT");
$DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id","LEFT");
$DBLIB->where("instancePositions.instances_id",  $AUTH->data['instance']['instances_id']);
$DBLIB->where("userInstances.userInstances_deleted",  0);
$DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
$PAGEDATA['users'] = $DBLIB->get("users", null, ["users.users_userid", "users.users_name1", "users.users_name2", "userInstances.userInstances_label", "instancePositions.instancePositions_displayName"]);

$PAGEDATA['publicData'] = json_decode($AUTH->data['instance']['instances_publicConfig'],true);

echo $TWIG->render('project/crew/vacantCrew.twig', $PAGEDATA);
?>
