<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/* Marks an asset as a case, or not. A case that still holds something stays one */
if (!$AUTH->instancePermissionCheck("ASSETS:EDIT")) die("404");
$assetId = intval($_POST['assets_id'] ?? 0);
$isCase = ($_POST['isCase'] ?? '') === '1';
$DBLIB->where("assets_id", $assetId);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assets_deleted", 0);
$asset = $DBLIB->getOne("assets", ["assets_id", "assets_tag"]);
if (!$asset) finish(false, ["code" => "PARAM-ERROR", "message" => "Asset not found"]);
if (!$isCase) {
    $DBLIB->where("assets_linkedTo", $assetId);
    $DBLIB->where("assets_deleted", 0);
    if ($DBLIB->getValue("assets", "COUNT(*)") > 0) finish(false, ["code" => "PARAM-ERROR", "message" => "Take its contents out first"]);
}
$DBLIB->where("assets_id", $assetId);
if (!$DBLIB->update("assets", ["assets_isCase" => $isCase ? 1 : 0], 1)) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not save"]);
$bCMS->auditLog("EDIT-ASSET", "assets", $bCMS->aTag($asset['assets_tag']) . ($isCase ? " is a case" : " is no longer a case"), $AUTH->data['users_userid'], null, null, $assetId);
finish(true);

/** @OA\Post(
 *     path="/assets/setCase.php",
 *     summary="Mark an asset as a case",
 *     description="A case holds other units. Scanning it on a job takes them along. Requires Instance Permission ASSETS:EDIT",
 *     operationId="setCase",
 *     tags={"assets"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="assets_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="isCase", in="query", description="1 or 0", required="true", @OA\Schema(type="number")),
 * )
 */
