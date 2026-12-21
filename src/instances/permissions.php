<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Auth/instanceActions.php';
require_once __DIR__ . '/../common/libs/Auth/PermissionGroups.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Roles & permissions", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:ROLES_AND_PERMISSIONS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$DBLIB->orderBy("instancePositions_rank", "ASC");
$DBLIB->orderBy("instancePositions_id", "ASC");
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("instancePositions_deleted",0);
$PAGEDATA['columns'] = [];
foreach ($DBLIB->get("instancePositions") as $position) {
    $PAGEDATA['columns'][] = ["id" => $position['instancePositions_id'], "name" => $position['instancePositions_displayName'],
        "actions" => explode(",", (string) $position['instancePositions_actions']), "all" => false];
}
$PAGEDATA['groups'] = PermissionGroups::build($instanceActions, false, $AUTH->data['instance']['modules']);

echo $TWIG->render('instances/instances_permissions.twig', $PAGEDATA);
?>
