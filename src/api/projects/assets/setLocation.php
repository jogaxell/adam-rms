<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS") || !isset($_POST['projects_id'], $_POST['strategy']) || !is_array($_POST['assetsAssignments_id'] ?? null) || !$_POST['assetsAssignments_id']) finish(false, ["code" => "MISSINGFIELDS", "message" => "Missing required fields"]);
$strategy = $_POST['strategy'];
if (!in_array($strategy, ['project', 'storage', 'other'], true)) finish(false, ["code" => "INVALIDSTRATEGY", "message" => "Invalid strategy"]);
if ($strategy === 'other' && !is_numeric($_POST['locations_id'] ?? null)) finish(false, ["code" => "MISSINGFIELDS", "message" => "locations_id required for 'other' strategy"]);

$DBLIB->where("projects_id", (int) $_POST['projects_id']);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
$project = $DBLIB->getOne("projects", ["projects_id", "projects_name", "locations_id"]);
if (!$project) finish(false, ["code" => "NOTFOUND", "message" => "Project not found"]);
if ($strategy === 'project' && !$project['locations_id']) finish(false, ["code" => "NOVENUEASSIGNED", "message" => "This project has no venue assigned"]);

// Only units chosen on this job
$DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "INNER");
$DBLIB->where("assetsAssignments.assetsAssignments_id", array_map('intval', $_POST['assetsAssignments_id']), "IN");
$DBLIB->where("assetsAssignments.projects_id", $project['projects_id']);
$DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
$DBLIB->where("assetsAssignments.projectsLines_id IS NOT NULL");
$DBLIB->where("assets.assets_deleted", 0);
$units = $DBLIB->get("assetsAssignments", null, ["assetsAssignments.assetsAssignments_id", "assets.assets_id", "assets.assets_tag", "assets.assets_storageLocation", "assets.instances_id"]);

// Another business's assets only move for those who may change statuses there too
require_once __DIR__ . '/../../../common/libs/Booking/Warehouse.php';
$denied = array_column(array_filter($units, fn($unit) => !Warehouse::mayHandle((int) $unit['instances_id'])), 'assets_tag', 'assetsAssignments_id');
$units = array_values(array_filter($units, fn($unit) => !isset($denied[$unit['assetsAssignments_id']])));

// The other location must belong to the job's business or one whose asset is selected
if ($strategy === 'other') {
    $DBLIB->where("locations_id", (int) $_POST['locations_id']);
    $DBLIB->where("instances_id", array_unique([(int) $AUTH->data['instance']['instances_id'], ...array_column($units, 'instances_id')]), "IN");
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("locations_archived", 0);
    if (!$DBLIB->getOne("locations", ["locations_id"])) finish(false, ["code" => "INVALIDLOCATION", "message" => "Location not found"]);
}
$target = fn($unit) => match ($strategy) {'project' => (int) $project['locations_id'], 'storage' => (int) $unit['assets_storageLocation'], 'other' => (int) $_POST['locations_id']};

// The first barcode of each asset and of each target location
$DBLIB->where("assets_id", array_column($units, 'assets_id') ?: [0], "IN");
$DBLIB->where("assetsBarcodes_deleted", 0);
$DBLIB->groupBy("assets_id");
$assetBarcodes = array_column($DBLIB->get("assetsBarcodes", null, ["assets_id", "MIN(assetsBarcodes_id) AS barcode"]), 'barcode', 'assets_id');
$DBLIB->where("locations_id", array_map($target, $units) ?: [0], "IN");
$DBLIB->where("locationsBarcodes_deleted", 0);
$DBLIB->groupBy("locations_id");
$locationBarcodes = array_column($DBLIB->get("locationsBarcodes", null, ["locations_id", "MIN(locationsBarcodes_id) AS barcode"]), 'barcode', 'locations_id');

$succeeded = [];
$skipped = [];
$scans = [];
$found = array_column($units, null, 'assetsAssignments_id');
foreach (array_map('intval', $_POST['assetsAssignments_id']) as $id) {
    $unit = $found[$id] ?? null;
    if (isset($denied[$id])) {
        $skipped[] = ["assetsAssignments_id" => $id, "assets_tag" => $denied[$id], "reason" => "No permission in the business that owns it"];
        continue;
    }
    $reason = !$unit ? "Asset not found" : ($strategy === 'storage' && !$unit['assets_storageLocation'] ? "No storage location set" : (!isset($assetBarcodes[$unit['assets_id']]) ? "No barcode registered for asset" : (!isset($locationBarcodes[$target($unit)]) ? "Target location has no barcode" : null)));
    if ($reason) {
        $skipped[] = ["assetsAssignments_id" => $id, "assets_tag" => $unit['assets_tag'] ?? null, "reason" => $reason];
        continue;
    }
    // Not a physical scan, so recorded like a manually set location; the validation text says where it came from
    $scans[] = ["assetsBarcodes_id" => $assetBarcodes[$unit['assets_id']], "users_userid" => $AUTH->data['users_userid'], "assetsBarcodesScans_timestamp" => date('Y-m-d H:i:s'), "locationsBarcodes_id" => $locationBarcodes[$target($unit)],
        "assetsBarcodesScans_barcodeWasScanned" => 0, "assetsBarcodesScans_validation" => "Dispatched from Project " . $project['projects_name']];
    $succeeded[] = ["assetsAssignments_id" => $id, "assets_tag" => $unit['assets_tag']];
}
if ($scans) $DBLIB->insertMulti("assetsBarcodesScans", $scans);

$bCMS->auditLog("LOCATION-DISPATCH", "assetsAssignments", "Strategy: " . $strategy . " | " . count($succeeded) . " succeeded, " . count($skipped) . " skipped", $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true, null, ["succeeded" => $succeeded, "skipped" => $skipped]);

/** @OA\Post(
 *     path="/projects/assets/setLocation.php",
 *     summary="Location Dispatch: assign location to project assets",
 *     description="Bulk-assigns a location to selected project asset assignments by creating barcode scan entries.
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS
Strategies:
- project: assigns the project's venue to all selected assets
- storage: assigns each asset's own pre-defined storage location (assets without one are skipped)
- other: assigns a caller-supplied locations_id to all selected assets
Assets without a registered barcode are always skipped. Partial success is returned in the 'skipped' array.
",
 *     operationId="setAssetAssignmentLocation",
 *     tags={"project_assets"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(
 *                 type="object",
 *                 @OA\Property(property="result", type="boolean"),
 *                 @OA\Property(
 *                     property="response",
 *                     type="object",
 *                     @OA\Property(property="succeeded", type="array", @OA\Items(type="object")),
 *                     @OA\Property(property="skipped",   type="array", @OA\Items(type="object")),
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Parameter(name="projects_id",           in="query", required=true,  @OA\Schema(type="number")),
 *     @OA\Parameter(name="strategy",              in="query", required=true,  @OA\Schema(type="string", enum={"project","storage","other"})),
 *     @OA\Parameter(name="assetsAssignments_id[]", in="query", required=true,  @OA\Schema(type="array", @OA\Items(type="number"))),
 *     @OA\Parameter(name="locations_id",           in="query", required=false, @OA\Schema(type="number")),
 * )
 */
