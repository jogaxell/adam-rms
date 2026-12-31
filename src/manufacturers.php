<?php
require_once __DIR__ . '/common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Manufacturers", "BREADCRUMB" => false];

$PAGEDATA['search'] = isset($_GET['q']) ? trim($_GET['q']) : "";
$PAGEDATA['all'] = isset($_GET['all']);
$instance = (int) $AUTH->data['instance']['instances_id'];

$where = SharedLists::visible("manufacturers", $instance, "m");
$params = [];
if ($PAGEDATA['search'] !== "") {
    $where .= " AND (m.manufacturers_name LIKE ? OR m.manufacturers_website LIKE ?)";
    array_push($params, "%" . $PAGEDATA['search'] . "%", "%" . $PAGEDATA['search'] . "%");
} elseif (!$PAGEDATA['all']) { // the business's own, and shared ones it has assets of
    $used = array_column($DBLIB->rawQuery("SELECT DISTINCT t.manufacturers_id FROM assets a JOIN assetTypes t ON t.assetTypes_id = a.assetTypes_id WHERE a.instances_id = ? AND a.assets_deleted = 0 AND t.manufacturers_id IS NOT NULL", [$instance]), 'manufacturers_id');
    $where .= " AND (m.instances_id = ?" . ($used ? " OR m.manufacturers_id IN (" . implode(",", SharedLists::current("manufacturers", $instance, $used)) . ")" : "") . ")";
    $params[] = $instance;
}
// Which can be deleted: its own if no asset type at all has it, a shared one if none of the business's does
$PAGEDATA['manufacturers'] = $DBLIB->rawQuery("SELECT m.*, NOT EXISTS (SELECT 1 FROM assetTypes t WHERE t.manufacturers_id = m.manufacturers_id
        AND (m.instances_id IS NOT NULL OR (t.assetTypes_deleted = 0 AND (t.instances_id = ? OR (t.instances_id IS NULL AND EXISTS (SELECT 1 FROM assets a WHERE a.assetTypes_id = t.assetTypes_id AND a.instances_id = ? AND a.assets_deleted = 0)))))) AS unused
    FROM manufacturers m WHERE " . $where . " ORDER BY m.manufacturers_name", [$instance, $instance, ...$params]);

echo $TWIG->render('manufacturers.twig', $PAGEDATA);
