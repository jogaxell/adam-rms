<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_STATUSES:EDIT")) die("404");

$in = [];
foreach ($_POST['formData'] ?? [] as $item) $in[$item['name']] = $item['value'];
$status = null;
if (isset($in['projectsStatuses_id'])) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsStatuses_deleted", 0);
    $DBLIB->where("projectsStatuses_id", $in['projectsStatuses_id']);
    $status = $DBLIB->getOne("projectsStatuses");
}
if (!$status) finish(false, ["code" => "PARAM-ERROR", "message" => "Status not found"]);

$new = [];
foreach (["projectsStatuses_name", "projectsStatuses_description", "projectsStatuses_fontAwesome", "projectsStatuses_foregroundColour", "projectsStatuses_backgroundColour"] as $column) {
    if (array_key_exists($column, $in)) $new[$column] = $in[$column];
}
if (isset($new['projectsStatuses_name']) and trim($new['projectsStatuses_name']) === '') finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the status a name"]);
if (array_key_exists('projectsStatuses_assetsReleased', $in)) $new['projectsStatuses_assetsReleased'] = in_array($in['projectsStatuses_assetsReleased'], [1, '1', 'on'], true) ? 1 : 0;
if (($in['projectsStatuses_deleted'] ?? null) == 1) $new['projectsStatuses_deleted'] = 1;
if (isset($in['projectsStatuses_stockEffect'])) {
    if (!in_array($in['projectsStatuses_stockEffect'], ['hold', 'book', 'release'], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown stock effect"]);
    $new['projectsStatuses_stockEffect'] = $in['projectsStatuses_stockEffect'];
}

// Jobs with this status whose booking time no longer matches the new effect (see BookingAvailability::bookedSince)
$jobs = 0;
$effect = $new['projectsStatuses_stockEffect'] ?? $status['projectsStatuses_stockEffect'];
if ($effect !== $status['projectsStatuses_stockEffect']) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsStatuses_id", $status['projectsStatuses_id']);
    $DBLIB->where("projects_booked", null, $effect === 'book' ? "IS" : "IS NOT");
    $jobs = (int) $DBLIB->getValue("projects", "count(*)");
    if ($jobs and empty($_POST['confirmed'])) finish(true, false, ["needsConfirm" => $jobs]);
}

$DBLIB->startTransaction();
$DBLIB->where("projectsStatuses_id", $status['projectsStatuses_id']);
if ($new) $DBLIB->update("projectsStatuses", $new);
if ($jobs) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsStatuses_id", $status['projectsStatuses_id']);
    $DBLIB->where("projects_booked", null, $effect === 'book' ? "IS" : "IS NOT");
    $DBLIB->update("projects", ["projects_booked" => $effect === 'book' ? date('Y-m-d H:i:s') : null]);
}
if ($DBLIB->getLastErrno()) {
    $DBLIB->rollback();
    finish(false);
}
$DBLIB->commit();

$bCMS->auditLog("EDIT", "projectsStatuses", json_encode($new + ["jobs" => $jobs]), $AUTH->data['users_userid']);
finish(true, false, ["jobs" => $jobs]);

/**
 *  @OA\Post(
 *      path="/instances/projectStatus/edit.php",
 *      summary="Edit Project Status",
 *      description="Edit Project Status details. If projectsStatuses_stockEffect (hold, book, release) changes and jobs with this status would get a different projects_booked, the response is {needsConfirm: number of jobs} until confirmed=1 is sent",
 *      operationId="editProjectStatus",
 *      tags={"projectStatus"},
 *      @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *      @OA\Parameter(name="formData", in="query", description="Project Status Data", required="true", @OA\Schema(type="object")),
 *      @OA\Parameter(name="confirmed", in="query", description="1 to accept the change to existing jobs", @OA\Schema(type="integer")),
 *  )
 */
