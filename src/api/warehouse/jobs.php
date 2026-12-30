<?php
require_once __DIR__ . '/jobCommon.php';

/* The jobs of the scanner page: to check out, or with something out to check in */
$back = ($_POST['mode'] ?? '') === 'checkin';
if (!$AUTH->instancePermissionCheck(jobPermission($back))) die("404");
finish(true, null, ["jobs" => Packing::jobs((int) $AUTH->data['instance']['instances_id'], $back)]);

/** @OA\Post(
 *     path="/warehouse/jobs.php",
 *     summary="Jobs to pack or to check in",
 *     description="Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS, or PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN with mode=checkin",
 *     operationId="warehouseJobs",
 *     tags={"warehouse"},
 *     @OA\Response(response="200", description="jobs, each with id, number, name, client, start, end, group (soon, later or gone; with mode=checkin due or out), short, overdue and how many units there are in total, picked, out, back and missing"),
 *     @OA\Parameter(name="mode", in="query", description="checkin for jobs with something out", required="false", @OA\Schema(type="string")),
 * )
 */
