<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectFinance.php';
require_once __DIR__ . '/common.php';

/*
 * Saves changes to several free text lines of one project at once (fork), from the inline fields of the asset list:
 * changes is JSON [{"id": projectsFreeLines_id, "name"?, "quantity"?, "unitPrice"?, "discount"?, "comment"?}].
 * Everything is checked first, so either all of it is saved or nothing is.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$currencyCode = $AUTH->data['instance']['instances_config_currency'];
$changes = json_decode((string) ($_POST['changes'] ?? ''), true);
if (!is_array($changes) or count($changes) < 1 or count($changes) > 1000) finish(false, ["code" => "PARAM-ERROR", "message" => "No changes to save"]);

$projectId = null;
$plan = [];
foreach ($changes as $change) {
    if (!is_array($change) or !isset($change['id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid change"]);
    foreach (array_keys($change) as $key) if (!in_array($key, ["id", "name", "quantity", "unitPrice", "discount", "comment"], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid change"]);
    $DBLIB->where("projectsFreeLines.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsFreeLines.projectsFreeLines_deleted", 0);
    $DBLIB->where("projectsFreeLines.projectsFreeLines_id", $change['id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->join("projects", "projectsFreeLines.projects_id=projects.projects_id", "LEFT");
    $line = $DBLIB->getOne("projectsFreeLines", ["projectsFreeLines.*"]);
    if (!$line) finish(false, ["code" => "NOT-FOUND", "message" => "Free text line not found"]);
    if ($projectId === null) $projectId = $line['projects_id'];
    elseif ($projectId != $line['projects_id']) finish(false, ["code" => "PARAM-ERROR", "message" => "The lines must all be on one project"]);
    $checked = freeLineValues($change, $line, $currencyCode);
    if (isset($checked['error'])) finish(false, ["code" => "PARAM-ERROR", "message" => "\"" . $line['projectsFreeLines_name'] . "\": " . $checked['error']]);
    $plan[] = [$line, $checked['data']];
}

$DBLIB->startTransaction();
$cacher = new projectFinanceCacher($projectId);
foreach ($plan as [$line, $data]) {
    $DBLIB->where("projectsFreeLines_id", $line['projectsFreeLines_id']);
    if (!$DBLIB->update("projectsFreeLines", $data)) {
        $DBLIB->rollback();
        finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the lines"]);
    }
    freeLineCacheAdjust($cacher, $line, $currencyCode, true);
    freeLineCacheAdjust($cacher, $data, $currencyCode);
    $bCMS->auditLog("EDIT-FREE-LINE", "projectsFreeLines", json_encode($data), $AUTH->data['users_userid'], null, $projectId, $line['projectsFreeLines_id']);
}
if (!$cacher->save()) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-ERROR", "message" => "Could not update the project's totals"]);
}
$DBLIB->commit();
finish(true, null, ["saved" => count($plan)]);

/** @OA\Post(
 *     path="/projects/freeLines/editMany.php",
 *     summary="Edit Free Text Lines",
 *     description="Save changes to several free text lines of one project at once; all or nothing.
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS
",
 *     operationId="editFreeLines",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="changes", in="query", description="JSON [{id, name?, quantity?, unitPrice?, discount?, comment?}]", required="true", @OA\Schema(type="string")),
 * )
 */
