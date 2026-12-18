<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/dashboardTimeline.php';

/*
 * The dashboard timeline (fork) for the days from start: live jobs with their resources, and the people and
 * vehicles booked (with PROJECTS:RESOURCES:VIEW).
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$start = (string) ($_POST['start'] ?? date("Y-m-d"));
$date = DateTime::createFromFormat('!Y-m-d', $start);
if (!$date or $date->format('Y-m-d') !== $start) finish(false, ["code" => "PARAM-ERROR", "message" => "Please give a start date"]);
$days = (int) ($_POST['days'] ?? 10);
if ($days < 1 or $days > 31) finish(false, ["code" => "PARAM-ERROR", "message" => "The timeline shows 1 to 31 days"]);

finish(true, null, dashboardTimeline::timeline($AUTH->data['instance']['instances_id'], $start, $days, $AUTH->instancePermissionCheck("PROJECTS:RESOURCES:VIEW")));

/** @OA\Post(
 *     path="/dashboard/timeline.php",
 *     summary="Dashboard Timeline",
 *     description="Live jobs, their resources and the people and vehicles booked, for days from start.
Requires Instance Permission PROJECTS:VIEW (resources: PROJECTS:RESOURCES:VIEW)
",
 *     operationId="dashboardTimeline",
 *     tags={"resources"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="start", in="query", description="First day, Y-m-d (default today)", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="days", in="query", description="Number of days, 1-31 (default 10)", required="false", @OA\Schema(type="number")),
 * )
 */
