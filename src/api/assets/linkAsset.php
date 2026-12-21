<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:EDIT")) die("404");

// Adds an asset to what another comes with (assets_linkedTo): whenever the other is added to a project, this one is too.
// Only changes the link - editAsset.php would also reset the asset's value and rate overrides.
$assetsId = intval($_POST['assets_id'] ?? 0);
$parentId = intval($_POST['assets_linkedTo'] ?? 0); // 0 removes the link
if ($assetsId < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$assets = [];
foreach (array_filter([$assetsId, $parentId]) as $id) {
    $DBLIB->where("assets.assets_id", $id);
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("assets.assets_deleted", 0);
    $asset = $DBLIB->getOne("assets", ["assets.assets_id", "assets.assets_tag", "assets.assets_linkedTo"]);
    if (!$asset) finish(false, ["code" => "PARAM-ERROR", "message" => "Asset not found"]);
    $assets[] = $asset;
}
$asset = $assets[0];
$parent = $assets[1] ?? null;

if ($parent) {
    if ($parent['assets_id'] == $asset['assets_id']) finish(false, ["code" => "PARAM-ERROR", "message" => "An asset can't come with itself"]);
    // Refuse a loop: the new parent must not already come with this asset, directly or further down
    $ancestor = $parent['assets_linkedTo'];
    for ($steps = 0; $ancestor and $steps < 100; $steps++) {
        if ($ancestor == $asset['assets_id']) finish(false, ["code" => "PARAM-ERROR", "message" => $bCMS->aTag($asset['assets_tag']) . " already comes with " . $bCMS->aTag($parent['assets_tag'])]);
        $DBLIB->where("assets_id", $ancestor);
        $ancestor = $DBLIB->getValue("assets", "assets_linkedTo");
    }
}

// Something linked into an asset makes it a case; fixed contents only go out with it
$fixed = ($parent and ($_POST['fixed'] ?? '0') === '1') ? 1 : 0;
$DBLIB->where("assets_id", $asset['assets_id']);
if (!$DBLIB->update("assets", ["assets_linkedTo" => ($parent ? $parent['assets_id'] : null), "assets_caseFixed" => $fixed], 1)) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not update the link"]);
if ($parent) {
    $DBLIB->where("assets_id", $parent['assets_id']);
    $DBLIB->update("assets", ["assets_isCase" => 1], 1);
}
$bCMS->auditLog("LINK-ASSET", "assets", ($parent ? $bCMS->aTag($parent['assets_tag']) . " comes with " . $bCMS->aTag($asset['assets_tag']) : $bCMS->aTag($asset['assets_tag']) . " no longer comes with another asset"), $AUTH->data['users_userid'], null, null, $asset['assets_id']);
finish(true);

/** @OA\Post(
 *     path="/assets/linkAsset.php",
 *     summary="Link an asset to another",
 *     description="Adds an asset to what another comes with: whenever the other is added to a project, this one is added too.
Requires Instance Permission ASSETS:EDIT
",
 *     operationId="linkAsset",
 *     tags={"assets"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="assets_id", in="query", description="The asset that is added with the other", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="assets_linkedTo", in="query", description="The case it goes in (it becomes a case), or 0 to remove the link", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="fixed", in="query", description="1: fixed in the case, so it is only booked with it. 0 (default): can be booked on its own too", required="false", @OA\Schema(type="number")),
 * )
 */
