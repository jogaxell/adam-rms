<?php
require_once __DIR__ . '/common.php';

/* The sections of another job ("from") with what is in them, to pick from for "Copy from job" */
materialRequire("PROJECTS:VIEW");
$DBLIB->where("projects_id", (int) ($_POST['from'] ?? 0));
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
if (!$DBLIB->has("projects")) materialFail("Job not found");
$sections = [0 => ["id" => 0, "name" => null, "lines" => []]];
foreach ($DBLIB->rawQuery("SELECT projectsSections_id, projectsSections_name FROM projectsSections WHERE projects_id = ? AND projectsSections_deleted = 0 ORDER BY projectsSections_rank, projectsSections_id", [(int) $_POST['from']]) as $section) {
    $sections[$section['projectsSections_id']] = ["id" => (int) $section['projectsSections_id'], "name" => $section['projectsSections_name'], "lines" => []];
}
foreach ($DBLIB->rawQuery("SELECT projectsSections_id, projectsLines_quantity, COALESCE(projectsLines_name, assetTypes_name) AS name FROM projectsLines
    LEFT JOIN assetTypes ON assetTypes.assetTypes_id = projectsLines.assetTypes_id WHERE projects_id = ? AND projectsLines_deleted = 0 ORDER BY projectsLines_rank, projectsLines_id", [(int) $_POST['from']]) as $line) {
    $section = isset($sections[$line['projectsSections_id']]) ? $line['projectsSections_id'] : 0;
    $sections[$section]["lines"][] = (float) $line['projectsLines_quantity'] . "x " . $line['name'];
}
if (!$sections[0]["lines"]) unset($sections[0]);
finish(true, null, ["sections" => array_values($sections)]);
