<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:EDIT")) die("404");

// Makes a type a reference item of another: booked with it, a number per unit. A quantity of 0 removes it.
// "preTicked" (1 or 0) says whether it is ticked when booking; "kind" is how that used to be said
$assetTypesId = intval($_POST['assetTypes_id'] ?? 0);
$linkedAssetTypesId = intval($_POST['linkedAssetTypes_id'] ?? 0);
$quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0, "max_range" => 100]]);
if ($assetTypesId < 1 or $linkedAssetTypesId < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
if ($quantity === false) finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter a quantity between 0 and 100"]);
$kind = $_POST['kind'] ?? null;
if ($kind !== null and !in_array($kind, ['always', 'default', 'optional'], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose always, by default or optional"]);
$preTicked = $_POST['preTicked'] ?? ($kind === null ? null : ($kind === 'optional' ? '0' : '1'));
if ($preTicked !== null and !in_array($preTicked, ['0', '1'], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Pre-ticked must be 0 or 1"]);
if ($assetTypesId == $linkedAssetTypesId) finish(false, ["code" => "PARAM-ERROR", "message" => "A type can't come with itself"]);

$types = [];
foreach ([$assetTypesId, $linkedAssetTypesId] as $typeId) {
    $DBLIB->where("assetTypes.assetTypes_id", $typeId);
    $DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$AUTH->data['instance']['instances_id']]);
    $DBLIB->where("assetTypes.assetTypes_deleted", 0);
    $type = $DBLIB->getOne("assetTypes", ["assetTypes_id", "assetTypes_name"]);
    if (!$type) finish(false, ["code" => "PARAM-ERROR", "message" => "Asset type not found"]);
    $types[] = $type;
}
[$assetType, $linkedType] = $types;

$DBLIB->where("assetTypesLinkedTypes.assetTypes_id", $assetTypesId);
$DBLIB->where("assetTypesLinkedTypes.linkedAssetTypes_id", $linkedAssetTypesId);
$DBLIB->where("assetTypesLinkedTypes.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assetTypesLinkedTypes.assetTypesLinkedTypes_deleted", 0);
$existing = $DBLIB->getOne("assetTypesLinkedTypes", ["assetTypesLinkedTypes_id"]);

$auditText = $assetType['assetTypes_name'] . " comes with " . $quantity . "× " . $linkedType['assetTypes_name'] . ($preTicked === '0' ? " (not pre-ticked)" : "");
if ($quantity == 0) {
    if (!$existing) finish(true, null, ["assetTypesLinkedTypes_id" => null]);
    $DBLIB->where("assetTypesLinkedTypes_id", $existing['assetTypesLinkedTypes_id']);
    if (!$DBLIB->update("assetTypesLinkedTypes", ["assetTypesLinkedTypes_deleted" => 1])) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not remove the link"]);
    $bCMS->auditLog("UNLINK-TYPE", "assetTypes", $assetType['assetTypes_name'] . " no longer comes with " . $linkedType['assetTypes_name'], $AUTH->data['users_userid'], null, null, $assetTypesId);
    finish(true, null, ["assetTypesLinkedTypes_id" => null]);
}
if ($existing) {
    $DBLIB->where("assetTypesLinkedTypes_id", $existing['assetTypesLinkedTypes_id']);
    if (!$DBLIB->update("assetTypesLinkedTypes", ["assetTypesLinkedTypes_quantity" => $quantity] + ($preTicked === null ? [] : ["assetTypesLinkedTypes_preTicked" => (int) $preTicked]))) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not update the link"]);
    $linkId = $existing['assetTypesLinkedTypes_id'];
} else {
    // Refuse a loop (A comes with B, B comes with A): it would book along until the depth limit
    $reached = [$linkedAssetTypesId];
    $queue = [$linkedAssetTypesId];
    while (count($queue) > 0) {
        $DBLIB->where("assetTypesLinkedTypes.assetTypes_id", $queue, "IN");
        $DBLIB->where("assetTypesLinkedTypes.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("assetTypesLinkedTypes.assetTypesLinkedTypes_deleted", 0);
        $next = array_diff(array_unique(array_column($DBLIB->get("assetTypesLinkedTypes", null, ["linkedAssetTypes_id"]), "linkedAssetTypes_id")), $reached);
        if (in_array($assetTypesId, $next)) finish(false, ["code" => "PARAM-ERROR", "message" => $linkedType['assetTypes_name'] . " already comes with " . $assetType['assetTypes_name']]);
        $reached = array_merge($reached, $next);
        $queue = array_values($next);
    }
    $linkId = $DBLIB->insert("assetTypesLinkedTypes", [
        "instances_id" => $AUTH->data['instance']['instances_id'],
        "assetTypes_id" => $assetTypesId,
        "linkedAssetTypes_id" => $linkedAssetTypesId,
        "assetTypesLinkedTypes_quantity" => $quantity,
        "assetTypesLinkedTypes_preTicked" => (int) ($preTicked ?? 1),
    ]);
    if (!$linkId) finish(false, ["code" => "INSERT-FAIL", "message" => "Could not link the type"]);
}
$bCMS->auditLog("LINK-TYPE", "assetTypes", $auditText, $AUTH->data['users_userid'], null, null, $assetTypesId);
finish(true, null, ["assetTypesLinkedTypes_id" => $linkId]);

/** @OA\Post(
 *     path="/assets/linkTypeToType.php",
 *     summary="Link an asset type to another",
 *     description="Makes a type a reference item of another: when the other is booked on a project, that many per unit are booked with it. A quantity of 0 removes it.
Requires Instance Permission ASSETS:EDIT
",
 *     operationId="linkTypeToType",
 *     tags={"assets"},
 *     @OA\Response(response="200", description="Success: assetTypesLinkedTypes_id (null once removed)"),
 *     @OA\Parameter(name="assetTypes_id", in="query", description="The type that comes with the other", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="linkedAssetTypes_id", in="query", description="The type added with it", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="quantity", in="query", description="How many (0-100, 0 removes the link)", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="preTicked", in="query", description="Whether it is ticked when booking: 1 (default for a new one) or 0. Left out, an existing one stays as it is", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="kind", in="query", description="Older form of preTicked: always and default are 1, optional is 0", required="false", @OA\Schema(type="string")),
 * )
 */
