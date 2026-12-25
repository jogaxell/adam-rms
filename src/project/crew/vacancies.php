<?php
require_once __DIR__ . '/../../common/headSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/Vacancies.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Crew Role Vacancies", "BREADCRUMB" => false];

// What's open, or everything you applied for; from a date on
$show = (($_GET['show'] ?? '') === 'mine' and Vacancies::applicationsOn($AUTH->data['instance'])) ? 'mine' : 'open';
$from = preg_match('/^\d{4}-\d\d-\d\d$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : '';
$PAGEDATA['SHOW'] = $show;
$PAGEDATA['FROM'] = $from;

$DBLIB->where("projectsVacantRoles.projectsVacantRoles_deleted",0);
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
if ($show === 'open') {
    $DBLIB->where("projectsVacantRoles.projectsVacantRoles_open",1);
    if ($AUTH->data['instance']["instancePositions_id"]) $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_visibleToGroups IS NULL OR (FIND_IN_SET(" . $AUTH->data['instance']["instancePositions_id"] . ", projectsVacantRoles.projectsVacantRoles_visibleToGroups) > 0))"); //If the user doesn't have a position - they're server admins
    $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_deadline IS NULL OR projectsVacantRoles.projectsVacantRoles_deadline >= '" . date("Y-m-d H:i:s") . "')");
    $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_slots > projectsVacantRoles.projectsVacantRoles_slotsFilled)");
    $DBLIB->where("projects.projects_archived", 0);
    $DBLIB->where("(projects.projects_dates_use_end IS NULL OR projects.projects_dates_use_end >= '" . date("Y-m-d H:i:s") . "')");
} else {
    $DBLIB->where("projectsVacantRoles.projectsVacantRoles_id IN (SELECT projectsVacantRoles_id FROM projectsVacantRolesApplications WHERE projectsVacantRolesApplications_deleted = 0 AND users_userid = " . (int) $AUTH->data['users_userid'] . ")");
}
$DBLIB->join("projects","projectsVacantRoles.projects_id=projects.projects_id","LEFT");
$DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
$DBLIB->join("users", "projects.projects_manager=users.users_userid", "LEFT");
$roles = $DBLIB->get("projectsVacantRoles",null,["projectsVacantRoles.*","projects.*", "clients.clients_name","users.users_userid", "users.users_name1", "users.users_name2", "users.users_email"]);
$PAGEDATA['roles'] = [];
foreach($roles as $role) {
    $state = Vacancies::describe($role);
    if ($show === 'open' and $state['closed']) continue;
    if ($from !== '' and $state['end'] and substr($state['end'], 0, 10) < $from) continue;
    //information about existing applications
    $DBLIB->where("projectsVacantRoles_id",$role['projectsVacantRoles_id']);
    $DBLIB->where("projectsVacantRolesApplications_deleted",0);
    $DBLIB->where("users_userid",$AUTH->data['users_userid']);
    $DBLIB->orderBy("projectsVacantRolesApplications_id", "DESC");
    $application = $DBLIB->getOne("projectsVacantRolesApplications",["projectsVacantRolesApplications_id", "projectsVacantRolesApplications_status", "projectsVacantRolesApplications_withdrawn"]);
    $role['application'] = ($application and !$application['projectsVacantRolesApplications_withdrawn']) ? $application : null;
    $role['applicationText'] = !$application ? null : ($application['projectsVacantRolesApplications_withdrawn'] ? "Withdrawn" : ["Waiting for a decision", "Accepted", "Unsuccessful"][(int) $application['projectsVacantRolesApplications_status']]);
    $role['state'] = $state;

    //get parent project if set
    if ($role['projects_parent_project_id']) {
        $DBLIB->where("projects_id",$role['projects_parent_project_id']);
        $DBLIB->where("projects_deleted",0);
        $DBLIB->where("projects_archived",0);
        $role['parentProject'] = $DBLIB->getOne("projects",["projects_id","projects_name"]);
    }

    $PAGEDATA['roles'][] = $role;
}
// By date, the soonest first
usort($PAGEDATA['roles'], fn($a, $b) => [$a['state']['start'] ?? '9999', $a['projects_id'], $a['projectsVacantRoles_id']] <=> [$b['state']['start'] ?? '9999', $b['projects_id'], $b['projectsVacantRoles_id']]);
echo $TWIG->render('project/crew/vacancies.twig', $PAGEDATA);
?>
