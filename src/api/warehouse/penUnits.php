<?php
require_once __DIR__ . '/../projects/assets/pickCommon.php';
require_once __DIR__ . '/jobCommon.php';

/* The units of a line that can be set to a status by hand, for the user to tick */
[$project, $line, $status] = jobLine();
$step = $status['assetsAssignmentsStatus_step'];
$mayChoose = ($line['projectsLines_kind'] === 'type' and $step !== 'back' and $line['projectsLines_perCase'] === null and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN"));
finish(true, null, ["open" => $mayChoose ? pickOpen($line) : 0, "units" => penCandidates($project, $line, $status), "subHires" => array_values(penSubHires($line, $step))]);

/** @OA\Post(
 *     path="/warehouse/penUnits.php",
 *     summary="Units of a line to set without scanning",
 *     description="Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS, or PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN for a status whose step is back",
 *     operationId="warehousePenUnits",
 *     tags={"warehouse"},
 *     @OA\Response(response="200", description="open (how many more can be chosen for the line), units, each with assets_id, tag, location, chosen, reason (why it can't be set) and warning, and subHires (id, supplier, left, prepared, out, back)"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsLines_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="status", in="query", required="true", @OA\Schema(type="number")),
 * )
 */
