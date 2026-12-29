<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("TRAINING:EDIT:CERTIFY_USER") or (!isset($_POST['userid']) and !isset($_POST['userids']))) finish(false, ["code" => "AUTH-ERROR", "message"=> "No auth for action"]);

//The module and the users must all be in this business
$DBLIB->where("modules_id", $_POST['modules_id']);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("modules_deleted", 0);
if (!$DBLIB->getOne("modules", ["modules_id"])) finish(false, ["message"=> "Module not found"]);
$users = array_unique(array_map('intval', array_filter(is_array($_POST['userids'] ?? null) ? $_POST['userids'] : [$_POST['userid'] ?? 0], 'is_scalar')));
if (!$users) finish(false, ["message"=> "User not found"]);
foreach ($users as $user) if (!$bCMS->userIsInInstance($user, $AUTH->data['instance']['instances_id'])) finish(false, ["message"=> "User not found"]);
//The day it was done, today unless given
$timestamp = date('Y-m-d H:i:s');
if (!empty($_POST['date'])) {
    $date = is_string($_POST['date']) ? DateTime::createFromFormat('!Y-m-d', $_POST['date']) : false;
    if (!$date or $date->format('Y-m-d') !== $_POST['date'] or $date->format('Y') < 1980) finish(false, ["message"=> "Please choose a date"]);
    if ($_POST['date'] > date('Y-m-d')) finish(false, ["message"=> "The date can't be in the future"]);
    if ($_POST['date'] !== date('Y-m-d')) $timestamp = $_POST['date'] . " 12:00:00";
}
$comment = (is_string($_POST['comment'] ?? null) and trim($_POST['comment']) !== '') ? mb_substr(trim($_POST['comment']), 0, 2000) : null;
$DBLIB->startTransaction();
foreach ($users as $user) {
    $insert = $DBLIB->insert("userModulesCertifications",[
        "users_userid" => $user,
        "userModulesCertifications_approvedBy" => $AUTH->data['users_userid'],
        "modules_id" => $_POST['modules_id'],
        "userModulesCertifications_approvedComment" => $comment,
        "userModulesCertifications_timestamp" => $timestamp
    ]);
    if (!$insert) {
        $DBLIB->rollback();
        finish(false, ["message"=> "Could not add certification"]);
    }
}
$DBLIB->commit();
$bCMS->auditLog("CERTIFY", "userModulesCertifications", json_encode(["modules_id" => (int) $_POST['modules_id'], "users" => array_values($users)]), $AUTH->data['users_userid'], count($users) === 1 ? reset($users) : null);
finish(true);

/** @OA\Post(
 *     path="/training/certify.php", 
 *     summary="Certify", 
 *     description="Certify a user for a module  
Requires instance permission TRAINING:EDIT:CERTIFY_USER
", 
 *     operationId="certify", 
 *     tags={"training"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="userid",
 *         in="query",
 *         description="User ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="modules_id",
 *         in="query",
 *         description="Module ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="comment",
 *         in="query",
 *         description="Comment",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 * )
 */