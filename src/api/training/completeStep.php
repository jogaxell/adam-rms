<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Training.php';

if (!isset($_POST['id'])) finish(false, ["code" => "AUTH-ERROR", "message"=> "No auth for action"]);

$DBLIB->where("modulesSteps_deleted",0);
$DBLIB->where("modulesSteps_id",$_POST['id']);
$DBLIB->where("modulesSteps_show",1);
$DBLIB->join("modules", "modules.modules_id=modulesSteps.modules_id", "LEFT");
$DBLIB->where("modules.instances_id", $AUTH->data['instance']['instances_id']); //Only this business's modules
$DBLIB->where("modules.modules_deleted", 0);
$step = $DBLIB->getone("modulesSteps",["modulesSteps.modulesSteps_id","modulesSteps.modules_id"]);
if (!$step) finish(false, ["message"=> "Can't find step"]);

// A module that is offered to them; drafts only for those who see drafts
$module = Training::modules((int) $AUTH->data['instance']['instances_id'], $AUTH->instancePermissionCheck("TRAINING:VIEW:DRAFT_MODULES") ? null : true, (int) $step['modules_id'])[(int) $step['modules_id']] ?? null;
$me = Training::me($AUTH->data);
if (!$module or ($me['positions'] and !Training::offeredTo($module, $me) and !$AUTH->instancePermissionCheck("TRAINING:EDIT"))) finish(false, ["message"=> "Can't find step"]);
$error = Training::completeStep($module, (int) $step['modulesSteps_id'], (int) $AUTH->data['users_userid']);
if ($error) finish(false, ["message"=> $error]);
finish(true);

/** @OA\Post(
 *     path="/training/completeStep.php", 
 *     summary="Complete Step", 
 *     description="Complete a training step
", 
 *     operationId="completeStep", 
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
 *         name="id",
 *         in="query",
 *         description="Step ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */