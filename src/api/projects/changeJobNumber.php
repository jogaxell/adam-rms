<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/*
 * Sets a project's custom job number (fork), shown instead of its ID. An empty number goes back to the ID.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:EDIT:JOB_NUMBER") or !isset($_POST['projects_id'])) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id']);
$project = $DBLIB->getOne("projects", ["projects_id", "projects_number"]);
if (!$project) finish(false, ["code" => "NOT-FOUND", "message" => "Project not found"]);

$checked = $bCMS->validateJobNumber($_POST['projects_number'] ?? '', $AUTH->data['instance']['instances_id'], $project['projects_id']);
if (isset($checked['error'])) finish(false, ["code" => "PARAM-ERROR", "message" => $checked['error']]);
if ($checked['number'] === $project['projects_number']) finish(true, null, ["projects_number" => $checked['number']]);
if (!$bCMS->saveJobNumber($project['projects_id'], $checked)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the job number"]);

$bCMS->auditLog("UPDATE-JOB-NUMBER", "projects", $checked['number'] === null ? "Removed the job number" : "Set the job number to " . $checked['number'], $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true, null, ["projects_number" => $checked['number']]);

/** @OA\Post(
 *     path="/projects/changeJobNumber.php",
 *     summary="Change Job Number",
 *     description="Set the custom job number of a project, shown instead of its ID (letters, digits and - _ / ., at most 50, unique in the business). An empty number goes back to the ID.
Requires Instance Permission PROJECTS:EDIT:JOB_NUMBER
",
 *     operationId="changeJobNumber",
 *     tags={"projects"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(
 *                 type="object",
 *                 @OA\Property(property="result", type="boolean", description="Whether the request was successful"),
 *                 @OA\Property(property="response", type="object", @OA\Property(property="projects_number", type="string", description="The saved job number, or null")),
 *             ),
 *         ),
 *     ),
 *     @OA\Parameter(name="projects_id", in="query", description="Project ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projects_number", in="query", description="Job number, or empty for the project ID", required="false", @OA\Schema(type="string")),
 * )
 */
