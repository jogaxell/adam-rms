<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/scan.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS") or !isset($_POST['projects_id']) or !isset($_POST['assetsAssignments_status']) or !isset($_POST['text']) or strlen($_POST['text']) < 1) finish(false);

$projectId = (int) $_POST['projects_id'];
$hasType = isset($_POST['type']) && strlen($_POST['type']) > 0 && $_POST['type'] !== 'UNKNOWN';
$locationType = strtolower($_POST['locationType'] ?? '');
// recordScan=location: only record a scan when a location is given, and only once the status has been set.
// Without it every scan is recorded up front, with or without a location.
$recordLocationOnly = (isset($_POST['recordScan']) && $_POST['recordScan'] === "location");

$DBLIB->where("assetsBarcodes.assetsBarcodes_value", $_POST['text']);
if ($hasType) $DBLIB->where("assetsBarcodes.assetsBarcodes_type", $_POST['type']);
$DBLIB->where("assetsBarcodes.assetsBarcodes_deleted", 0);
scanWhereAssets($projectId);
scanPreferAsset($projectId);
$DBLIB->where("assets.assets_deleted", 0);
$DBLIB->join("assets", "assets.assets_id=assetsBarcodes.assets_id", "INNER");
$DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
$asset = $DBLIB->getOne("assetsBarcodes", ["assets.assets_id", "assets.assets_tag", "assets.assets_storageLocation", "assets.instances_id", "assetTypes.assetTypes_name", "assetsBarcodes.assetsBarcodes_id"]);
if (!$asset) {
    // Not an asset: tell the caller if it's a location's barcode, so a scanner can switch location
    $DBLIB->where("locationsBarcodes.locationsBarcodes_value", $_POST['text']);
    if ($hasType) $DBLIB->where("locationsBarcodes.locationsBarcodes_type", $_POST['type']);
    $DBLIB->where("locationsBarcodes.locationsBarcodes_deleted", 0);
    $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("locations.locations_deleted", 0);
    $DBLIB->join("locations", "locations.locations_id=locationsBarcodes.locations_id", "INNER");
    $location = $DBLIB->getOne("locationsBarcodes", ["locations.locations_id", "locationsBarcodes.locationsBarcodes_id", "locations.locations_name", "locations.locations_archived"]);
    if ($location) finish(false, ["message" => "This is the barcode of the location " . $location['locations_name'], "code" => "ISLOCATION", "location" => $location]);
    scanPackage($projectId, (string) $_POST['text']);
    finish(false, ["message" => "Barcode not found", "code" => "NOTFOUND"]);
}
$assetId = (int) $asset['assets_id'];
$assetInfo = ["assets_id" => $assetId, "assets_tag" => $asset['assets_tag'], "assetTypes_name" => $asset['assetTypes_name']] + Warehouse::scanOwner((string) $_POST['text'], (int) $asset['instances_id']);
scanMayHandle($asset); // Before anything is recorded

if (!$recordLocationOnly) {
    $DBLIB->insert("assetsBarcodesScans", $scan = [
        "assetsBarcodes_id" => $asset['assetsBarcodes_id'],
        "users_userid" => $AUTH->data['users_userid'],
        "assetsBarcodesScans_timestamp" => date('Y-m-d H:i:s'),
        "locationsBarcodes_id" => ($locationType == "barcode" && isset($_POST['location']) ? $_POST['location'] : null),
        "location_assets_id" => ($locationType == "asset" && isset($_POST['location']) ? $_POST['location'] : null),
        "assetsBarcodes_customLocation" => ($locationType == "custom" && isset($_POST['location']) ? $_POST['location'] : null),
    ]);
}

$status = scanStatus($_POST['assetsAssignments_status'], $asset['instances_id'], $projectId, $assetId); // Before choosing the asset, so a bad status doesn't change the job
scanOtherJob($projectId, $assetId, $assetInfo);
$inspection = scanInspection($projectId, $assetId, $status, $assetInfo);
$scanned = $assetId;
$bound = scanClaim($projectId, $assetId, $assetInfo, $short);
// The scanner pages show this field as the scan's warning
if ($short) $inspection = trim($inspection . " " . $short . " of what comes with it " . ($short == 1 ? "is" : "are") . " not free.");
$unit = scanUnit($projectId, $assetId);
if (!$unit) scanNotOnJob($assetInfo);

// Work out where the asset is going before touching its status, so a bad location doesn't leave a half-done scan
$scanLocation = null;
$locationSkipped = null;
$locationWithBarcode = function ($locationsId) use ($DBLIB, $AUTH, $asset) {
    $DBLIB->where("locations.locations_id", $locationsId);
    // The job's venue, or where the asset's own business stores it
    $DBLIB->where("locations.instances_id", [(int) $AUTH->data['instance']['instances_id'], (int) $asset['instances_id']], "IN");
    $DBLIB->where("locations.locations_deleted", 0);
    $DBLIB->where("locationsBarcodes.locationsBarcodes_deleted", 0);
    $DBLIB->join("locations", "locations.locations_id=locationsBarcodes.locations_id", "INNER");
    $DBLIB->orderBy("locationsBarcodes.locationsBarcodes_id", "ASC");
    return $DBLIB->getOne("locationsBarcodes", ["locationsBarcodes.locationsBarcodes_id", "locations.locations_name"]);
};
if ($recordLocationOnly and $locationType != "") {
    if ($locationType == "barcode") {
        if (!isset($_POST['location']) or !is_numeric($_POST['location'])) finish(false, ["message" => "No location given", "code" => "INVALIDLOCATION"]);
        $DBLIB->where("locationsBarcodes.locationsBarcodes_id", (int) $_POST['location']);
        $DBLIB->where("locationsBarcodes.locationsBarcodes_deleted", 0);
        $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("locations.locations_deleted", 0);
        $DBLIB->join("locations", "locations.locations_id=locationsBarcodes.locations_id", "INNER");
        $scanLocation = $DBLIB->getOne("locationsBarcodes", ["locationsBarcodes.locationsBarcodes_id", "locations.locations_name", "locations.locations_archived"]);
        if (!$scanLocation) finish(false, ["message" => "Location not found", "code" => "INVALIDLOCATION"]);
        if ($scanLocation['locations_archived'] == 1) finish(false, ["message" => "Location " . $scanLocation['locations_name'] . " is archived", "code" => "INVALIDLOCATION"]);
    } elseif ($locationType == "project") {
        if (!$unit['locations_id']) finish(false, ["message" => "This project has no venue assigned", "code" => "NOVENUEASSIGNED"]);
        $scanLocation = $locationWithBarcode($unit['locations_id']);
        if (!$scanLocation) finish(false, ["message" => "The project venue has no barcode", "code" => "INVALIDLOCATION"]);
    } elseif ($locationType == "storage") {
        if ($asset['assets_storageLocation']) $scanLocation = $locationWithBarcode($asset['assets_storageLocation']);
        if (!$scanLocation) $locationSkipped = "NOSTORAGELOCATION";
    } else finish(false, ["message" => "Unknown location type", "code" => "INVALIDLOCATION"]);
}

$packedInto = scanPackInto($projectId, $unit, $assetId);
// A scan that finds the status already set is a success too
$already = ($unit['assetsAssignmentsStatus_id'] == $status['assetsAssignmentsStatus_id'] and !$bound);
// Undo takes a unit this scan chose off the job again, unless its case was booked instead
$undo = $already ? null : scanUndo($unit, $projectId, $assetId, $status) + ["chosen" => ($bound and $assetId === $scanned)];
if (!$already and !scanSetStatus($unit, $assetId, $projectId, $status['assetsAssignmentsStatus_id'], $status['assetsAssignmentsStatus_step'] === 'back')) scanNotOnJob($assetInfo);
$bCMS->auditLog("EDIT-STATUS", "assetsAssignments", "set to " . $status['assetsAssignmentsStatus_id'] . " by barcode scan", $AUTH->data['users_userid'], null, $projectId);
$inside = scanInside($projectId, $assetId, $status);
$caseContents = scanCase($projectId, $assetId, $status, $inspection);
if (isset($scan)) scanRecordInside($projectId, $assetId, $scan);
if ($scanLocation) {
    $DBLIB->insert("assetsBarcodesScans", $scan = [
        "assetsBarcodes_id" => $asset['assetsBarcodes_id'],
        "users_userid" => $AUTH->data['users_userid'],
        "assetsBarcodesScans_timestamp" => date('Y-m-d H:i:s'),
        "locationsBarcodes_id" => $scanLocation['locationsBarcodes_id'],
        "assetsBarcodesScans_barcodeWasScanned" => (isset($_POST['scanned']) && $_POST['scanned'] == "true" ? 1 : 0),
        // Same wording as Location Dispatch, so the asset's location history shows where the move came from
        "assetsBarcodesScans_validation" => "Dispatched from Project " . $unit['projects_name'],
    ]);
    scanRecordInside($projectId, $assetId, $scan);
}
finish(true, null, $assetInfo + [
    "assetsAssignmentsStatus_name" => $status['assetsAssignmentsStatus_name'],
    "location_name" => $scanLocation['locations_name'] ?? null,
    "locationSkipped" => $locationSkipped,
    "bound" => $bound,
    "already" => $already,
    "inside" => $inside,
    "packedInto" => $packedInto, "inspection" => $inspection, "caseContents" => $caseContents, "undo" => $undo,
]);

/** @OA\Post(
 *     path="/projects/assets/setStatusBarcode.php",
 *     summary="Set Asset Assignment Status using Barcode",
 *     description="Set the status for an asset assignment using a barcode
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS
If the barcode belongs to a location rather than an asset, fails with code ISLOCATION and returns the location.
An asset that isn't on the job yet is chosen for an open line of its type first. Fails with CONFLICT if that can't be saved (booked elsewhere, blocked, ...), PACKAGEADDED if the code is a package's (the package is added to the job, nothing else changes), OTHERJOB (with project) if it is prepared for, out on or missing from another job, and NOTASSIGNED (with assetTypes_id and canAdd) if the job has no open line for it.
assetsAssignments_status may be next: the first status of the step after the one the unit has (picked, out, back). The response field undo is what undoStatus.php takes. A status whose step is back clears a missing mark. A case passes its status on to what is in it (inside: how many; null if it isn't a case); a unit can be packed into a case on the job with case (its assets_id), answered as packedInto. FIXEDINCASE: the unit is fixed in a case that isn't on the job.
",
 *     operationId="setAssetAssignmentStatusBarcode",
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
 *                 @OA\Property(
 *                     property="response",
 *                     type="object",
 *                     description="assets_id, assets_tag, assetTypes_name, assetsAssignmentsStatus_name, location_name (the location recorded, or null), locationSkipped (NOSTORAGELOCATION when locationType=storage and the asset has no storage location, otherwise null), bound (true when this scan chose the asset for a line of the job) and already (true when it had this status already)",
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Parameter(
 *         name="text",
 *         in="query",
 *         description="barcode value",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="type",
 *         in="query",
 *         description="barcode type (optional - if not provided or set to UNKNOWN, searches by value only)",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="locationType",
 *         in="query",
 *         description="location type - 'barcode', 'asset' or 'custom'. With recordScan=location: 'barcode' (a locationsBarcodes_id in location), 'project' (the project's venue) or 'storage' (each asset's storage location)",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="location",
 *         in="query",
 *         description="a locationsBarcodes_id, assets_id or custom string, depending on locationType",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="recordScan",
 *         in="query",
 *         description="optional - 'location' to only record a scan when a location is given, after the status has been set, with the note 'Dispatched from Project {name}'. If omitted every scan is recorded, with or without a location.",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="scanned",
 *         in="query",
 *         description="optional - 'true' if the barcode was physically scanned (used with recordScan=location)",
 *         @OA\Schema(
 *             type="string"),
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
 *         name="assetsAssignments_status",
 *         in="query",
 *         description="Status ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
