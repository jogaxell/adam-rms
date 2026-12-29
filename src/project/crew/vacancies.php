<?php
require_once __DIR__ . '/../../common/headSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/Vacancies.php';

/*
 * Open crew places (v2): every place nobody fills yet on the coming jobs, with the advertised vacancies on them.
 *
 * Who sees what: the places of jobs' bookings for those who see resources (they see them on the jobs anyway); advertised
 * vacancies for those who may view and apply for them, as before. With Crew applications off it is a list to read,
 * with "Assign people" for those who may: nothing can be applied for.
 * Those who may recruit choose here what the public site lists (when it's on), whether or not applications are.
 */
$canPlaces = $AUTH->instancePermissionCheck("PROJECTS:RESOURCES:VIEW");
$canVacancies = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES");
if (!$canPlaces and !$canVacancies) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Open crew places", "BREADCRUMB" => false];
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$applications = Vacancies::applicationsOn($AUTH->data['instance']);

// What's open, or everything you applied for
$show = (($_GET['show'] ?? '') === 'mine' and $applications and $canVacancies) ? 'mine' : 'open';
$date = fn($value) => preg_match('/^\d{4}-\d\d-\d\d$/', (string) $value) ? $value : '';
$from = $date($_GET['from'] ?? '');
$to = $date($_GET['to'] ?? '');
$role = is_string($_GET['role'] ?? null) ? $_GET['role'] : '';
$job = (int) (is_scalar($_GET['job'] ?? null) ? $_GET['job'] : 0);
$PAGEDATA += ["SHOW" => $show, "FROM" => $from, "TO" => $to, "ROLE" => $role, "JOB" => $job, "CAN_VACANCIES" => $canVacancies,
    "CAN_ASSIGN" => $AUTH->instancePermissionCheck("PROJECTS:RESOURCES:EDIT") and $AUTH->instancePermissionCheck("PROJECTS:VIEW"),
    "CAN_OPEN_JOB" => $AUTH->instancePermissionCheck("PROJECTS:VIEW")];

// What the public site lists: by crew booking, and vacancies without one
$PAGEDATA['CAN_RECRUIT'] = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT:CREW_RECRUITMENT");
$PAGEDATA['CAN_PUBLISH'] = ($PAGEDATA['CAN_RECRUIT'] and Vacancies::publicSiteOn($AUTH->data['instance']));
$PAGEDATA['PUBLIC'] = ["bookings" => [], "vacancies" => []];
if ($PAGEDATA['CAN_PUBLISH']) foreach (Vacancies::onPublicSite($instanceId) as $listed) {
    if ($listed['projectsResources_id']) $PAGEDATA['PUBLIC']['bookings'][] = (int) $listed['projectsResources_id'];
    else $PAGEDATA['PUBLIC']['vacancies'][] = (int) $listed['projectsVacantRoles_id'];
}

$vacancies = [];
if ($canVacancies) {
    $DBLIB->where("projectsVacantRoles.projectsVacantRoles_deleted",0);
    $DBLIB->where("projects.instances_id", $instanceId);
    $DBLIB->where("projects.projects_deleted", 0);
    if ($show === 'open') {
        $DBLIB->where("projectsVacantRoles.projectsVacantRoles_open",1);
        if ($AUTH->data['instance']["instancePositions_id"]) $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_visibleToGroups IS NULL OR (FIND_IN_SET(" . (int) $AUTH->data['instance']["instancePositions_id"] . ", projectsVacantRoles.projectsVacantRoles_visibleToGroups) > 0))"); //If the user doesn't have a position - they're server admins
        $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_deadline IS NULL OR projectsVacantRoles.projectsVacantRoles_deadline >= '" . date("Y-m-d H:i:s") . "')");
        $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_slots > projectsVacantRoles.projectsVacantRoles_slotsFilled)");
        $DBLIB->where("projects.projects_archived", 0);
        $DBLIB->where("(projects.projects_dates_use_end IS NULL OR projects.projects_dates_use_end >= '" . date("Y-m-d H:i:s") . "')");
    } else {
        $DBLIB->where("projectsVacantRoles.projectsVacantRoles_id IN (SELECT projectsVacantRoles_id FROM projectsVacantRolesApplications WHERE projectsVacantRolesApplications_deleted = 0 AND users_userid = " . (int) $AUTH->data['users_userid'] . ")");
    }
    $DBLIB->join("projects","projectsVacantRoles.projects_id=projects.projects_id","LEFT");
    $DBLIB->join("projects AS main", "main.projects_id=projects.projects_parent_project_id AND main.projects_deleted=0", "LEFT");
    $DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
    foreach ($DBLIB->get("projectsVacantRoles", null, ["projectsVacantRoles.*", "projects.projects_name", "projects.projects_number", "projects.projects_manager", "main.projects_name AS mainName", "clients.clients_name"]) as $vacancy) {
        $vacancy['state'] = Vacancies::describe($vacancy);
        if ($show === 'open' and $vacancy['state']['closed']) continue;
        $DBLIB->where("projectsVacantRoles_id",$vacancy['projectsVacantRoles_id']);
        $DBLIB->where("projectsVacantRolesApplications_deleted",0);
        $DBLIB->where("users_userid",$AUTH->data['users_userid']);
        $DBLIB->orderBy("projectsVacantRolesApplications_id", "DESC");
        $application = $DBLIB->getOne("projectsVacantRolesApplications",["projectsVacantRolesApplications_id", "projectsVacantRolesApplications_status", "projectsVacantRolesApplications_withdrawn"]);
        $vacancy['application'] = ($application and !$application['projectsVacantRolesApplications_withdrawn']) ? $application : null;
        $vacancy['applicationText'] = !$application ? null : ($application['projectsVacantRolesApplications_withdrawn'] ? "Withdrawn" : ["Waiting for a decision", "Accepted", "Unsuccessful"][(int) $application['projectsVacantRolesApplications_status']]);
        $vacancies[] = $vacancy;
    }
}

// One row for each open booking, with the vacancies advertising it; other vacancies have a row of their own
$rows = [];
if ($canPlaces and $show === 'open') {
    foreach (Vacancies::openPlaces($instanceId) as $place) {
        $key = $place['projectsResources_id'] ? "r" . $place['projectsResources_id'] : "c" . count($rows);
        $rows[$key] = $place + ["vacancies" => []];
    }
}
foreach ($vacancies as $vacancy) {
    $key = "r" . $vacancy['projectsResources_id'];
    if ($vacancy['projectsResources_id'] and isset($rows[$key])) {
        $rows[$key]['vacancies'][] = $vacancy;
        continue;
    }
    $rows["v" . $vacancy['projectsVacantRoles_id']] = [
        "projects_id" => $vacancy['projects_id'], "projects_name" => $vacancy['projects_name'], "projects_number" => $vacancy['projects_number'], "mainName" => $vacancy['mainName'],
        "clients_name" => $vacancy['clients_name'], "locations_name" => $vacancy['state']['venue'], "role" => $vacancy['projectsVacantRoles_name'],
        "start" => $vacancy['state']['start'], "end" => $vacancy['state']['end'], "period" => $vacancy['state']['period'], "slots" => [],
        "projectsResources_id" => null, "open" => $vacancy['state']['left'], "quantity" => null, "people" => null, "vacancies" => [$vacancy],
    ];
}

// What can be filtered by: the roles and jobs there are
$PAGEDATA['ROLES'] = array_values(array_unique(array_column($rows, 'role')));
natcasesort($PAGEDATA['ROLES']);
$PAGEDATA['JOBS'] = [];
foreach ($rows as $row) $PAGEDATA['JOBS'][$row['projects_id']] = ["id" => (int) $row['projects_id'], "name" => trim($row['projects_number'] . " " . $row['projects_name'])];
usort($PAGEDATA['JOBS'], fn($a, $b) => strnatcasecmp($a['name'], $b['name']));

$rows = array_filter($rows, fn($row) => ($role === '' or $row['role'] === $role) and (!$job or (int) $row['projects_id'] === $job)
    and ($from === '' or !$row['end'] or substr($row['end'], 0, 10) >= $from) and ($to === '' or !$row['start'] or substr($row['start'], 0, 10) <= $to));
usort($rows, fn($a, $b) => [$a['start'] ?? '9999', $a['projects_id'], $a['role']] <=> [$b['start'] ?? '9999', $b['projects_id'], $b['role']]);
$PAGEDATA['ROWS'] = $rows;
$PAGEDATA['PLACES'] = array_sum(array_column($rows, 'open'));
echo $TWIG->render('project/crew/vacancies.twig', $PAGEDATA);
?>
