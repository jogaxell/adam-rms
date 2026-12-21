<?php
require_once __DIR__ . '/common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Manufacturers", "BREADCRUMB" => false];

$PAGEDATA['search'] = isset($_GET['q']) ? trim($_GET['q']) : "";
$PAGEDATA['all'] = isset($_GET['all']);
$instance = $AUTH->data['instance']['instances_id'];

$where = "(m.instances_id IS NULL OR m.instances_id = ?)";
$params = [$instance];
if ($PAGEDATA['search'] !== "") {
    $where .= " AND (m.manufacturers_name LIKE ? OR m.manufacturers_website LIKE ?)";
    array_push($params, "%" . $PAGEDATA['search'] . "%", "%" . $PAGEDATA['search'] . "%");
} elseif (!$PAGEDATA['all']) { // the business's own, and shared ones it has assets of
    $where .= " AND (m.instances_id = ? OR m.manufacturers_id IN (SELECT t.manufacturers_id FROM assets a JOIN assetTypes t ON t.assetTypes_id = a.assetTypes_id WHERE a.instances_id = ? AND a.assets_deleted = 0))";
    array_push($params, $instance, $instance);
}
$PAGEDATA['manufacturers'] = $DBLIB->rawQuery("SELECT m.*, NOT EXISTS (SELECT 1 FROM assetTypes WHERE assetTypes.manufacturers_id = m.manufacturers_id) AS unused
    FROM manufacturers m WHERE " . $where . " ORDER BY m.manufacturers_name", $params);

echo $TWIG->render('manufacturers.twig', $PAGEDATA);
