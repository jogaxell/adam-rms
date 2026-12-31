<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS") || !isset($_POST['assetsAssignments_status']) || !(isset($_POST['assetsAssignments_id']) || isset($_POST['projects_id']))) finish(false);

// Units chosen on a job of this business, by id or all of a job's
if (isset($_POST['assetsAssignments_id'])) $DBLIB->where("assetsAssignments.assetsAssignments_id", $_POST['assetsAssignments_id'], is_array($_POST['assetsAssignments_id']) ? 'IN' : '=');
else $DBLIB->where("assetsAssignments.projects_id", $_POST['projects_id']);
$DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
$DBLIB->where("assetsAssignments.projectsLines_id IS NOT NULL");
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "INNER");
$DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "INNER");
$units = $DBLIB->get("assetsAssignments", null, ["assetsAssignments.assetsAssignments_id", "assetsAssignments.assets_id", "assetsAssignments.projects_id", "assetsAssignments.assetsAssignmentsStatus_id", "assets.instances_id", "assets.assets_isCase"]);
if (!$units) finish(false);

// Another business's assets only for those who may change statuses there too
require_once __DIR__ . '/../../../common/libs/Booking/Warehouse.php';
$denied = array_values(array_filter($units, fn($unit) => !Warehouse::mayHandle((int) $unit['instances_id'])));
if ($denied) {
    $units = array_values(array_filter($units, fn($unit) => Warehouse::mayHandle((int) $unit['instances_id'])));
    if (!$units) finish(false, ["message" => $bCMS->sanitizeString(Warehouse::refusal((int) $denied[0]['instances_id'])), "code" => "NOPERMISSION"]);
}

// A status belongs to one business, so a selection of several businesses' assets only changes those it fits
$DBLIB->where("assetsAssignmentsStatus_id", $_POST['assetsAssignments_status']);
$DBLIB->where("instances_id", array_unique(array_column($units, 'instances_id')), "IN");
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$status = $DBLIB->get("assetsAssignmentsStatus", null, ["instances_id", "assetsAssignmentsStatus_step"]);
$valid = array_column($status, 'instances_id');
$units = array_filter($units, fn($unit) => in_array($unit['instances_id'], $valid));
if (!$units) finish(false, ["message" => "Status not found", "code" => "STATUSNOTFOUND"]);

// As when scanned: what maintenance or a failed inspection blocks doesn't leave the warehouse
$skipped = [];
if (in_array($status[0]['assetsAssignmentsStatus_step'], ['prepared', 'out'], true)) {
    require_once __DIR__ . '/../../../common/libs/Booking/AssetInfo.php';
    $moving = array_filter($units, fn($unit) => $unit['assetsAssignmentsStatus_id'] != $_POST['assetsAssignments_status']);
    $marks = AssetInfo::marks(array_column($moving, 'assets_id'));
    foreach ($moving as $key => $unit) {
        if (!$marks[$unit['assets_id']]['COUNT']['BLOCK']) continue;
        $skipped[] = (int) $unit['assetsAssignments_id'];
        unset($units[$key]);
    }
    if (!$units) finish(false, ["message" => "Not changed: blocked by maintenance or a failed inspection.", "code" => "BLOCKED"]);
}
$ids = array_column($units, 'assetsAssignments_id');
// Asked for when a case takes what is in it along, as a scan does
if (($_POST['withContents'] ?? '') === '1') {
    require_once __DIR__ . '/../../../common/libs/Booking/Cases.php';
    foreach ($units as $unit) {
        if ($unit['assets_isCase']) $ids = array_merge($ids, array_column(Cases::onJob((int) $unit['projects_id'], (int) $unit['assets_id']), 'assetsAssignments_id'));
    }
    $ids = array_values(array_diff(array_unique($ids), $skipped));
}

$DBLIB->where("assetsAssignments_id", $ids, "IN");
$DBLIB->update("assetsAssignments", ["assetsAssignmentsStatus_id" => $_POST['assetsAssignments_status']]);
// A status that means it is back also means it isn't missing any more
$DBLIB->where("assetsAssignments_id", $ids, "IN");
$DBLIB->where("assetsAssignments_missing IS NOT NULL");
$DBLIB->where("assetsAssignmentsStatus_id IN (SELECT assetsAssignmentsStatus_id FROM assetsAssignmentsStatus WHERE assetsAssignmentsStatus_step = 'back')");
$DBLIB->update("assetsAssignments", ["assetsAssignments_missing" => null]);
$name = $DBLIB->rawQueryOne("SELECT assetsAssignmentsStatus_name FROM assetsAssignmentsStatus WHERE assetsAssignmentsStatus_id = ?", [$_POST['assetsAssignments_status']])['assetsAssignmentsStatus_name'];
foreach ($DBLIB->rawQuery("SELECT assetsAssignments.projects_id, assets.assets_id, assets.assets_tag FROM assetsAssignments INNER JOIN assets ON assets.assets_id = assetsAssignments.assets_id
    WHERE assetsAssignments_id IN (" . implode(",", array_map('intval', $ids)) . ")") as $unit) $bCMS->auditLog("EDIT-STATUS", "assetsAssignments", $unit['assets_tag'] . " set to " . $name . " by hand", $AUTH->data['users_userid'], null, $unit['projects_id'], $unit['assets_id']);

// Where they are now, recorded as a scan would
$noLocation = [];
if (in_array($_POST['locationStrategy'] ?? null, ['project', 'storage', 'other'], true)) {
    require_once __DIR__ . '/locationCommon.php';
    $project = $DBLIB->rawQueryOne("SELECT projects_id, projects_name, locations_id FROM projects WHERE projects_id = ?", [reset($units)['projects_id']]);
    $strategy = $_POST['locationStrategy'];
    // What is back isn't at the venue any more
    if ($strategy === 'project' and $status[0]['assetsAssignmentsStatus_step'] === 'back') $strategy = 'storage';
    $recorded = recordLocations($project, $ids, $strategy, (int) ($_POST['locations_id'] ?? 0));
    $noLocation = is_string($recorded) ? [["assets_tag" => null, "reason" => $recorded]] : $recorded[1];
}
finish(true, null, ["noLocation" => $noLocation, "skipped" => $skipped, "denied" => array_map(fn($unit) => (int) $unit['assetsAssignments_id'], $denied)]);

/** @OA\Post(
 *     path="/projects/assets/setStatus.php", 
 *     summary="Set Asset Assignment Status", 
 *     description="Set the status for an asset assignment  
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS
", 
 *     operationId="setAssetAssignmentStatus", 
 *     tags={"project_assets"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="assetsAssignments_status",
 *         in="query",
 *         description="Status",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="assetsAssignments_id",
 *         in="query",
 *         description="Asset Assignment ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projects_id",
 *         in="query",
 *         description="Project ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="status_is_order",
 *         in="query",
 *         description="Whether the status is an ordering rather than a status",
 *         required="false", 
 *         @OA\Schema(
 *             type="boolean"), 
 *         ), 
 * )
 */