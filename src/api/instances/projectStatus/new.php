<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_STATUSES:CREATE")) die("404");

$in = [];
foreach ($_POST['formData'] ?? [] as $item) $in[$item['name']] = $item['value'];
if (trim($in['projectsStatuses_name'] ?? '') === '') finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the status a name"]);
$effect = $in['projectsStatuses_stockEffect'] ?? 'hold';
if (!in_array($effect, ['hold', 'book', 'release'], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown stock effect"]);

$row = [
    "instances_id" => $AUTH->data['instance']['instances_id'],
    "projectsStatuses_name" => trim($in['projectsStatuses_name']),
    "projectsStatuses_description" => $in['projectsStatuses_description'] ?? '',
    "projectsStatuses_fontAwesome" => $in['projectsStatuses_fontAwesome'] ?? null,
    "projectsStatuses_foregroundColour" => $in['projectsStatuses_foregroundColour'] ?? '#000000',
    "projectsStatuses_backgroundColour" => $in['projectsStatuses_backgroundColour'] ?? '#F5F5F5',
    "projectsStatuses_assetsReleased" => in_array($in['projectsStatuses_assetsReleased'] ?? 0, [1, '1', 'on'], true) ? 1 : 0,
    "projectsStatuses_stockEffect" => $effect,
];
if (!$DBLIB->insert("projectsStatuses", $row)) finish(false);

$bCMS->auditLog("INSERT", "projectsStatuses", json_encode($row), $AUTH->data['users_userid']);
finish(true);

/**
 *  @OA\Post(
 *      path="/instances/projectStatus/new.php",
 *      summary="Create Project Status",
 *      description="Create new Project Status. projectsStatuses_stockEffect is hold, book or release (default hold)",
 *      operationId="createProjectStatus",
 *      tags={"projectStatus"},
 *      @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *      @OA\Parameter(name="formData", in="query", description="Project Status Data", required="true", @OA\Schema(type="object")),
 *  )
 */
