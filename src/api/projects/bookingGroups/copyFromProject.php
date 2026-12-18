<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

/*
 * After duplicating a project (fork): puts the assets booked on the copy into the booking groups they were in on
 * the original. projects/clone.php copied the groups in the same order, so they are matched by position. A single
 * asset goes where that asset was; for types booked by quantity, as many as each group had of the type.
 */
if (!$AUTH->instancePermissionCheck("PROJECTS:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$groupsOf = function ($projectId) {
    global $DBLIB;
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("projectsBookingGroups_deleted", 0);
    $DBLIB->orderBy("projectsBookingGroups_rank", "ASC");
    $DBLIB->orderBy("projectsBookingGroups_id", "ASC");
    return array_column($DBLIB->get("projectsBookingGroups", null, ["projectsBookingGroups_id"]), "projectsBookingGroups_id");
};
$projects = [];
foreach (["projects_id", "from_projects_id"] as $key) {
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projects.projects_id", $_POST[$key] ?? 0);
    $projects[$key] = $DBLIB->getOne("projects", ["projects_id"]);
    if (!$projects[$key]) finish(false, ["code" => "NOT-FOUND", "message" => "Project not found"]);
}
$sourceGroups = $groupsOf($projects['from_projects_id']['projects_id']);
$targetGroups = $groupsOf($projects['projects_id']['projects_id']);
$map = [];
foreach ($sourceGroups as $index => $groupId) if (isset($targetGroups[$index])) $map[$groupId] = $targetGroups[$index];
if (!$map) finish(true, null, ["grouped" => 0]);

// Where each asset, and how many of each type, sat on the original
$DBLIB->where("assetsAssignments.projects_id", $projects['from_projects_id']['projects_id']);
$DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
$DBLIB->where("assetsAssignments.projectsBookingGroups_id", null, "IS NOT");
$DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "LEFT");
$byAsset = [];
$byType = [];
foreach ($DBLIB->get("assetsAssignments", null, ["assetsAssignments.assets_id", "assetsAssignments.projectsBookingGroups_id", "assets.assetTypes_id"]) as $row) {
    if (!isset($map[$row['projectsBookingGroups_id']])) continue;
    $byAsset[$row['assets_id']] = $map[$row['projectsBookingGroups_id']];
    $byType[$row['assetTypes_id']][$map[$row['projectsBookingGroups_id']]] = ($byType[$row['assetTypes_id']][$map[$row['projectsBookingGroups_id']]] ?? 0) + 1;
}

$DBLIB->where("assetsAssignments.projects_id", $projects['projects_id']['projects_id']);
$DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
$DBLIB->where("assetsAssignments.projectsBookingGroups_id", null, "IS");
$DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "LEFT");
$DBLIB->orderBy("assetsAssignments.assetsAssignments_id", "ASC");
$grouped = 0;
$rows = $DBLIB->get("assetsAssignments", null, ["assetsAssignments.assetsAssignments_id", "assetsAssignments.assets_id", "assets.assetTypes_id"]);
$DBLIB->startTransaction();
// The same asset first, then the rest of each type by the original's counts
foreach ([true, false] as $sameAsset) {
    foreach ($rows as $index => $row) {
        $group = null;
        if ($sameAsset and isset($byAsset[$row['assets_id']])) $group = $byAsset[$row['assets_id']];
        elseif (!$sameAsset) {
            foreach ($byType[$row['assetTypes_id']] ?? [] as $candidate => $count) if ($count > 0) { $group = $candidate; break; }
        }
        if ($group === null) continue;
        $byType[$row['assetTypes_id']][$group] = ($byType[$row['assetTypes_id']][$group] ?? 0) - 1;
        $DBLIB->where("assetsAssignments_id", $row['assetsAssignments_id']);
        $DBLIB->update("assetsAssignments", ["projectsBookingGroups_id" => $group]);
        unset($rows[$index]);
        $grouped++;
    }
}
$DBLIB->commit();
finish(true, null, ["grouped" => $grouped]);

/** @OA\Post(
 *     path="/projects/bookingGroups/copyFromProject.php",
 *     summary="Copy Booking Groups of Assets",
 *     description="After duplicating a project: put its booked assets into the booking groups they were in on the original.
Requires Instance Permission PROJECTS:CREATE
",
 *     operationId="copyBookingGroupsFromProject",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projects_id", in="query", description="The copy", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="from_projects_id", in="query", description="The original", required="true", @OA\Schema(type="number")),
 * )
 */
