<?php
require_once __DIR__ . '/jobNumberCommon.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) die("404");
if (!isset($_POST['format'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

["settings" => $settings, "next" => $next] = submittedJobNumberFormat();
$instanceId = $settings['instances_id'];
unset($settings['instances_id']);
$DBLIB->where("instances_id", $instanceId);
if (!$DBLIB->update("instances", $settings, 1)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the job number format"]);
// The counter only when it was changed, so saving the form doesn't wind it back
if ($next !== null) JobNumbers::setCounter($instanceId, $settings['instances_jobNumberReset'], $next);
$bCMS->auditLog("EDIT", "instances", json_encode($settings + ($next !== null ? ["jobNumberNext" => $next] : [])), $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/instances/editJobNumberFormat.php",
 *     summary="Edit Job Number Format",
 *     description="How new projects of the business are numbered.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
",
 *     operationId="editJobNumberFormat",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="format", in="query", description="e.g. DV-{YY}{NNN}; empty for the project ID", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="reset", in="query", description="never (default), year or month", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="subJobs", in="query", description="own (default), letters or numbers", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="next", in="query", description="Sets the counter for the current period", required="false", @OA\Schema(type="number")),
 * )
 */
