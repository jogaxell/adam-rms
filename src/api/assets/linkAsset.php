<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:EDIT")) die("404");

// Puts an asset in a case (assets_linkedTo): it goes with the case from then on.
// Only changes the link - editAsset.php would also reset the asset's value and rate overrides.
$assetsId = intval($_POST['assets_id'] ?? 0);
$parentId = intval($_POST['assets_linkedTo'] ?? 0); // 0 removes the link
if ($assetsId < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$assets = [];
foreach (array_filter([$assetsId, $parentId]) as $id) {
    $DBLIB->where("assets.assets_id", $id);
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("assets.assets_deleted", 0);
    $asset = $DBLIB->getOne("assets", ["assets.assets_id", "assets.assets_tag", "assets.assets_linkedTo", "assets.assetTypes_id"]);
    if (!$asset) finish(false, ["code" => "PARAM-ERROR", "message" => "Asset not found"]);
    $assets[] = $asset;
}
$asset = $assets[0];
$parent = $assets[1] ?? null;

require_once __DIR__ . '/../../common/libs/Booking/Cases.php';
if ($parent) {
    $case = Cases::type((int) $parent['assetTypes_id'], (int) $AUTH->data['instance']['instances_id']);
    if ($case and !$case['fixed']) finish(false, ["code" => "PARAM-ERROR", "message" => $bCMS->aTag($parent['assets_tag']) . " isn't a fixed case"]);
    if ($parent['assets_id'] == $asset['assets_id']) finish(false, ["code" => "PARAM-ERROR", "message" => "An asset can't come with itself"]);
    // Refuse a loop: the new parent must not already come with this asset, directly or further down
    $ancestor = $parent['assets_linkedTo'];
    for ($steps = 0; $ancestor and $steps < 100; $steps++) {
        if ($ancestor == $asset['assets_id']) finish(false, ["code" => "PARAM-ERROR", "message" => $bCMS->aTag($asset['assets_tag']) . " already comes with " . $bCMS->aTag($parent['assets_tag'])]);
        $DBLIB->where("assets_id", $ancestor);
        $ancestor = $DBLIB->getValue("assets", "assets_linkedTo");
    }
}

// What is linked into a unit is inside it, and its type a case
$fixed = $parent ? 1 : 0;
$DBLIB->where("assets_id", $asset['assets_id']);
if (!$DBLIB->update("assets", ["assets_linkedTo" => ($parent ? $parent['assets_id'] : null), "assets_caseFixed" => $fixed], 1)) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not update the link"]);
if ($parent) {
    Cases::markType((int) $parent['assetTypes_id'], (int) $AUTH->data['instance']['instances_id']);
    $DBLIB->rawQuery("UPDATE assetsAssignments SET assetsAssignments_takenOut = NULL WHERE assets_id = ?", [$asset['assets_id']]);
}
$bCMS->auditLog("LINK-ASSET", "assets", ($parent ? $bCMS->aTag($asset['assets_tag']) . " in case " . $bCMS->aTag($parent['assets_tag']) : $bCMS->aTag($asset['assets_tag']) . " no longer comes with another asset"), $AUTH->data['users_userid'], null, null, $asset['assets_id']);
finish(true);

/** @OA\Post(
 *     path="/assets/linkAsset.php",
 *     summary="Link an asset to another",
 *     description="Puts an asset in a case (another asset), or takes it out. Its type becomes a case type.
Requires Instance Permission ASSETS:EDIT
",
 *     operationId="linkAsset",
 *     tags={"assets"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="assets_id", in="query", description="The asset that is added with the other", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="assets_linkedTo", in="query", description="The case it goes in (it becomes a case), or 0 to remove the link", required="true", @OA\Schema(type="number")),
 * )
 */
