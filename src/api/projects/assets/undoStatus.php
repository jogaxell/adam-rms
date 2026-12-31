<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/scan.php';

/* Takes back the last scan on a job: puts the unit (and, for a case, what was in it) back to the status it had */
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS")) die("404");
$undo = json_decode((string) ($_POST['undo'] ?? ''), true);
if (!is_array($undo) or !array_key_exists('from', $undo) or !is_numeric($undo['to'] ?? null) or ($undo['from'] !== null and !is_numeric($undo['from']))
    or !is_array($undo['inside'] ?? [])) finish(false, ["code" => "PARAM-ERROR", "message" => "Nothing to undo"]);
// Marking a unit missing again is for those who check in
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN")) {
    $undo['missing'] = null;
    foreach ($undo['inside'] ?? [] as $key => $inside) if (is_array($inside)) $undo['inside'][$key]['missing'] = null;
}
if (!Warehouse::undo($undo, (int) $AUTH->data['instance']['instances_id'], (int) $AUTH->data['users_userid'], "scan undone", "PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS")) {
    finish(false, ["code" => "CONFLICT", "message" => "It was changed again since, so nothing was undone."]);
}
$unit = $DBLIB->rawQueryOne("SELECT projects_id FROM assetsAssignments WHERE assetsAssignments_id = ?", [(int) $undo['assetsAssignments_id']]); // Checked by undo()
scanRelease($undo, (int) $unit['projects_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/assets/undoStatus.php",
 *     summary="Undo a scan on a job",
 *     description="Puts back what setStatusBarcode.php or setStatusByTag.php changed, as long as nobody changed it since. Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS",
 *     operationId="undoAssetAssignmentStatus",
 *     tags={"project_assets"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="undo", in="query", description="The undo field of the scan's response, as JSON", required="true", @OA\Schema(type="string")),
 * )
 */
