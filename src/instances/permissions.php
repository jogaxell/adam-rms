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
$positions = $DBLIB->get("instancePositions");
// How many people have each role (deleted accounts keep their membership rows, so aren't counted)
$users = array_column($DBLIB->rawQuery("SELECT userInstances.instancePositions_id AS id, COUNT(DISTINCT userInstances.users_userid) AS users FROM userInstances
    INNER JOIN instancePositions ON instancePositions.instancePositions_id = userInstances.instancePositions_id
    INNER JOIN users ON users.users_userid = userInstances.users_userid
    WHERE instancePositions.instances_id = ? AND userInstances_deleted = 0 AND users_deleted = 0 GROUP BY userInstances.instancePositions_id", [$AUTH->data['instance']['instances_id']]), 'users', 'id');
$PAGEDATA['roles'] = [];
$PAGEDATA['columns'] = [];
foreach ($positions as $position) {
    $PAGEDATA['roles'][] = ["id" => $position['instancePositions_id'], "name" => $position['instancePositions_displayName'], "users" => (int) ($users[$position['instancePositions_id']] ?? 0)];
    $PAGEDATA['columns'][] = ["id" => $position['instancePositions_id'], "name" => $position['instancePositions_displayName'],
        "actions" => explode(",", (string) $position['instancePositions_actions']), "all" => false];
}
$PAGEDATA['groups'] = PermissionGroups::build($instanceActions, false, $AUTH->data['instance']['modules']);

echo $TWIG->render('instances/instances_permissions.twig', $PAGEDATA);
?>
