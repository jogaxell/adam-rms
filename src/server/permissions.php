<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Auth/serverActions.php';
require_once __DIR__ . '/../common/libs/Auth/instanceActions.php';
require_once __DIR__ . '/../common/libs/Auth/DefaultRoles.php';
require_once __DIR__ . '/../common/libs/Auth/PermissionGroups.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Server roles", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("PERMISSIONS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$DBLIB->orderBy("positions_rank", "ASC");
$DBLIB->orderBy("positions_id", "ASC");
$positions = $DBLIB->get("positions");
// How many people have each server role (deleted accounts keep their rows, so aren't counted)
$users = array_column($DBLIB->rawQuery("SELECT userPositions.positions_id AS id, COUNT(DISTINCT userPositions.users_userid) AS users FROM userPositions
    INNER JOIN users ON users.users_userid = userPositions.users_userid AND users.users_deleted = 0
    WHERE userPositions.positions_id IS NOT NULL GROUP BY userPositions.positions_id"), 'users', 'id');
$PAGEDATA['serverRoles'] = [];
$PAGEDATA['columns'] = [];
foreach ($positions as $position) {
    $PAGEDATA['serverRoles'][] = ["id" => $position['positions_id'], "name" => $position['positions_displayName'], "users" => (int) ($users[$position['positions_id']] ?? 0)];
    $PAGEDATA['columns'][] = ["id" => $position['positions_id'], "name" => $position['positions_displayName'],
        "actions" => explode(",", (string) $position['positions_actions']), "all" => false];
}
$PAGEDATA['groups'] = PermissionGroups::build($serverActions, true);

$PAGEDATA['roleColumns'] = [];
foreach (DefaultRoles::templates() as $role) {
    $PAGEDATA['roleColumns'][] = ["id" => $role['defaultInstancePositions_id'], "name" => $role['defaultInstancePositions_name'],
        "actions" => explode(",", $role['defaultInstancePositions_actions']), "all" => trim($role['defaultInstancePositions_actions']) === "*"];
}
$PAGEDATA['roleGroups'] = PermissionGroups::build($instanceActions);

echo $TWIG->render('server/permissions.twig', $PAGEDATA);
?>
