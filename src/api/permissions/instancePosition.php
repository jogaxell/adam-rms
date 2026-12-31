<?php
require_once __DIR__ . '/../apiHeadSecure.php';

/* Renames, reorders or deletes a role of the business (v2) */
if (!$AUTH->instancePermissionCheck("BUSINESS:ROLES_AND_PERMISSIONS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$action = $_POST['action'] ?? '';

$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("instancePositions_deleted", 0);
$DBLIB->orderBy("instancePositions_rank", "ASC");
$DBLIB->orderBy("instancePositions_id", "ASC");
$roles = $DBLIB->get("instancePositions", null, ["instancePositions_id", "instancePositions_displayName", "instancePositions_rank"]);
$index = array_search((int) ($_POST['position'] ?? 0), array_map('intval', array_column($roles, 'instancePositions_id')), true);
if ($index === false) finish(false, ["code" => "NOT-FOUND", "message" => "That role no longer exists."]);
$role = $roles[$index];
$id = (int) $role['instancePositions_id'];

function saveRole(int $id, array $data): void
{
    global $DBLIB, $instanceId;
    $DBLIB->where("instancePositions_id", $id);
    $DBLIB->where("instances_id", $instanceId);
    if (!$DBLIB->update("instancePositions", $data)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the role."]);
}

if ($action === "edit") {
    $name = trim((string) ($_POST['name'] ?? ''));
    if ($name === "" or mb_strlen($name) > 200) finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter a name."]);
    saveRole($id, ["instancePositions_displayName" => $name]);
    // Its new place in the list (1 is first); the others move up or down to make room
    $order = max(1, min(count($roles), (int) ($_POST['order'] ?? $index + 1)));
    if ($order !== $index + 1) {
        array_splice($roles, $index, 1);
        array_splice($roles, $order - 1, 0, [$role]);
        foreach ($roles as $rank => $each) saveRole((int) $each['instancePositions_id'], ["instancePositions_rank" => $rank + 1]);
    }
    $bCMS->auditLog("UPDATE", "instancePositions", $id . " - " . $name . " - order " . $order, $AUTH->data['users_userid']);
} elseif ($action === "delete") {
    // A role somebody still has can't be deleted, as for server positions
    $users = (int) $DBLIB->rawQueryOne("SELECT COUNT(DISTINCT userInstances.users_userid) AS users FROM userInstances INNER JOIN users ON users.users_userid = userInstances.users_userid
        WHERE instancePositions_id = ? AND userInstances_deleted = 0 AND users_deleted = 0", [$id])['users'];
    if ($users > 0) finish(false, ["code" => "IN-USE", "message" => "Users still have this role (" . $users . "). Give them another role first."]);
    saveRole($id, ["instancePositions_deleted" => 1]);
    $bCMS->auditLog("DELETE", "instancePositions", $id . " - " . $role['instancePositions_displayName'], $AUTH->data['users_userid']);
} else finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown action"]);
finish(true);

/** @OA\Post(
 *     path="/permissions/instancePosition.php",
 *     summary="Edit or delete a role of the business",
 *     description="Requires Instance Permission BUSINESS:ROLES_AND_PERMISSIONS:EDIT. action = edit (position, name, order from 1) or delete (position; refused while users have the role)",
 *     operationId="instancePosition",
 *     tags={"permissions"},
 *     @OA\Response(response="200", description="Success"),
 * )
 */
