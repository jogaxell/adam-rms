<?php
require_once __DIR__ . '/common.php';

/**
 * What the dialog for adding material shows about one asset type ("assetTypes_id") or package ("packages_id") for this
 * job: how many are free (also day by day, for the chart), its reference items, and what could be booked instead
 */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
const DAYS_AROUND = 3;
const MOST_DAYS = 92;
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$DBLIB->where("projects_id", $_POST['projects_id']);
$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("projects_deleted", 0);
$project = $DBLIB->getOne("projects", ["projects_id", "projects_dates_deliver_start", "projects_dates_deliver_end"]);
if (!$project or !$project['projects_dates_deliver_start'] or !$project['projects_dates_deliver_end']) materialFail("Please set the job's dates before adding material");
[$start, $end] = [$project['projects_dates_deliver_start'], $project['projects_dates_deliver_end']];
$owner = materialStockInstance(); // Whose stock is being booked
$stock = fn(array $typeIds, ?int $of = null) => BookingAvailability::forPeriod($typeIds, $of ?? $owner, $start, $end, (int) $project['projects_id']);
$numbers = fn(array $stock) => array_intersect_key($stock, ["owned" => 0, "free" => 0, "held" => 0]);

/** What particular assets of a type bring along when chosen: what is inside or linked to them, and items set on the one asset */
function pickWithUnits(int $typeId, int $owner, int $instanceId, string $end): array
{
    global $DBLIB;
    $bring = [];
    foreach ($DBLIB->rawQuery("SELECT unit.assets_tag AS unit, child.assets_tag AS tag, assetTypes.assetTypes_name AS name FROM assets AS child
        INNER JOIN assets AS unit ON unit.assets_id = child.assets_linkedTo INNER JOIN assetTypes ON assetTypes.assetTypes_id = child.assetTypes_id
        WHERE unit.assetTypes_id = ? AND unit.instances_id = ? AND unit.assets_deleted = 0 AND child.assets_deleted = 0 AND (unit.assets_endDate IS NULL OR unit.assets_endDate >= ?)
        ORDER BY unit.assets_tag, child.assets_tag LIMIT 500", [$typeId, $owner, $end]) as $row) $bring[$row['unit']][] = $row['tag'] . " " . $row['name'];
    foreach ($DBLIB->rawQuery("SELECT unit.assets_tag AS unit, assetsLinkedTypes_quantity AS quantity, assetTypes.assetTypes_name AS name FROM assetsLinkedTypes
        INNER JOIN assets AS unit ON unit.assets_id = assetsLinkedTypes.assets_id INNER JOIN assetTypes ON assetTypes.assetTypes_id = assetsLinkedTypes.assetTypes_id
        WHERE unit.assetTypes_id = ? AND unit.instances_id = ? AND assetsLinkedTypes.instances_id = ? AND assetsLinkedTypes_deleted = 0 AND unit.assets_deleted = 0 AND assetTypes_deleted = 0
        AND (unit.assets_endDate IS NULL OR unit.assets_endDate >= ?) ORDER BY unit.assets_tag, assetTypes.assetTypes_name LIMIT 500", [$typeId, $owner, $instanceId, $end]) as $row) $bring[$row['unit']][] = $row['quantity'] . "× " . $row['name'];
    $withUnits = [];
    foreach ($bring as $tag => $items) {
        // Assets that bring the same are said once
        $key = implode("|", $items);
        $withUnits[$key] ??= ["tags" => [], "items" => $items, "more" => 0];
        if (count($withUnits[$key]['tags']) < 6) $withUnits[$key]['tags'][] = (string) $tag;
        else $withUnits[$key]['more']++;
    }

    return array_slice(array_values($withUnits), 0, 10);
}

/** The pre-ticked reference items of a type, and theirs, as far as booking goes */
function pickAlong(int $typeId, int $instanceId, int $times = 1, array $path = []): array
{
    $path[] = $typeId;
    $along = [];
    foreach (JobMaterialEditor::references($typeId, $instanceId) as $item) {
        if (!$item['preTicked'] or in_array($item['id'], $path) or count($path) > 10 or count($along) >= 50) continue;
        $quantity = $item['quantity'] * $times;
        array_push($along, ["name" => $item['name'], "quantity" => $quantity], ...pickAlong($item['id'], $instanceId, $quantity, $path));
    }
    return $along;
}

if (is_numeric($_POST['packages_id'] ?? null)) {
    if ($owner !== $instanceId) materialFail("Packages are booked from your own stock");
    $package = JobMaterialEditor::package((int) $_POST['packages_id'], $instanceId, (int) $AUTH->data['users_userid']);
    if (!$package) materialFail("Package not found");
    $free = $stock(array_column($package['items'], 'assetTypes_id'));
    $names = [];
    if ($package['items']) {
        $DBLIB->where("assetTypes_id", array_column($package['items'], 'assetTypes_id'), "IN");
        $names = array_column($DBLIB->get("assetTypes", null, ["assetTypes_id", "assetTypes_name"]), 'assetTypes_name', 'assetTypes_id');
    }
    finish(true, null, ["package" => ["id" => (int) $package['packages_id'], "name" => $package['packages_name']], "contents" => array_map(fn($item) => [
        "id" => (int) $item['assetTypes_id'], "name" => $names[$item['assetTypes_id']] ?? "", "quantity" => (int) $item['packagesItems_quantity'],
        "references" => pickAlong((int) $item['assetTypes_id'], $instanceId),
        "withUnits" => pickWithUnits((int) $item['assetTypes_id'], $owner, $instanceId, $end),
    ] + $numbers($free[$item['assetTypes_id']]), $package['items'])]);
}

/** A type the business can book: its own or a shared one */
function pickType(int $typeId, int $instanceId, int $owner): ?array
{
    global $DBLIB;
    $DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", $instanceId), "LEFT");
    $DBLIB->join("assetCategories", SharedLists::on("assetCategories", "assetTypes.assetCategories_id", $instanceId), "LEFT");
    $DBLIB->where("assetTypes.assetTypes_id", $typeId);
    $DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$owner]);
    $DBLIB->where("assetTypes.assetTypes_deleted", 0);
    return $DBLIB->getOne("assetTypes", ["assetTypes.assetTypes_id", "assetTypes.assetTypes_name", "assetTypes.assetCategories_id AS category_id", "manufacturers.manufacturers_id", "manufacturers.manufacturers_name", "assetCategories.assetCategories_name"]);
}
$type = pickType((int) ($_POST['assetTypes_id'] ?? 0), $instanceId, $owner);
if (!$type) materialFail("Asset type not found");
$typeId = (int) $type['assetTypes_id'];

// The reference items, with their own, as far as booking goes
$ids = [];
$tree = function (int $id, array $path) use (&$tree, &$ids, $instanceId): array {
    $path[] = $id;
    if (count($path) > 10) return [];
    $items = [];
    foreach (JobMaterialEditor::references($id, $instanceId) as $item) {
        if (in_array($item['id'], $path) or count($ids) >= 100) continue;
        $ids[] = $item['id'];
        $items[] = $item + ["items" => $tree($item['id'], $path)];
    }
    return $items;
};
$references = $tree($typeId, []);

// Reference items only the job's business has come from its own stock (JobMaterialEditor::linkedStock)
$free = $stock(array_values(array_unique(array_merge([$typeId], $ids))));
if ($owner !== $instanceId and $ids) {
    $DBLIB->where("assetTypes_id", $ids, "IN");
    $DBLIB->where("instances_id", $instanceId);
    $ownTypes = array_map('intval', array_column($DBLIB->get("assetTypes", null, ["assetTypes_id"]), 'assetTypes_id'));
    if ($ownTypes) $free = $stock($ownTypes, $instanceId) + $free;
}

// Alternatives, in every business the user may book from: the ones named on the type, the same type elsewhere, and others
// of its category (another business's own category counts if it has the same name)
$DBLIB->where("assetTypes_id", $typeId);
$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("assetTypesAlternatives_deleted", 0);
$marked = array_map('intval', array_column($DBLIB->get("assetTypesAlternatives", null, ["alternativeAssetTypes_id"]), 'alternativeAssetTypes_id'));
$businesses = materialBusinesses();
$alternatives = [];
foreach ($businesses as $business => $businessName) {
    $candidates = array_merge($marked, $business === $owner ? [] : [$typeId]);
    if ($type['category_id'] !== null) {
        $categories = SharedLists::expand("assetCategories", $instanceId, [$type['category_id']]);
        $categories = SharedLists::expand("assetCategories", $business, $categories);
        $DBLIB->join("assetCategories", "assetCategories.assetCategories_id = assetTypes.assetCategories_id", "LEFT");
        $DBLIB->where("(assetTypes.assetCategories_id IN (" . implode(",", $categories) . ") OR assetCategories.assetCategories_name = ?)", [$type['assetCategories_name']]);
        $DBLIB->where("assetTypes.assetTypes_id", $typeId, "!=");
        $DBLIB->where("assetTypes.assetTypes_deleted", 0);
        $DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$business]);
        $DBLIB->where("EXISTS (SELECT 1 FROM assets WHERE assets.assetTypes_id = assetTypes.assetTypes_id AND assets_deleted = 0 AND assets.instances_id = " . $business . ")");
        $DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
        $candidates = array_merge($candidates, array_column($DBLIB->get("assetTypes", 50, ["assetTypes.assetTypes_id"]), 'assetTypes_id'));
    }
    $candidates = array_values(array_unique(array_map('intval', $candidates)));
    $there = $stock($candidates, $business);
    $found = [];
    foreach ($candidates as $id) {
        if (($id === $typeId and $business === $owner) or ($there[$id]['free'] ?? 0) < 1) continue;
        $other = pickType($id, $instanceId, $business);
        if ($other) $found[] = ["id" => $id, "name" => JobMaterial::typeName($other), "marked" => in_array($id, $marked) || $id === $typeId,
            "stockInstance" => $business, "business" => count($businesses) > 1 ? $businessName : null] + $numbers($there[$id]);
    }
    usort($found, fn($a, $b) => [$a['id'] !== $typeId, !$a['marked'], $a['name']] <=> [$b['id'] !== $typeId, !$b['marked'], $b['name']]);
    array_push($alternatives, ...array_slice($found, 0, 8));
}
// The ones named for the type first, whichever business has them
usort($alternatives, fn($a, $b) => !$a['marked'] <=> !$b['marked']);

$withStock = function (array $items) use (&$withStock, $free, $numbers): array {
    return array_map(fn($item) => ["items" => $withStock($item['items'])] + $item + $numbers($free[$item['id']]), $items);
};

$case = Cases::type($typeId, $owner);
$holding = Cases::holding($typeId, $owner);
$freeCases = $holding ? $stock(array_keys($holding)) : [];
$from = gmdate("Y-m-d", strtotime($start . " UTC") - DAYS_AROUND * 86400);
$to = gmdate("Y-m-d", min(strtotime($end . " UTC") + DAYS_AROUND * 86400, strtotime($from . " UTC") + (MOST_DAYS - 1) * 86400));
finish(true, null, [
    "type" => ["id" => $typeId, "name" => JobMaterial::typeName($type), "category" => $type['assetCategories_name']],
    "days" => BookingAvailability::perDay([$typeId], $owner, $from, $to, $start, $end, (int) $project['projects_id'])[$typeId],
    "references" => $withStock($references), "withUnits" => $case ? [] : pickWithUnits($typeId, $owner, $instanceId, $end), "alternatives" => $alternatives,
    "caseContents" => $case ? array_map(fn($id) => ["name" => $case['names'][$id], "quantity" => $case['contents'][$id]], array_keys($case['contents'])) : [],
    // Cases it goes in, to book with it
    "cases" => array_map(fn($id) => ["id" => $id, "name" => $holding[$id]['name'], "holds" => $holding[$id]['contents'][$typeId],
        "others" => array_map(fn($other) => ["id" => $other, "name" => $holding[$id]['names'][$other], "quantity" => $holding[$id]['contents'][$other]], array_values(array_diff(array_keys($holding[$id]['contents']), [$typeId])))] + $numbers($freeCases[$id]), array_keys($holding)),
    "stockInstance" => $owner,
] + $numbers($free[$typeId]));
