<?php
require_once __DIR__ . '/../apiHeadSecure.php';
if (!$AUTH->serverPermissionCheck("PERMISSIONS:EDIT:USER_POSITION")) die("Sorry - you can't access this page");

if (!isset($_POST['action']) or !isset($_POST['users_userid']) or !isset($_POST["userPositions_id"])) finish(false, ["code" => null, "message"=> "Attribute error"]);

// Taking a server role away (or swapping it) must not leave nobody, or the editor, unable to change server permissions
require_once __DIR__ . '/../../common/libs/Auth/PermissionGroups.php';
$DBLIB->startTransaction();
$adminsBefore = PermissionGroups::serverAdmins();
function finishChecked(string $log, string $table, string $target, string $user): void
{
    global $DBLIB, $AUTH, $bCMS, $adminsBefore;
    $refused = PermissionGroups::lockOut($adminsBefore, (int) $AUTH->data['users_userid']);
    if ($refused) {
        $DBLIB->rollback();
        finish(false, ["code" => "LAST-ADMIN", "message" => $refused]);
    }
    $DBLIB->commit();
    $bCMS->auditLog($log, $table, $target, $AUTH->data['users_userid'], $user);
    finish(true);
}

if ($_POST['action'] == "DELETE") {
    $DBLIB->where("users_userid", $bCMS->sanitizeString($_POST["users_userid"]));
    $DBLIB->where("userPositions_id", $bCMS->sanitizeString($_POST["userPositions_id"]));
    if ($DBLIB->delete("userPositions")) finishChecked("DELETE", "userPositions", $bCMS->sanitizeString($_POST["userPositions_id"]), $bCMS->sanitizeString($_POST["users_userid"])); else finish(false, ["code" => null, "message"=> "Delete error"]);
} elseif ($_POST['action'] == "EDIT") {
    if (strlen($_POST["userPositions_show"] ?? "") < 1) finish(false, ["code" => null, "message"=> "Attribute data error"]);
    $data = [
        "users_userid"=>$bCMS->sanitizeString($_POST["users_userid"]),
        "positions_id"=>$bCMS->sanitizeString($_POST["positions_id"]),
        "userPositions_show"=>$bCMS->sanitizeString($_POST["userPositions_show"])
    ];
    if ($_POST['userPositions_id'] == 'new') {
        if ($DBLIB->insert("userPositions",$data)) finishChecked("CREATE", "userPositions", json_encode($data), $bCMS->sanitizeString($_POST["users_userid"])); else finish(false, ["code" => null, "message"=> "Insert error" . $DBLIB->getlastError()]);
    } else {
        $DBLIB->where("users_userid", $bCMS->sanitizeString($_POST["users_userid"]));
        $DBLIB->where("userPositions_id", $bCMS->sanitizeString($_POST["userPositions_id"]));
        if ($DBLIB->update("userPositions",$data)) finishChecked("EDIT", "userPositions", $bCMS->sanitizeString($_POST["userPositions_id"]), $bCMS->sanitizeString($_POST["users_userid"])); else finish(false, ["code" => null, "message"=> "Edit error"]);
    }
} else finish(false, ["code" => null, "message"=> "Attribute action error"]);

/** @OA\Post(
 *     path="/account/permissions.php", 
 *     summary="Permission Management", 
 *     description="Manage user pemissions
Requires server permission PERMISSIONS:EDIT:USER_POSITION", 
 *     operationId="permissionManagement", 
 *     tags={"account"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="action",
 *         in="query",
 *         description="DELETE, EDIT or new",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="users_userid",
 *         in="query",
 *         description="undefined",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="userPositions_id",
 *         in="query",
 *         description="undefined",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 * )
 */
