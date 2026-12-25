<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../../common/libs/Booking/MaterialCsv.php';

/* The material list of a job ("projects_id") as a CSV file, in the columns the import reads */
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !is_numeric($_GET['projects_id'] ?? null)) die("404");
$DBLIB->where("projects_id", (int) $_GET['projects_id']);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
$project = $DBLIB->getOne("projects");
if (!$project) die("404");
require_once __DIR__ . '/../../../common/libs/bCMS/projectFinance.php';
$material = new JobMaterial($project, (new projectFinance())->durationMathsForProject($project), $AUTH->data['instance']['instances_config_currency']);
// Money only for those who see it on the job
$money = ($AUTH->data['instance']['modules']['finance'] and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:VIEW"));
$name = preg_replace('/[^A-Za-z0-9._-]+/', '-', "material-" . ($project['projects_number'] ?? $project['projects_id']));
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $name . '.csv"');
echo MaterialCsv::write($material, $money);
