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

require_once __DIR__ . '/locationCommon.php';
$recorded = recordLocations($project, $_POST['assetsAssignments_id'], $strategy, (int) ($_POST['locations_id'] ?? 0), ($_POST['withContents'] ?? '') === '1');
if (is_string($recorded)) finish(false, ["code" => "INVALIDLOCATION", "message" => $recorded]);
[$succeeded, $skipped] = $recorded;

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
An asset without a barcode gets its tag as one. Partial success is returned in the 'skipped' array.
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
 *     @OA\Parameter(name="withContents",          in="query", required=false, description="1: what is in a case on the job too", @OA\Schema(type="number")),
 *     @OA\Parameter(name="locations_id",           in="query", required=false, @OA\Schema(type="number")),
 * )
 */
