<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Project Statuses", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_STATUSES:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));


$DBLIB->join("projects", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id AND projects.projects_deleted=0", "LEFT");
$DBLIB->where("projectsStatuses.instances_id", $AUTH->data['instance']["instances_id"]);
$DBLIB->groupBy("projectsStatuses.projectsStatuses_id");
$DBLIB->orderBy("projectsStatuses.projectsStatuses_deleted", "ASC");
$DBLIB->orderBy("projectsStatuses.projectsStatuses_rank", "ASC");
$PAGEDATA['projectStatuses'] = [];
foreach ($DBLIB->get("projectsStatuses", null, ["projectsStatuses.*", "COUNT(projects.projects_id) AS project_count"]) as $status) {
  $status['projectsStatuses_deleted'] = (bool) $status['projectsStatuses_deleted'];
  if ($status['projectsStatuses_deleted'] and $status['project_count'] == 0) continue;
  $PAGEDATA['projectStatuses'][] = $status;
}

echo $TWIG->render('instances/projectStatuses.twig', $PAGEDATA);
?>
