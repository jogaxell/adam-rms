<?php
require_once __DIR__ . '/jobNumberCommon.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die("404");

["settings" => $settings, "next" => $next] = submittedJobNumberFormat();
if (!$settings['instances_jobNumberFormat']) finish(true, null, ["number" => null, "next" => null, "subJob" => null]);
$counter = JobNumbers::counter($settings['instances_id'], $settings['instances_jobNumberReset']);
$number = JobNumbers::preview($settings, null, $next ?? $counter);
$subJob = $settings['instances_jobNumberSubJobs'] === "own" ? null : JobNumbers::preview($settings, ["projects_id" => 0, "projects_number" => $number]);
finish(true, null, ["number" => $number, "next" => $counter, "subJob" => $subJob]);

/** @OA\Post(
 *     path="/instances/previewJobNumberFormat.php",
 *     summary="Preview Job Number Format",
 *     description="The job number the next new project would get with these settings, and the counter now. Nothing is saved.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:VIEW
",
 *     operationId="previewJobNumberFormat",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="Success: number, next, subJob"),
 *     @OA\Parameter(name="format", in="query", description="e.g. DV-{YY}{NNN}; empty for the project ID", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="reset", in="query", description="never, year or month", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="subJobs", in="query", description="own, letters or numbers", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="next", in="query", description="Counter value to preview from", required="false", @OA\Schema(type="number")),
 * )
 */
