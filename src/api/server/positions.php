<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Auth/PermissionGroups.php';

/* Adds, renames, reorders and deletes server roles (v2). Their permissions are changed by permissions/permissionsEditor.php */
if (!$AUTH->serverPermissionCheck("PERMISSIONS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$action = $_POST['action'] ?? '';
$id = (int) ($_POST['id'] ?? 0);
$name = trim((string) ($_POST['name'] ?? ''));
if (in_array($action, ["add", "rename"]) and ($name === "" or mb_strlen($name) > 255)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter a name."]);

$DBLIB->startTransaction();
$roles = $DBLIB->rawQuery("SELECT positions_id, positions_displayName, positions_rank FROM positions ORDER BY positions_rank, positions_id FOR UPDATE");
$index = array_search($id, array_map('intval', array_column($roles, 'positions_id')), true);
if ($action !== "add" and $index === false) finish(false, ["code" => "NOT-FOUND", "message" => "That server role no longer exists."]);
$admins = PermissionGroups::serverAdmins();

function saveRole(int $id, array $data): void
{
    global $DBLIB;
    $DBLIB->where("positions_id", $id);
    if (!$DBLIB->update("positions", $data)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the server role."]);
}

if ($action === "add") {
    // Listed after the others, with no permissions yet. The rank column holds up to 127
    $rank = $roles ? min(127, max(array_column($roles, 'positions_rank')) + 1) : 1;
    $id = $DBLIB->insert("positions", ["positions_displayName" => $name, "positions_rank" => $rank, "positions_actions" => ""]);
    if (!$id) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not add the server role."]);
    $log = ["INSERT", $id . " - " . $name];
} elseif ($action === "rename") {
    saveRole($id, ["positions_displayName" => $name]);
    $log = ["UPDATE", $id . " - renamed to " . $name];
} elseif ($action === "move") {
    $to = $index + (($_POST['direction'] ?? '') === "up" ? -1 : 1);
    if (isset($roles[$to])) {
        [$roles[$index], $roles[$to]] = [$roles[$to], $roles[$index]];
        foreach ($roles as $rank => $role) saveRole((int) $role['positions_id'], ["positions_rank" => min(127, $rank + 1)]);
    }
    $log = ["UPDATE", $id . " - moved to " . ($to + 1)];
} elseif ($action === "delete") {
    $users = (int) $DBLIB->rawQueryOne("SELECT COUNT(DISTINCT users.users_userid) AS c FROM userPositions
        JOIN users ON users.users_userid = userPositions.users_userid AND users.users_deleted = 0 WHERE userPositions.positions_id = ?", [$id])['c'];
    if ($users > 0) finish(false, ["code" => "IN-USE", "message" => "Users still have this server role (" . $users . "). Remove it from them first."]);
    // Deleted accounts may still have it: take it off them first, or the database would delete their rows with the role
    $DBLIB->where("positions_id", $id);
    if (!$DBLIB->update("userPositions", ["positions_id" => null])) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not delete the server role."]);
    $DBLIB->where("positions_id", $id);
    if (!$DBLIB->delete("positions")) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not delete the server role."]);
    $log = ["DELETE", $id . " - " . $roles[$index]['positions_displayName']];
} else finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown action"]);

$refused = PermissionGroups::lockOut($admins, (int) $AUTH->data['users_userid']);
if ($refused) {
    $DBLIB->rollback();
    finish(false, ["code" => "LAST-ADMIN", "message" => $refused]);
}
$DBLIB->commit();
$bCMS->auditLog($log[0], "positions", $log[1], $AUTH->data['users_userid']);
finish(true, null, ["id" => $id]);

/** @OA\Post(
 *     path="/server/positions.php",
 *     summary="Server roles",
 *     description="Requires server permission PERMISSIONS:EDIT. action = add (name), rename (id, name), move (id, direction up|down) or delete (id, refused while users have the role)",
 *     operationId="serverRoles",
 *     tags={"permissions"},
 *     @OA\Response(response="200", description="Success"),
 * )
 */
