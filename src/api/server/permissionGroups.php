<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Auth/PermissionGroups.php';

/* Creates, renames and deletes server permission groups (v2). Their permissions are changed by permissions/permissionsEditor.php */
if (!$AUTH->serverPermissionCheck("PERMISSIONS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$action = $_POST['action'] ?? '';
$name = trim((string) ($_POST['name'] ?? ''));
$id = (int) ($_POST['id'] ?? 0);
if ($action !== "delete" and ($name === "" or mb_strlen($name) > 255)) finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter a name."]);

if ($action === "create") {
    $id = $DBLIB->insert("positionsGroups", ["positionsGroups_name" => $name, "positionsGroups_actions" => ""]);
    if (!$id) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not create the group."]);
    $bCMS->auditLog("INSERT", "positionsGroups", $id . " - " . $name, $AUTH->data['users_userid']);
    finish(true, null, ["id" => $id]);
}

$DBLIB->where("positionsGroups_id", $id);
$group = $DBLIB->getOne("positionsGroups");
if (!$group) finish(false, ["code" => "NOT-FOUND", "message" => "That group no longer exists."]);

if ($action === "rename") {
    $DBLIB->where("positionsGroups_id", $id);
    if (!$DBLIB->update("positionsGroups", ["positionsGroups_name" => $name])) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not rename the group."]);
    $bCMS->auditLog("UPDATE", "positionsGroups", $id . " - renamed to " . $name, $AUTH->data['users_userid']);
    finish(true);
}
if ($action === "delete") {
    $DBLIB->startTransaction();
    $used = $DBLIB->rawQuery("SELECT positions_displayName FROM positions WHERE FIND_IN_SET(?, positions_positionsGroups)", [$id]);
    if ($used) finish(false, ["code" => "IN-USE", "message" => "Take this group off these positions first: " . htmlspecialchars(implode(", ", array_column($used, 'positions_displayName')))]);
    $DBLIB->where("positionsGroups_id", $id);
    if (!$DBLIB->delete("positionsGroups")) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not delete the group."]);
    if (!PermissionGroups::serverAdminLeft()) {
        $DBLIB->rollback();
        finish(false, ["code" => "LAST-ADMIN", "message" => "Nobody would be able to change server permissions any more."]);
    }
    $DBLIB->commit();
    $bCMS->auditLog("DELETE", "positionsGroups", $id . " - " . $group['positionsGroups_name'] . " - " . $group['positionsGroups_actions'], $AUTH->data['users_userid']);
    finish(true);
}
finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown action"]);

/** @OA\Post(
 *     path="/server/permissionGroups.php",
 *     summary="Server permission groups",
 *     description="Requires server permission PERMISSIONS:EDIT. action = create (name), rename (id, name) or delete (id)",
 *     operationId="serverPermissionGroups",
 *     tags={"permissions"},
 *     @OA\Response(response="200", description="Success"),
 * )
 */
