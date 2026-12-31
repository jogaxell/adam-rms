<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Auth/instanceActions.php';
require_once __DIR__ . '/../../common/libs/Auth/DefaultRoles.php';
require_once __DIR__ . '/../../common/libs/Auth/PermissionGroups.php';

/* The roles new businesses get (v2): add, rename, move, delete and change what each may do */
if (!$AUTH->serverPermissionCheck("PERMISSIONS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$action = $_POST['action'] ?? '';
$id = (int) ($_POST['id'] ?? $_POST['position'] ?? 0);
$name = trim((string) ($_POST['name'] ?? ''));
if (in_array($action, ["add", "rename"]) and ($name === "" or mb_strlen($name) > 200)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter a name."]);
$roles = DefaultRoles::templates();

function saveRole(int $id, array $data): void
{
    global $DBLIB, $bCMS, $AUTH;
    $DBLIB->where("defaultInstancePositions_id", $id);
    if (!$DBLIB->update("defaultInstancePositions", $data)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the role."]);
    $bCMS->auditLog("UPDATE", "defaultInstancePositions", $id . " - " . json_encode($data), $AUTH->data['users_userid']);
}

if ($action === "add") {
    $rank = $roles ? max(array_column($roles, 'defaultInstancePositions_rank')) + 1 : 1;
    $id = $DBLIB->insert("defaultInstancePositions", ["defaultInstancePositions_name" => $name, "defaultInstancePositions_rank" => $rank, "defaultInstancePositions_actions" => ""]);
    if (!$id) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not add the role."]);
    $bCMS->auditLog("INSERT", "defaultInstancePositions", $id . " - " . $name, $AUTH->data['users_userid']);
    finish(true, null, ["id" => $id]);
}

$index = array_search($id, array_map('intval', array_column($roles, 'defaultInstancePositions_id')), true);
if ($index === false) finish(false, ["code" => "NOT-FOUND", "message" => "That role no longer exists."]);
$role = $roles[$index];

if ($action === "rename") {
    saveRole($id, ["defaultInstancePositions_name" => $name]);
} elseif ($action === "delete") {
    saveRole($id, ["defaultInstancePositions_deleted" => 1]);
} elseif ($action === "move") {
    $to = $index + (($_POST['direction'] ?? '') === "up" ? -1 : 1);
    if (isset($roles[$to])) {
        [$roles[$index], $roles[$to]] = [$roles[$to], $roles[$index]];
        foreach ($roles as $rank => $each) saveRole((int) $each['defaultInstancePositions_id'], ["defaultInstancePositions_rank" => $rank + 1]);
    }
} elseif ($action === "all") {
    // Switching "all" off keeps every permission ticked, ready to untick some
    saveRole($id, ["defaultInstancePositions_actions" => ($_POST['all'] ?? '') === "1" ? "*" : implode(",", array_keys($instanceActions))]);
} elseif ($action === "") {
    if (trim($role['defaultInstancePositions_actions']) === "*") finish(false, ["code" => "PARAM-ERROR", "message" => "This role has all permissions. Switch that off first."]);
    $actions = PermissionGroups::change($role['defaultInstancePositions_actions'], $_POST, $instanceActions);
    if ($actions === null) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown permission"]);
    saveRole($id, ["defaultInstancePositions_actions" => $actions]);
} else finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown action"]);
finish(true);

/** @OA\Post(
 *     path="/server/defaultRoles.php",
 *     summary="Roles for new businesses",
 *     description="Requires server permission PERMISSIONS:EDIT. action = add (name), rename (id, name), delete (id), move (id, direction up|down), all (id, all 1|0), or none to change permissions (position = id, addpermission / removepermission, one key or an array)",
 *     operationId="serverDefaultRoles",
 *     tags={"permissions"},
 *     @OA\Response(response="200", description="Success"),
 * )
 */
