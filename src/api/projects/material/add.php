<?php
require_once __DIR__ . '/common.php';

/* Books a package ("packages_id" and "quantity"), a number of an asset type ("assetTypes_id" and "quantity"), or particular assets ("assets_id", one or a list).
 * For an asset inside a case "inCase" says "book" (the case) or "takeout" (the asset alone); without it the answer is INCASE.
 * With particular assets and "preview" = 1 nothing is saved: "came" says what would come along with them.
 * A type brings its pre-ticked reference items, and those in "extras" (a list of their types) as well. Instead, "references" says exactly which to book, as JSON
 * [{"id": type, "quantity": in all, "items": [the same for its own]}], with "alternatives" [{"id": type, "quantity"}] booked for what is short ("quantity" can then
 * be 0) and "alternativeNote" = 1 to say on them what they stand in for.
 * "case" = {"id": type, "quantity"} books it in cases whose contents are chosen on the job (from pick.php).
 * "stockInstance" books a type from the stock of another business the user belongs to */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
if (isset($_POST['assets_id'])) {
    $assets = materialIds('assets_id');
    materialChange(fn($job) => $job->addUnits($assets, materialAddSection(), materialInCase()), "lines", ($_POST['preview'] ?? '') === '1');
}
/** A posted JSON list, or null if it wasn't sent */
function addList(string $field): ?array
{
    if (!isset($_POST[$field])) return null;
    $list = is_string($_POST[$field]) ? json_decode($_POST[$field], true, 25) : null;
    if (!is_array($list) or count($list) > 200) materialFail("Invalid " . $field);
    return $list;
}
$references = addList('references');
$alternatives = addList('alternatives') ?? [];
$quantity = filter_var($_POST['quantity'] ?? 1, FILTER_VALIDATE_INT, ["options" => ["min_range" => $alternatives ? 0 : 1, "max_range" => JobMaterialEditor::MAX_QUANTITY]]);
if ($quantity === false) materialFail("Please enter a quantity between 1 and " . JobMaterialEditor::MAX_QUANTITY);
$owner = materialStockInstance();
if (is_numeric($_POST['packages_id'] ?? null)) materialChange(fn($job) => [$job->addPackage((int) $_POST['packages_id'], $quantity, materialAddSection())], "lines");
if (!is_numeric($_POST['assetTypes_id'] ?? null)) materialFail("Asset type not found");
if ($references !== null) materialChange(fn($job) => $job->addChoice((int) $_POST['assetTypes_id'], $quantity, materialAddSection(), $references, $alternatives, ($_POST['alternativeNote'] ?? '') === '1', $owner, addList('case')), "lines");
if ($quantity === 0 or $alternatives) materialFail("Invalid alternative");
$extras = array_filter((array) ($_POST['extras'] ?? []), 'is_numeric');
materialChange(fn($job) => [$job->addType((int) $_POST['assetTypes_id'], $quantity, materialAddSection(), $owner, $extras)], "lines");
