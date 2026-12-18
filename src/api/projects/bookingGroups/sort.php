<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

/*
 * Puts a project's booking groups in a new order (fork): order is a list of projectsBookingGroups_id, first first.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS") or !isset($_POST['order']) or !is_array($_POST['order'])) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id'] ?? 0);
$project = $DBLIB->getOne("projects", ["projects_id"]);
if (!$project) finish(false, ["code" => "NOT-FOUND", "message" => "Project not found"]);

foreach (array_values($_POST['order']) as $rank => $id) {
    $DBLIB->where("projects_id", $project['projects_id']);
    $DBLIB->where("projectsBookingGroups_id", $id);
    $DBLIB->update("projectsBookingGroups", ["projectsBookingGroups_rank" => $rank]);
}
finish(true);

/** @OA\Post(
 *     path="/projects/bookingGroups/sort.php",
 *     summary="Sort Booking Groups",
 *     description="Set the order of a project's booking groups.
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS
",
 *     operationId="sortBookingGroups",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projects_id", in="query", description="Project ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="order", in="query", description="Group IDs in order", required="true", @OA\Schema(type="array", @OA\Items(type="number"))),
 * )
 */
