<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Auth/serverActions.php';
require_once __DIR__ . '/../common/libs/Auth/instanceActions.php';
require_once __DIR__ . '/../common/libs/Auth/DefaultRoles.php';
require_once __DIR__ . '/../common/libs/Auth/PermissionGroups.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Permissions", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("PERMISSIONS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$DBLIB->orderBy("positionsGroups_id", "ASC");
$PAGEDATA['columns'] = [];
foreach ($DBLIB->get("positionsGroups") as $group) {
    $PAGEDATA['columns'][] = ["id" => $group['positionsGroups_id'], "name" => $group['positionsGroups_name'],
        "actions" => explode(",", (string) $group['positionsGroups_actions']), "all" => false];
}
$PAGEDATA['groups'] = PermissionGroups::build($serverActions, true);

$DBLIB->orderBy("positions_rank", "ASC");
$DBLIB->orderBy("positions_id", "ASC");
$PAGEDATA['positions'] = [];
foreach ($DBLIB->get("positions") as $position) {
    $position['groups'] = array_map('intval', explode(",", (string) $position['positions_positionsGroups']));
    $PAGEDATA['positions'][] = $position;
}

$PAGEDATA['roleColumns'] = [];
foreach (DefaultRoles::templates() as $role) {
    $PAGEDATA['roleColumns'][] = ["id" => $role['defaultInstancePositions_id'], "name" => $role['defaultInstancePositions_name'],
        "actions" => explode(",", $role['defaultInstancePositions_actions']), "all" => trim($role['defaultInstancePositions_actions']) === "*"];
}
$PAGEDATA['roleGroups'] = PermissionGroups::build($instanceActions);

echo $TWIG->render('server/permissions.twig', $PAGEDATA);
?>
