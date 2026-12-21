<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Auth/serverActions.php';
require_once __DIR__ . '/../../common/libs/Auth/PermissionGroups.php';
header("Content-Type: text/plain");


if (!$AUTH->serverPermissionCheck("PERMISSIONS:EDIT") or !isset($_POST['position'])) die("404");

$DBLIB->startTransaction();
$group = $DBLIB->rawQueryOne("SELECT * FROM positionsGroups WHERE positionsGroups_id = ? FOR UPDATE", [(int) $_POST['position']]);
$actions = $group ? PermissionGroups::change($group['positionsGroups_actions'], $_POST, $serverActions) : null;
if ($actions === null) die('2');
$DBLIB->where('positionsGroups_id', $group['positionsGroups_id']);
if (!$DBLIB->update('positionsGroups', ['positionsGroups_actions' => $actions])) die('2');
if (!PermissionGroups::serverAdminLeft()) {
	$DBLIB->rollback();
	die('Nobody would be able to change server permissions any more, so this was not saved.');
}
$DBLIB->commit();
$bCMS->auditLog("UPDATE", "positionsGroups", $group['positionsGroups_id'] . " - " . $actions, $AUTH->data['users_userid']);
die('1');

/** @OA\Post(
 *     path="/permissions/permissionsEditor.php", 
 *     summary="AdamRMS Permission Editor", 
 *     description="Edit the permissions of an AdamRMS position  
Requires server permission PERMISSIONS:EDIT. position is a server permission group; addpermission and removepermission take one key or an array of keys.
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
 *         description="Position id",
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
