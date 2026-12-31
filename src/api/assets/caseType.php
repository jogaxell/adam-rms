<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Booking/Cases.php';

/* Makes an asset type a case of the business (or no longer one) and saves its content list */
if (!$AUTH->instancePermissionCheck("ASSETS:EDIT")) die("404");
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$typeId = intval($_POST['assetTypes_id'] ?? 0);

$typeOf = function (int $id) use ($DBLIB, $instanceId): ?array {
    $DBLIB->where("assetTypes_id", $id);
    $DBLIB->where("(instances_id IS NULL OR instances_id = ?)", [$instanceId]);
    $DBLIB->where("assetTypes_deleted", 0);
    return $DBLIB->getOne("assetTypes", ["assetTypes_id", "assetTypes_name"]);
};
$type = $typeOf($typeId);
if (!$type) finish(false, ["code" => "PARAM-ERROR", "message" => "Asset type not found"]);
foreach (["isCase", "fixed", "priceIncludes"] as $flag) if (isset($_POST[$flag]) and !in_array($_POST[$flag], ['0', '1'], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid " . $flag]);

$contents = null;
if (isset($_POST['contents'])) {
    $list = is_string($_POST['contents']) ? json_decode($_POST['contents'], true) : null;
    if (!is_array($list) or count($list) > 100) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid contents"]);
    $contents = [];
    foreach ($list as $item) {
        $id = is_array($item) ? (int) ($item['id'] ?? 0) : 0;
        $quantity = is_array($item) ? filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => 100]]) : false;
        if ($quantity === false) finish(false, ["code" => "PARAM-ERROR", "message" => "Quantity 1 to 100"]);
        if ($id === $typeId or !$typeOf($id)) finish(false, ["code" => "PARAM-ERROR", "message" => "Asset type not found"]);
        $contents[$id] = $quantity;
    }
    // Refuse a loop: none of them may hold this type already, at any depth
    $level = array_keys($contents);
    for ($depth = 0; $level and $depth < 10; $depth++) {
        $next = [];
        foreach (Cases::types($level, $instanceId) as $case) {
            if (isset($case['contents'][$typeId])) finish(false, ["code" => "PARAM-ERROR", "message" => "Holds " . $type['assetTypes_name']]);
            $next = array_merge($next, array_keys($case['contents']));
        }
        $level = $next;
    }
}

$current = Cases::type($typeId, $instanceId);
$fixed = isset($_POST['fixed']) ? $_POST['fixed'] === '1' : ($current['fixed'] ?? false);
if (($_POST['isCase'] ?? '') === '0' or ($current and !$fixed)) {
    $filled = $DBLIB->rawQueryOne("SELECT unit.assets_tag FROM assets AS unit INNER JOIN assets AS child ON child.assets_linkedTo = unit.assets_id AND child.assets_deleted = 0
        WHERE unit.assetTypes_id = ? AND unit.instances_id = ? AND unit.assets_deleted = 0 LIMIT 1", [$typeId, $instanceId]);
    if ($filled) finish(false, ["code" => "PARAM-ERROR", "message" => "Not empty: " . $bCMS->sanitizeString($filled['assets_tag'])]);
}
if (($_POST['isCase'] ?? '') === '0') {
    $DBLIB->rawQuery("DELETE FROM assetTypesCaseContents WHERE instances_id = ? AND assetTypes_id = ?", [$instanceId, $typeId]);
    $DBLIB->rawQuery("DELETE FROM assetTypesCases WHERE instances_id = ? AND assetTypes_id = ?", [$instanceId, $typeId]);
    $DBLIB->rawQuery("UPDATE assets SET assets_isCase = 0 WHERE instances_id = ? AND assetTypes_id = ?", [$instanceId, $typeId]);
} else {
    if (!$current and ($_POST['isCase'] ?? '') !== '1') finish(false, ["code" => "PARAM-ERROR", "message" => "Not a case type"]);
    Cases::markType($typeId, $instanceId);
    if (!$current or $fixed !== $current['fixed']) Cases::setFixed($typeId, $instanceId, $fixed);
    if (isset($_POST['priceIncludes'])) $DBLIB->rawQuery("UPDATE assetTypesCases SET assetTypesCases_priceIncludes = ? WHERE instances_id = ? AND assetTypes_id = ?", [(int) $_POST['priceIncludes'], $instanceId, $typeId]);
    if ($contents !== null) {
        $DBLIB->rawQuery("DELETE FROM assetTypesCaseContents WHERE instances_id = ? AND assetTypes_id = ?", [$instanceId, $typeId]);
        foreach ($contents as $id => $quantity) $DBLIB->insert("assetTypesCaseContents", ["instances_id" => $instanceId, "assetTypes_id" => $typeId, "contentType_id" => $id, "assetTypesCaseContents_quantity" => $quantity]);
    }
}
$bCMS->auditLog("EDIT-CASE", "assetTypes", $type['assetTypes_name'], $AUTH->data['users_userid'], null, null, $typeId);
$case = Cases::type($typeId, $instanceId);
finish(true, null, ["isCase" => (bool) $case, "fixed" => (bool) ($case['fixed'] ?? false), "priceIncludes" => (bool) ($case['priceIncludes'] ?? false),
    "contents" => array_map(fn($id) => ["id" => $id, "quantity" => $case['contents'][$id]], array_keys($case['contents'] ?? []))]);

/** @OA\Post(
 *     path="/assets/caseType.php",
 *     summary="Case type and its contents",
 *     description="Requires Instance Permission ASSETS:EDIT",
 *     operationId="caseType",
 *     tags={"assets"},
 *     @OA\Response(response="200", description="isCase, fixed, priceIncludes and contents as saved"),
 *     @OA\Parameter(name="assetTypes_id", in="query", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="isCase", in="query", description="1 or 0; 0 only while no unit holds anything", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="fixed", in="query", description="1: each unit holds particular assets; 0: the assets are chosen on each job, only while no unit holds anything. 0 for a new case", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="priceIncludes", in="query", description="1: the case carries the price of its contents", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="contents", in="query", description="The whole list as JSON [{id, quantity}]", required="false", @OA\Schema(type="string")),
 * )
 */
