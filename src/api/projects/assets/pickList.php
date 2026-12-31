<?php
require_once __DIR__ . '/pickCommon.php';

/* The units a line could be picked from, for picking without a scanner: which can be ticked, where they are and why not */
[$project, $line] = pickLine();
$units = pickCandidates($project, $line);
require_once __DIR__ . '/../../../common/libs/Booking/AssetBarcodes.php';
$codes = AssetBarcodes::codes(array_column($units, 'assets_id'));
finish(true, null, [
    "open" => pickOpen($line),
    "units" => array_map(fn($unit) => [
        "assets_id" => $unit['assets_id'], "tag" => $bCMS->aTag($unit['assets_tag']), "codes" => $codes[$unit['assets_id']] ?? [], "notes" => $bCMS->sanitizeString($unit['assets_notes']),
        "location" => $bCMS->sanitizeString($unit['location']), "assetsAssignments_id" => $unit['assetsAssignments_id'],
        "reason" => $unit['reason'] === null ? null : $bCMS->sanitizeString($unit['reason']), "warning" => $unit['warning'] === null ? null : $bCMS->sanitizeString($unit['warning']),
    ], $units),
]);

/** @OA\Post(
 *     path="/projects/assets/pickList.php",
 *     summary="Units a line can be picked from",
 *     description="Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS, and the same in the business that owns the line's stock",
 *     operationId="pickList",
 *     tags={"project_assets"},
 *     @OA\Response(response="200", description="open (how many are still to choose) and units, each with assets_id, tag, location, reason (why it can't be ticked) and warning"),
 *     @OA\Parameter(name="projects_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projectsLines_id", in="query", required="true", @OA\Schema(type="number")),
 * )
 */
