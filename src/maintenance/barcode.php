<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Booking/Warehouse.php';

if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_BARCODES:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Barcode Scanner", "BREADCRUMB" => false];
if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:CHECK_IN")) $PAGEDATA['checkInStatuses'] = Warehouse::statuses((int) $AUTH->data['instance']['instances_id']);

// Check out: jobs that haven't ended (or ended in the last week) and still use material, soonest first
if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS")) {
    $statuses = Warehouse::statuses((int) $AUTH->data['instance']['instances_id'])['all'];
    $jobs = $DBLIB->rawQuery("SELECT projects.projects_id, projects.projects_name, projects.projects_number, projects.projects_dates_deliver_start, projects.projects_dates_deliver_end, clients.clients_name
        FROM projects INNER JOIN projectsTypes ON projectsTypes.projectsTypes_id = projects.projectsTypes_id
        INNER JOIN projectsStatuses ON projectsStatuses.projectsStatuses_id = projects.projectsStatuses_id
        LEFT JOIN clients ON clients.clients_id = projects.clients_id
        WHERE projects.instances_id = ? AND projects_deleted = 0 AND projects_archived = 0 AND projectsTypes_config_assets = 1 AND projectsStatuses_stockEffect != 'release'
        AND (projects_dates_deliver_end IS NULL OR projects_dates_deliver_end >= ?)
        AND EXISTS (SELECT 1 FROM projectsLines WHERE projectsLines.projects_id = projects.projects_id AND projectsLines_deleted = 0 AND projectsLines_kind = 'type')
        ORDER BY projects_dates_deliver_start IS NULL, projects_dates_deliver_start, projects.projects_id LIMIT 300",
        [$AUTH->data['instance']['instances_id'], date('Y-m-d H:i:s', strtotime('-7 days'))]);
    $PAGEDATA['checkOut'] = [
        "statuses" => array_values(array_filter($statuses, fn($status) => $status['assetsAssignmentsStatus_step'] !== 'back')),
        "jobs" => $jobs,
    ];
}

echo $TWIG->render('maintenance/barcode.twig', $PAGEDATA);
