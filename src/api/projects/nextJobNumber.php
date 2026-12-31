<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/jobNumbers.php';

/* The job number a new project would get (fork), for the New Project form. Nothing is taken. */
if (!$AUTH->instancePermissionCheck("PROJECTS:CREATE")) die("404");

$parent = null;
if (isset($_POST['projects_parent_project_id']) and !in_array($_POST['projects_parent_project_id'], ["", "-1"], true)) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_deleted", 0);
    $DBLIB->where("projects_id", $_POST['projects_parent_project_id']);
    $parent = $DBLIB->getOne("projects", ["projects_id", "projects_number"]);
    if (!$parent) finish(false, ["code" => "PARAM-ERROR", "message" => "Parent project not found"]);
}
finish(true, null, ["number" => JobNumbers::preview($AUTH->data['instance'], $parent)]);

/** @OA\Post(
 *     path="/projects/nextJobNumber.php",
 *     summary="Next Job Number",
 *     description="The job number a project created now would get, or null when the business has no format.
Requires Instance Permission PROJECTS:CREATE
",
 *     operationId="nextJobNumber",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success: number"),
 *     @OA\Parameter(name="projects_parent_project_id", in="query", description="Parent project, for a sub-job", required="false", @OA\Schema(type="number")),
 * )
 */
