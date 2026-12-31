<?php
require_once __DIR__ . '/common.php';

/* Ticks sub-hired units off in the warehouse by quantity: how many are prepared, out and back, and whether they went back to the supplier */
materialRequire("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS");
if (!is_numeric($_POST['projectsSubHires_id'] ?? null)) materialFail("Sub-hire not found");
$subHire = $DBLIB->rawQueryOne("SELECT projectsSubHires.* FROM projectsSubHires INNER JOIN projects ON projects.projects_id = projectsSubHires.projects_id
    WHERE projectsSubHires_id = ? AND projectsSubHires.projects_id = ? AND projects.instances_id = ? AND projectsSubHires_deleted = 0 AND projects_deleted = 0",
    [(int) $_POST['projectsSubHires_id'], (int) $_POST['projects_id'], $AUTH->data['instance']['instances_id']]);
if (!$subHire) materialFail("Sub-hire not found");
$values = [];
foreach (["prepared", "out", "back"] as $step) {
    if (!isset($_POST[$step])) continue;
    $count = filter_var($_POST[$step], FILTER_VALIDATE_INT, ["options" => ["min_range" => 0, "max_range" => (int) $subHire['projectsSubHires_quantity']]]);
    if ($count === false) materialFail("Between 0 and " . $subHire['projectsSubHires_quantity'] . " can be " . $step);
    $values["projectsSubHires_" . $step] = $count;
}
if (isset($_POST['returned'])) $values["projectsSubHires_returned"] = $_POST['returned'] === '1' ? date("Y-m-d H:i:s") : null;
if (!$values) materialFail("Nothing to change");
$DBLIB->where("projectsSubHires_id", $subHire['projectsSubHires_id']);
if (!$DBLIB->update("projectsSubHires", $values)) finish(false, ["code" => "SAVE-FAIL", "message" => "Could not save"]);
$bCMS->auditLog("SUB-HIRE-STEPS", "projectsSubHires", json_encode($values), $AUTH->data['users_userid'], null, $subHire['projects_id'], $subHire['projectsSubHires_id']);
$DBLIB->where("projectsSubHires_id", $subHire['projectsSubHires_id']);
finish(true, null, ["subHire" => $DBLIB->getOne("projectsSubHires", ["projectsSubHires_id", "projectsSubHires_quantity", "projectsSubHires_prepared", "projectsSubHires_out", "projectsSubHires_back", "projectsSubHires_returned"])]);
