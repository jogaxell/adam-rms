<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Auth/PermissionGroups.php';

/* Creates, changes and deletes server positions: a name, a rank and the permission groups it is in (v2) */
if (!$AUTH->serverPermissionCheck("PERMISSIONS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$action = $_POST['action'] ?? '';
$id = (int) ($_POST['id'] ?? 0);

$position = null;
if ($id) {
    $DBLIB->where("positions_id", $id);
    $position = $DBLIB->getOne("positions");
    if (!$position) finish(false, ["code" => "NOT-FOUND", "message" => "That position no longer exists."]);
}

$DBLIB->startTransaction();
if ($action === "save") {
    $name = trim((string) ($_POST['name'] ?? ''));
    if ($name === "" or mb_strlen($name) > 255) finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter a name."]);
    $rank = filter_var($_POST['rank'] ?? 4, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0, "max_range" => 127]]);
    if ($rank === false) finish(false, ["code" => "PARAM-ERROR", "message" => "Rank must be a number from 0 to 127."]);
    $known = array_column($DBLIB->rawQuery("SELECT positionsGroups_id FROM positionsGroups"), 'positionsGroups_id');
    $groups = array_values(array_intersect($known, array_map('intval', (array) ($_POST['groups'] ?? []))));
    $data = ["positions_displayName" => $name, "positions_rank" => $rank, "positions_positionsGroups" => implode(",", $groups)];
    if ($position) {
        $DBLIB->where("positions_id", $id);
        if (!$DBLIB->update("positions", $data)) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not save the position."]);
    } else {
        $id = $DBLIB->insert("positions", $data);
        if (!$id) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not create the position."]);
    }
    $log = $id . " - " . $name . " - rank " . $rank . " - groups " . implode(",", $groups);
} elseif ($action === "delete" and $position) {
    $DBLIB->where("positions_id", $id);
    $users = $DBLIB->getValue("userPositions", "COUNT(*)");
    if ($users > 0) finish(false, ["code" => "IN-USE", "message" => "Users still have this position (" . (int) $users . "). Remove it from them first."]);
    $DBLIB->where("positions_id", $id);
    if (!$DBLIB->delete("positions")) finish(false, ["code" => "SAVE-ERROR", "message" => "Could not delete the position."]);
    $log = $id . " - " . $position['positions_displayName'];
} else finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown action"]);

if (!PermissionGroups::serverAdminLeft()) {
    $DBLIB->rollback();
    finish(false, ["code" => "LAST-ADMIN", "message" => "Nobody would be able to change server permissions any more."]);
}
$DBLIB->commit();
$bCMS->auditLog($action === "delete" ? "DELETE" : ($position ? "UPDATE" : "INSERT"), "positions", $log, $AUTH->data['users_userid']);
finish(true, null, ["id" => $id]);

/** @OA\Post(
 *     path="/server/positions.php",
 *     summary="Server positions",
 *     description="Requires server permission PERMISSIONS:EDIT. action = save (id to change, name, rank 0-127, groups[] ids) or delete (id)",
 *     operationId="serverPositions",
 *     tags={"permissions"},
 *     @OA\Response(response="200", description="Success"),
 * )
 */
