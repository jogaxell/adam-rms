<?php
require_once __DIR__ . '/../projects/assets/pickCommon.php';
require_once __DIR__ . '/jobCommon.php';

/* The units of a line that can be set to a status by hand */
finish(true, null, ["units" => penCandidates(...jobLine())]);

/** @OA\Post(
 *     path="/warehouse/penUnits.php",
 *     summary="Units of a line to set without scanning",
 *     description="Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS, or PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN for a status whose step is back",
 *     operationId="warehousePenUnits",
 *     tags={"warehouse"},
 *     @OA\Response(response="200", description="units, each with assets_id, tag, location, chosen, reason (why it can't be set) and warning"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsLines_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="status", in="query", required="true", @OA\Schema(type="number")),
 * )
 */
