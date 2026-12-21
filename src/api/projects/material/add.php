<?php
require_once __DIR__ . '/common.php';

/* Books a package ("packages_id" and "quantity"), a number of an asset type ("assetTypes_id" and "quantity", with optional accessories as "extras", a list of their types), or particular assets ("assets_id", one or a list) */
materialRequire("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
if (isset($_POST['assets_id'])) {
    $assets = materialIds('assets_id');
    materialChange(fn($job) => $job->addUnits($assets, materialSection()), "lines");
}
$quantity = filter_var($_POST['quantity'] ?? 1, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => JobMaterialEditor::MAX_QUANTITY]]);
if ($quantity === false) materialFail("Please enter a quantity between 1 and " . JobMaterialEditor::MAX_QUANTITY);
if (is_numeric($_POST['packages_id'] ?? null)) materialChange(fn($job) => [$job->addPackage((int) $_POST['packages_id'], $quantity, materialSection())], "lines");
if (!is_numeric($_POST['assetTypes_id'] ?? null)) materialFail("Asset type not found");
$owner = is_numeric($_POST['stockInstance'] ?? null) ? (int) $_POST['stockInstance'] : null;
$extras = array_filter((array) ($_POST['extras'] ?? []), 'is_numeric');
materialChange(fn($job) => [$job->addType((int) $_POST['assetTypes_id'], $quantity, materialSection(), $owner, $extras)], "lines");
