<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Auth/serverActions.php';
require_once __DIR__ . '/../../common/libs/Auth/PermissionGroups.php';
header("Content-Type: text/plain");


if (!$AUTH->serverPermissionCheck("PERMISSIONS:EDIT") or !isset($_POST['position'])) die("404");

$DBLIB->startTransaction();
$role = $DBLIB->rawQueryOne("SELECT * FROM positions WHERE positions_id = ? FOR UPDATE", [(int) $_POST['position']]);
$actions = $role ? PermissionGroups::change($role['positions_actions'], $_POST, $serverActions) : null;
if ($actions === null) die('2');
$admins = PermissionGroups::serverAdmins();
$DBLIB->where('positions_id', $role['positions_id']);
if (!$DBLIB->update('positions', ['positions_actions' => $actions])) die('2');
$refused = PermissionGroups::lockOut($admins, (int) $AUTH->data['users_userid']);
if ($refused) {
	$DBLIB->rollback();
	die($refused);
}
$DBLIB->commit();
$bCMS->auditLog("UPDATE", "positions", $role['positions_id'] . " - " . $actions, $AUTH->data['users_userid']);
die('1');

/** @OA\Post(
 *     path="/permissions/permissionsEditor.php", 
 *     summary="AdamRMS Permission Editor", 
 *     description="Edit the permissions of a server role  
Requires server permission PERMISSIONS:EDIT. position is a server role id; addpermission and removepermission take one key or an array of keys.
", 
 *     operationId="permissionEditor", 
 *     tags={"permissions"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/text", 
 *             @OA\Schema( 
 *                 type="number", 
 *                 ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="position",
 *         in="query",
 *         description="Server role id",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="removepermission",
 *         in="query",
 *         description="Permission id to remove",
 *         required="undefined", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="addpermission",
 *         in="query",
 *         description="Permission id to add",
 *         required="undefined", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */
