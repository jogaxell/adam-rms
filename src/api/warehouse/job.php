<?php
require_once __DIR__ . '/jobCommon.php';

/* A job's lines with how many are picked, out and back */
if (!$AUTH->instancePermissionCheck(jobPermission(false)) and !$AUTH->instancePermissionCheck(jobPermission(true))) die("404");
finish(true, null, Packing::job(jobProject()));

/** @OA\Post(
 *     path="/warehouse/job.php",
 *     summary="What a job needs from the warehouse",
 *     description="Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS or PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN",
 *     operationId="warehouseJob",
 *     tags={"warehouse"},
 *     @OA\Response(response="200", description="job (id, number, name and counts) and sections, each with name and rows: id, kind, name, quantity, comment, depth, may, short, subHired, suppliers (name, quantity), owner (another business whose stock it is), problems, units (tag, rank: 0 to pick, 1 prepared, 2 out, 3 back, and missing), total, picked, out, back and missing"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 * )
 */
