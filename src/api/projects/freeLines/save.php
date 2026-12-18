<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectFinance.php';
require_once __DIR__ . '/common.php';

/*
 * Adds a free text line to a project's material list, or changes one when projectsFreeLines_id is given (fork):
 * an item that isn't an asset, with its own quantity, unit price (for the whole project), discount, comment,
 * optional mass per unit and booking group. It counts towards the equipment totals, so the finance cache moves
 * by the difference.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$instanceId = $AUTH->data['instance']['instances_id'];
$currencyCode = $AUTH->data['instance']['instances_config_currency'];

$DBLIB->where("projects.instances_id", $instanceId);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id'] ?? 0);
$project = $DBLIB->getOne("projects", ["projects_id"]);
if (!$project) finish(false, ["code" => "NOT-FOUND", "message" => "Project not found"]);

$existing = null;
if (isset($_POST['projectsFreeLines_id']) and $_POST['projectsFreeLines_id'] !== '') {
    $DBLIB->where("projectsFreeLines_id", $_POST['projectsFreeLines_id']);
    $DBLIB->where("projects_id", $project['projects_id']);
    $DBLIB->where("projectsFreeLines_deleted", 0);
    $existing = $DBLIB->getOne("projectsFreeLines");
    if (!$existing) finish(false, ["code" => "NOT-FOUND", "message" => "Free text line not found"]);
}

$checked = freeLineValues([
    "name" => $_POST['projectsFreeLines_name'] ?? '',
    "quantity" => $_POST['projectsFreeLines_quantity'] ?? '1',
    "unitPrice" => $_POST['projectsFreeLines_unitPrice'] ?? '',
    "discount" => $_POST['projectsFreeLines_discount'] ?? '',
    "comment" => $_POST['projectsFreeLines_comment'] ?? '',
    "mass" => $_POST['projectsFreeLines_mass'] ?? '',
], $existing, $currencyCode);
if (isset($checked['error'])) finish(false, ["code" => "PARAM-ERROR", "message" => $checked['error']]);

$groupId = null;
if (isset($_POST['projectsBookingGroups_id']) and $_POST['projectsBookingGroups_id'] !== '') {
    $DBLIB->where("projectsBookingGroups_id", $_POST['projectsBookingGroups_id']);
    $DBLIB->where("projects_id", $project['projects_id']);
    $DBLIB->where("projectsBookingGroups_deleted", 0);
    $group = $DBLIB->getOne("projectsBookingGroups", ["projectsBookingGroups_id"]);
    if (!$group) finish(false, ["code" => "PARAM-ERROR", "message" => "Please choose one of this project's groups"]);
    $groupId = (int) $group['projectsBookingGroups_id'];
}

$data = ["projectsBookingGroups_id" => $groupId] + $checked['data'];

$DBLIB->startTransaction();
if ($existing) {
    $DBLIB->where("projectsFreeLines_id", $existing['projectsFreeLines_id']);
    if (!$DBLIB->update("projectsFreeLines", $data)) {
        $DBLIB->rollback();
        finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the line"]);
    }
    $id = (int) $existing['projectsFreeLines_id'];
} else {
    $DBLIB->where("projects_id", $project['projects_id']);
    $data['projectsFreeLines_rank'] = (int) $DBLIB->getValue("projectsFreeLines", "COALESCE(MAX(projectsFreeLines_rank), -1)") + 1;
    $data['projects_id'] = $project['projects_id'];
    $data['instances_id'] = $instanceId;
    $id = $DBLIB->insert("projectsFreeLines", $data);
    if (!$id) {
        $DBLIB->rollback();
        finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the line"]);
    }
}

// The finance cache moves by what changed: the line's price, its discount and its mass
$cacher = new projectFinanceCacher($project['projects_id']);
freeLineCacheAdjust($cacher, $data, $currencyCode);
if ($existing) freeLineCacheAdjust($cacher, $existing, $currencyCode, true);
if (!$cacher->save()) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-ERROR", "message" => "Could not update the project's totals"]);
}
$DBLIB->commit();
$bCMS->auditLog($existing ? "EDIT-FREE-LINE" : "ADD-FREE-LINE", "projectsFreeLines", json_encode($data), $AUTH->data['users_userid'], null, $project['projects_id'], $id);
finish(true, null, ["projectsFreeLines_id" => $id]);

/** @OA\Post(
 *     path="/projects/freeLines/save.php",
 *     summary="Save Free Text Line",
 *     description="Add a free text line to a project's material list, or change one when projectsFreeLines_id is given.
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS
",
 *     operationId="saveFreeLine",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projects_id", in="query", description="Project ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsFreeLines_id", in="query", description="Line to change", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsFreeLines_name", in="query", description="Text", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsFreeLines_quantity", in="query", description="Amount, up to 2 decimals (default 1)", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsFreeLines_unitPrice", in="query", description="Price per unit for the whole project, e.g. 49.90 (may be negative)", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsFreeLines_discount", in="query", description="Discount in percent", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsFreeLines_comment", in="query", description="Comment", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsFreeLines_mass", in="query", description="Mass per unit in kg", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="projectsBookingGroups_id", in="query", description="Booking group (empty for none)", required="false", @OA\Schema(type="number")),
 * )
 */
