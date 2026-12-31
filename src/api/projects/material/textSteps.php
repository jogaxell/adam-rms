<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../../common/libs/Booking/DispatchList.php';

/* Ticks a free text line off in the warehouse by quantity: how many are prepared, out and back, as subHireSteps.php does for sub-hires */
materialRequire("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS");
if (!is_numeric($_POST['projectsLines_id'] ?? null)) materialFail("Line not found");
$line = $DBLIB->rawQueryOne("SELECT projectsLines.* FROM projectsLines INNER JOIN projects ON projects.projects_id = projectsLines.projects_id
    WHERE projectsLines_id = ? AND projectsLines.projects_id = ? AND projects.instances_id = ? AND projectsLines_kind = 'text' AND projectsLines_deleted = 0 AND projects_deleted = 0",
    [(int) $_POST['projectsLines_id'], (int) $_POST['projects_id'], $AUTH->data['instance']['instances_id']]);
$quantity = $line ? DispatchList::textCount($line) : 0;
if (!$quantity) materialFail("Line not found");
$values = [];
foreach (["prepared", "out", "back"] as $step) {
    if (!isset($_POST[$step])) continue;
    $count = filter_var($_POST[$step], FILTER_VALIDATE_INT, ["options" => ["min_range" => 0, "max_range" => $quantity]]);
    if ($count === false) materialFail("Between 0 and " . $quantity . " can be " . $step);
    $values["projectsLines_" . $step] = $count;
}
if (!$values) materialFail("Nothing to change");
$DBLIB->where("projectsLines_id", $line['projectsLines_id']);
if (!$DBLIB->update("projectsLines", $values)) finish(false, ["code" => "SAVE-FAIL", "message" => "Could not save"]);
$bCMS->auditLog("LINE-STEPS", "projectsLines", json_encode($values), $AUTH->data['users_userid'], null, $line['projects_id'], $line['projectsLines_id']);
finish(true, null, ["line" => array_intersect_key($values + $line, array_flip(["projectsLines_id", "projectsLines_prepared", "projectsLines_out", "projectsLines_back"])) + ["quantity" => $quantity]]);

/** @OA\Post(
 *     path="/projects/material/textSteps.php",
 *     summary="Set how many of a free text line are prepared, out and back",
 *     description="Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS",
 *     operationId="materialTextSteps",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="The line with its counts"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsLines_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="prepared", in="query", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="out", in="query", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="back", in="query", required="false", @OA\Schema(type="number")),
 * )
 */
