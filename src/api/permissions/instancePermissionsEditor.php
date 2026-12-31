<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Auth/instanceActions.php';
require_once __DIR__ . '/../../common/libs/Auth/PermissionGroups.php';
header("Content-Type: text/plain");


if (!$AUTH->instancePermissionCheck("BUSINESS:ROLES_AND_PERMISSIONS:EDIT") or !isset($_POST['position'])) die("404");

$DBLIB->where ('instancePositions_id', (int) $_POST['position']);
$DBLIB->where ('instances_id', $AUTH->data['instance']['instances_id']);
$position = $DBLIB->getone("instancePositions");
if (!$position) die('2');
$actions = PermissionGroups::change($position['instancePositions_actions'], $_POST, $instanceActions);
if ($actions === null) die('2');
$DBLIB->where ('instancePositions_id', $position['instancePositions_id']);
$DBLIB->where ('instances_id', $AUTH->data['instance']['instances_id']);
if ($DBLIB->update ('instancePositions', ['instancePositions_actions' => $actions])) {
	$bCMS->auditLog("UPDATE", "instancePositions", $position['instancePositions_id'] . " - " . $actions, $AUTH->data['users_userid'], null, $AUTH->data['instance']['instances_id']);
	die('1');
}
else die('2');

/** @OA\Post(
 *     path="/permissions/instancePermissionEditor.php", 
 *     summary="Instance Permission Editor", 
 *     description="Edit the permissions of a position  
Requires Instance Permission BUSINESS:ROLES_AND_PERMISSIONS:EDIT. addpermission and removepermission take one key or an array of keys.
", 
 *     operationId="instancePermissionEditor", 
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
