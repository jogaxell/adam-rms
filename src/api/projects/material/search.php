<?php
require_once __DIR__ . '/common.php';

/* Finds asset types to add to a job by name, with how many are free, or the asset with exactly this tag or barcode */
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

$DBLIB->join("manufacturers", SharedLists::on("manufacturers", "assetTypes.manufacturers_id", (int) $AUTH->data['instance']['instances_id']), "LEFT");
$DBLIB->join("assetCategories", SharedLists::on("assetCategories", "assetTypes.assetCategories_id", (int) $AUTH->data['instance']['instances_id']), "LEFT");
foreach (array_slice(preg_split('/\s+/', $term), 0, 8) as $word) {
    $like = "%" . addcslashes($word, '%_\\') . "%";
    $DBLIB->where("(assetTypes.assetTypes_name LIKE ? OR manufacturers.manufacturers_name LIKE ?)", [$like, $like]);
}
$DBLIB->where("EXISTS (SELECT 1 FROM assets WHERE assets.assetTypes_id = assetTypes.assetTypes_id AND assets_deleted = 0 AND assets.instances_id = " . $owner . ")");
$DBLIB->orderBy("(assetTypes.assetTypes_name LIKE '" . $DBLIB->escape(addcslashes($term, '%_\\')) . "%')", "DESC");
$DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
$types = $DBLIB->get("assetTypes", 12, ["assetTypes.assetTypes_id", "assetTypes.assetTypes_name", "manufacturers.manufacturers_id", "manufacturers.manufacturers_name", "assetCategories.assetCategories_name"]);
$stock = BookingAvailability::forPeriod(array_column($types, 'assetTypes_id'), $owner, $project['projects_dates_deliver_start'], $project['projects_dates_deliver_end'], (int) $project['projects_id']);
// Packages by name, or by their code
$like = "%" . addcslashes($term, '%_\\') . "%";
// Packages are the job's business's own, so they are only offered with its stock
$packages = $owner !== $instanceId ? [] : $DBLIB->rawQuery("SELECT packages_id AS id, packages_name AS name, packages_description AS description, packages_barcode <=> ? AS exact,
        (SELECT COUNT(*) FROM packagesItems WHERE packagesItems.packages_id = packages.packages_id AND packagesItems_deleted = 0) AS types
    FROM packages WHERE instances_id = ? AND packages_deleted = 0 AND (users_userid IS NULL OR users_userid = ?) AND (packages_name LIKE ? OR packages_barcode = ?)
    ORDER BY packages_barcode = ? DESC, packages_name LIMIT 5", [$term, $AUTH->data['instance']['instances_id'], $AUTH->data['users_userid'], $like, $term, $term]);
$extras = JobMaterialEditor::extras(array_column($types, 'assetTypes_id'), (int) $AUTH->data['instance']['instances_id']);
finish(true, null, ["asset" => $asset, "packages" => $packages, "types" => array_map(fn($type) => [
    "id" => (int) $type['assetTypes_id'], "name" => JobMaterial::typeName($type), "category" => $type['assetCategories_name'], "extras" => $extras[$type['assetTypes_id']] ?? [],
] + array_intersect_key($stock[$type['assetTypes_id']], ["owned" => 0, "free" => 0, "held" => 0]), $types)]);
