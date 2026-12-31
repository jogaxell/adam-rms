<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_STATUSES:EDIT")) die("404");

$ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['order'] ?? [])))));
if ($ids) {
    $cases = implode(" ", array_map(fn($position) => "WHEN ? THEN $position", array_keys($ids)));
    $marks = implode(",", array_fill(0, count($ids), "?"));
    $DBLIB->rawQuery("UPDATE projectsStatuses SET projectsStatuses_rank = CASE projectsStatuses_id $cases END WHERE projectsStatuses_id IN ($marks) AND instances_id = ?", array_merge($ids, $ids, [$AUTH->data['instance']['instances_id']]));
    if ($DBLIB->getLastErrno()) finish(false);
}
$bCMS->auditLog("RANK-PROJECTSTATUSES", "projectsStatuses", "Set the order of project statuses", $AUTH->data['users_userid']);
finish(true);

/**
 *  @OA\Post(
 *      path="/instances/projectStatus/editPageRank.php",
 *      summary="Edit Project Status Order",
 *      description="Edit status flow order",
 *      operationId="editProjectStatusOrder",
 *      tags={"projectStatus"},
 *      @OA\Response(
 *          response="200",
 *          description="Success",
 *          @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *      @OA\Parameter(
 *          name="order",
 *          in="query",
 *          description="Array of Project Statuses",
 *          required="true",
 *          @OA\Schema(
 *              type="array",
 *          ),
 *      ),
 *  )
 */