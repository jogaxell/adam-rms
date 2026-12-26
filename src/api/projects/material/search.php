<?php
require_once __DIR__ . '/common.php';

/* Finds asset types to add to a job by name or category, with how many are free, or the asset with exactly this tag or barcode.
   all=1 finds types in every business the user may book from */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
$term = trim((string) ($_POST['term'] ?? ''));
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$owner = materialStockInstance(); // Whose stock is searched
if ($term === '') finish(true, null, ["types" => [], "asset" => null]);
$DBLIB->where("projects_id", $_POST['projects_id']);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
$project = $DBLIB->getOne("projects", ["projects_id", "projects_dates_deliver_start", "projects_dates_deliver_end"]);
if (!$project or !$project['projects_dates_deliver_start'] or !$project['projects_dates_deliver_end']) materialFail("Please set the job's dates before adding material");

$asset = null;
$assetId = AssetInfo::byTag($term, [$owner]);
if ($assetId !== null) {
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "INNER");
    $DBLIB->where("assets_id", $assetId);
    $asset = $DBLIB->getOne("assets", ["assets_id AS id", "assets_tag AS tag", "assetTypes_name AS name"]);
    $asset['reason'] = JobMaterialEditor::unavailable([$assetId], $project)[$assetId] ?? null;
}

/** Asset types of one business's stock that match the query already set up with $where, with what is free */
function searchTypes(int $owner, array $project, callable $where, int $limit): array
{
    global $DBLIB, $AUTH;
    $instanceId = (int) $AUTH->data['instance']['instances_id'];
    $DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", $instanceId), "LEFT");
    $DBLIB->join("assetCategories", SharedLists::on("assetCategories", "assetTypes.assetCategories_id", $instanceId), "LEFT");
    $where();
    $DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$owner]);
    $DBLIB->where("assetTypes.assetTypes_deleted", 0);
    $DBLIB->where("EXISTS (SELECT 1 FROM assets WHERE assets.assetTypes_id = assetTypes.assetTypes_id AND assets_deleted = 0 AND assets.instances_id = " . $owner . ")");
    $DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
    $types = $DBLIB->get("assetTypes", $limit, ["assetTypes.assetTypes_id", "assetTypes.assetTypes_name", "manufacturers.manufacturers_id", "manufacturers.manufacturers_name", "assetCategories.assetCategories_name"]);
    if (!$types) return [];
    $stock = BookingAvailability::forPeriod(array_column($types, 'assetTypes_id'), $owner, $project['projects_dates_deliver_start'], $project['projects_dates_deliver_end'], (int) $project['projects_id']);
    $extras = JobMaterialEditor::extras(array_column($types, 'assetTypes_id'), $instanceId);
    return array_map(fn($type) => [
        "id" => (int) $type['assetTypes_id'], "name" => JobMaterial::typeName($type), "category" => $type['assetCategories_name'], "extras" => $extras[$type['assetTypes_id']] ?? [],
    ] + array_intersect_key($stock[$type['assetTypes_id']], ["owned" => 0, "free" => 0, "held" => 0]), $types);
}

/** Types whose name or manufacturer has every word of the term, those starting with it first */
function searchByName(int $owner, array $project, string $term): array
{
    return searchTypes($owner, $project, function () use ($term) {
        global $DBLIB;
        foreach (array_slice(preg_split('/\s+/', $term), 0, 8) as $word) {
            $like = "%" . addcslashes($word, '%_\\') . "%";
            $DBLIB->where("(assetTypes.assetTypes_name LIKE ? OR manufacturers.manufacturers_name LIKE ?)", [$like, $like]);
        }
        $DBLIB->orderBy("(assetTypes.assetTypes_name LIKE '" . $DBLIB->escape(addcslashes($term, '%_\\')) . "%')", "DESC");
    }, 12);
}

/**
 * The categories the term names, by their own name or their group's ("mixing desk" finds "Mixing Desks"), with all their
 * types the business has stock of
 * @return array<int, array{name: string, group: string, types: array}>
 */
function searchCategories(int $owner, array $project, string $term): array
{
    global $DBLIB;
    if (mb_strlen($term) < 3) return [];
    $words = array_map(fn($word) => mb_strlen($word) > 3 ? preg_replace('/s$/u', '', $word) : $word, preg_split('/\s+/', mb_strtolower($term)));
    $matches = function (?string $name) use ($words) {
        foreach ($words as $word) if (mb_strpos(mb_strtolower((string) $name), $word) === false) return false;
        return true;
    };
    SharedLists::categories($owner);
    $DBLIB->orderBy("assetCategories.assetCategories_name", "ASC");
    $found = [];
    foreach ($DBLIB->get("assetCategories", null, ["assetCategories.assetCategories_id", "assetCategories.assetCategories_name", "assetCategoriesGroups.assetCategoriesGroups_name"]) as $category) {
        if (!$matches($category['assetCategories_name']) and !$matches($category['assetCategoriesGroups_name'])) continue;
        $found[$category['assetCategories_name']] ??= ["group" => $category['assetCategoriesGroups_name'], "ids" => []];
        $found[$category['assetCategories_name']]['ids'][] = (int) $category['assetCategories_id'];
    }
    $categories = [];
    $left = 150; // So a short term can't list the whole stock
    foreach (array_slice($found, 0, 8, true) as $name => $category) {
        if ($left < 1) break;
        $ids = SharedLists::expand("assetCategories", $owner, $category['ids']);
        $types = searchTypes($owner, $project, function () use ($ids) {
            global $DBLIB;
            $DBLIB->where("assetTypes.assetCategories_id", $ids, "IN");
        }, $left);
        if (!$types) continue;
        $left -= count($types);
        $categories[] = ["name" => (string) $name, "group" => (string) $category['group'], "types" => $types];
    }
    return $categories;
}

if (($_POST['all'] ?? '') === '1') { // Alternatives: the stock of every business the user may book from
    $types = [];
    foreach (materialBusinesses() as $business => $name) {
        $found = array_merge(searchByName($business, $project, $term), ...array_column(searchCategories($business, $project, $term), 'types'));
        foreach (array_column($found, null, 'id') as $type) $types[] = $type + ["stockInstance" => $business, "business" => $name];
    }
    finish(true, null, ["asset" => null, "packages" => [], "types" => $types, "categories" => []]);
}

$categories = searchCategories($owner, $project, $term);
$grouped = [];
foreach ($categories as $category) foreach ($category['types'] as $type) $grouped[$type['id']] = true;
$types = array_values(array_filter(searchByName($owner, $project, $term), fn($type) => !isset($grouped[$type['id']])));
// Packages by name, or by their code
$like = "%" . addcslashes($term, '%_\\') . "%";
// Packages are the job's business's own, so they are only offered with its stock
$packages = $owner !== $instanceId ? [] : $DBLIB->rawQuery("SELECT packages_id AS id, packages_name AS name, packages_description AS description, packages_barcode <=> ? AS exact,
        (SELECT COUNT(*) FROM packagesItems WHERE packagesItems.packages_id = packages.packages_id AND packagesItems_deleted = 0) AS types
    FROM packages WHERE instances_id = ? AND packages_deleted = 0 AND (users_userid IS NULL OR users_userid = ?) AND (packages_name LIKE ? OR packages_barcode = ?)
    ORDER BY packages_barcode = ? DESC, packages_name LIMIT 5", [$term, $AUTH->data['instance']['instances_id'], $AUTH->data['users_userid'], $like, $term, $term]);
finish(true, null, ["asset" => $asset, "packages" => $packages, "types" => $types, "categories" => $categories]);
