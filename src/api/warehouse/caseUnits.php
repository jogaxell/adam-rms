<?php
require_once __DIR__ . '/../projects/assets/pickCommon.php';
require_once __DIR__ . '/jobCommon.php';

/* What can go into a case that isn't fixed, once it is picked or out: for the user to scan or tick */
[, $case, $lines] = caseLines();
finish(true, null, ["case" => ["assets_id" => (int) $case['assets_id'], "tag" => $case['assets_tag'], "step" => $case['assetsAssignmentsStatus_step']], "lines" => array_map(fn($line) => ["id" => (int) $line['line']['projectsLines_id'], "name" => $line['line']['name'], "limit" => $line['line']['limit'],
    "open" => $line['open'], "units" => array_values($line['candidates'])], $lines)]);

/** @OA\Post(
 *     path="/warehouse/caseUnits.php",
 *     summary="Units that can go into a case",
 *     description="Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS",
 *     operationId="warehouseCaseUnits",
 *     tags={"warehouse"},
 *     @OA\Response(response="200", description="case, and lines with id, name, limit (how many more go into it), open (how many can still be chosen for the line) and units as in penUnits.php"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="case", in="query", description="assets_id of the case", required="true", @OA\Schema(type="number")),
 * )
 */
