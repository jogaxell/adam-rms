<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectFinance.php';

/*
 * Removes a free text line from a project (fork), taking it out of the finance cache.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS") or !isset($_POST['projectsFreeLines_id'])) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$DBLIB->where("projectsFreeLines.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsFreeLines.projectsFreeLines_deleted", 0);
$DBLIB->where("projectsFreeLines.projectsFreeLines_id", $_POST['projectsFreeLines_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->join("projects", "projectsFreeLines.projects_id=projects.projects_id", "LEFT");
$line = $DBLIB->getOne("projectsFreeLines", ["projectsFreeLines.*"]);
if (!$line) finish(false, ["code" => "NOT-FOUND", "message" => "Free text line not found"]);

$DBLIB->startTransaction();
$DBLIB->where("projectsFreeLines_id", $line['projectsFreeLines_id']);
if (!$DBLIB->update("projectsFreeLines", ["projectsFreeLines_deleted" => 1])) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-ERROR", "message" => "Could not remove the line"]);
}
$totals = projectFinance::freeLineTotals($line, $AUTH->data['instance']['instances_config_currency']);
$cacher = new projectFinanceCacher($line['projects_id']);
$cacher->adjust('projectsFinanceCache_equipmentSubTotal', $totals['price'], true);
$cacher->adjust('projectsFinanceCache_equiptmentDiscounts', $totals['price']->subtract($totals['discountPrice']), true);
$cacher->adjust('projectsFinanceCache_mass', $line['projectsFreeLines_mass'] === null ? 0.0 : round((float) $line['projectsFreeLines_mass'] * (float) $line['projectsFreeLines_quantity'], 2), true);
if (!$cacher->save()) {
    $DBLIB->rollback();
    finish(false, ["code" => "SAVE-ERROR", "message" => "Could not update the project's totals"]);
}
$DBLIB->commit();
$bCMS->auditLog("DELETE-FREE-LINE", "projectsFreeLines", $line['projectsFreeLines_name'], $AUTH->data['users_userid'], null, $line['projects_id'], $line['projectsFreeLines_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/freeLines/delete.php",
 *     summary="Delete Free Text Line",
 *     description="Remove a free text line from a project.
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS
",
 *     operationId="deleteFreeLine",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projectsFreeLines_id", in="query", description="Line ID", required="true", @OA\Schema(type="number")),
 * )
 */
