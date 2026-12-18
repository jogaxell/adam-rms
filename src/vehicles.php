<?php
require_once __DIR__ . '/common/headSecure.php';

/*
 * Vehicles (fork): a business's vans and trucks, kept apart from assets, with a price per km for transport costs.
 */
$PAGEDATA['pageConfig'] = ["TITLE" => "Vehicles", "BREADCRUMB" => false];
if (!$AUTH->instancePermissionCheck("BUSINESS:VEHICLES:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['showArchived'] = isset($_GET['archive']);
$PAGEDATA['search'] = isset($_GET['q']) ? trim((string) $_GET['q']) : '';

$DBLIB->where("vehicles.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("vehicles.vehicles_deleted", 0);
$DBLIB->where("vehicles.vehicles_archived", $PAGEDATA['showArchived'] ? 1 : 0);
if ($PAGEDATA['search'] !== '') {
    $DBLIB->where("(vehicles.vehicles_name LIKE ? OR vehicles.vehicles_licensePlate LIKE ? OR vehicles.vehicles_brand LIKE ? OR vehicles.vehicles_model LIKE ?)", array_fill(0, 4, '%' . $PAGEDATA['search'] . '%'));
}
$DBLIB->orderBy("vehicles.vehicles_name", "ASC");
$DBLIB->join("crewRoles", "vehicles.crewRoles_id=crewRoles.crewRoles_id", "LEFT");
$PAGEDATA['vehicles'] = $DBLIB->get("vehicles", null, ["vehicles.*", "crewRoles.crewRoles_name", "crewRoles.crewRoles_deleted"]);
$PAGEDATA['crewRoles'] = $bCMS->crewRoles($AUTH->data['instance']['instances_id']); // For the driver role (fork)

// How far each one has been charged on projects, and when it was last used
foreach ($PAGEDATA['vehicles'] as $index => $vehicle) {
    $DBLIB->where("payments.payments_vehicles_id", $vehicle['vehicles_id']);
    $DBLIB->where("payments.payments_type", 5);
    $DBLIB->where("payments.payments_deleted", 0);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->join("projects", "payments.projects_id=projects.projects_id", "LEFT");
    $usage = $DBLIB->getOne("payments", ["COUNT(*) AS jobs", "SUM(payments.payments_distanceKm) AS km", "MAX(payments.payments_date) AS lastUsed"]);
    $PAGEDATA['vehicles'][$index]['usage'] = $usage;
}

echo $TWIG->render('vehicles.twig', $PAGEDATA);
